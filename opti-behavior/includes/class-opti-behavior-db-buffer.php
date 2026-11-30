<?php
/**
 * File buffer for writes made while the separate database is unreachable.
 *
 * When the plugin runs on a second database (OPT-3199) and that server is
 * down, every write the plugin tries is written to a journal file in the data
 * folder (OPT-3196) instead of being lost. As soon as the database answers
 * again the journal is replayed in order (cron every fifteen minutes, plus an
 * opportunistic replay on an admin page load).
 *
 * Rules kept on purpose:
 * - only DML the plugin owns is buffered (INSERT / REPLACE / UPDATE / DELETE);
 *   never a SELECT, never DDL (a schema change belongs to create_table()).
 * - never a fallback write into the WordPress database: the data stays in one
 *   place, which is the whole point of the separate database.
 * - the journal is capped (size + free disk space). Over the cap the oldest
 *   data is kept and the new rows are counted as dropped: a full disk would
 *   take the whole site down, a counted loss would not.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_DB_Buffer {

	/** Sub-folder of the data dir holding the journal files. */
	const DIR = 'db-buffer/';

	/** Journal files waiting to be replayed. */
	const QUEUE_PREFIX = 'queue-';

	/** A journal file taken for the current replay run. */
	const WORK_PREFIX = 'replay-';

	/** File extension of a journal (one JSON record per line). */
	const EXT = '.jsonl';

	/**
	 * Per-site secret part of every journal file name (not autoloaded, never
	 * shown). The folder is protected by .htaccess / web.config only, which
	 * nginx ignores: a name made of the date alone could be guessed.
	 */
	const SECRET_OPTION = 'opti_behavior_db_buffer_secret';

	/** A journal file name that already carries a secret part. */
	const SECRET_NAME_PATTERN = '/-[A-Za-z0-9]{32}\.jsonl$/';

	/** Counters shown in Settings (rows, bytes, dropped, failed, times). */
	const STATE_OPTION = 'opti_behavior_db_buffer_state';

	/**
	 * Autoloaded 0/1 flag: "something is waiting". The counters themselves are
	 * NOT autoloaded (they change on every buffered write), so this flag is how
	 * an admin page load learns there is nothing to do without a query.
	 */
	const PENDING_OPTION = 'opti_behavior_db_buffer_pending';

	/** Only one replay at a time. */
	const LOCK_TRANSIENT = 'opti_behavior_db_buffer_lock';

	/** Lock lifetime: long enough for a batch, short enough after a crash. */
	const LOCK_TTL = 300;

	/** Cron hook replaying the journal. */
	const CRON_HOOK = 'opti_behavior_db_buffer_replay';

	/** Time budget of one replay batch, in seconds. */
	const BATCH_SECONDS = 15;

	/** Hard cap of the journal: over it, new rows are dropped and counted. */
	const MAX_BYTES = 536870912; // 512 MB.

	/** Keep at least this much free disk space. */
	const MIN_FREE_BYTES = 268435456; // 256 MB.

	/** Operations allowed in the journal. */
	const OPS = array( 'insert', 'replace', 'update', 'delete', 'query' );

	/** @var array|null In-memory copy of the counters. */
	private static $state = null;

	/** @var bool Guard: one opportunistic replay per request at most. */
	private static $tried_this_request = false;

	/** @var string|null In-memory copy of the file name secret. */
	private static $secret = null;

	/** @var bool Guard: old date-only names renamed once per request at most. */
	private static $legacy_checked = false;

	/**
	 * Hooks. Called from the plugin bootstrap, in every context (the front-end
	 * ingest writes too, and the cron batch runs outside the admin).
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_replay_now' ), 99 );
	}

	/**
	 * Keep the replay event scheduled while rows are waiting; drop it when the
	 * journal is empty (nothing to do = no cron slot taken).
	 */
	public static function maybe_schedule() {
		if ( ! self::has_pending_flag() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$pending = self::pending_rows();
		$next    = wp_next_scheduled( self::CRON_HOOK );

		if ( $pending > 0 && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'every_fifteen_minutes', self::CRON_HOOK );
		} elseif ( 0 === $pending && $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}
	}

	/**
	 * Cron entry point: replay as much as the time budget allows.
	 */
	public static function run_cron() {
		self::replay( self::BATCH_SECONDS );
	}

	/**
	 * Admin page load: if rows are waiting and the database answers again,
	 * replay a short batch so a small outage heals without waiting for cron.
	 */
	public static function maybe_replay_now() {
		if ( self::$tried_this_request || wp_doing_ajax() ) {
			return;
		}
		self::$tried_this_request = true;

		if ( ! self::has_pending_flag() ) {
			return;
		}

		if ( self::pending_rows() < 1 || ! self::database_ready() ) {
			return;
		}

		self::replay( 5 );
	}

	/* ------------------------------------------------------------------ */
	/* Writing                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Is the buffer the right place for a write right now?
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'Opti_Behavior_DB' )
			&& Opti_Behavior_DB::is_separate()
			&& Opti_Behavior_DB::is_down();
	}

	/**
	 * Queue a row write (insert / replace / update / delete).
	 *
	 * @param string $op    One of insert, replace, update, delete.
	 * @param string $table Full table name, as the caller used it.
	 * @param array  $data  Column => value.
	 * @param array  $extra Optional keys: format, where, where_format.
	 * @return bool True when the record was written to the journal.
	 */
	public static function record( $op, $table, $data, $extra = array() ) {
		$op = strtolower( (string) $op );

		if ( ! in_array( $op, self::OPS, true ) || 'query' === $op ) {
			return false;
		}

		if ( '' === (string) $table || ! is_array( $data ) ) {
			return false;
		}

		$record = array(
			'op'    => $op,
			'table' => (string) $table,
			'data'  => $data,
			't'     => time(),
		);

		foreach ( array( 'format', 'where', 'where_format' ) as $key ) {
			if ( isset( $extra[ $key ] ) && null !== $extra[ $key ] ) {
				$record[ $key ] = $extra[ $key ];
			}
		}

		if ( ( 'update' === $op || 'delete' === $op ) && empty( $record['where'] ) ) {
			// A WHERE-less update/delete is never what the plugin meant to do.
			return false;
		}

		return self::append( $record );
	}

	/**
	 * Queue a raw statement already built by the caller (prepared SQL).
	 *
	 * @param string $sql Statement.
	 * @return bool True when the record was written to the journal.
	 */
	public static function record_query( $sql ) {
		$sql = trim( (string) $sql );

		if ( '' === $sql || ! self::is_buffered_statement( $sql ) ) {
			return false;
		}

		return self::append(
			array(
				'op'  => 'query',
				'sql' => $sql,
				't'   => time(),
			)
		);
	}

	/**
	 * Only the statements that change rows are replayable. A SELECT answered
	 * "nothing" cannot be replayed (nobody is waiting for it any more) and a
	 * schema change is the business of create_table().
	 *
	 * @param string $sql Statement.
	 * @return bool
	 */
	public static function is_buffered_statement( $sql ) {
		// Skip leading comments / parentheses so "/* x */ INSERT" is seen.
		$head = preg_replace( '#^(\s|/\*.*?\*/|--[^\n]*\n|\#[^\n]*\n)+#s', '', (string) $sql );

		return 1 === preg_match( '/^(INSERT|REPLACE|UPDATE|DELETE)\s/i', (string) $head );
	}

	/**
	 * Append one record to the current journal file.
	 *
	 * @param array $record Record.
	 * @return bool
	 */
	private static function append( $record ) {
		$line = wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( ! is_string( $line ) || '' === $line ) {
			self::bump( array( 'dropped' => 1 ) );

			return false;
		}

		$dir = self::dir();
		if ( '' === $dir ) {
			self::bump( array( 'dropped' => 1 ) );

			return false;
		}

		$state = self::state();
		$size  = strlen( $line ) + 1;

		if ( $state['bytes'] + $size > self::MAX_BYTES || ! self::has_free_space( $dir, $size ) ) {
			self::bump( array( 'dropped' => 1 ) );

			return false;
		}

		self::secure_legacy_names( $dir );

		$file = $dir . self::QUEUE_PREFIX . gmdate( 'YmdH' ) . '-' . self::secret() . self::EXT;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Appending to a local journal; WP_Filesystem has no append mode.
		$written = @file_put_contents( $file, $line . "\n", FILE_APPEND | LOCK_EX );

		if ( false === $written || 0 === $written ) {
			self::bump( array( 'dropped' => 1 ) );

			return false;
		}

		self::bump(
			array(
				'rows'  => 1,
				'bytes' => $size,
			)
		);

		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Replaying                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Is the separate database answering right now?
	 *
	 * @return bool
	 */
	public static function database_ready() {
		if ( ! class_exists( 'Opti_Behavior_DB' ) || ! Opti_Behavior_DB::is_separate() ) {
			// Default mode: the journal can only hold rows from a time when the
			// site did use a separate database. They are replayed on the
			// connection the router hands out now, which is the live one.
			return true;
		}

		if ( Opti_Behavior_DB::is_down() ) {
			// Give the circuit breaker a chance to close before every batch.
			delete_transient( Opti_Behavior_DB::DOWN_TRANSIENT );
			Opti_Behavior_DB::flush_cache();
		}

		return Opti_Behavior_DB::is_available();
	}

	/**
	 * Replay the journal, oldest record first, for at most $budget seconds.
	 *
	 * @param int $budget Seconds.
	 * @return array {done:int, failed:int, remaining:int, state:string}
	 */
	public static function replay( $budget = self::BATCH_SECONDS ) {
		$result = array(
			'done'      => 0,
			'failed'    => 0,
			'remaining' => self::pending_rows(),
			'state'     => 'idle',
		);

		$dir = self::dir();
		if ( '' === $dir ) {
			$result['state'] = 'no-folder';

			return $result;
		}

		if ( ! self::lock() ) {
			$result['state'] = 'busy';

			return $result;
		}

		// Files left by an older version under a date-only name: renamed even
		// while the database is still down (the cron keeps running).
		self::secure_legacy_names( $dir, true );

		if ( ! self::database_ready() ) {
			self::unlock();
			$result['state'] = 'database-down';

			return $result;
		}

		$deadline = microtime( true ) + max( 1, (int) $budget );

		foreach ( self::files_to_replay( $dir ) as $file ) {
			if ( microtime( true ) >= $deadline ) {
				$result['state'] = 'time-out';
				break;
			}

			$outcome          = self::replay_file( $file, $deadline );
			$result['done']  += $outcome['done'];
			$result['failed'] += $outcome['failed'];

			if ( 'database-down' === $outcome['state'] ) {
				$result['state'] = 'database-down';
				break;
			}

			if ( 'time-out' === $outcome['state'] ) {
				$result['state'] = 'time-out';
				break;
			}
		}

		self::recount( $dir );
		self::unlock();

		$result['remaining'] = self::pending_rows();

		if ( 'idle' === $result['state'] ) {
			$result['state'] = $result['remaining'] > 0 ? 'more' : 'empty';
		}

		if ( $result['done'] > 0 || $result['failed'] > 0 ) {
			self::bump(
				array(
					'replayed'    => $result['done'],
					'failed'      => $result['failed'],
					'last_replay' => time(),
				)
			);
		}

		return $result;
	}

	/**
	 * The journal files, in the order they must be replayed: the ones a crashed
	 * run left behind first, then the queued ones, oldest name first. Each
	 * queued file is renamed before it is read, so writes that arrive during
	 * the replay land in a fresh file and are never lost.
	 *
	 * @param string $dir Buffer dir (trailing slash).
	 * @return array Absolute paths.
	 */
	private static function files_to_replay( $dir ) {
		$work = glob( $dir . self::WORK_PREFIX . '*' . self::EXT );
		$work = is_array( $work ) ? $work : array();
		sort( $work );

		$queued = glob( $dir . self::QUEUE_PREFIX . '*' . self::EXT );
		$queued = is_array( $queued ) ? $queued : array();
		sort( $queued );

		foreach ( $queued as $file ) {
			$target = $dir . self::WORK_PREFIX . substr( basename( $file ), strlen( self::QUEUE_PREFIX ) );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local journal rotation inside one folder.
			if ( @rename( $file, $target ) ) {
				$work[] = $target;
			}
		}

		return $work;
	}

	/**
	 * Replay one journal file. The records that could not be written are kept:
	 * the file is rewritten with what is left (so a time-out or an outage in
	 * the middle of a big file costs nothing).
	 *
	 * @param string $file     Absolute path.
	 * @param float  $deadline microtime when the batch must stop.
	 * @return array {done:int, failed:int, state:string}
	 */
	private static function replay_file( $file, $deadline ) {
		$out = array(
			'done'   => 0,
			'failed' => 0,
			'state'  => 'done',
		);

		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Line-by-line read of a local journal.
		if ( ! $handle ) {
			$out['state'] = 'unreadable';

			return $out;
		}

		$leftover = '';

		while ( ! feof( $handle ) ) {
			if ( microtime( true ) >= $deadline ) {
				$out['state'] = 'time-out';
				break;
			}

			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}

			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			$record = json_decode( $line, true );
			if ( ! is_array( $record ) || empty( $record['op'] ) ) {
				// Unreadable record: counted, not kept (it would never replay).
				++$out['failed'];
				continue;
			}

			$written = self::write_record( $record );

			if ( 'down' === $written ) {
				$out['state'] = 'database-down';
				$leftover    .= $line . "\n";
				break;
			}

			if ( true === $written ) {
				++$out['done'];
			} else {
				++$out['failed'];
			}
		}

		// Whatever is left in the file after the stopping point stays queued.
		if ( 'done' !== $out['state'] ) {
			while ( ! feof( $handle ) ) {
				$line = fgets( $handle );
				if ( false === $line ) {
					break;
				}
				$leftover .= $line;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Line-by-line journal of visitor writes: WP_Filesystem has no streaming API and is not loaded on a front-end hit.
		fclose( $handle );

		if ( '' !== $leftover ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewriting the local journal with what is left.
			@file_put_contents( $file, $leftover, LOCK_EX );
		} else {
			wp_delete_file( $file );
		}

		return $out;
	}

	/**
	 * Send one record to the database.
	 *
	 * @param array $record Journal record.
	 * @return true|false|string True written, false refused by the server
	 *                           (counted and skipped), 'down' no connection.
	 */
	private static function write_record( $record ) {
		$op = isset( $record['op'] ) ? (string) $record['op'] : '';

		if ( ! in_array( $op, self::OPS, true ) ) {
			return false;
		}

		if ( 'query' === $op ) {
			$sql = isset( $record['sql'] ) ? (string) $record['sql'] : '';
			if ( '' === $sql || ! self::is_buffered_statement( $sql ) ) {
				return false;
			}

			$db = self::connection( self::table_of_statement( $sql ) );
			if ( self::is_dead_end( $db ) ) {
				return 'down';
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Replay of a statement the plugin prepared itself before the outage.
			$ok = $db->query( $sql );

			return self::verdict( $db, false !== $ok );
		}

		$table = isset( $record['table'] ) ? (string) $record['table'] : '';
		$data  = isset( $record['data'] ) && is_array( $record['data'] ) ? $record['data'] : array();

		if ( '' === $table || empty( $data ) ) {
			return false;
		}

		$db = self::connection( $table );
		if ( self::is_dead_end( $db ) ) {
			return 'down';
		}

		$format       = isset( $record['format'] ) ? $record['format'] : null;
		$where        = isset( $record['where'] ) && is_array( $record['where'] ) ? $record['where'] : array();
		$where_format = isset( $record['where_format'] ) ? $record['where_format'] : null;

		switch ( $op ) {
			case 'insert':
				$ok = $db->insert( $table, $data, $format );
				break;
			case 'replace':
				$ok = $db->replace( $table, $data, $format );
				break;
			case 'update':
				if ( empty( $where ) ) {
					return false;
				}
				$ok = $db->update( $table, $data, $where, $format, $where_format );
				break;
			case 'delete':
				if ( empty( $where ) ) {
					return false;
				}
				$ok = $db->delete( $table, $where, $where_format );
				break;
			default:
				return false;
		}

		return self::verdict( $db, false !== $ok );
	}

	/**
	 * A write came back false: tell "the server refused this row" (skip it)
	 * from "the connection is gone" (stop the batch, keep the rows).
	 *
	 * @param wpdb|object $db Connection used.
	 * @param bool        $ok Result of the write.
	 * @return true|false|string
	 */
	private static function verdict( $db, $ok ) {
		if ( $ok ) {
			return true;
		}

		if ( ! self::database_ready() ) {
			return 'down';
		}

		$error = isset( $db->last_error ) ? (string) $db->last_error : '';

		if ( '' !== $error && preg_match( '/(gone away|lost connection|can\'t connect|connection refused|server has gone)/i', $error ) ) {
			if ( class_exists( 'Opti_Behavior_DB' ) ) {
				Opti_Behavior_DB::note_failure( $error );
			}

			return 'down';
		}

		return false;
	}

	/**
	 * The connection a replayed record belongs to (the router decides from the
	 * real table name, so a row of a WordPress table never lands elsewhere).
	 *
	 * @param string $table Table name, '' when unknown.
	 * @return wpdb|object
	 */
	private static function connection( $table ) {
		global $wpdb;

		if ( ! class_exists( 'Opti_Behavior_DB' ) ) {
			return $wpdb;
		}

		if ( '' !== $table ) {
			return Opti_Behavior_DB::db_for( $table );
		}

		return Opti_Behavior_DB::db();
	}

	/**
	 * First table named by a statement, so the router can pick its connection.
	 *
	 * @param string $sql Statement.
	 * @return string Table name, '' when it could not be read.
	 */
	public static function table_of_statement( $sql ) {
		if ( preg_match( '/^\s*(?:INSERT|REPLACE)\s+(?:LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+)*(?:INTO\s+)?`?([A-Za-z0-9_$]+)`?/i', $sql, $m ) ) {
			return $m[1];
		}

		if ( preg_match( '/^\s*UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*`?([A-Za-z0-9_$]+)`?/i', $sql, $m ) ) {
			return $m[1];
		}

		if ( preg_match( '/^\s*DELETE\s+.*?FROM\s+`?([A-Za-z0-9_$]+)`?/is', $sql, $m ) ) {
			return $m[1];
		}

		return '';
	}

	/**
	 * Is this object the stand-in handed out while the database is down?
	 *
	 * @param mixed $db Connection.
	 * @return bool
	 */
	private static function is_dead_end( $db ) {
		return ! is_object( $db ) || $db instanceof Opti_Behavior_DB_Dead_End;
	}

	/* ------------------------------------------------------------------ */
	/* Counters, folder, lock                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Buffer folder, created on first use. '' when the data folder is not
	 * writable (then nothing is buffered, and the loss is counted).
	 *
	 * @param bool $create Create it when missing.
	 * @return string Trailing-slashed path, or ''.
	 */
	public static function dir( $create = true ) {
		return self::resolve_dir( $create );
	}

	/**
	 * The per-site secret part of the journal file names: 32 random letters /
	 * digits, created once, stored in a non-autoloaded option (the options live
	 * in the WordPress database, which answers while the separate one is down).
	 *
	 * @return string
	 */
	private static function secret() {
		if ( is_string( self::$secret ) && '' !== self::$secret ) {
			return self::$secret;
		}

		$stored = get_option( self::SECRET_OPTION, '' );

		if ( ! is_string( $stored ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $stored ) ) {
			try {
				$fresh = bin2hex( random_bytes( 16 ) );
			} catch ( Exception $e ) {
				$fresh = wp_generate_password( 32, false, false );
			}

			// add_option() refuses when another request created it first: then
			// that one wins, so two parallel first writes share one name.
			if ( ! add_option( self::SECRET_OPTION, $fresh, '', false ) ) {
				wp_cache_delete( self::SECRET_OPTION, 'options' );
				$stored = get_option( self::SECRET_OPTION, '' );

				if ( ! is_string( $stored ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $stored ) ) {
					update_option( self::SECRET_OPTION, $fresh, false );
					$stored = $fresh;
				}
			} else {
				$stored = $fresh;
			}
		}

		self::$secret = $stored;

		return self::$secret;
	}

	/**
	 * Rename the journal files written by an older version under a date-only
	 * name (queue-YmdH.jsonl / replay-YmdH.jsonl) so they carry the secret too.
	 * Rows are never lost: rename, or append-then-delete when the target exists.
	 *
	 * A visitor write ($with_work = false) only touches queued files; the
	 * "replay-" files are renamed by the replay itself, under its lock, so a
	 * file being read is never moved from under it.
	 *
	 * @param string $dir       Buffer dir (trailing slash).
	 * @param bool   $with_work Also rename the replay- files (caller holds the lock).
	 * @return int Files renamed.
	 */
	private static function secure_legacy_names( $dir, $with_work = false ) {
		if ( ! $with_work ) {
			if ( self::$legacy_checked ) {
				return 0;
			}
			self::$legacy_checked = true;
		}

		$files = (array) glob( $dir . self::QUEUE_PREFIX . '*' . self::EXT );
		if ( $with_work ) {
			$files = array_merge( $files, (array) glob( $dir . self::WORK_PREFIX . '*' . self::EXT ) );
		}

		$renamed = 0;
		foreach ( $files as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || preg_match( self::SECRET_NAME_PATTERN, basename( $file ) ) ) {
				continue;
			}

			$target = $dir . substr( basename( $file ), 0, -strlen( self::EXT ) ) . '-' . self::secret() . self::EXT;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local journal rename inside one folder.
			if ( ! file_exists( $target ) && @rename( $file, $target ) ) {
				++$renamed;
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local journal file.
			$content = @file_get_contents( $file );
			if ( ! is_string( $content ) ) {
				continue;
			}
			if ( '' !== $content && "\n" !== substr( $content, -1 ) ) {
				$content .= "\n";
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Appending to a local journal; WP_Filesystem has no append mode.
			$written = '' === $content ? 0 : @file_put_contents( $target, $content, FILE_APPEND | LOCK_EX );
			if ( strlen( $content ) === $written ) {
				wp_delete_file( $file );
				++$renamed;
			}
		}

		return $renamed;
	}

	/**
	 * The journal folder (see dir()).
	 *
	 * @param bool $create Create it when missing.
	 * @return string Trailing-slashed path, or ''.
	 */
	private static function resolve_dir( $create ) {
		if ( ! class_exists( 'Opti_Behavior_Storage_Location' ) ) {
			return '';
		}

		$dir = Opti_Behavior_Storage_Location::path( self::DIR );

		if ( '' === $dir ) {
			return '';
		}

		if ( ! is_dir( $dir ) ) {
			if ( ! $create ) {
				return '';
			}

			wp_mkdir_p( $dir );

			if ( ! is_dir( $dir ) ) {
				return '';
			}

			Opti_Behavior_Storage_Location::write_protection_files( $dir );
		}

		return trailingslashit( $dir );
	}

	/**
	 * Counters (rows and bytes waiting, dropped, replayed, failed, times).
	 *
	 * @return array
	 */
	public static function state() {
		if ( null === self::$state ) {
			$stored = get_option( self::STATE_OPTION, array() );

			self::$state = wp_parse_args(
				is_array( $stored ) ? $stored : array(),
				array(
					'rows'        => 0,
					'bytes'       => 0,
					'dropped'     => 0,
					'replayed'    => 0,
					'failed'      => 0,
					'first_write' => 0,
					'last_write'  => 0,
					'last_replay' => 0,
				)
			);
		}

		return self::$state;
	}

	/**
	 * Rows waiting in the journal.
	 *
	 * @return int
	 */
	public static function pending_rows() {
		$state = self::state();

		return max( 0, (int) $state['rows'] );
	}

	/**
	 * Bytes waiting in the journal.
	 *
	 * @return int
	 */
	public static function pending_bytes() {
		$state = self::state();

		return max( 0, (int) $state['bytes'] );
	}

	/**
	 * Add to the counters (negative values allowed).
	 *
	 * @param array $delta rows / bytes / dropped / replayed / failed, or the
	 *                     absolute timestamps last_replay / last_write.
	 */
	private static function bump( $delta ) {
		$state = self::state();

		foreach ( array( 'rows', 'bytes', 'dropped', 'replayed', 'failed' ) as $key ) {
			if ( isset( $delta[ $key ] ) ) {
				$state[ $key ] = max( 0, (int) $state[ $key ] + (int) $delta[ $key ] );
			}
		}

		if ( ! empty( $delta['rows'] ) && (int) $delta['rows'] > 0 ) {
			$state['last_write'] = time();
			if ( empty( $state['first_write'] ) ) {
				$state['first_write'] = $state['last_write'];
			}
		}

		if ( isset( $delta['last_replay'] ) ) {
			$state['last_replay'] = (int) $delta['last_replay'];
		}

		self::$state = $state;
		update_option( self::STATE_OPTION, $state, false );
		self::set_pending_flag( (int) $state['rows'] > 0 );
	}

	/**
	 * The autoloaded "something is waiting" flag (no query).
	 *
	 * @return bool
	 */
	public static function has_pending_flag() {
		return (bool) get_option( self::PENDING_OPTION, 0 );
	}

	/**
	 * Write the flag, only when it changes (it is autoloaded).
	 *
	 * @param bool $pending Rows are waiting.
	 */
	private static function set_pending_flag( $pending ) {
		$pending = $pending ? 1 : 0;

		if ( (int) get_option( self::PENDING_OPTION, 0 ) === $pending ) {
			return;
		}

		update_option( self::PENDING_OPTION, $pending, true );
	}

	/**
	 * Recount the journal from the files themselves (the counters are a cache;
	 * a crash between a write and the option update must not strand rows).
	 *
	 * @param string $dir Buffer dir.
	 */
	private static function recount( $dir ) {
		$files = array_merge(
			(array) glob( $dir . self::QUEUE_PREFIX . '*' . self::EXT ),
			(array) glob( $dir . self::WORK_PREFIX . '*' . self::EXT )
		);

		$rows  = 0;
		$bytes = 0;

		foreach ( $files as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				continue;
			}

			$size   = (int) filesize( $file );
			$bytes += $size;

			if ( $size < 1 ) {
				wp_delete_file( $file );
				continue;
			}

			$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Counting the lines of a local journal.
			if ( ! $handle ) {
				continue;
			}
			while ( false !== fgets( $handle ) ) {
				++$rows;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Line-by-line journal of visitor writes: WP_Filesystem has no streaming API and is not loaded on a front-end hit.
			fclose( $handle );
		}

		$state                = self::state();
		$state['rows']        = $rows;
		$state['bytes']       = $bytes;
		$state['first_write'] = $rows > 0 ? (int) $state['first_write'] : 0;
		self::$state          = $state;
		update_option( self::STATE_OPTION, $state, false );
		self::set_pending_flag( $rows > 0 );
	}

	/**
	 * Enough room left on the volume for one more record?
	 *
	 * @param string $dir  Buffer dir.
	 * @param int    $size Bytes about to be written.
	 * @return bool
	 */
	private static function has_free_space( $dir, $size ) {
		$free = @disk_free_space( $dir );

		if ( false === $free || null === $free ) {
			return true; // Unknown (open_basedir, some hosts): the cap still applies.
		}

		return ( (float) $free - (float) $size ) > self::MIN_FREE_BYTES;
	}

	/**
	 * Take the replay lock.
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			return false;
		}

		set_transient( self::LOCK_TRANSIENT, time(), self::LOCK_TTL );

		return true;
	}

	/**
	 * Release the replay lock.
	 */
	private static function unlock() {
		delete_transient( self::LOCK_TRANSIENT );
	}

	/**
	 * Throw the journal away (Settings / WP-CLI, after an explicit confirmation
	 * by the administrator: the rows are lost on purpose).
	 *
	 * @return int Files removed.
	 */
	public static function discard() {
		$dir = self::dir( false );

		if ( '' === $dir ) {
			return 0;
		}

		$files = array_merge(
			(array) glob( $dir . self::QUEUE_PREFIX . '*' . self::EXT ),
			(array) glob( $dir . self::WORK_PREFIX . '*' . self::EXT )
		);

		$removed = 0;
		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
				++$removed;
			}
		}

		$state                = self::state();
		$state['rows']        = 0;
		$state['bytes']       = 0;
		$state['first_write'] = 0;
		self::$state          = $state;
		update_option( self::STATE_OPTION, $state, false );
		self::set_pending_flag( false );

		return $removed;
	}

	/**
	 * Forget the cached counters (tests, settings save).
	 */
	public static function flush_cache() {
		self::$state              = null;
		self::$tried_this_request = false;
		self::$secret             = null;
		self::$legacy_checked     = false;
	}
}
