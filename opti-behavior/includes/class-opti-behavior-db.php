<?php
/**
 * Database router: where the Opti-Behavior tables live.
 *
 * By default every table stays in the WordPress database and this class is a
 * thin pass-through over the global `$wpdb` (zero extra connection, zero extra
 * query). The site owner can instead point the plugin at a SEPARATE database
 * (Settings -> Storage), so a busy site keeps its WordPress database small and
 * its backups fast.
 *
 * Nothing else in Free or Pro may build a table name with
 * `$wpdb->prefix . 'optibehavior_...'`: every caller asks this class
 * (`Opti_Behavior_DB::table( 'events' )`) and runs its query on
 * `Opti_Behavior_DB::db()`.
 *
 * Precedence:
 *   1. constants in wp-config.php (`OPTI_BEHAVIOR_DB_HOST`, `_NAME`, `_USER`,
 *      `_PASSWORD`, `_PREFIX`) — hosts / agencies; the Settings form is then
 *      read-only,
 *   2. option `opti_behavior_db_location` (Settings -> Storage),
 *   3. the WordPress database (default).
 *
 * Safety rules (a second database must NEVER break the site):
 *   - the connection is opened lazily, on the first query that needs it, never
 *     on plugin load;
 *   - it is opened with a short timeout and `$allow_bail = false`, so a dead
 *     server can never call `wp_die()` on a visitor page;
 *   - after a failure a circuit breaker (60 s transient) stops every further
 *     connection attempt, and `db()` returns a dead-end object whose queries
 *     answer "nothing" instead of throwing;
 *   - there is NO automatic fallback to the WordPress database: that would cut
 *     the data in two halves. Tracking buffers to disk instead.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_DB {

	/** Option holding the chosen database. */
	const OPTION = 'opti_behavior_db_location';

	/** Proof that a verified copy switched this install (OPT-3704). */
	const ACTIVATED_OPTION = 'opti_behavior_db_activated';

	/** Transient raised when the separate database just failed. */
	const DOWN_TRANSIENT = 'opti_behavior_db_down';

	/** How long we stop trying after a failure (seconds). */
	const DOWN_TTL = 60;

	/** Connection timeout in seconds: a visitor must never wait on MySQL. */
	const CONNECT_TIMEOUT = 2;

	/** Prefix of every plugin table, after the site prefix. */
	const TABLE_PREFIX = 'optibehavior_';

	/** Older spelling, still used by the two funnel tables. */
	const LEGACY_TABLE_PREFIX = 'opti_behavior_';

	/** Resolved connection (wpdb subclass), false when it failed. */
	private static $connection = null;

	/** Dead-end object handed out while the separate database is down. */
	private static $dead_end = null;

	/** Runtime cache of the resolved settings. */
	private static $settings_cache = null;

	/**
	 * Safety ceiling for open() (OPT-3591).
	 *
	 * open() hands out an extra connection on the second database (migration,
	 * "Test the connection"). Without a ceiling a long-running process could
	 * hold hundreds of them and eat the whole connection budget of the host:
	 * the site itself then answers "Too many connections".
	 */
	const MAX_EXTRA_CONNECTIONS = 3;

	/** Extra connections handed out by open() and not closed yet. */
	private static $extra_connections = 0;

	/**
	 * Saved settings, already merged with the wp-config constants.
	 *
	 * @return array {mode, host, name, user, password, prefix}
	 */
	public static function settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}

		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$settings = array(
			'mode'      => ( isset( $saved['mode'] ) && 'separate' === $saved['mode'] ) ? 'separate' : 'wp',
			'host'      => isset( $saved['host'] ) ? (string) $saved['host'] : '',
			'name'      => isset( $saved['name'] ) ? (string) $saved['name'] : '',
			'user'      => isset( $saved['user'] ) ? (string) $saved['user'] : '',
			'password'  => '',
			'prefix'    => isset( $saved['prefix'] ) ? (string) $saved['prefix'] : '',
			// OPT-3704: credentials saved but not in use yet. 'mode' is what the
			// site reads and writes right now; 'target' is only a note of what
			// the next "Copy my data and switch" should aim at.
			'target'    => ( isset( $saved['target'] ) && 'separate' === $saved['target'] ) ? 'separate' : '',
			'target_at' => isset( $saved['target_at'] ) ? (int) $saved['target_at'] : 0,
		);

		if ( ! empty( $saved['password'] ) ) {
			$settings['password'] = (string) self::decrypt( (string) $saved['password'] );
		}

		$constants = self::constant_settings();
		if ( ! empty( $constants ) ) {
			$settings           = array_merge( $settings, $constants );
			$settings['mode']   = 'separate';
			$settings['target'] = '';
		}

		self::$settings_cache = $settings;

		return $settings;
	}

	/**
	 * Credentials forced by wp-config.php, empty array when none.
	 *
	 * All of host / name / user must be defined: a half-written block is
	 * ignored, with a notice in the Settings screen.
	 *
	 * @return array
	 */
	public static function constant_settings() {
		$map = array(
			'host'     => 'OPTI_BEHAVIOR_DB_HOST',
			'name'     => 'OPTI_BEHAVIOR_DB_NAME',
			'user'     => 'OPTI_BEHAVIOR_DB_USER',
			'password' => 'OPTI_BEHAVIOR_DB_PASSWORD',
			'prefix'   => 'OPTI_BEHAVIOR_DB_PREFIX',
		);

		$out = array();
		foreach ( $map as $key => $constant ) {
			if ( defined( $constant ) ) {
				$out[ $key ] = (string) constant( $constant );
			}
		}

		if ( empty( $out['host'] ) || empty( $out['name'] ) || empty( $out['user'] ) ) {
			return array();
		}

		return $out;
	}

	/**
	 * True when wp-config decides: the Settings fields are read-only.
	 *
	 * @return bool
	 */
	public static function is_locked_by_constant() {
		return array() !== self::constant_settings();
	}

	/**
	 * Is the plugin configured to use a separate database?
	 *
	 * @return bool
	 */
	public static function is_separate() {
		$settings = self::settings();

		return 'separate' === $settings['mode']
			&& '' !== $settings['host']
			&& '' !== $settings['name']
			&& '' !== $settings['user'];
	}

	/**
	 * Table prefix used for the plugin tables.
	 *
	 * Default mode: the site prefix (`wp_`). Separate mode: the prefix of the
	 * settings, or the site prefix when it is empty — on multisite the site
	 * prefix keeps one set of tables per site inside the shared database.
	 *
	 * @return string
	 */
	public static function prefix() {
		global $wpdb;

		if ( ! self::is_separate() ) {
			return $wpdb->prefix;
		}

		$settings = self::settings();
		if ( '' !== $settings['prefix'] ) {
			$prefix = $settings['prefix'];
			if ( is_multisite() && ! is_main_site() ) {
				$prefix .= get_current_blog_id() . '_';
			}

			return $prefix;
		}

		return $wpdb->prefix;
	}

	/**
	 * Full name of a plugin table.
	 *
	 * @param string $key Table key without prefix, e.g. 'events' or
	 *                    'optibehavior_events' (both accepted).
	 * @return string
	 */
	public static function table( $key ) {
		$key = (string) $key;

		// The two funnel tables were created with the older `opti_behavior_`
		// spelling: they are passed whole and keep their name.
		if ( 0 === strpos( $key, self::LEGACY_TABLE_PREFIX ) ) {
			return self::prefix() . $key;
		}

		if ( 0 === strpos( $key, self::TABLE_PREFIX ) ) {
			$key = substr( $key, strlen( self::TABLE_PREFIX ) );
		}

		return self::prefix() . self::TABLE_PREFIX . $key;
	}

	/**
	 * Full name of a table given without prefix, plugin or WordPress.
	 *
	 * Plugin tables (either spelling) follow the storage routing via table();
	 * anything else keeps the WordPress prefix. For loops over suffix lists
	 * that used `$wpdb->prefix . $suffix` and so missed routed tables (OPT-4486).
	 *
	 * @param string $suffix Table name without prefix.
	 * @return string
	 */
	public static function full_name( $suffix ) {
		global $wpdb;

		$suffix = (string) $suffix;
		if ( self::is_plugin_table( $suffix ) ) {
			return self::table( $suffix );
		}

		return $wpdb->prefix . $suffix;
	}

	/**
	 * Does this full table name belong to the plugin?
	 *
	 * Used where the table name only becomes known at run time (helpers that
	 * receive it as an argument: `table_exists()`, `SHOW TABLES LIKE`,
	 * `OPTIMIZE TABLE`, cleanup loops...). Plugin tables always carry one of
	 * the two plugin spellings in their name, WordPress tables never do, so the
	 * test holds whatever prefix or `esc_like()` escaping the caller used.
	 *
	 * @param string $table Full table name (may be back-quoted or esc_like'd).
	 * @return bool
	 */
	public static function is_plugin_table( $table ) {
		$table = str_replace( array( '\\', '`' ), '', (string) $table );
		if ( '' === $table ) {
			return false;
		}

		return false !== strpos( $table, self::TABLE_PREFIX ) || false !== strpos( $table, self::LEGACY_TABLE_PREFIX );
	}

	/**
	 * The connection to run a query on, decided from the table name.
	 *
	 * Same as `db()` for a plugin table, the WordPress `$wpdb` for anything
	 * else. Call sites where the table arrives as an argument use this instead
	 * of `db()`: the choice is then made from the real name, so a helper shared
	 * with a WordPress table (`wp_options` in the maintenance trait) keeps
	 * running where that table lives.
	 *
	 * @param string $table Full table name.
	 * @return wpdb|Opti_Behavior_DB_Dead_End
	 */
	public static function db_for( $table ) {
		global $wpdb;

		return self::is_plugin_table( $table ) ? self::db() : $wpdb;
	}

	/**
	 * Name of the database a table lives in, decided from the table name.
	 *
	 * @param string $table Full table name.
	 * @return string
	 */
	public static function name_for( $table ) {
		if ( self::is_plugin_table( $table ) ) {
			return self::name();
		}

		return defined( 'DB_NAME' ) ? (string) DB_NAME : '';
	}

	/**
	 * Name of the database the plugin tables really live in.
	 *
	 * Needed by every `information_schema` / `SHOW TABLES` lookup: with the
	 * WordPress DB_NAME the plugin would think its tables are missing and
	 * recreate them.
	 *
	 * @return string
	 */
	public static function name() {
		if ( self::is_separate() ) {
			$settings = self::settings();

			return $settings['name'];
		}

		return defined( 'DB_NAME' ) ? (string) DB_NAME : '';
	}

	/**
	 * The connection to run plugin queries on.
	 *
	 * Default mode: the global `$wpdb`. Separate mode: the second connection,
	 * or a dead-end object when that database is unreachable (no fatal error,
	 * no white page, screens simply show nothing and an admin notice explains
	 * why).
	 *
	 * @return wpdb|Opti_Behavior_DB_Dead_End
	 */
	public static function db() {
		global $wpdb;

		if ( ! self::is_separate() ) {
			return $wpdb;
		}

		if ( self::is_down() ) {
			return self::dead_end();
		}

		if ( null === self::$connection ) {
			self::$connection = self::connect();
		}

		if ( false === self::$connection ) {
			return self::dead_end();
		}

		return self::$connection;
	}

	/**
	 * Is the separate database known to be down right now?
	 *
	 * @return bool
	 */
	public static function is_down() {
		if ( ! self::is_separate() ) {
			return false;
		}

		if ( false === self::$connection ) {
			return true;
		}

		return (bool) get_transient( self::DOWN_TRANSIENT );
	}

	/**
	 * True when plugin queries can be answered right now.
	 *
	 * Callers that write visitor data use this to decide between the database
	 * and the file buffer.
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! self::is_separate() ) {
			return true;
		}

		return ! self::is_down() && false !== self::db() && ! ( self::db() instanceof Opti_Behavior_DB_Dead_End );
	}

	/**
	 * Open the second connection. Never bails, never dies.
	 *
	 * @return wpdb|false
	 */
	private static function connect() {
		$settings = self::settings();

		if ( ! class_exists( 'Opti_Behavior_DB_Connection' ) ) {
			require_once __DIR__ . '/class-opti-behavior-db-connection.php';
		}

		$previous_timeout = ini_get( 'mysqli.connect_timeout' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Short-lived: a visitor must never wait on a dead MySQL host.
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
		@ini_set( 'mysqli.connect_timeout', (string) self::CONNECT_TIMEOUT );

		$connection = new Opti_Behavior_DB_Connection(
			$settings['user'],
			$settings['password'],
			$settings['name'],
			$settings['host']
		);
		// OPT-3746: the only connection allowed to open the circuit breaker.
		$connection->opti_behavior_set_live( true );

		$ok = $connection->opti_behavior_connect();

		if ( false !== $previous_timeout ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restoring the previous value.
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
			@ini_set( 'mysqli.connect_timeout', (string) $previous_timeout );
		}

		if ( ! $ok ) {
			self::note_failure( $connection->last_error );

			return false;
		}

		// OPT-3746: the server is there but the saved database is not (renamed,
		// deleted, right removed). Every query would fail one by one: treated as
		// down, so visits are buffered on disk instead of being lost.
		if ( $connection->opti_behavior_select_failed() ) {
			self::note_failure( $connection->last_error );

			return false;
		}

		delete_transient( self::DOWN_TRANSIENT );

		return $connection;
	}

	/**
	 * Remember that the separate database just failed (circuit breaker).
	 *
	 * @param string $error Driver message, stored for the admin notice.
	 */
	public static function note_failure( $error = '' ) {
		self::$connection = false;
		set_transient( self::DOWN_TRANSIENT, 1, self::DOWN_TTL );
		update_option(
			'opti_behavior_db_last_error',
			array(
				'time'    => time(),
				// OPT-3746: shown on the settings screen, so plain text only.
				'message' => substr( self::plain_error( $error ), 0, 300 ),
			),
			false
		);
	}

	/**
	 * Forget the cached settings and connection (after a settings save).
	 */
	public static function flush_cache() {
		self::$settings_cache = null;
		self::$connection     = null;
		delete_transient( self::DOWN_TRANSIENT );
	}

	/**
	 * The object handed out while the separate database is unreachable.
	 *
	 * @return Opti_Behavior_DB_Dead_End
	 */
	private static function dead_end() {
		if ( null === self::$dead_end ) {
			if ( ! class_exists( 'Opti_Behavior_DB_Dead_End' ) ) {
				require_once __DIR__ . '/class-opti-behavior-db-dead-end.php';
			}
			self::$dead_end = new Opti_Behavior_DB_Dead_End();
		}

		return self::$dead_end;
	}

	/**
	 * Charset / collation clause for a CREATE TABLE on the chosen database.
	 *
	 * @return string
	 */
	public static function charset_collate() {
		$db = self::db();
		if ( method_exists( $db, 'get_charset_collate' ) ) {
			$clause = (string) $db->get_charset_collate();
			if ( '' !== $clause ) {
				return $clause;
			}
		}

		global $wpdb;

		return $wpdb->get_charset_collate();
	}

	/**
	 * Create or update a plugin table on the chosen database.
	 *
	 * `dbDelta()` always talks to the global `$wpdb`, so it can only be used in
	 * default mode. On a separate database the statement is applied by
	 * `sync_separate_table()`: create when missing, otherwise add the columns
	 * and keys the statement describes and the table does not have yet.
	 *
	 * @param string|array $sql CREATE TABLE statement(s), as `dbDelta()` takes
	 *                          them: one statement, several separated by `;`,
	 *                          or an array.
	 * @return bool True when the tables exist afterwards.
	 */
	public static function create_table( $sql ) {
		if ( ! self::is_separate() ) {
			if ( ! function_exists( 'dbDelta' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}
			dbDelta( $sql );

			return true;
		}

		$db = self::db();
		if ( $db instanceof Opti_Behavior_DB_Dead_End ) {
			return false;
		}

		$statements = array();
		foreach ( (array) $sql as $one ) {
			$one = trim( (string) $one );
			if ( '' === $one ) {
				continue;
			}
			// One call can carry several CREATE TABLE statements.
			foreach ( preg_split( '/;\s*(?=CREATE\s+TABLE)/i', $one ) as $piece ) {
				$piece = trim( $piece );
				if ( '' !== $piece ) {
					$statements[] = $piece;
				}
			}
		}

		$ok = ! empty( $statements );
		foreach ( $statements as $statement ) {
			if ( ! self::sync_separate_table( $db, $statement ) ) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * Apply a CREATE TABLE statement on the separate database.
	 *
	 * Stands in for `dbDelta()`, which can only talk to the WordPress
	 * connection. Same contract as the part of `dbDelta()` the plugin relies
	 * on, nothing more: the table is created when missing, and on an existing
	 * table the missing columns and keys are added. Nothing is ever dropped,
	 * narrowed or retyped — a schema that drifted stays as it is rather than
	 * losing data.
	 *
	 * @param object $db  Connection to the separate database.
	 * @param string $sql CREATE TABLE statement.
	 * @return bool True when the table exists afterwards.
	 */
	private static function sync_separate_table( $db, $sql ) {
		if ( ! preg_match( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z0-9_$]+)`?/i', $sql, $m ) ) {
			return false;
		}
		$table = $m[1];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( (string) $table !== (string) $found ) {
			$create = preg_replace( '/^\s*CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $sql );
			$db->query( $create );

			return '' === (string) $db->last_error;
		}

		$wanted = self::parse_create_statement( $sql );
		if ( ! $wanted['columns'] && ! $wanted['keys'] ) {
			return true;
		}

		$have_columns = array();
		$rows         = $db->get_results( 'SHOW COLUMNS FROM `' . $table . '`', ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['Field'] ) ) {
					$have_columns[ strtolower( $row['Field'] ) ] = 1;
				}
			}
		}
		if ( ! $have_columns ) {
			// The table answered SHOW TABLES but not SHOW COLUMNS: leave it alone.
			return true;
		}

		foreach ( $wanted['columns'] as $name => $definition ) {
			if ( isset( $have_columns[ strtolower( $name ) ] ) ) {
				continue;
			}
			$db->query( 'ALTER TABLE `' . $table . '` ADD COLUMN `' . $name . '` ' . $definition );
		}

		$have_keys = array();
		$rows      = $db->get_results( 'SHOW INDEX FROM `' . $table . '`', ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['Key_name'] ) ) {
					$have_keys[ strtolower( $row['Key_name'] ) ] = 1;
				}
			}
		}

		foreach ( $wanted['keys'] as $name => $definition ) {
			if ( isset( $have_keys[ strtolower( $name ) ] ) ) {
				continue;
			}
			$db->query( 'ALTER TABLE `' . $table . '` ADD ' . $definition );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared

		return true;
	}

	/**
	 * Columns and keys described by a CREATE TABLE statement.
	 *
	 * @param string $sql CREATE TABLE statement.
	 * @return array{columns: array<string,string>, keys: array<string,string>}
	 */
	private static function parse_create_statement( $sql ) {
		$out = array(
			'columns' => array(),
			'keys'    => array(),
		);

		$open = strpos( $sql, '(' );
		if ( false === $open ) {
			return $out;
		}
		$close = strrpos( $sql, ')' );
		if ( false === $close || $close <= $open ) {
			return $out;
		}
		$body = substr( $sql, $open + 1, $close - $open - 1 );

		// Split on the commas that are not inside parentheses.
		$parts = array();
		$depth = 0;
		$piece = '';
		$len   = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $body[ $i ];
			if ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c ) {
				--$depth;
			}
			if ( ',' === $c && 0 === $depth ) {
				$parts[] = $piece;
				$piece   = '';
				continue;
			}
			$piece .= $c;
		}
		$parts[] = $piece;

		foreach ( $parts as $part ) {
			$part = trim( preg_replace( '/\s+/', ' ', $part ) );
			if ( '' === $part ) {
				continue;
			}

			if ( preg_match( '/^PRIMARY\s+KEY\b/i', $part ) ) {
				$out['keys']['primary'] = $part;
				continue;
			}
			if ( preg_match( '/^(?:(?:UNIQUE|FULLTEXT|SPATIAL)\s+)?(?:KEY|INDEX)\s+`?([a-zA-Z0-9_$]+)`?\s*\(/i', $part, $km ) ) {
				$out['keys'][ $km[1] ] = $part;
				continue;
			}
			if ( preg_match( '/^(?:CONSTRAINT|FOREIGN\s+KEY|CHECK)\b/i', $part ) ) {
				continue;
			}
			if ( preg_match( '/^`?([a-zA-Z0-9_$]+)`?\s+(.+)$/', $part, $cm ) ) {
				$out['columns'][ $cm[1] ] = $cm[2];
			}
		}

		return $out;
	}

	/**
	 * Does a plugin table exist on the chosen database?
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		$db = self::db();
		if ( $db instanceof Opti_Behavior_DB_Dead_End ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return (string) $table === (string) $found;
	}

	/**
	 * Why a connection attempt failed, as precisely as MySQL allows (OPT-3704).
	 *
	 * "the server did not answer" was shown for a wrong password too, which
	 * sent owners looking for a firewall problem that did not exist.
	 *
	 * @param Opti_Behavior_DB_Connection $connection The failed connection.
	 * @return string
	 */
	private static function connect_failure_message( $connection ) {
		if ( '' !== (string) $connection->last_error ) {
			return (string) $connection->last_error;
		}

		if ( method_exists( $connection, 'opti_behavior_connect_error' ) ) {
			$detail = $connection->opti_behavior_connect_error();
			if ( '' !== $detail ) {
				return $detail;
			}
		}

		return __( 'the server did not answer', 'opti-behavior' );
	}

	/**
	 * A driver message fit for a screen: no HTML, one line (OPT-3746).
	 *
	 * `wpdb::select()` bails with a whole HTML page ("<h1>Cannot select
	 * database</h1>..."), which was printed as raw text in the red notice.
	 *
	 * @param string $message Raw driver or wpdb message.
	 * @return string
	 */
	private static function plain_error( $message ) {
		$message = (string) $message;
		// <h1>a</h1><p>b</p> must not become "ab".
		$message = preg_replace( '#<(?:/p|/h[1-6]|br\s*/?|/li|/ul)>#i', ' ', $message );
		$message = wp_strip_all_tags( $message );
		$message = preg_replace( '/\s+/', ' ', $message );

		return trim( $message );
	}

	/**
	 * Why these credentials were refused, in plain words (OPT-3746).
	 *
	 * Four different answers, because four different things have to be fixed:
	 * the database does not exist, the user is not allowed on it, the server
	 * did not answer at all, or the user may not create tables there.
	 *
	 * @param string $message Plain driver message.
	 * @param string $name    Database name that was tried.
	 * @return WP_Error
	 */
	private static function refused_error( $message, $name ) {
		$message = self::plain_error( $message );

		if ( false !== stripos( $message, 'Unknown database' ) || preg_match( '/\b1049\b/', $message ) ) {
			return self::missing_database_error( $name );
		}

		if ( false !== stripos( $message, 'Access denied' ) || preg_match( '/\b104[45]\b/', $message ) ) {
			return new WP_Error(
				'opti_behavior_db_denied',
				sprintf(
					/* translators: %s: database error message. */
					__( 'The database server refused this user or this password. Check the user name and the password given by your host. (%s)', 'opti-behavior' ),
					$message
				)
			);
		}

		return new WP_Error(
			'opti_behavior_db_unreachable',
			sprintf(
				/* translators: %s: database error message. */
				__( 'The database server did not answer: %s. Check the host name, and that your host allows this connection.', 'opti-behavior' ),
				$message
			)
		);
	}

	/**
	 * "This database does not exist" (OPT-3746).
	 *
	 * @param string $name Database name that was tried.
	 * @return WP_Error
	 */
	private static function missing_database_error( $name ) {
		return new WP_Error(
			'opti_behavior_db_missing',
			sprintf(
				/* translators: %s: database name. */
				__( 'This database does not exist, or this user has no access to it: %s. Check its name in your hosting account.', 'opti-behavior' ),
				$name
			)
		);
	}

	/**
	 * Try a set of credentials without touching the saved ones.
	 *
	 * Used by the "Test the connection" button.
	 *
	 * @param array $creds {host, name, user, password}
	 * @return true|WP_Error
	 */
	public static function test_credentials( $creds ) {
		$host = isset( $creds['host'] ) ? trim( (string) $creds['host'] ) : '';
		$name = isset( $creds['name'] ) ? trim( (string) $creds['name'] ) : '';
		$user = isset( $creds['user'] ) ? trim( (string) $creds['user'] ) : '';
		$pass = isset( $creds['password'] ) ? (string) $creds['password'] : '';

		if ( '' === $host || '' === $name || '' === $user ) {
			return new WP_Error( 'opti_behavior_db_incomplete', __( 'Host, database name and user are all required.', 'opti-behavior' ) );
		}

		if ( ! class_exists( 'Opti_Behavior_DB_Connection' ) ) {
			require_once __DIR__ . '/class-opti-behavior-db-connection.php';
		}

		$previous_timeout = ini_get( 'mysqli.connect_timeout' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Short-lived: the admin must not wait on a dead MySQL host.
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
		@ini_set( 'mysqli.connect_timeout', (string) self::CONNECT_TIMEOUT );

		$probe = new Opti_Behavior_DB_Connection( $user, $pass, $name, $host );
		$ok    = $probe->opti_behavior_connect();

		if ( false !== $previous_timeout ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restoring the previous value.
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
			@ini_set( 'mysqli.connect_timeout', (string) $previous_timeout );
		}

		if ( ! $ok ) {
			$message = self::connect_failure_message( $probe );
			// OPT-3591: a failed attempt can still hold a socket; drop it.
			$probe->opti_behavior_close();

			return self::refused_error( $message, $name );
		}

		// OPT-3746: the server answered but the database name is unknown. Said
		// plainly, with the name, instead of the HTML page wpdb bails with.
		if ( $probe->opti_behavior_select_failed() ) {
			$probe->opti_behavior_close();

			return self::missing_database_error( $name );
		}

		// A table must be creatable, or the migration would fail halfway.
		$probe_table = 'optibehavior_probe_' . wp_rand( 100000, 999999 );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$probe->query( 'CREATE TABLE `' . $probe_table . '` (id BIGINT UNSIGNED NOT NULL) ' . $probe->get_charset_collate() );
		if ( '' !== (string) $probe->last_error ) {
			$error = self::plain_error( (string) $probe->last_error );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$select_failed = $probe->opti_behavior_select_failed();
			$probe->opti_behavior_close();

			// OPT-3746: a database that went away mid-probe is not a missing right.
			if ( $select_failed ) {
				return self::missing_database_error( $name );
			}

			return new WP_Error(
				'opti_behavior_db_no_create',
				sprintf(
					/* translators: %s: database error message. */
					__( 'Connected, but this user may not create tables in this database. Ask your host to grant it the CREATE right. (%s)', 'opti-behavior' ),
					$error
				)
			);
		}
		$probe->query( 'DROP TABLE IF EXISTS `' . $probe_table . '`' );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// OPT-3591: the probe is over; nothing must stay open on the target.
		$probe->opti_behavior_close();

		return true;
	}

	/**
	 * Open a connection on a given set of credentials, without saving them and
	 * without touching the connection the plugin is using.
	 *
	 * Used by the table migration (OPT-3199), which has to read one database
	 * and write the other at the same time.
	 *
	 * @param array $creds {host, name, user, password}
	 * @return Opti_Behavior_DB_Connection|WP_Error
	 */
	public static function open( $creds ) {
		$host = isset( $creds['host'] ) ? trim( (string) $creds['host'] ) : '';
		$name = isset( $creds['name'] ) ? trim( (string) $creds['name'] ) : '';
		$user = isset( $creds['user'] ) ? trim( (string) $creds['user'] ) : '';
		$pass = isset( $creds['password'] ) ? (string) $creds['password'] : '';

		if ( '' === $host || '' === $name || '' === $user ) {
			return new WP_Error( 'opti_behavior_db_incomplete', __( 'Host, database name and user are all required.', 'opti-behavior' ) );
		}

		if ( ! class_exists( 'Opti_Behavior_DB_Connection' ) ) {
			require_once __DIR__ . '/class-opti-behavior-db-connection.php';
		}

		// OPT-3591: never hold more than a handful of extra connections. A caller
		// that forgot to close gets the same answer as a busy server, so it takes
		// the existing "wait and try again" road (D7 of OPT-3566) instead of
		// filling the connection table of the host.
		if ( self::$extra_connections >= self::MAX_EXTRA_CONNECTIONS ) {
			return new WP_Error(
				'opti_behavior_db_too_many_local',
				__( 'Connection refused: too many connections are already open on the second database. Try again in a moment.', 'opti-behavior' )
			);
		}

		$previous_timeout = ini_get( 'mysqli.connect_timeout' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Short-lived: nothing may hang on a dead MySQL host.
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
		@ini_set( 'mysqli.connect_timeout', (string) self::CONNECT_TIMEOUT );

		$connection = new Opti_Behavior_DB_Connection( $user, $pass, $name, $host );
		$ok         = $connection->opti_behavior_connect();

		if ( false !== $previous_timeout ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restoring the previous value.
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Connection timeout only, restored right after; a visitor must never wait on a dead MySQL host.
			@ini_set( 'mysqli.connect_timeout', (string) $previous_timeout );
		}

		if ( ! $ok ) {
			$message = self::connect_failure_message( $connection );
			$connection->opti_behavior_close();

			return self::refused_error( $message, $name );
		}

		// OPT-3746: unknown database name, said plainly (and nothing left open).
		if ( $connection->opti_behavior_select_failed() ) {
			$connection->opti_behavior_close();

			return self::missing_database_error( $name );
		}

		++self::$extra_connections;

		return $connection;
	}

	/**
	 * Close a connection handed out by open() (OPT-3591).
	 *
	 * Every caller of open() must call this when its round is over, success or
	 * failure: PHP only closes connections when the process ends, and a
	 * background job runs round after round inside the same process.
	 *
	 * @param mixed $connection What open() returned (anything else is ignored).
	 * @return bool True when a connection was really closed.
	 */
	public static function close( $connection ) {
		if ( ! ( $connection instanceof Opti_Behavior_DB_Connection ) ) {
			return false;
		}

		// The plugin's own connection is reused all request long: never close it
		// here, or the next query of the page would reconnect for nothing.
		if ( self::$connection instanceof Opti_Behavior_DB_Connection && $connection === self::$connection ) {
			return false;
		}

		$closed = $connection->opti_behavior_close();

		if ( self::$extra_connections > 0 ) {
			--self::$extra_connections;
		}

		return $closed;
	}

	/**
	 * How many extra connections open() is holding right now (tests, D7 guard).
	 *
	 * @return int
	 */
	public static function extra_connections() {
		return (int) self::$extra_connections;
	}

	/**
	 * Save the chosen database.
	 *
	 * OPT-3704: saving a separate database NEVER moves the site onto it. The
	 * credentials are kept as the target of the next copy, the site keeps
	 * reading and writing the database it uses now, and only the end of
	 * "Copy my data and switch" (after the row counts were verified) activates
	 * the new one — which is what the screen has always promised. Before this,
	 * a plain Save switched the reads at once: the existing rows stayed behind
	 * in the WordPress database, the screens showed zero, and the new visits
	 * landed in the empty database (data cut in two).
	 *
	 * The password is stored encrypted with the WordPress keys, never in clear
	 * text and never echoed back to the form.
	 *
	 * @param string $mode     'wp' or 'separate'.
	 * @param array  $creds    {host, name, user, password, prefix}; an empty
	 *                         password keeps the saved one.
	 * @param bool   $activate True only for the end of a verified copy: the
	 *                         site really changes database. Default false.
	 * @return array|WP_Error The saved settings.
	 */
	public static function save_location( $mode, $creds = array(), $activate = false ) {
		if ( self::is_locked_by_constant() ) {
			return new WP_Error( 'opti_behavior_db_locked', __( 'The database is set in wp-config.php: this setting is read-only.', 'opti-behavior' ) );
		}

		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		if ( 'separate' !== $mode ) {
			// Going back to the WordPress database moves data too: the rows
			// written while the separate database was in use live there. Only
			// the end of a verified copy back may flip the switch.
			if ( ! $activate && self::is_separate() ) {
				return new WP_Error(
					'opti_behavior_db_needs_copy_back',
					__( 'Your tables are in the separate database. Use "Bring my data back to the WordPress database" so every row is copied first: saving alone would leave them behind.', 'opti-behavior' )
				);
			}

			$next           = $saved;
			$next['mode']   = 'wp';
			$next['target'] = '';
			unset( $next['target_at'] );
			update_option( self::OPTION, $next, false );

			if ( $activate ) {
				delete_option( self::ACTIVATED_OPTION );
			}

			self::flush_cache();

			return self::settings();
		}

		$host = isset( $creds['host'] ) ? trim( (string) $creds['host'] ) : '';
		$name = isset( $creds['name'] ) ? trim( (string) $creds['name'] ) : '';
		$user = isset( $creds['user'] ) ? trim( (string) $creds['user'] ) : '';
		$pass = isset( $creds['password'] ) ? (string) $creds['password'] : '';
		$pre  = isset( $creds['prefix'] ) ? trim( (string) $creds['prefix'] ) : '';

		if ( '' === $pass && ! empty( $saved['password'] ) ) {
			$pass = (string) self::decrypt( (string) $saved['password'] );
		}

		if ( '' !== $pre && ! preg_match( '/^[A-Za-z0-9_]{1,32}$/', $pre ) ) {
			return new WP_Error( 'opti_behavior_db_prefix', __( 'The table prefix may only contain letters, numbers and underscores.', 'opti-behavior' ) );
		}

		$test = self::test_credentials(
			array(
				'host'     => $host,
				'name'     => $name,
				'user'     => $user,
				'password' => $pass,
			)
		);
		if ( is_wp_error( $test ) ) {
			return $test;
		}

		if ( ! $activate && self::is_separate() ) {
			// Already on a separate database: pointing it at ANOTHER one without
			// copying would cut the data in two just the same.
			$live = self::settings();
			if ( $host !== $live['host'] || $name !== $live['name'] || $pre !== $live['prefix'] ) {
				return new WP_Error(
					'opti_behavior_db_needs_copy',
					__( 'Your tables are in the database the plugin uses now. Bring them back to the WordPress database first, then save and copy them to the new one: saving alone would leave them behind.', 'opti-behavior' )
				);
			}
		}

		$next = array(
			'mode'     => 'separate',
			'host'     => $host,
			'name'     => $name,
			'user'     => $user,
			'password' => self::encrypt( $pass ),
			'prefix'   => $pre,
			'target'   => '',
		);

		if ( ! $activate && ! self::is_separate() ) {
			// Saved, not used: the site stays on the WordPress database until
			// the copy ends (OPT-3704).
			$next['mode']      = 'wp';
			$next['target']    = 'separate';
			$next['target_at'] = time();
		}

		update_option( self::OPTION, $next, false );

		if ( $activate ) {
			// Durable proof that a verified copy switched this install, kept
			// even if the owner hides the finished migration (OPT-3704).
			update_option(
				self::ACTIVATED_OPTION,
				array(
					'host'   => $host,
					'name'   => $name,
					'prefix' => $pre,
					'at'     => time(),
				),
				false
			);
		}

		self::flush_cache();

		return self::settings();
	}

	/**
	 * Activate a separate database for real (end of a verified copy, OPT-3704).
	 *
	 * @param array $creds {host, name, user, password, prefix}.
	 * @return array|WP_Error
	 */
	public static function activate_separate( $creds ) {
		return self::save_location( 'separate', $creds, true );
	}

	/**
	 * Activate the WordPress database for real (end of a verified copy back).
	 *
	 * @return array|WP_Error
	 */
	public static function activate_wp() {
		return self::save_location( 'wp', array(), true );
	}

	/**
	 * Is a separate database saved as the target of the next copy, while the
	 * site still reads and writes the WordPress database? (OPT-3704)
	 *
	 * @return bool
	 */
	public static function has_pending_target() {
		$settings = self::settings();

		return 'separate' === $settings['target']
			&& 'separate' !== $settings['mode']
			&& '' !== $settings['host']
			&& '' !== $settings['name']
			&& '' !== $settings['user'];
	}

	/**
	 * The saved-but-unused credentials, password in clear text (OPT-3704).
	 *
	 * @return array Empty array when there is no pending target.
	 */
	public static function pending_target() {
		if ( ! self::has_pending_target() ) {
			return array();
		}

		$settings = self::settings();

		return array(
			'host'     => $settings['host'],
			'name'     => $settings['name'],
			'user'     => $settings['user'],
			'password' => $settings['password'],
			'prefix'   => $settings['prefix'],
			'saved_at' => (int) $settings['target_at'],
		);
	}

	/**
	 * Did a verified copy ever switch this install onto the database it uses?
	 * (OPT-3704)
	 *
	 * @return bool
	 */
	public static function activation_recorded() {
		if ( ! self::is_separate() ) {
			return false;
		}

		$mark = get_option( self::ACTIVATED_OPTION, array() );
		if ( ! is_array( $mark ) || empty( $mark['name'] ) ) {
			return false;
		}

		$settings = self::settings();

		return (string) $mark['name'] === (string) $settings['name'];
	}

	/**
	 * Put a site that was switched without a copy back on the WordPress
	 * database (OPT-3704, repair of the 1.11.1 bug).
	 *
	 * The credentials are kept as the pending target, nothing is copied and
	 * nothing is deleted: the rows already written in the other database stay
	 * there, and the owner decides what to do with them.
	 *
	 * @return bool True when the mode was put back to 'wp'.
	 */
	public static function demote_to_pending_target() {
		if ( self::is_locked_by_constant() ) {
			return false;
		}

		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) || ! isset( $saved['mode'] ) || 'separate' !== $saved['mode'] ) {
			return false;
		}

		$saved['mode']      = 'wp';
		$saved['target']    = 'separate';
		$saved['target_at'] = isset( $saved['target_at'] ) ? (int) $saved['target_at'] : time();

		update_option( self::OPTION, $saved, false );
		self::flush_cache();

		return true;
	}

	/**
	 * Encrypt the database password with the WordPress keys.
	 *
	 * Changing the keys in wp-config makes the password unreadable: the
	 * Settings screen says so, and the owner types it again.
	 *
	 * @param string $value Clear text.
	 * @return string Stored form.
	 */
	public static function encrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'plain:' . base64_encode( $value );
		}

		$iv     = substr( hash( 'sha256', self::key_salt(), true ), 0, 16 );
		$cipher = openssl_encrypt( $value, 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return 'plain:' . base64_encode( $value );
		}

		return 'aes:' . base64_encode( $cipher );
	}

	/**
	 * Read back a stored password.
	 *
	 * @param string $stored Stored form.
	 * @return string Clear text, '' when the keys changed.
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 === strpos( $stored, 'plain:' ) ) {
			return (string) base64_decode( substr( $stored, 6 ) );
		}

		if ( 0 !== strpos( $stored, 'aes:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$iv    = substr( hash( 'sha256', self::key_salt(), true ), 0, 16 );
		$clear = openssl_decrypt( (string) base64_decode( substr( $stored, 4 ) ), 'aes-256-cbc', self::encryption_key(), OPENSSL_RAW_DATA, $iv );

		return false === $clear ? '' : (string) $clear;
	}

	/**
	 * Key material: the WordPress secret keys, never a plugin constant.
	 *
	 * @return string
	 */
	private static function encryption_key() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
		if ( '' === $material ) {
			$material = (string) get_option( 'opti_behavior_db_key_fallback' );
			if ( '' === $material ) {
				$material = wp_generate_password( 64, true, true );
				update_option( 'opti_behavior_db_key_fallback', $material, false );
			}
		}

		return hash( 'sha256', $material, true );
	}

	/**
	 * Salt for the initialisation vector.
	 *
	 * @return string
	 */
	private static function key_salt() {
		return ( defined( 'AUTH_SALT' ) ? AUTH_SALT : 'opti-behavior' ) . self::OPTION;
	}
}
