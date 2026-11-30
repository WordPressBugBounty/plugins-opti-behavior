<?php
/**
 * Give the deleted rows' disk space back to the operating system (OPT-3721).
 *
 * A retention purge deletes rows; InnoDB keeps their pages inside the
 * tablespace (DATA_FREE grows, the .ibd file does not shrink). The schema
 * migration tick already runs `OPTIMIZE TABLE`, but only under a size ceiling
 * of 64 / 128 MB (OPT-3374): exactly the big tables that hold the freed space
 * are never rebuilt. Measured on the QA copy (15/11): `optibehavior_pageviews`
 * 2 825 MB on disk, 173 MB DATA_FREE, 60 live rows, and `run_tick()` returning
 * "nothing to do".
 *
 * So this class rebuilds ONE table at a time, with the guards the size ceiling
 * was protecting the site from:
 *
 *  - online rebuild only: `ALTER TABLE … ENGINE=InnoDB, ALGORITHM=INPLACE,
 *    LOCK=NONE`. A server that refuses it gets a journal line, never a
 *    locking fallback;
 *  - at night only (01:00-05:00 site time) when nobody asked for it;
 *  - free disk space checked first: a rebuild copies the table, so it needs
 *    its whole footprint again (+ 10 %). Unknown free space (remote database,
 *    `disk_free_space()` disabled) = no automatic rebuild at all;
 *  - never two rebuilds at once, never during a database or folder migration;
 *  - one journal line per table (before → after, MB reclaimed, duration) or
 *    the reason it did not run.
 *
 * @package OptiBehavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Opti_Behavior_DB_Space_Reclaim
 */
class Opti_Behavior_DB_Space_Reclaim {

	/** One-off hook: the Storage screen button + the continuation of a queue. */
	const HOOK = 'opti_behavior_db_space_reclaim_run';

	/** State option (not autoloaded). */
	const STATE_OPTION = 'opti_behavior_db_space_reclaim_state';

	/** Shared lock: one rebuild at a time, whoever started it. */
	const LOCK_OPTION = 'opti_behavior_db_space_reclaim_lock';

	/** A rebuild of a multi-gigabyte table may hold the lock this long. */
	const LOCK_TTL = 3 * HOUR_IN_SECONDS;

	/** Journal / history type. */
	const LOG_TYPE = 'db-space-reclaim';

	/** Minimum reclaimable space (MB) worth a rebuild. */
	const MIN_FREE_MB = 64.0;

	/** …and minimum share of the table's footprint. */
	const MIN_FREE_RATIO = 0.20;

	/** Night window (site time), start hour included, end hour excluded. */
	const WINDOW_START_HOUR = 1;
	const WINDOW_END_HOUR   = 5;

	/** Do not rebuild the same table again before this delay. */
	const RETRY_AFTER = 7 * DAY_IN_SECONDS;

	/** Copy headroom: a rebuild needs the footprint again, plus 10 %. */
	const DISK_HEADROOM = 1.10;

	/**
	 * Generous disk footprint (bytes) allowed per live row, data + indexes, for
	 * this plugin's widest row. Used to tell a legitimately big table from a
	 * purged one: `DATA_FREE` does NOT grow after a mass DELETE on InnoDB
	 * (2 825 MB table, 0 live rows, DATA_FREE 173 MB = 6 % on the QA copy), so
	 * it cannot be the measure of what a rebuild gives back. The live rows can.
	 */
	const ROW_BYTES_GENEROUS = 1024;

	/**
	 * A table whose live rows explain less than this share of its footprint has
	 * been purged: a rebuild gives back (almost) everything else.
	 */
	const EXPLAINED_RATIO = 0.5;

	/** A bounded live-row count scans pages: its answer is reused this long. */
	const ROWS_CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * One transient per table holds every row answer of that table (the bounded
	 * scans, keyed by their ceiling, and the estimate). One key per table is what
	 * makes `flush_rows_cache()` possible: a purge that deleted rows must not be
	 * hidden by a six-hour-old count (OPT-3835).
	 */
	const ROWS_CACHE_PREFIX = 'opti_behavior_reclaim_rows_';

	/**
	 * The row count of a table too big to scan comes from InnoDB statistics, which
	 * are sampled: a table is only called bloated when it still looks bloated with
	 * twice as many rows as the estimate. In doubt, we do not touch the table.
	 */
	const ESTIMATE_SAFETY = 2.0;

	/**
	 * A live-row count reads pages, so it is stopped at this many rows. A table
	 * that still has that many live rows is treated as "the rows explain the
	 * size": no rebuild. Being wrong this way costs nothing (the table is left
	 * alone); scanning millions of rows on every Storage screen would cost the
	 * site. 200 000 rows at the generous 1 KB each already account for ~195 MB.
	 */
	const MAX_SCAN_ROWS = 200000;

	/**
	 * How many live-statistics scopes are open (nested calls share one setting).
	 *
	 * @var int
	 */
	private static $stats_depth = 0;

	/**
	 * `information_schema_stats_expiry` of the session before the first scope,
	 * put back when the last one closes. Null when the server does not know the
	 * variable (MySQL 5.7, MariaDB: always live) or when it was already 0.
	 *
	 * @var int|null
	 */
	private static $stats_expiry_saved = null;

	/**
	 * Ask this session for live INFORMATION_SCHEMA statistics, remembering what
	 * it answered with before.
	 *
	 * MySQL 8 caches those statistics for a day: sizes and row counts of a table
	 * purged this morning still look full. Every reading of one card has to come
	 * from the same world, otherwise the screen offers a rebuild on a size that
	 * no longer exists and the journal reports a gain nobody got (OPT-3844: the
	 * same table read 1 052.5 MB then 0.09 MB inside one request). Scopes nest,
	 * and `live_stats_end()` always puts the session back as it was: nothing of
	 * this leaks into the rest of the request.
	 *
	 * @return void
	 */
	private static function live_stats_begin() {
		if ( ! class_exists( 'Opti_Behavior_DB' ) ) {
			return;
		}
		++self::$stats_depth;
		if ( self::$stats_depth > 1 ) {
			return;
		}

		$db = Opti_Behavior_DB::db();

		// MySQL 5.7 and MariaDB do not know the variable (they are always live):
		// their error is expected, dropped, and nothing is changed for them.
		$suppress = $db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- session setting, no table involved.
		$before = $db->get_var( 'SELECT @@SESSION.information_schema_stats_expiry' );
		$db->suppress_errors( $suppress );
		$db->last_error = '';

		if ( null === $before || ! is_numeric( $before ) ) {
			self::$stats_expiry_saved = null;
			return;
		}

		self::$stats_expiry_saved = (int) $before;
		if ( 0 === self::$stats_expiry_saved ) {
			return;
		}

		$suppress = $db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- session setting, no table involved.
		$db->query( 'SET SESSION information_schema_stats_expiry = 0' );
		$db->suppress_errors( $suppress );
		$db->last_error = '';
	}

	/**
	 * Close one live-statistics scope and, for the last one, give the session
	 * back the setting it had.
	 *
	 * @return void
	 */
	private static function live_stats_end() {
		if ( self::$stats_depth < 1 ) {
			return;
		}
		--self::$stats_depth;
		if ( self::$stats_depth > 0 ) {
			return;
		}

		$saved                    = self::$stats_expiry_saved;
		self::$stats_expiry_saved = null;
		if ( null === $saved || 0 === $saved || ! class_exists( 'Opti_Behavior_DB' ) ) {
			return;
		}

		$db       = Opti_Behavior_DB::db();
		$suppress = $db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- session setting, no table involved.
		$db->query( $db->prepare( 'SET SESSION information_schema_stats_expiry = %d', $saved ) );
		$db->suppress_errors( $suppress );
		$db->last_error = '';
	}

	/**
	 * Stored state.
	 *
	 * @return array {
	 *     @type array  $queue      Table names asked for by the admin.
	 *     @type array  $running    { table, started, bytes_before } while an ALTER runs.
	 *     @type array  $done       table => timestamp of the last rebuild.
	 *     @type array  $manual     table => reason the server refused an online rebuild.
	 *     @type array  $last       Summary of the last tick.
	 *     @type bool   $disk_ack   Admin confirmed a rebuild with unknown free space.
	 * }
	 */
	public static function get_state() {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Save the state (never autoloaded).
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save_state( array $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Is the clock inside the night window of the site?
	 *
	 * @param int|null $timestamp UTC timestamp (defaults to now).
	 * @return bool
	 */
	public static function in_night_window( $timestamp = null ) {
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		$start     = (int) apply_filters( 'opti_behavior_reclaim_window_start_hour', self::WINDOW_START_HOUR );
		$end       = (int) apply_filters( 'opti_behavior_reclaim_window_end_hour', self::WINDOW_END_HOUR );
		$hour      = (int) wp_date( 'G', $timestamp );

		if ( $start === $end ) {
			return false;
		}
		if ( $start < $end ) {
			return $hour >= $start && $hour < $end;
		}

		// Window crossing midnight (e.g. 23 → 4).
		return $hour >= $start || $hour < $end;
	}

	/**
	 * Why a rebuild must not start at all ('' = it may).
	 *
	 * @return string
	 */
	public static function blocker() {
		if ( ! (bool) apply_filters( 'opti_behavior_reclaim_enabled', true ) ) {
			return __( 'Disk space reclaim disabled by filter.', 'opti-behavior' );
		}
		if ( class_exists( 'Opti_Behavior_Storage_Migration' ) && Opti_Behavior_Storage_Migration::is_active() ) {
			return __( 'A storage move is running; the rebuild waits for it to finish.', 'opti-behavior' );
		}
		if ( class_exists( 'Opti_Behavior_DB_Table_Migration' ) && Opti_Behavior_DB_Table_Migration::is_active() ) {
			return __( 'A database copy is running; the rebuild waits for it to finish.', 'opti-behavior' );
		}
		if ( class_exists( 'Opti_Behavior_DB_Schema_Migration' ) && ! Opti_Behavior_DB_Schema_Migration::server_supports_large_index_prefix() ) {
			return __( 'This database server is too old for an online table rebuild.', 'opti-behavior' );
		}
		return '';
	}

	/**
	 * Free space (MB) on the filesystem that holds the database files, or null
	 * when it cannot be read (remote database, `disk_free_space()` disabled).
	 *
	 * @return float|null
	 */
	public static function disk_free_mb() {
		$dir  = self::data_dir();
		$free = null;

		if ( '' !== $dir && function_exists( 'disk_free_space' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir / a remote path throws a warning; null is the answer we want.
			$bytes = @disk_free_space( $dir );
			if ( false !== $bytes && null !== $bytes ) {
				$free = round( (float) $bytes / MB_IN_BYTES, 2 );
			}
		}

		/**
		 * Free space (MB) on the disk that holds the database, or null when it
		 * cannot be known. A host whose database lives on a volume PHP cannot
		 * stat can answer here instead of losing the automatic rebuild.
		 *
		 * @since 1.11.1
		 * @param float|null $free Megabytes free, null = unknown.
		 * @param string     $dir  `@@datadir`, '' when it is not a local path.
		 */
		$free = apply_filters( 'opti_behavior_reclaim_disk_free_mb', $free, $dir );

		return null === $free ? null : (float) $free;
	}

	/**
	 * `@@datadir` of the server holding the plugin tables, when it is a real
	 * local directory ('' otherwise: remote host, or a path PHP cannot see).
	 *
	 * @return string
	 */
	public static function data_dir() {
		$db = Opti_Behavior_DB::db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- server variable, no table involved.
		$dir = (string) $db->get_var( 'SELECT @@datadir' );
		if ( '' === $dir ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable path must answer "unknown", not warn.
		if ( ! @is_dir( $dir ) ) {
			return '';
		}
		return $dir;
	}

	/**
	 * One row per plugin table, with what a rebuild would give back and what it
	 * would need. Feeds the Storage screen and the automatic tick.
	 *
	 * @return array[] { name, mb, free_mb, reclaim_mb, live_rows, needed_mb, rows, eligible, reason }
	 */
	public static function candidates() {
		$min_free  = (float) apply_filters( 'opti_behavior_reclaim_min_free_mb', self::MIN_FREE_MB );
		$min_ratio = (float) apply_filters( 'opti_behavior_reclaim_min_free_ratio', self::MIN_FREE_RATIO );
		$state     = self::get_state();

		// Sizes, free space and row counts of this card all come from one world:
		// live statistics for the whole judgement, the session put back as it was
		// after it. Mixing a size cached for a day with a live row count showed a
		// 1 052 MB table that held 27 rows and promised a gain of 1 052 MB that a
		// rebuild could never give (OPT-3844).
		self::live_stats_begin();

		$tables = class_exists( 'Opti_Behavior_DB_Schema_Migration' ) ? Opti_Behavior_DB_Schema_Migration::list_plugin_tables() : array();
		$out    = array();

		foreach ( $tables as $row ) {
			$name    = $row['name'];
			$free_mb = (float) $row['free_mb'];
			$mb      = (float) $row['mb'];
			$innodb  = 'innodb' === strtolower( (string) $row['engine'] );
			$reason  = '';

			// What a rebuild really gives back. Two readings, the larger wins:
			//  - DATA_FREE, when InnoDB did report the freed pages;
			//  - the footprint the live rows cannot account for (a purged table:
			//    DATA_FREE stays small, the pages stay inside the tablespace).
			// The row count is only asked of a table big enough to be worth a
			// rebuild under the SHIPPED floor: a test that lowers the threshold
			// must not make the screen scan every small table of the install.
			$live_rows = -1;
			$est_rows  = -1;
			$source    = 'none';
			if ( $innodb && $mb >= $min_free && $mb >= self::MIN_FREE_MB ) {
				$live_rows = self::live_rows_bounded( $name, $mb );
				$source    = $live_rows >= 0 ? 'scan' : 'none';
				if ( $live_rows < 0 ) {
					// The scan hit its ceiling: every table over ~390 MB used to
					// fall back on DATA_FREE alone, which stays small on InnoDB,
					// so the biggest sites were exactly the ones never offered a
					// rebuild (OPT-3835). The row count then comes from InnoDB
					// statistics, with a safety margin, and still no COUNT(*).
					$est_rows = self::estimated_rows( $name );
					if ( $est_rows >= 0 ) {
						$source = 'estimate';
					}
				}
			}
			$reclaim_mb = 'estimate' === $source
				? self::reclaimable_mb( $mb, $free_mb, $est_rows, self::ESTIMATE_SAFETY )
				: self::reclaimable_mb( $mb, $free_mb, $live_rows );
			$ratio      = $mb > 0 ? $reclaim_mb / $mb : 0.0;

			if ( ! $innodb ) {
				$reason = __( 'not an InnoDB table', 'opti-behavior' );
			} elseif ( $reclaim_mb < $min_free ) {
				$reason = __( 'less than 64 MB to reclaim', 'opti-behavior' );
			} elseif ( $ratio < $min_ratio ) {
				$reason = __( 'less than 20 % of the table to reclaim', 'opti-behavior' );
			} elseif ( isset( $state['manual'][ $name ] ) ) {
				$reason = __( 'needs a manual rebuild (the server refused an online one)', 'opti-behavior' );
			} elseif ( isset( $state['done'][ $name ] ) && ( time() - (int) $state['done'][ $name ] ) < self::RETRY_AFTER ) {
				$reason = __( 'rebuilt less than a week ago', 'opti-behavior' );
			}

			$out[] = array(
				'name'       => $name,
				'mb'         => round( $mb, 2 ),
				'free_mb'    => round( $free_mb, 2 ),
				'reclaim_mb' => round( $reclaim_mb, 2 ),
				'live_rows'  => $live_rows,
				'est_rows'   => $est_rows,
				'rows_from'  => $source,
				'needed_mb'  => round( $mb * self::DISK_HEADROOM, 2 ),
				'rows'       => (int) $row['rows'],
				'eligible'   => '' === $reason,
				'reason'     => $reason,
			);
		}

		self::live_stats_end();

		/**
		 * The tables a rebuild may consider, already sized and judged.
		 *
		 * @since 1.11.1
		 * @param array[] $out One row per plugin table { name, mb, free_mb, reclaim_mb, live_rows, est_rows, rows_from, needed_mb, rows, eligible, reason }.
		 */
		$out = (array) apply_filters( 'opti_behavior_reclaim_candidates', $out );

		// Biggest win first.
		usort(
			$out,
			static function ( $a, $b ) {
				$ga = isset( $a['reclaim_mb'] ) ? (float) $a['reclaim_mb'] : (float) $a['free_mb'];
				$gb = isset( $b['reclaim_mb'] ) ? (float) $b['reclaim_mb'] : (float) $b['free_mb'];
				if ( $ga === $gb ) {
					return 0;
				}
				return $ga < $gb ? 1 : -1;
			}
		);

		return $out;
	}

	/**
	 * What a rebuild would really give back (MB) for one table.
	 *
	 * Two readings, the larger one wins:
	 *  - `DATA_FREE`, when InnoDB did report the freed pages;
	 *  - the footprint the live rows cannot account for. After a mass DELETE the
	 *    pages stay inside the tablespace and `DATA_FREE` barely moves (QA copy:
	 *    2 825 MB, 0 live rows, DATA_FREE 173 MB = 6 %), so the live rows are the
	 *    only honest measure. A rebuilt empty InnoDB table weighs ~128 KB.
	 *
	 * @param float $mb        Footprint of the table (MB).
	 * @param float $free_mb   `DATA_FREE` of the table (MB).
	 * @param int   $live_rows Live rows, -1 when they were not counted.
	 * @param float $safety    Multiplier applied to the rows before they are
	 *                         believed (1.0 = an exact count; `ESTIMATE_SAFETY`
	 *                         for a sampled estimate).
	 * @return float
	 */
	public static function reclaimable_mb( $mb, $free_mb, $live_rows, $safety = 1.0 ) {
		$mb      = (float) $mb;
		$free_mb = (float) $free_mb;
		$gain    = $free_mb;
		$safety  = max( 1.0, (float) $safety );

		if ( (int) $live_rows >= 0 ) {
			$explained = (int) $live_rows * self::ROW_BYTES_GENEROUS * $safety / MB_IN_BYTES;
			if ( $explained < self::EXPLAINED_RATIO * $mb ) {
				$gain = max( $gain, $mb - $explained );
			}
		}

		return max( 0.0, min( $gain, $mb ) );
	}

	/**
	 * How many live rows a table holds, counted up to the number that would
	 * already explain half of its footprint (`LIMIT`, so a healthy table stops
	 * the scan early). The answer is cached: the count reads pages, and both the
	 * Storage screen and the nightly tick ask for it.
	 *
	 * @param string $table Plugin table name (from INFORMATION_SCHEMA).
	 * @param float  $mb    Footprint of the table in MB.
	 * @return int Live rows; -1 when the question was left unanswered (count
	 *             impossible, or the table holds more rows than the scan reads).
	 */
	public static function live_rows_bounded( $table, $mb ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		if ( '' === $table || ! class_exists( 'Opti_Behavior_DB' ) ) {
			return -1;
		}

		// Rows that would already explain half of the footprint…
		$needed = max( 1, (int) ceil( self::EXPLAINED_RATIO * (float) $mb * MB_IN_BYTES / self::ROW_BYTES_GENEROUS ) + 1 );
		// …and how far the scan is allowed to go to find them.
		$ceiling = max( 1, (int) apply_filters( 'opti_behavior_reclaim_max_scan_rows', self::MAX_SCAN_ROWS ) );
		$cap     = min( $needed, $ceiling );
		$hit     = self::rows_cache_read( $table, 'scan:' . $cap );
		if ( null !== $hit ) {
			return $hit;
		}

		$db = Opti_Behavior_DB::db();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		// $table is one of this plugin's own tables, read back from INFORMATION_SCHEMA and filtered above; identifiers cannot be placeholders. $cap is an integer.
		$count = $db->get_var( "SELECT COUNT(*) FROM ( SELECT 1 FROM `{$table}` LIMIT {$cap} ) AS opti_rows" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( null === $count ) {
			return -1;
		}

		$count = (int) $count;
		// The scan stopped on its ceiling before answering the question: the
		// table has at least that many live rows, and we do not pretend to know
		// how many. DATA_FREE stays the only reading for it.
		if ( $count >= $cap && $cap < $needed ) {
			$count = -1;
		}

		self::rows_cache_write( $table, 'scan:' . $cap, $count );

		return $count;
	}

	/**
	 * How many rows a table holds according to InnoDB's own statistics: no scan,
	 * no `COUNT(*)`, one `INFORMATION_SCHEMA` read. This is the only reading left
	 * for a table too big for the bounded scan (over ~390 MB), where `DATA_FREE`
	 * alone kept the Storage card silent (OPT-3835). The figure is sampled, so
	 * `reclaimable_mb()` is given a safety margin on top of it.
	 *
	 * @param string $table Plugin table name.
	 * @return int Estimated rows, -1 when the database would not answer.
	 */
	public static function estimated_rows( $table ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		if ( '' === $table || ! class_exists( 'Opti_Behavior_DB' ) ) {
			return -1;
		}

		$hit = self::rows_cache_read( $table, 'estimate' );
		if ( null !== $hit ) {
			return $hit;
		}

		$db = Opti_Behavior_DB::db();

		// MySQL 8 answers INFORMATION_SCHEMA row counts from a cache that can be
		// a day old: a table purged this morning would still look full. The scope
		// asks this session for live statistics and gives the setting back right
		// after, so no other reading of the request changes meaning (OPT-3844).
		self::live_stats_begin();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $db->get_var(
			$db->prepare(
				'SELECT TABLE_ROWS FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
				Opti_Behavior_DB::name(),
				$table
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		self::live_stats_end();

		if ( null === $rows ) {
			return -1;
		}

		$rows = max( 0, (int) $rows );
		self::rows_cache_write( $table, 'estimate', $rows );

		return $rows;
	}

	/**
	 * Transient that holds every row answer of one table.
	 *
	 * @param string $table Plugin table name (already sanitised).
	 * @return string
	 */
	private static function rows_cache_key( $table ) {
		return self::ROWS_CACHE_PREFIX . md5( (string) $table );
	}

	/**
	 * Read one cached row answer.
	 *
	 * @param string $table Table name.
	 * @param string $slot  'scan:<cap>' or 'estimate'.
	 * @return int|null Null when nothing was cached.
	 */
	private static function rows_cache_read( $table, $slot ) {
		$cache = get_transient( self::rows_cache_key( $table ) );
		if ( ! is_array( $cache ) || ! array_key_exists( $slot, $cache ) ) {
			return null;
		}
		return (int) $cache[ $slot ];
	}

	/**
	 * Cache one row answer. Every answer of a table shares one transient, so a
	 * purge can drop them all at once.
	 *
	 * @param string $table Table name.
	 * @param string $slot  'scan:<cap>' or 'estimate'.
	 * @param int    $value Row count (-1 = unanswered).
	 * @return void
	 */
	private static function rows_cache_write( $table, $slot, $value ) {
		$key   = self::rows_cache_key( $table );
		$cache = get_transient( $key );
		if ( ! is_array( $cache ) ) {
			$cache = array();
		}
		$cache[ $slot ] = (int) $value;
		set_transient( $key, $cache, (int) apply_filters( 'opti_behavior_reclaim_rows_cache_ttl', self::ROWS_CACHE_TTL ) );
	}

	/**
	 * Forget the cached row counts of a table: they are what the Storage card
	 * judges on, and they are wrong as soon as rows were deleted or the table was
	 * rebuilt. Called by the cleanup and retention tasks, and after a rebuild.
	 *
	 * @param string $table Full table name; '' = every plugin table.
	 * @return void
	 */
	public static function flush_rows_cache( $table = '' ) {
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );

		if ( '' !== $table ) {
			delete_transient( self::rows_cache_key( $table ) );
			return;
		}

		$tables = class_exists( 'Opti_Behavior_DB_Schema_Migration' ) ? Opti_Behavior_DB_Schema_Migration::list_plugin_tables() : array();
		foreach ( $tables as $row ) {
			if ( isset( $row['name'] ) ) {
				delete_transient( self::rows_cache_key( (string) $row['name'] ) );
			}
		}
	}

	/**
	 * Same, from the per-table row counts a cleanup run reports
	 * (`table_suffix => deleted rows`, the map `optimize_touched_tables()` gets).
	 * Only the tables that really lost rows are forgotten.
	 *
	 * @param array $rows_by_table Suffix (or full name) => deleted rows.
	 * @return void
	 */
	public static function flush_rows_cache_for_cleanup( $rows_by_table ) {
		if ( ! class_exists( 'Opti_Behavior_DB' ) ) {
			return;
		}
		$prefix = Opti_Behavior_DB::prefix();

		foreach ( (array) $rows_by_table as $key => $value ) {
			$name    = is_string( $key ) ? $key : (string) $value;
			$deleted = is_string( $key ) ? (int) $value : 1;
			if ( '' === $name || $deleted <= 0 ) {
				continue;
			}
			if ( 0 !== strpos( $name, $prefix ) ) {
				$name = $prefix . $name;
			}
			self::flush_rows_cache( $name );
		}
	}

	/**
	 * What the Storage screen shows (and the AJAX answer): tables, totals,
	 * free disk space, window, and whether a rebuild is running.
	 *
	 * @return array
	 */
	public static function status() {
		$state      = self::get_state();
		$candidates = self::candidates();
		$free_mb    = self::disk_free_mb();
		$reclaimable = 0.0;

		foreach ( $candidates as $row ) {
			if ( $row['eligible'] ) {
				$reclaimable += isset( $row['reclaim_mb'] ) ? (float) $row['reclaim_mb'] : (float) $row['free_mb'];
			}
		}

		return array(
			'tables'           => $candidates,
			'reclaimable_mb'   => round( $reclaimable, 2 ),
			'disk_free_mb'     => $free_mb,
			'disk_free_known'  => null !== $free_mb,
			'queue'            => isset( $state['queue'] ) && is_array( $state['queue'] ) ? array_values( $state['queue'] ) : array(),
			'running'          => isset( $state['running']['table'] ) ? (string) $state['running']['table'] : '',
			'in_window'        => self::in_night_window(),
			'blocker'          => self::blocker(),
			'last'             => isset( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : array(),
		);
	}

	/**
	 * Admin asked for a rebuild (Storage screen button): queue the tables and
	 * run the first one in the background, never in the admin request.
	 *
	 * @param string[] $tables   Table names ('' / empty = every eligible table).
	 * @param bool     $disk_ack Admin ticked "free disk space unknown, do it anyway".
	 * @return array { queued[], message }
	 */
	public static function request_reclaim( array $tables = array(), $disk_ack = false ) {
		$eligible = array();
		foreach ( self::candidates() as $row ) {
			if ( $row['eligible'] ) {
				$eligible[] = $row['name'];
			}
		}

		$tables = array_map( 'strval', $tables );
		$queue  = $tables ? array_values( array_intersect( $eligible, $tables ) ) : $eligible;

		$state             = self::get_state();
		$state['queue']    = $queue;
		$state['disk_ack'] = (bool) $disk_ack;
		self::save_state( $state );

		if ( $queue && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
			spawn_cron();
		}

		return array(
			'queued'  => $queue,
			'message' => $queue
				? sprintf(
					/* translators: %d: number of tables queued for a rebuild */
					__( 'Queued %d table(s): the rebuild runs in the background, one table at a time.', 'opti-behavior' ),
					count( $queue )
				)
				: __( 'Nothing to reclaim: no table has enough free space yet.', 'opti-behavior' ),
		);
	}

	/**
	 * Admin pressed "Stop": drop what has not started. The table being rebuilt
	 * right now is never interrupted (an ALTER cannot be cancelled safely).
	 *
	 * @return array { cancelled, running }
	 */
	public static function cancel() {
		$state          = self::get_state();
		$cancelled      = isset( $state['queue'] ) && is_array( $state['queue'] ) ? count( $state['queue'] ) : 0;
		$state['queue'] = array();
		self::save_state( $state );

		return array(
			'cancelled' => $cancelled,
			'running'   => isset( $state['running']['table'] ) ? (string) $state['running']['table'] : '',
		);
	}

	/**
	 * Rebuild at most one table.
	 *
	 * Called by the daily maintenance tick (automatic, night only) and by the
	 * one-off hook behind the Storage screen button (`manual`).
	 *
	 * @param array $args { trigger: 'background'|'manual' }.
	 * @return array Summary { rebuilt, skipped, reclaimed_mb, notes[], pending }
	 */
	public static function run_tick( $args = array() ) {
		$trigger = isset( $args['trigger'] ) ? (string) $args['trigger'] : 'background';
		$manual  = 'manual' === $trigger;
		$summary = array(
			'rebuilt'      => '',
			'skipped'      => array(),
			'reclaimed_mb' => 0.0,
			'notes'        => array(),
			'pending'      => 0,
		);

		$state = self::get_state();

		// A previous rebuild that never came back (PHP killed, MySQL stopped):
		// the table itself is intact (an unfinished ALTER rolls back), so only
		// the bookkeeping has to be cleaned, and only once the lock has expired.
		if ( isset( $state['running']['table'] ) ) {
			if ( Opti_Behavior_Background_Budget::claim_lock( self::LOCK_OPTION, self::LOCK_TTL ) ) {
				$stale = (string) $state['running']['table'];
				unset( $state['running'] );
				self::save_state( $state );
				Opti_Behavior_Background_Budget::release_lock( self::LOCK_OPTION );
				$summary['notes'][] = sprintf(
					/* translators: %s: database table name */
					__( '%s: previous rebuild interrupted; the table is unchanged and can be rebuilt again.', 'opti-behavior' ),
					$stale
				);
				self::log( $summary, 'interrupted', $trigger );
				return $summary;
			}
			// Someone else is rebuilding right now.
			$summary['notes'][] = __( 'A table rebuild is already running.', 'opti-behavior' );
			$summary['pending'] = 1;
			return $summary;
		}

		$queue = isset( $state['queue'] ) && is_array( $state['queue'] ) ? array_values( $state['queue'] ) : array();

		$blocker = self::blocker();
		if ( '' !== $blocker ) {
			$summary['notes'][] = $blocker;
			$summary['pending'] = count( $queue );
			self::log( $summary, 'skipped', $trigger );
			return $summary;
		}

		if ( ! $manual && ! $queue && ! self::in_night_window() ) {
			// Automatic rebuilds happen at night only; nothing is logged, the
			// daily tick passes here every day.
			$summary['notes'][] = __( 'Outside the night window (01:00-05:00).', 'opti-behavior' );
			return $summary;
		}

		$next = self::pick_table( $queue );
		if ( '' === $next['name'] ) {
			if ( '' !== $next['reason'] ) {
				$summary['notes'][] = $next['reason'];
			}
			$state['queue'] = array();
			self::save_state( $state );
			// A pass somebody asked for always leaves a trace: "Run now" with
			// nothing to rebuild used to be silent (no journal line, "Last run"
			// stuck on "—"). The daily automatic pass stays quiet.
			if ( $manual || $queue ) {
				self::log( $summary, 'skipped', $trigger );
			}
			return $summary;
		}

		$table   = $next['name'];
		$mb      = (float) $next['mb'];
		$free_mb = isset( $next['reclaim_mb'] ) ? (float) $next['reclaim_mb'] : (float) $next['free_mb'];

		// Disk check: a rebuild writes a full copy of the table next to it.
		$disk_free = self::disk_free_mb();
		$needed    = $mb * self::DISK_HEADROOM;
		if ( null === $disk_free ) {
			if ( ! $manual || empty( $state['disk_ack'] ) ) {
				$summary['skipped'][] = $table;
				$summary['notes'][]   = sprintf(
					/* translators: %s: database table name */
					__( '%s: free disk space unknown, no automatic rebuild.', 'opti-behavior' ),
					$table
				);
				self::log( $summary, 'skipped', $trigger );
				return $summary;
			}
		} elseif ( $disk_free < $needed ) {
			$summary['skipped'][] = $table;
			$summary['notes'][]   = sprintf(
				/* translators: 1: table name, 2: needed MB, 3: free MB */
				__( '%1$s: not enough free disk space (needs %2$s MB, %3$s MB free); nothing was started.', 'opti-behavior' ),
				$table,
				number_format_i18n( $needed, 1 ),
				number_format_i18n( $disk_free, 1 )
			);
			self::log( $summary, 'skipped', $trigger );
			return $summary;
		}

		if ( ! Opti_Behavior_Background_Budget::claim_lock( self::LOCK_OPTION, self::LOCK_TTL ) ) {
			$summary['notes'][] = __( 'A table rebuild is already running.', 'opti-behavior' );
			$summary['pending'] = max( 1, count( $queue ) );
			return $summary;
		}

		$db                = Opti_Behavior_DB::db();
		$started           = microtime( true );
		$state['running']  = array(
			'table'        => $table,
			'started'      => time(),
			'bytes_before' => (int) round( $mb * MB_IN_BYTES ),
			'trigger'      => $trigger,
		);
		self::save_state( $state );

		// Online rebuild only: a locking rebuild of a multi-gigabyte table would
		// freeze every write for minutes. A server that refuses INPLACE / LOCK=NONE
		// gets a journal line and the table is left to the host (OPT-3721).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is one of this plugin's own tables read back from INFORMATION_SCHEMA (list_plugin_tables, backtick-free); identifiers cannot be placeholders on WP < 6.2.
		$ok    = $db->query( "ALTER TABLE `{$table}` ENGINE=InnoDB, ALGORITHM=INPLACE, LOCK=NONE" );
		$error = (string) $db->last_error;

		$state = self::get_state();
		unset( $state['running'] );
		$state['queue'] = array_values( array_diff( $queue, array( $table ) ) );

		if ( false === $ok ) {
			$state['manual'][ $table ] = array(
				'at'    => time(),
				'error' => $error,
			);
			self::save_state( $state );
			Opti_Behavior_Background_Budget::release_lock( self::LOCK_OPTION );

			$summary['skipped'][] = $table;
			$summary['notes'][]   = sprintf(
				/* translators: 1: table name, 2: database error */
				__( '%1$s: needs a manual rebuild — the server refused an online one (%2$s).', 'opti-behavior' ),
				$table,
				'' !== $error ? $error : __( 'no error message', 'opti-behavior' )
			);
			$summary['pending'] = count( $state['queue'] );
			self::log( $summary, 'failed', $trigger );
			self::schedule_continuation( $state['queue'] );
			return $summary;
		}

		$after = self::table_mb( $table );
		// The table was just rewritten: its cached row counts describe the old one.
		self::flush_rows_cache( $table );
		unset( $state['manual'][ $table ] );
		$state['done'][ $table ] = time();
		self::save_state( $state );
		Opti_Behavior_Background_Budget::release_lock( self::LOCK_OPTION );

		$summary['rebuilt']      = $table;
		$summary['reclaimed_mb'] = null === $after ? round( $free_mb, 2 ) : round( max( 0.0, $mb - $after ), 2 );
		$summary['duration_s']   = round( microtime( true ) - $started, 1 );
		$summary['notes'][]      = sprintf(
			/* translators: 1: table name, 2: MB before, 3: MB after, 4: MB reclaimed, 5: seconds */
			__( '%1$s rebuilt: %2$s MB → %3$s MB on disk, %4$s MB given back in %5$s s.', 'opti-behavior' ),
			$table,
			number_format_i18n( $mb, 1 ),
			number_format_i18n( null === $after ? max( 0.0, $mb - $free_mb ) : $after, 1 ),
			number_format_i18n( $summary['reclaimed_mb'], 1 ),
			number_format_i18n( $summary['duration_s'], 1 )
		);
		$summary['pending'] = count( $state['queue'] );

		self::log( $summary, 'completed', $trigger );
		self::schedule_continuation( $state['queue'] );

		return $summary;
	}

	/**
	 * The table to rebuild now: the queue first (admin order), then the biggest
	 * automatic candidate.
	 *
	 * @param string[] $queue Queued table names.
	 * @return array { name, mb, free_mb, reason }
	 */
	private static function pick_table( array $queue ) {
		$candidates = self::candidates();
		$by_name    = array();
		foreach ( $candidates as $row ) {
			$by_name[ $row['name'] ] = $row;
		}

		foreach ( $queue as $name ) {
			if ( isset( $by_name[ $name ] ) && $by_name[ $name ]['eligible'] ) {
				return $by_name[ $name ];
			}
		}

		foreach ( $candidates as $row ) {
			if ( $row['eligible'] ) {
				return $row;
			}
		}

		return array(
			'name'       => '',
			'mb'         => 0.0,
			'free_mb'    => 0.0,
			'reclaim_mb' => 0.0,
			'reason'     => __( 'Nothing to reclaim: no table has enough free space yet.', 'opti-behavior' ),
		);
	}

	/**
	 * Footprint (MB) of one table, read back after a rebuild.
	 *
	 * @param string $table Table name.
	 * @return float|null
	 */
	private static function table_mb( $table ) {
		// INFORMATION_SCHEMA answers from statistics that a rebuild does not
		// refresh: read straight after the ALTER it still gives the OLD size,
		// and the journal line said "84.6 MB → 84.6 MB, 0.0 MB given back"
		// right after giving 84 MB back (measured 15/11). One ANALYZE of that
		// single table puts the figures back in touch with the disk.
		$db    = Opti_Behavior_DB::db();
		$quiet = $db->hide_errors();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Plugin's own table, name already checked against the candidate list.
		// The file on disk, asked to InnoDB itself. INFORMATION_SCHEMA.TABLES
		// answers from statistics MySQL 8 caches for a day, so right after the
		// ALTER it still gives the old size: the journal said "84.6 MB → 84.6
		// MB, 0.0 MB given back" after giving 84 MB back (measured 15/11).
		$bytes = $db->get_var(
			$db->prepare(
				'SELECT FILE_SIZE FROM INFORMATION_SCHEMA.INNODB_TABLESPACES WHERE NAME = %s',
				Opti_Behavior_DB::name() . '/' . str_replace( '`', '', (string) $table )
			)
		);
		// phpcs:enable
		if ( ! $quiet ) {
			$db->show_errors();
		}

		if ( is_numeric( $bytes ) && (float) $bytes > 0 ) {
			return round( (float) $bytes / MB_IN_BYTES, 2 );
		}

		if ( ! class_exists( 'Opti_Behavior_DB_Schema_Migration' ) ) {
			return null;
		}
		// Fallback on INFORMATION_SCHEMA: read live, like the card's judgement,
		// or the line after a rebuild would compare a fresh size with a size
		// cached since the morning (OPT-3844).
		self::live_stats_begin();
		$mb = null;
		foreach ( Opti_Behavior_DB_Schema_Migration::list_plugin_tables() as $row ) {
			if ( $row['name'] === $table ) {
				$mb = round( (float) $row['mb'], 2 );
				break;
			}
		}
		self::live_stats_end();

		return $mb;
	}

	/**
	 * Keep going on the next tables, one background run at a time.
	 *
	 * @param array $queue What is left.
	 * @return void
	 */
	private static function schedule_continuation( array $queue ) {
		if ( ! $queue || wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
	}

	/**
	 * One Clean-up History line per table (shown on the Storage screen).
	 *
	 * @param array  $summary Tick summary.
	 * @param string $status  completed|skipped|failed|interrupted.
	 * @param string $trigger background|manual.
	 * @return void
	 */
	private static function log( array $summary, $status, $trigger ) {
		if ( ! class_exists( 'Opti_Behavior_Background_Budget' ) || ! method_exists( 'Opti_Behavior_Background_Budget', 'log' ) ) {
			return;
		}
		$notes = $summary['notes'];
		$note  = $notes ? array_shift( $notes ) : __( 'Nothing to reclaim.', 'opti-behavior' );

		// What the Cleanup Tasks panel reads back (last pass + its outcome).
		$state             = self::get_state();
		$state['last_run'] = current_time( 'mysql' );
		$state['last']     = array_merge( $summary, array( 'status' => $status, 'trigger' => $trigger ) );
		self::save_state( $state );

		Opti_Behavior_Background_Budget::log(
			self::LOG_TYPE,
			$note,
			array(
				'status'                    => $status,
				'trigger'                   => $trigger,
				'notes'                     => $notes,
				'optimized_tables'          => '' !== $summary['rebuilt'] ? array( $summary['rebuilt'] ) : array(),
				'estimated_bytes_reclaimed' => (int) round( (float) $summary['reclaimed_mb'] * MB_IN_BYTES ),
			)
		);
	}

	/**
	 * Lines for the Cleanup Tasks panel.
	 *
	 * @return string[]
	 */
	public static function describe() {
		$status = self::status();
		$lines  = array();

		$lines[] = sprintf(
			/* translators: %s: reclaimable MB */
			__( '%s MB of deleted rows still held inside the plugin tables.', 'opti-behavior' ),
			number_format_i18n( $status['reclaimable_mb'], 1 )
		);
		$lines[] = $status['disk_free_known']
			/* translators: %s: free disk space in MB */
			? sprintf( __( '%s MB free on the database disk.', 'opti-behavior' ), number_format_i18n( (float) $status['disk_free_mb'], 1 ) )
			: __( 'Free disk space unknown (remote database): the rebuild never starts on its own.', 'opti-behavior' );
		$lines[] = __( 'Tables are rebuilt one at a time, online, between 01:00 and 05:00.', 'opti-behavior' );

		return $lines;
	}
}
