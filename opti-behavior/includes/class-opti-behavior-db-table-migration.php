<?php
/**
 * Moving the plugin tables between the WordPress database and a separate one.
 *
 * Both ways (OPT-3199, point 5), in the background, in batches, with a cursor
 * per table so a 100-million-row table survives a killed PHP process. The site
 * keeps reading and writing the database it has now until the very last step:
 * the copy runs beside the live data, a catch-up pass picks up what was written
 * during the copy, and only then the setting is switched. Nothing is deleted:
 * the old tables stay until the administrator asks for it.
 *
 * Why not `$wpdb->query( 'INSERT ... SELECT' )`: the two databases are two
 * connections (often two servers), so every row goes through PHP.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_DB_Table_Migration {

	/** Where the state lives. */
	const OPTION = 'opti_behavior_db_table_migration';

	/** One batch. */
	const CRON_HOOK = 'opti_behavior_db_table_migration_run';

	/** Only one batch at a time. */
	const LOCK = 'opti_behavior_db_table_migration_lock';

	/**
	 * Lock lifetime (a killed batch frees it by itself).
	 *
	 * A batch lasts BATCH_SECONDS, so a few times that is enough; ten minutes
	 * meant one killed PHP process froze the whole migration for ten minutes.
	 * The owner pushes it further away after every chunk (heartbeat), so it can
	 * stay short without being lost by a round that works.
	 */
	const LOCK_TTL = 120;

	/** Time budget of one batch, in seconds (the shared background budget). */
	const BATCH_SECONDS = 10;

	/** Rows read (and written) per chunk. */
	const CHUNK_ROWS = 1000;

	/** Rows of a chunk on a table whose rows are wide (JSON payloads). */
	const CHUNK_ROWS_WIDE = 200;

	/** A row wider than this (bytes, average) makes a table "wide". */
	const WIDE_ROW_BYTES = 4096;

	/** Columns that say "this row was changed after it was written". */
	const TOUCH_COLUMNS = array( 'updated_at', 'last_activity', 'last_seen', 'modified_at', 'last_updated' );

	/**
	 * Primary keys read by one catch-up query.
	 *
	 * Without an index on the "touched" column, a catch-up query filtered only
	 * on that column scans the whole table: minutes of locks on a 3 GB install.
	 * Each query is therefore bounded to a window of keys, and the cursor moves
	 * window by window even when a window holds no changed row.
	 */
	const CATCHUP_WINDOW = 50000;

	/** A table of more than this many rows without a single-column key is reported. */
	const OFFSET_WARN_ROWS = 100000;

	/**
	 * Catch-up passes a table gets before the final check takes over.
	 *
	 * A pass that copies nothing closes the table at once, so this cap is only
	 * reached by a table written to faster than we read it; the final count
	 * check then reopens it (and the catch-up rounds below bound that loop).
	 */
	const CATCHUP_PASSES = 20;

	/**
	 * Times the final check may send the late tables back to catch-up.
	 *
	 * Under traffic the last check almost always finds a table a few rows
	 * short: that is caught up, not an error. The rounds are bounded so a site
	 * writing faster than the copy can read still ends with a clear message.
	 */
	const VERIFY_ROUNDS = 10;

	/** Failures for this long (seconds) stop the migration for good. */
	const ERROR_GIVE_UP = 86400;

	/**
	 * Wait after a round that could not copy a single row because the machine
	 * had no room left (memory or load), in seconds (OPT-3599). Short: the next
	 * process may well have the room this one did not have.
	 */
	const DEFER_SECONDS = 60;

	/** Name shown in the Clean-up History. */
	const LOG_TYPE = 'db-migration';

	/** The repair of OPT-3704 looks at most once an hour. */
	const REPAIR_CHECKED = 'opti_behavior_db_repair_checked';

	/** Where the one-time repair notice of OPT-3704 waits. */
	const REPAIR_NOTICE_OPTION = 'opti_behavior_db_repair_notice';

	/**
	 * Name of the table a "replace the old tables" copy writes into while it
	 * runs (OPT-3878): the real destination table is only touched at the very
	 * end, when every row has arrived and the counts agree.
	 */
	const STAGING_SUFFIX = '_obnew';

	/** Name the replaced table is parked under during the final swap. */
	const BACKUP_SUFFIX = '_obold';

	/** Where the question asked before replacing old tables waits (OPT-3878). */
	const QUESTION_OPTION = 'opti_behavior_db_leftover_question';

	/**
	 * Connection of the round in progress, parked for the next round of the same
	 * process (OPT-3591, OPT-3599): {key, direction, connection, ends}, or null
	 * when nothing is open.
	 */
	private static $open_endpoints = null;

	/**
	 * True once the "close whatever is parked" shutdown guard is in place
	 * (OPT-3599).
	 */
	private static $shutdown_hooked = false;

	/**
	 * Empty state.
	 *
	 * @return array
	 */
	public static function blank_state() {
		return array(
			'status'       => 'idle', // idle|running|paused|done|cancelled|error.
			'direction'    => '',     // to_separate|to_wp.
			'target'       => array(), // Credentials to activate when done (to_separate).
			'source_label' => '',
			'target_label' => '',
			'tables'       => array(), // name, target, rows_est, rows_done, cursor, pk, wide, done, catchup.
			'index'        => 0,
			'rows_done'    => 0,
			'rows_est'     => 0,
			'errors'       => 0,
			'last_error'   => '',
			'defer_until'  => 0,      // Nothing runs before this after an idle round (OPT-3599).
			'defer_why'    => '',     // 'memory' or 'load'.
			'defer_note'   => '',     // Reason already written in the history.
			'error_since'  => 0,     // First failure of the current streak.
			'retry_at'     => 0,     // Nothing runs before this (growing wait after an error).
			'resumed'      => 0,     // Times a crashed round was picked up again.
			'verify_tries' => 0,     // Times the final check sent the late tables back to catch-up.
			'started_at'   => 0,
			'updated_at'   => 0,
			'finished_at'  => 0,
			'switched'     => false,
			'old_tables'   => array(), // {label, tables[]} kept for the clean-up button.
			// OPT-3878: this copy writes into staging tables and puts them in
			// place of the old ones it was told to replace, at the very end.
			'replace_final' => false,
			'replaced'      => array(), // {tables, rows, moved_at, label} of what is replaced.
		);
	}

	/**
	 * Current state.
	 *
	 * @return array
	 */
	public static function state() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array_merge( self::blank_state(), $saved );
	}

	/**
	 * Save the state.
	 *
	 * @param array $state State.
	 */
	private static function save_state( $state ) {
		$state['updated_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The status written by ANOTHER process right now (OPT-3870).
	 *
	 * The option cache of this request holds the value this round wrote, so it
	 * is dropped before reading: a Pause clicked while the round was copying
	 * has to be seen.
	 *
	 * @return string
	 */
	private static function fresh_status() {
		wp_cache_delete( self::OPTION, 'options' );
		$saved = get_option( self::OPTION, array() );

		return ( is_array( $saved ) && isset( $saved['status'] ) ) ? (string) $saved['status'] : '';
	}

	/**
	 * Save the counters of this round without overruling a decision taken while
	 * it was copying (Pause, Continue, Cancel) — OPT-3870.
	 *
	 * @param array $state State of the round.
	 * @return array The state as it was saved.
	 */
	private static function save_progress( $state ) {
		$fresh = self::fresh_status();
		if ( '' !== $fresh && 'running' !== $fresh ) {
			$state['status'] = $fresh;
		}

		self::save_state( $state );

		return $state;
	}

	/**
	 * True while tables are being copied.
	 *
	 * @return bool
	 */
	public static function is_running() {
		return 'running' === self::state()['status'];
	}

	/**
	 * True while a migration is running or paused.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return in_array( self::state()['status'], array( 'running', 'paused' ), true );
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron_batch' ) );
		add_action( 'init', array( __CLASS__, 'maybe_reschedule' ), 20 );

		// OPT-3704: an install that a plain Save moved onto an empty database is
		// put back on the WordPress database. Admin screens only: a visitor page
		// never runs this.
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'repair_switch_without_copy' ) );
			add_action( 'admin_notices', array( __CLASS__, 'render_repair_notice' ) );
		}
	}

	/**
	 * Put back on the WordPress database an install that was switched without a
	 * copy (OPT-3704, repair of the 1.11.1 bug).
	 *
	 * Only acts on proof: the database in use holds no plugin row, the
	 * WordPress database still holds them, no wp-config constant decides, and
	 * no finished copy ever switched this install. Nothing is copied, nothing
	 * is deleted; the rows written in the other database since the bad Save
	 * stay there and the notice says so.
	 *
	 * @return void
	 */
	public static function repair_switch_without_copy() {
		global $wpdb;

		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_transient( self::REPAIR_CHECKED ) ) {
			return;
		}

		set_transient( self::REPAIR_CHECKED, 1, HOUR_IN_SECONDS );

		if ( ! Opti_Behavior_DB::is_separate() || Opti_Behavior_DB::is_locked_by_constant() ) {
			return;
		}

		// A copy that really ended switched this install: leave it alone.
		$state = self::state();
		if ( 'to_separate' === (string) $state['direction'] && ! empty( $state['switched'] ) ) {
			return;
		}

		if ( Opti_Behavior_DB::activation_recorded() ) {
			return;
		}

		if ( self::is_active() ) {
			return;
		}

		$live = Opti_Behavior_DB::db();
		if ( ! Opti_Behavior_DB::is_available() || $live instanceof Opti_Behavior_DB_Dead_End ) {
			return;
		}

		// Proof of the bug: nothing in the database in use, data still in the
		// WordPress one.
		if ( self::any_plugin_rows( $live, Opti_Behavior_DB::prefix() ) ) {
			return;
		}

		if ( ! self::any_plugin_rows( $wpdb, $wpdb->prefix ) ) {
			return;
		}

		$settings = Opti_Behavior_DB::settings();
		$target   = isset( $settings['name'] ) ? (string) $settings['name'] : '';

		if ( ! Opti_Behavior_DB::demote_to_pending_target() ) {
			return;
		}

		update_option(
			self::REPAIR_NOTICE_OPTION,
			array(
				'target' => $target,
				'at'     => time(),
			),
			false
		);

		self::log(
			sprintf(
				/* translators: %s: database name. */
				__( 'The plugin reads your WordPress database again: %s was saved but never received a copy. Nothing was copied or deleted.', 'opti-behavior' ),
				$target
			),
			array( 'status' => 'repaired' )
		);
	}

	/**
	 * The one-time notice of the repair above (OPT-3704).
	 *
	 * @return void
	 */
	public static function render_repair_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice = get_option( self::REPAIR_NOTICE_OPTION, array() );
		if ( empty( $notice ) || ! is_array( $notice ) ) {
			return;
		}

		delete_option( self::REPAIR_NOTICE_OPTION );

		$target = isset( $notice['target'] ) ? (string) $notice['target'] : '';
		$since  = isset( $notice['at'] ) ? (int) $notice['at'] : time();

		echo '<div class="notice notice-warning"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: database name, 2: date. */
				__( 'Opti-Behavior: your data is read from the WordPress database again. %1$s was saved as the next destination but never received a copy. Rows recorded in it since %2$s stay there; nothing was copied or deleted. Use "Copy my data and switch" to move your tables for real.', 'opti-behavior' ),
				'' !== $target ? $target : __( 'the separate database', 'opti-behavior' ),
				date_i18n( get_option( 'date_format' ), $since )
			)
		);
		echo '</p></div>';
	}

	/**
	 * Does this database hold at least one plugin row? (OPT-3704)
	 *
	 * @param wpdb   $db     Connection.
	 * @param string $prefix Table prefix to look under.
	 * @return bool
	 */
	private static function any_plugin_rows( $db, $prefix ) {
		foreach ( array( Opti_Behavior_DB::TABLE_PREFIX, Opti_Behavior_DB::LEGACY_TABLE_PREFIX ) as $family ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix . $family ) . '%' ) );

			if ( ! is_array( $names ) ) {
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				continue;
			}

			foreach ( $names as $name ) {
				$one = $db->get_var( 'SELECT 1 FROM ' . self::quote_table( (string) $name ) . ' LIMIT 1' );
				if ( ! empty( $one ) ) {
					// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					return true;
				}
			}
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return false;
	}

	/**
	 * A killed batch leaves no event behind: put one back.
	 */
	public static function maybe_reschedule() {
		// Not on a visitor page view: reading the (non-autoloaded) state there
		// cost one SQL query per page view for nothing.
		if ( ! Opti_Behavior_Background_Budget::may_reschedule() ) {
			return;
		}

		if ( ! self::is_running() ) {
			return;
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Start / pause / resume / cancel                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Start a migration.
	 *
	 * @param string $direction 'to_separate' or 'to_wp'.
	 * @param array  $creds     Target credentials {host, name, user, password,
	 *                          prefix} for 'to_separate'; ignored for 'to_wp'.
	 * @param array  $options   OPT-3878: {replace_leftovers} = the owner clicked
	 *                          "replace the old tables of the earlier move".
	 * @return array|WP_Error State, or why it cannot start.
	 */
	public static function start( $direction, $creds = array(), $options = array() ) {
		global $wpdb;

		// OPT-3591: the extra connection this call opens, closed on every way out.
		$opened = null;

		$state = self::state();

		if ( in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			return new WP_Error( 'already_running', __( 'A table migration is already running.', 'opti-behavior' ) );
		}

		if ( class_exists( 'Opti_Behavior_Storage_Migration' ) && Opti_Behavior_Storage_Migration::is_active() ) {
			return new WP_Error( 'files_moving', __( 'The data folder is being moved. Wait for that move to finish, then start this one.', 'opti-behavior' ) );
		}

		if ( ! in_array( $direction, array( 'to_separate', 'to_wp' ), true ) ) {
			return new WP_Error( 'bad_direction', __( 'Unknown direction.', 'opti-behavior' ) );
		}

		if ( Opti_Behavior_DB::is_locked_by_constant() ) {
			return new WP_Error( 'locked', __( 'The database is set in wp-config.php: change the constants, then migrate.', 'opti-behavior' ) );
		}

		if ( 'to_separate' === $direction ) {
			if ( Opti_Behavior_DB::is_separate() ) {
				return new WP_Error( 'already_separate', __( 'The plugin already uses a separate database.', 'opti-behavior' ) );
			}

			$creds = self::normalize_creds( $creds );

			// OPT-3704: the Save only wrote a target, so the copy may be started
			// from a screen (or a WP-CLI call) that passed nothing: take what
			// was saved.
			$pending = Opti_Behavior_DB::pending_target();
			if ( ! empty( $pending ) && ( '' === $creds['host'] || '' === $creds['name'] || '' === $creds['user'] ) ) {
				$creds = self::normalize_creds(
					array(
						'host'     => $pending['host'],
						'name'     => $pending['name'],
						'user'     => $pending['user'],
						'password' => $pending['password'],
						'prefix'   => $pending['prefix'],
					)
				);
			}
			$test  = Opti_Behavior_DB::test_credentials( $creds );
			if ( is_wp_error( $test ) ) {
				return $test;
			}

			$source = $wpdb;
			$target = Opti_Behavior_DB::open( $creds );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			// OPT-3591: whatever start() opens must be closed before it returns.
			$opened = $target;

			$source_prefix = $wpdb->prefix;
			$target_prefix = self::prefix_of( $creds );
			$source_label  = DB_NAME;
			$target_label  = $creds['name'];

			if ( self::same_server( $creds ) && $source_prefix === $target_prefix && DB_NAME === $creds['name'] ) {
				Opti_Behavior_DB::close( $opened );

				return new WP_Error( 'same_tables', __( 'That is the database and prefix the plugin already uses.', 'opti-behavior' ) );
			}
		} else {
			if ( ! Opti_Behavior_DB::is_separate() ) {
				return new WP_Error( 'already_wp', __( 'The plugin already uses the WordPress database.', 'opti-behavior' ) );
			}

			$settings = Opti_Behavior_DB::settings();
			$source   = Opti_Behavior_DB::open( $settings );
			if ( is_wp_error( $source ) ) {
				return $source;
			}

			$opened = $source;

			$creds         = array();
			$target        = $wpdb;
			$source_prefix = Opti_Behavior_DB::prefix();
			$target_prefix = $wpdb->prefix;
			$source_label  = $settings['name'];
			$target_label  = DB_NAME;
		}

		$tables = self::plan_tables( $source, $source_prefix, $target_prefix );

		if ( empty( $tables ) ) {
			Opti_Behavior_DB::close( $opened );

			return new WP_Error( 'no_tables', __( 'No plugin table was found in the current database.', 'opti-behavior' ) );
		}

		// OPT-4150: staging tables a cancelled (or crashed) replace round left in
		// the destination are junk: no copy runs now, so none is in use. Without
		// this, a retry writes straight into the final tables and the half-filled
		// `_obnew` copies stay in that database for good.
		self::drop_orphan_staging( $target, $target_prefix, wp_list_pluck( $tables, 'name' ) );

		// OPT-3704: rows already sitting in a destination table are only emptied
		// when they are the leftovers of an earlier attempt towards the SAME
		// destination. Anything else is somebody's data: it is never truncated.
		$retrying = self::retrying_same_target( $state, $direction, $creds );
		$replaced = array();

		// OPT-3878: the tables THIS plugin left in that database at the end of
		// an earlier move are recognised, said in plain words, and replaced
		// only on an explicit click — through staging tables, so the data that
		// is there is dropped at the very end and only once the new copy is
		// complete and counted.
		if ( ! $retrying ) {
			$busy = self::target_tables_with_rows( $target, $tables );

			if ( ! empty( $busy ) ) {
				$found = self::known_leftovers( $busy, $state, $target_label );

				if ( ! empty( $found ) ) {
					if ( empty( $options['replace_leftovers'] ) ) {
						$found['direction'] = $direction;
						update_option( self::QUESTION_OPTION, $found, false );
						Opti_Behavior_DB::close( $opened );

						return new WP_Error( 'leftover_tables', self::leftover_sentence( $found ), $found );
					}

					$replaced = $found;
					$tables   = self::plan_tables( $source, $source_prefix, $target_prefix, true );
					self::drop_staging_tables( $target, $tables );
				}
			}
		}

		$prepared = self::create_target_tables( $source, $target, $tables, $retrying || ! empty( $replaced ) );
		if ( is_wp_error( $prepared ) ) {
			Opti_Behavior_DB::close( $opened );

			return $prepared;
		}

		self::forget_leftover_question();

		$rows_est = 0;
		foreach ( $tables as $table ) {
			$rows_est += (int) $table['rows_est'];
		}

		$state                  = self::blank_state();
		$state['replace_final'] = ! empty( $replaced );
		$state['replaced']      = $replaced;
		$state['status']        = 'running';
		$state['direction']   = $direction;
		$state['target']      = 'to_separate' === $direction ? self::hide_password( $creds ) : array();
		$state['source_label'] = $source_label;
		$state['target_label'] = $target_label;
		$state['tables']       = $tables;
		$state['rows_est']     = $rows_est;
		$state['started_at']   = time();

		self::save_state( $state );
		Opti_Behavior_Background_Budget::set_jobs_active( true );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		self::log(
			sprintf(
				/* translators: 1: number of tables, 2: estimated rows, 3: destination. */
				__( 'Table copy started: %1$s tables, about %2$s rows, towards %3$s.', 'opti-behavior' ),
				number_format_i18n( count( $tables ) ),
				number_format_i18n( $rows_est ),
				$target_label
			),
			array( 'status' => 'started' )
		);

		Opti_Behavior_DB::close( $opened );

		return self::state();
	}

	/**
	 * Pause: the copy stops, nothing is switched, the site keeps working on the
	 * database it uses now.
	 *
	 * @return array|WP_Error
	 */
	public static function pause() {
		$state = self::state();

		if ( 'running' !== $state['status'] ) {
			return new WP_Error( 'not_running', __( 'No migration is running.', 'opti-behavior' ) );
		}

		$state['status'] = 'paused';
		self::save_state( $state );

		self::log(
			sprintf(
				/* translators: %s: rows copied so far. */
				__( 'Table copy paused (%s rows copied).', 'opti-behavior' ),
				number_format_i18n( (int) $state['rows_done'] )
			),
			array( 'status' => 'paused' )
		);

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}

		return self::state();
	}

	/**
	 * Resume a paused migration (the cursors are kept).
	 *
	 * @return array|WP_Error
	 */
	public static function resume() {
		$state = self::state();

		if ( 'paused' !== $state['status'] ) {
			return new WP_Error( 'not_paused', __( 'No migration is paused.', 'opti-behavior' ) );
		}

		$state['status']   = 'running';
		$state['retry_at'] = 0;
		self::save_state( $state );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		self::log( __( 'Table copy resumed.', 'opti-behavior' ), array( 'status' => 'resumed' ) );

		return self::state();
	}

	/**
	 * Cancel: the half-written copy is left where it is (never the live data),
	 * and the setting is not changed. Only the staging tables of a replace
	 * round (`_obnew`, OPT-4150) are dropped: they hold nothing of their own.
	 *
	 * @return array
	 */
	public static function cancel() {
		$state              = self::state();
		$was                = (string) $state['status'];
		$state['status']    = 'cancelled';
		$state['finished_at'] = time();
		self::save_state( $state );
		Opti_Behavior_Background_Budget::refresh_jobs_flag();

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}

		if ( in_array( $was, array( 'running', 'paused', 'error' ), true ) ) {
			self::drop_cancelled_staging( $state );
		}

		return self::state();
	}

	/**
	 * Forget a finished migration (clears the screen).
	 *
	 * @return void
	 */
	public static function dismiss() {
		$state = self::state();

		if ( in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			return;
		}

		delete_option( self::OPTION );
	}

	/**
	 * What to show on the screen.
	 *
	 * @return array
	 */
	public static function progress() {
		$state = self::state();

		$percent = 0;
		if ( (int) $state['rows_est'] > 0 ) {
			$percent = min( 99, (int) floor( ( (int) $state['rows_done'] / (int) $state['rows_est'] ) * 100 ) );
		}
		if ( in_array( $state['status'], array( 'done' ), true ) ) {
			$percent = 100;
		}

		$tables_done = 0;
		foreach ( $state['tables'] as $table ) {
			if ( ! empty( $table['done'] ) ) {
				++$tables_done;
			}
		}

		// OPT-3554: a percentage alone told nobody that the copy of a big site
		// takes hours (measured ~300 rows/s under traffic, so ~4 h 30 for
		// 5 million rows). The rate is the real one of this run, so a slow
		// server or a busy site is already in the figure.
		$eta  = 0;
		$rate = 0.0;
		if ( 'running' === $state['status'] && (int) $state['rows_done'] > 0 && (int) $state['rows_est'] > (int) $state['rows_done'] ) {
			$elapsed = max( 1, time() - (int) $state['started_at'] );
			$rate    = (int) $state['rows_done'] / $elapsed;

			// OPT-3578: the last round is what the current mode really does. The
			// average since the start would hide a mode just changed, and the
			// remaining time with it. Rounds older than 10 minutes are ignored.
			if ( ! empty( $state['round_rows'] ) && ! empty( $state['round_seconds'] )
				&& ! empty( $state['round_at'] ) && ( time() - (int) $state['round_at'] ) < 600 ) {
				$rate = (int) $state['round_rows'] / max( 0.001, (float) $state['round_seconds'] );
			}

			if ( $rate > 0 ) {
				$eta = (int) round( ( (int) $state['rows_est'] - (int) $state['rows_done'] ) / $rate );
			}
		}

		return array(
			'status'       => $state['status'],
			'direction'    => $state['direction'],
			'percent'      => $percent,
			// OPT-3578: the speed the copy runs at, and the automatic drop back.
			'mode'         => Opti_Behavior_Background_Budget::mode(),
			'auto_gentle'  => Opti_Behavior_Background_Budget::last_downgrade(),
			'rows_done'    => (int) $state['rows_done'],
			'rows_est'     => (int) $state['rows_est'],
			'eta_seconds'  => $eta,
			'rows_per_sec' => (int) round( $rate ),
			'tables'       => count( $state['tables'] ),
			'tables_done'  => $tables_done,
			'current'      => isset( $state['tables'][ (int) $state['index'] ]['name'] ) ? $state['tables'][ (int) $state['index'] ]['name'] : '',
			'source_label' => $state['source_label'],
			'target_label' => $state['target_label'],
			'errors'       => (int) $state['errors'],
			'last_error'   => (string) $state['last_error'],
			// OPT-3599: waiting for room (memory, load), which is not an error.
			'waiting'      => ( ! empty( $state['defer_until'] ) && time() < (int) $state['defer_until'] ) ? (string) $state['defer_why'] : '',
			'started_at'   => (int) $state['started_at'],
			'finished_at'  => (int) $state['finished_at'],
			'switched'     => ! empty( $state['switched'] ),
			'old_tables'   => isset( $state['old_tables']['tables'] ) ? count( $state['old_tables']['tables'] ) : 0,
			// OPT-3878: this copy replaces the old tables of an earlier move.
			'replacing'    => ! empty( $state['replace_final'] ),
			'replaced'     => isset( $state['replaced'] ) && is_array( $state['replaced'] ) ? $state['replaced'] : array(),
		);
	}

	/* ------------------------------------------------------------------ */
	/* The batch                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * One batch from WP-Cron; reschedules itself while there is work left.
	 */
	public static function run_cron_batch() {
		$result = self::run_batch();

		// An error already put the next try on the clock, after its wait: do not
		// pull it back to the next second.
		if ( self::is_running() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// While rows are flowing, the next batch starts as soon as WP-Cron
			// can run it: a ten-second gap after a twenty-second batch threw a
			// third of the time away. Nothing copied (lock taken, no work) =
			// wait a little before looking again.
			$next = empty( $result['rows'] ) ? 20 : 1;

			// OPT-3599: no room to copy anything (memory, load) = look again after
			// the wait the round asked for, not in twenty seconds.
			if ( ! empty( $result['stop'] ) && in_array( $result['stop'], array( 'memory', 'load' ), true ) && empty( $result['rows'] ) ) {
				$next = self::DEFER_SECONDS;
			}

			wp_schedule_single_event( time() + $next, self::CRON_HOOK );
		}
	}

	/**
	 * Copy rows for at most $seconds seconds.
	 *
	 * @param int $seconds Time budget.
	 * @return array {rows, done, locked, error}
	 */
	public static function run_batch( $seconds = self::BATCH_SECONDS ) {
		$out = array(
			'rows'   => 0,
			'done'   => false,
			'locked' => false,
			'error'  => '',
			// OPT-3599: why the round gave the hand back ('', 'time', 'memory',
			// 'load'). A caller that loops must stop on 'memory' / 'load'.
			'stop'   => '',
		);

		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return $out;
		}

		// After an error the next try waits (1, 5, 15 then 60 minutes).
		if ( ! empty( $state['retry_at'] ) && time() < (int) $state['retry_at'] ) {
			$out['locked'] = true;

			return $out;
		}

		// OPT-3599: the round before this one had no room to copy anything. It
		// is not an error (no cursor, no counter moves): the job simply waits for
		// a process with more memory, and says so instead of spinning.
		if ( ! empty( $state['defer_until'] ) && time() < (int) $state['defer_until'] ) {
			$out['locked'] = true;
			$out['stop']   = isset( $state['defer_why'] ) ? (string) $state['defer_why'] : 'memory';

			// A caller that ignores 'stop' must not be able to burn a CPU core
			// either: an idle round never comes back in a microsecond.
			Opti_Behavior_Background_Budget::pause();

			return $out;
		}

		// One heavy background job at a time: the data folder move owns the disk.
		if ( class_exists( 'Opti_Behavior_Storage_Migration' ) && Opti_Behavior_Storage_Migration::is_running() ) {
			return $out;
		}

		$crashed = self::crash_detected( $state );

		if ( ! self::claim_lock() ) {
			$out['locked'] = true;

			return $out;
		}

		if ( $crashed ) {
			$state['resumed'] = (int) $state['resumed'] + 1;
			self::save_state( $state );
			self::log(
				sprintf(
					/* translators: %s: number of rows already copied. */
					__( 'Interrupted copy picked up again (%s rows already copied).', 'opti-behavior' ),
					number_format_i18n( (int) $state['rows_done'] )
				),
				array( 'status' => 'resumed' )
			);
		}

		$ends = self::endpoints( $state );
		if ( is_wp_error( $ends ) ) {
			// OPT-3566: a connection refused under load ("Too many connections")
			// is passing. It takes the same road as a chunk failure - growing
			// wait, cursors kept - and only stops the job for good after a whole
			// day of failures. Before, one refused connection ended a migration
			// at 73 % and resume() would not take it back.
			$message              = $ends->get_error_message();
			$state['errors']      = (int) $state['errors'] + 1;
			$state['last_error']  = $message;
			$state['error_since'] = empty( $state['error_since'] ) ? time() : (int) $state['error_since'];
			$wait                 = Opti_Behavior_Background_Budget::retry_delay( (int) $state['errors'] );
			$state['retry_at']    = time() + $wait;
			self::save_state( $state );
			self::release_lock();
			$out['error'] = $message;
			self::wait_or_give_up( $state, $message, $wait );

			return $out;
		}

		// OPT-3578: once per round, fast mode checks it is not hurting the site.
		Opti_Behavior_Background_Budget::guard_fast_mode( self::LOG_TYPE );

		$deadline = microtime( true ) + Opti_Behavior_Background_Budget::seconds( max( 2, (int) $seconds ) );

		// The mode of this round, kept in the state so the screen can show it.
		$mode = Opti_Behavior_Background_Budget::mode();
		if ( ! isset( $state['mode'] ) || $mode !== $state['mode'] ) {
			$state['mode'] = $mode;
		}

		// OPT-3599: the reason of the moment the round stopped, kept as it was
		// measured (asking again afterwards gave '' for a memory spike already
		// released, and the caller went round for ever).
		$stopped_by = '';

		while ( true ) {
			$stopped_by = Opti_Behavior_Background_Budget::stop_now( $deadline );
			if ( '' !== $stopped_by ) {
				break;
			}

			$index = (int) $state['index'];

			if ( ! isset( $state['tables'][ $index ] ) ) {
				break;
			}

			if ( ! empty( $state['tables'][ $index ]['done'] ) ) {
				++$state['index'];
				continue;
			}

			// copy_chunk() saves the state after EVERY chunk it writes (and
			// refreshes the lock): a process killed mid-round loses one chunk,
			// not the whole round.
			$copied = self::copy_chunk( $ends, $state, $index, $deadline );

			// Another round took the lock over while this one was frozen: stop at
			// once, without writing a state it has already moved past and without
			// releasing a lock that is no longer ours.
			if ( is_wp_error( $copied ) && 'opti_behavior_lock_lost' === $copied->get_error_code() ) {
				$out['locked'] = true;
				self::release_endpoints();

				return $out;
			}

			if ( is_wp_error( $copied ) ) {
				// OPT-3578: the database pushing back (refused connection, D7 of
				// OPT-3566) ends the fast mode; the copy still retries as before.
				Opti_Behavior_Background_Budget::downgrade( 'db_refused', self::LOG_TYPE );

				$state['errors']      = (int) $state['errors'] + 1;
				$state['last_error']  = $copied->get_error_message();
				$state['error_since'] = empty( $state['error_since'] ) ? time() : (int) $state['error_since'];
				$wait                 = Opti_Behavior_Background_Budget::retry_delay( (int) $state['errors'] );
				$state['retry_at']    = time() + $wait;
				self::save_state( $state );
				self::release_lock();
				$out['error'] = $copied->get_error_message();

				// A broken connection is not a reason to lose the cursors: the
				// next batch tries again, after a growing wait. The job only
				// stops for good when it has been failing for a whole day.
				self::wait_or_give_up( $state, $copied->get_error_message(), $wait );

				// OPT-3591: the error road is the one that leaked the most.
				self::release_endpoints();

				return $out;
			}

			$out['rows'] += (int) $copied['rows'];

			// A chunk went through: the failure streak is over.
			if ( $copied['rows'] > 0 && ( (int) $state['errors'] > 0 || (int) $state['retry_at'] > 0 ) ) {
				$state['errors']      = 0;
				$state['error_since'] = 0;
				$state['retry_at']    = 0;
				// The message of a failure the job has recovered from must not
				// stay on the screen next to a finished copy (OPT-3566).
				$state['last_error']  = '';
			}

			if ( ! empty( $state['tables'][ $index ]['done'] ) ) {
				++$state['index'];
			}

			$state = self::save_progress( $state );

			// OPT-3870: Pause / Cancel clicked while this round was copying wins
			// at once. Saving the state of the round used to put 'running' back
			// over it, so the button answered and the copy carried on.
			if ( 'running' !== $state['status'] ) {
				self::release_lock();
				self::release_endpoints();

				return $out;
			}

			// Let the visitors' queries through before the next chunk.
			Opti_Behavior_Background_Budget::pause();
		}

		// OPT-3599: what ended the round, and the stall guard. A big site uses
		// most of its memory limit just by loading WordPress: the memory guard
		// could then be true BEFORE the first chunk, run_batch returned 0 rows in
		// a few milliseconds, and a caller in a loop (WP-Cron reschedule, CLI
		// loop) called it again at once - 77 % of a CPU core and a copy frozen at
		// 6 % with no error anywhere.
		$out['stop'] = $stopped_by;

		if ( 0 === (int) $out['rows'] && in_array( $out['stop'], array( 'memory', 'load' ), true ) ) {
			$state['defer_until'] = time() + self::DEFER_SECONDS;
			$state['defer_why']   = $out['stop'];

			// One line in the history, once per reason, not once per round.
			if ( (string) $out['stop'] !== (string) ( isset( $state['defer_note'] ) ? $state['defer_note'] : '' ) ) {
				$state['defer_note'] = $out['stop'];
				self::log(
					'memory' === $out['stop']
						? __( 'The copy is waiting: this site uses nearly all the memory PHP is allowed before the copy even starts. It carries on by itself as soon as there is room (raising the PHP memory limit makes it faster).', 'opti-behavior' )
						: __( 'The copy is waiting: the server is busy serving visitors. It carries on by itself as soon as the load drops.', 'opti-behavior' ),
					array( 'status' => 'notice' )
				);
			}

			// Never hand back an idle round at full speed: even a caller that
			// ignores 'stop' cannot burn a core.
			Opti_Behavior_Background_Budget::pause();
		} elseif ( (int) $out['rows'] > 0 ) {
			$state['defer_until'] = 0;
			$state['defer_why']   = '';
			$state['defer_note']  = '';
		}

		$all_done = true;
		foreach ( $state['tables'] as $table ) {
			if ( empty( $table['done'] ) ) {
				$all_done = false;
				break;
			}
		}

		// OPT-3578: speed of THIS round, so the screen shows the speed of the mode
		// running now and not the average since the start.
		$round_seconds = max( 0.001, microtime( true ) - ( $deadline - Opti_Behavior_Background_Budget::seconds( max( 2, (int) $seconds ) ) ) );
		if ( (int) $out['rows'] > 0 ) {
			$state['round_rows']    = (int) $out['rows'];
			$state['round_seconds'] = round( $round_seconds, 2 );
			$state['round_at']      = time();

			// Kept across copies: the screen needs a speed to estimate how long
			// the NEXT copy will take before it starts (OPT-3578 point 1).
			Opti_Behavior_Background_Budget::record_speed( 'rows', (int) $out['rows'], (float) $round_seconds );
		}

		$state = self::save_progress( $state );
		self::release_lock();

		// A Pause (or a Cancel) that landed during this round is already saved:
		// the copy does not switch anything behind the owner's back (OPT-3870).
		if ( 'running' !== $state['status'] ) {
			self::release_endpoints();

			return $out;
		}

		if ( $all_done ) {
			$switch = self::finish_and_switch( $ends, $state );
			$out['done'] = true;
			if ( is_wp_error( $switch ) ) {
				$out['error'] = $switch->get_error_message();
			}

			// The job is over: nothing stays open on the second database
			// (OPT-3591).
			self::release_endpoints();

			return $out;
		}

		// OPT-3599: the round is over but the job is not. The connection is kept
		// for the next round of this process instead of being closed and reopened:
		// a close never gives its mysqlnd buffers back, which is what made the
		// copy grow by ~0.5 MB a round until the memory guard froze it.
		self::park_endpoints();

		return $out;
	}

	/**
	 * Copy one chunk of one table (and, when its rows are all copied, the
	 * catch-up pass for the rows written or changed during the copy).
	 *
	 * The state is saved after every chunk written (and the lock refreshed), so
	 * a batch killed in the middle only loses the chunk it was writing.
	 *
	 * @param array $ends     {source, target, source_db, target_db}.
	 * @param array $state    Whole migration state (updated in place).
	 * @param int   $index    Index of the table in the state.
	 * @param float $deadline Stop after this.
	 * @return array|WP_Error {table, rows}
	 */
	private static function copy_chunk( $ends, &$state, $index, $deadline ) {
		$table  = $state['tables'][ $index ];
		$source = $ends['source'];
		$target = $ends['target'];
		$into   = (string) $table['target'];
		// OPT-3578: the fast mode takes bigger chunks (same cursors, same resume).
		$chunk  = Opti_Behavior_Background_Budget::chunk( empty( $table['wide'] ) ? self::CHUNK_ROWS : self::CHUNK_ROWS_WIDE );
		$rows   = 0;
		$batch  = null;

		// A big table read with LIMIT/OFFSET costs more at every chunk: say it
		// once in the history instead of leaving the admin wondering.
		if ( '' === (string) $table['pk'] && empty( $table['offset_note'] )
			&& (int) $table['rows_est'] >= self::OFFSET_WARN_ROWS ) {
			$table['offset_note'] = 1;
			self::log(
				sprintf(
					/* translators: 1: table name, 2: row count. */
					__( '%1$s has no single-column key (%2$s rows): copied with OFFSET, slower than the other tables.', 'opti-behavior' ),
					(string) $table['name'],
					number_format_i18n( (int) $table['rows_est'] )
				),
				array(
					'status'   => 'notice',
					'warnings' => array( (string) $table['name'] ),
				)
			);
		}

		// The destination must end up as an exact picture of the source. A
		// left-over copy from an earlier migration (the same tables are kept
		// when the plugin moves away: nothing is ever deleted) would otherwise
		// bring back every row deleted since - retention, Danger Zone, purge -
		// because the copy is an INSERT IGNORE. So the destination table is
		// emptied once, before its first chunk.
		if ( empty( $table['cleared'] ) ) {
			if ( '' === (string) $table['cursor'] && 0 === (int) $table['rows_done'] && empty( $table['catchup'] ) ) {
				$emptied = self::empty_target_table( $target, $into );
				if ( is_wp_error( $emptied ) ) {
					return $emptied;
				}
			}

			// Nothing copied yet, or a migration started by an older version
			// (its rows are already in the destination): either way the table
			// is not emptied twice.
			$table['cleared'] = 1;
		}

		while ( ! Opti_Behavior_Background_Budget::should_stop( $deadline ) ) {
			$window = self::catchup_window( $source, $table );
			$batch  = self::read_rows( $source, $table, $chunk, $window );

			if ( is_wp_error( $batch ) ) {
				return $batch;
			}

			if ( empty( $batch ) ) {
				// A window of keys with no changed row: move the cursor to the
				// end of that window instead of reading the table again.
				if ( null !== $window && $window['end'] < $window['max'] ) {
					$table['cursor']           = (string) $window['end'];
					$state['tables'][ $index ] = $table;
					if ( ! self::checkpoint( $state ) ) {
						return self::lock_lost_error();
					}
					Opti_Behavior_Background_Budget::pause();
					continue;
				}

				break;
			}

			$write_started = microtime( true );
			$written       = self::write_rows( $target, $into, $batch, ! empty( $table['catchup'] ) );
			if ( is_wp_error( $written ) ) {
				return $written;
			}

			// OPT-3578: a write that took seconds means the database is suffering;
			// the fast mode gives the server back to the visitors by itself.
			Opti_Behavior_Background_Budget::report_write_time( microtime( true ) - $write_started, self::LOG_TYPE );

			$rows += count( $batch );

			$table['rows_done'] = (int) $table['rows_done'] + count( $batch );
			$table['cursor']    = self::cursor_after( $table, $batch );

			// Rows of the pass running right now: a catch-up pass that brings
			// nothing is the only proof the table has stopped moving (OPT-3566).
			$table['pass_rows'] = ( isset( $table['pass_rows'] ) ? (int) $table['pass_rows'] : 0 ) + count( $batch );

			// Checkpoint after EVERY chunk written: this is what a killed batch
			// comes back to.
			$state['tables'][ $index ] = $table;
			$state['rows_done']        = (int) $state['rows_done'] + count( $batch );
			if ( ! self::checkpoint( $state ) ) {
				return self::lock_lost_error();
			}

			if ( count( $batch ) < $chunk ) {
				// Fewer rows than asked inside a bounded window only means that
				// window is finished, not the table.
				if ( null !== $window && $window['end'] < $window['max'] ) {
					$table['cursor']           = (string) $window['end'];
					$state['tables'][ $index ] = $table;
					if ( ! self::checkpoint( $state ) ) {
						return self::lock_lost_error();
					}
					Opti_Behavior_Background_Budget::pause();
					continue;
				}

				break;
			}

			Opti_Behavior_Background_Budget::pause();
		}

		// The main pass read everything it could see. Catch-up passes pick up the
		// rows the live site wrote or changed while we were copying.
		if ( is_array( $batch ) && empty( $batch ) ) {
			if ( empty( $table['catchup'] ) ) {
				$table['catchup'] = 1;
				self::open_catchup_pass( $table );
			} else {
				// OPT-3566: one pass is never enough on a site with traffic - the
				// visitors keep writing while the pass runs, and the table used to
				// be closed anyway (done = 1), so the final count check could only
				// fail. A table is finished when a whole pass copied nothing new;
				// the cap only protects a table written to faster than we read it,
				// and the final check then reopens it.
				$pass_rows          = isset( $table['pass_rows'] ) ? (int) $table['pass_rows'] : 0;
				$table['passes']    = ( isset( $table['passes'] ) ? (int) $table['passes'] : 0 ) + 1;
				$table['pass_rows'] = 0;

				if ( 0 === $pass_rows || (int) $table['passes'] >= self::CATCHUP_PASSES ) {
					$table['done'] = 1;
				} else {
					self::open_catchup_pass( $table );
				}
			}

			$table['pk_max'] = '';
		}

		$state['tables'][ $index ] = $table;
		if ( ! self::checkpoint( $state ) ) {
			return self::lock_lost_error();
		}

		return array(
			'table' => $table,
			'rows'  => $rows,
		);
	}

	/**
	 * Open one more catch-up pass over a table.
	 *
	 * The pass reads what the live site wrote or changed since the pass before
	 * it started: with a "touched at" column the whole table is walked again,
	 * filtered on that column; without one the table only grows, so the cursor
	 * is kept and the pass reads whatever was appended.
	 *
	 * @param array $table Table state (changed in place).
	 */
	private static function open_catchup_pass( &$table ) {
		$since = empty( $table['pass_at'] ) ? (int) $table['started_at'] : (int) $table['pass_at'];

		$table['pass_at']   = time();
		$table['pass_rows'] = 0;
		$table['pk_max']    = '';

		if ( '' !== (string) $table['touch_column'] ) {
			$table['cursor']      = '';
			$table['touch_since'] = $since;
		}
	}

	/**
	 * Save the state and push the lock away: the point a killed batch returns
	 * to.
	 *
	 * The lock comes first: a round frozen longer than LOCK_TTL has lost it to
	 * another round, and must not write a state that other round moved past.
	 *
	 * @param array $state State.
	 * @return bool False when this round no longer owns the lock (nothing written).
	 */
	private static function checkpoint( $state ) {
		if ( ! Opti_Behavior_Background_Budget::touch_lock( self::LOCK, self::LOCK_TTL ) ) {
			return false;
		}

		self::save_state( $state );

		return true;
	}

	/**
	 * The error a round returns when another round took its lock over.
	 *
	 * Never shown to the user (run_batch() stops silently), so it is not
	 * translated.
	 *
	 * @return WP_Error
	 */
	private static function lock_lost_error() {
		return new WP_Error( 'opti_behavior_lock_lost', 'Migration lock taken over by another round.' );
	}

	/**
	 * The window of primary keys the next catch-up query may read.
	 *
	 * The catch-up pass filters on the "touched" column, which has no index on
	 * most installs: left alone, one query would scan the whole table. Bounding
	 * it to CATCHUP_WINDOW keys keeps every query short, and the cursor walks
	 * the table window by window even where nothing changed.
	 *
	 * @param wpdb  $source Source connection.
	 * @param array $table  Table state (pk_max filled in place by the caller).
	 * @return array|null {start, end, max} or null when windows do not apply.
	 */
	private static function catchup_window( $source, &$table ) {
		if ( empty( $table['catchup'] ) || '' === (string) $table['pk'] ) {
			return null;
		}

		if ( '' === (string) $table['touch_column'] || empty( $table['touch_since'] ) ) {
			return null;
		}

		if ( ! isset( $table['pk_max'] ) || '' === (string) $table['pk_max'] ) {
			$table['pk_max'] = (string) self::max_key( $source, (string) $table['name'], (string) $table['pk'] );
		}

		// Text keys (uuid, hash) cannot be walked by arithmetic: keep the plain
		// query for them.
		if ( ! is_numeric( $table['pk_max'] ) ) {
			return null;
		}

		$cursor = '' === (string) $table['cursor'] ? 0 : $table['cursor'];
		if ( ! is_numeric( $cursor ) ) {
			return null;
		}

		$start  = (int) $cursor;
		$max    = (int) $table['pk_max'];
		$window = (int) apply_filters( 'opti_behavior_migration_catchup_window', self::CATCHUP_WINDOW );
		$window = max( 1000, min( 1000000, $window ) );
		$end    = min( $max, $start + $window );

		return array(
			'start' => $start,
			'end'   => $end,
			'max'   => $max,
		);
	}

	/**
	 * Highest value of a key column (0 when the table is empty).
	 *
	 * @param wpdb   $source Source connection.
	 * @param string $table  Table name.
	 * @param string $pk     Key column.
	 * @return string
	 */
	private static function max_key( $source, $table, $pk ) {
		$name   = self::quote_table( $table );
		$column = '`' . str_replace( '`', '', $pk ) . '`';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$max = $source->get_var( 'SELECT MAX(' . $column . ') FROM ' . $name );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null === $max ? '0' : (string) $max;
	}

	/**
	 * Read the next rows of a table.
	 *
	 * Cursor on the primary key when there is a single-column one (the only way
	 * that stays cheap on a 100-million-row table); OFFSET otherwise.
	 *
	 * @param wpdb       $source Source connection.
	 * @param array      $table  Table state.
	 * @param int        $chunk  Rows wanted.
	 * @param array|null $window Bound of primary keys {start, end, max}, or null.
	 * @return array|WP_Error Rows as associative arrays.
	 */
	private static function read_rows( $source, $table, $chunk, $window = null ) {
		$name   = self::quote_table( (string) $table['name'] );
		$pk     = (string) $table['pk'];
		$cursor = (string) $table['cursor'];

		if ( '' !== $pk ) {
			$column = '`' . str_replace( '`', '', $pk ) . '`';
			$where  = '';
			$args   = array();

			if ( '' !== $cursor ) {
				$where  = ' WHERE ' . $column . ' > %s';
				$args[] = $cursor;
			}

			// Bounded catch-up query: it can never walk past this window of keys.
			if ( is_array( $window ) ) {
				$where .= ( '' === $where ? ' WHERE ' : ' AND ' ) . $column . ' <= %d';
				$args[] = (int) $window['end'];
			}

			if ( ! empty( $table['catchup'] ) && ! empty( $table['touch_since'] ) && '' !== (string) $table['touch_column'] ) {
				$touch  = '`' . str_replace( '`', '', (string) $table['touch_column'] ) . '`';
				$where .= ( '' === $where ? ' WHERE ' : ' AND ' ) . $touch . ' >= %s';
				$args[] = gmdate( 'Y-m-d H:i:s', (int) $table['touch_since'] - 60 );
			}

			$sql = 'SELECT * FROM ' . $name . $where . ' ORDER BY ' . $column . ' ASC LIMIT ' . (int) $chunk;
		} else {
			$offset = (int) $cursor;
			$sql    = 'SELECT * FROM ' . $name . ' LIMIT ' . (int) $chunk . ' OFFSET ' . $offset;
			$args   = array();
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$prepared = empty( $args ) ? $sql : $source->prepare( $sql, ...$args );
		$rows     = $source->get_results( $prepared, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) ) {
			$error = isset( $source->last_error ) ? (string) $source->last_error : '';

			/* translators: 1: table name, 2: database error. */
			return new WP_Error( 'read_failed', sprintf( __( 'Could not read %1$s: %2$s', 'opti-behavior' ), $table['name'], $error ) );
		}

		return $rows;
	}

	/**
	 * Write rows into the target table.
	 *
	 * One multi-row statement per chunk (a row-by-row insert cannot keep up with
	 * millions of rows). INSERT IGNORE on the main pass: a row already copied by
	 * an interrupted batch must not stop the migration. REPLACE on the catch-up
	 * pass: a row changed since it was copied has to be refreshed.
	 *
	 * @param wpdb   $target  Target connection.
	 * @param string $into    Target table name.
	 * @param array  $rows    Rows (associative).
	 * @param bool   $refresh Catch-up pass.
	 * @return true|WP_Error
	 */
	private static function write_rows( $target, $into, $rows, $refresh = false ) {
		// One statement must stay under the server's max_allowed_packet (1 MB
		// on many shared hosts). Wide rows are cut into several statements
		// instead of lowering the chunk for everybody.
		$slices = self::slice_rows( $rows );

		if ( count( $slices ) > 1 ) {
			foreach ( $slices as $slice ) {
				$written = self::write_rows_once( $target, $into, $slice, $refresh );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
			}

			return true;
		}

		return self::write_rows_once( $target, $into, $rows, $refresh );
	}

	/**
	 * Cut a chunk into statement-sized slices (bytes, not rows).
	 *
	 * @param array $rows Rows (associative).
	 * @return array List of row lists.
	 */
	private static function slice_rows( $rows ) {
		$budget = 262144; // 256 KB of values per statement.
		$slices = array();
		$slice  = array();
		$size   = 0;

		foreach ( $rows as $row ) {
			$bytes = 0;
			foreach ( $row as $value ) {
				$bytes += null === $value ? 4 : strlen( (string) $value ) + 3;
			}

			if ( $slice && $size + $bytes > $budget ) {
				$slices[] = $slice;
				$slice    = array();
				$size     = 0;
			}

			$slice[] = $row;
			$size   += $bytes;
		}

		if ( $slice ) {
			$slices[] = $slice;
		}

		return $slices;
	}

	/**
	 * Write one statement-sized slice.
	 *
	 * @param wpdb   $target  Target connection.
	 * @param string $into    Target table name.
	 * @param array  $rows    Rows (associative).
	 * @param bool   $refresh Catch-up pass.
	 * @return true|WP_Error
	 */
	private static function write_rows_once( $target, $into, $rows, $refresh = false ) {
		$columns = array_keys( $rows[0] );
		$list    = array();
		foreach ( $columns as $column ) {
			$list[] = '`' . str_replace( '`', '', (string) $column ) . '`';
		}

		$chunks = array();
		$values = array();

		foreach ( $rows as $row ) {
			$holders = array();
			foreach ( $columns as $column ) {
				$value = isset( $row[ $column ] ) ? $row[ $column ] : null;

				if ( null === $value ) {
					$holders[] = 'NULL';
					continue;
				}

				$holders[] = '%s';
				$values[]   = $value;
			}
			$chunks[] = '(' . implode( ',', $holders ) . ')';
		}

		$verb = $refresh ? 'REPLACE INTO' : 'INSERT IGNORE INTO';
		$sql  = $verb . ' ' . self::quote_table( $into ) . ' (' . implode( ',', $list ) . ') VALUES ' . implode( ',', $chunks );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$prepared = empty( $values ) ? $sql : $target->prepare( $sql, ...$values );
		$done     = $target->query( $prepared );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $done ) {
			$error = isset( $target->last_error ) ? (string) $target->last_error : '';

			/* translators: 1: table name, 2: database error. */
			return new WP_Error( 'write_failed', sprintf( __( 'Could not write into %1$s: %2$s', 'opti-behavior' ), $into, $error ) );
		}

		return true;
	}

	/**
	 * Cursor value after a chunk.
	 *
	 * @param array $table Table state.
	 * @param array $rows  Rows just copied.
	 * @return string
	 */
	private static function cursor_after( $table, $rows ) {
		$pk = (string) $table['pk'];

		if ( '' === $pk ) {
			return (string) ( (int) $table['cursor'] + count( $rows ) );
		}

		$last = end( $rows );

		return isset( $last[ $pk ] ) ? (string) $last[ $pk ] : (string) $table['cursor'];
	}

	/* ------------------------------------------------------------------ */
	/* Planning the tables                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * The plugin tables of the source database, with what the copy needs.
	 *
	 * The list is read from the server (`SHOW TABLES`), not from a hard-coded
	 * array: it then covers the Pro tables and anything an older version left
	 * behind, with no list to keep in sync.
	 *
	 * @param wpdb   $source        Source connection.
	 * @param string $source_prefix Prefix in the source.
	 * @param string $target_prefix Prefix in the target.
	 * @param bool   $staging       OPT-3878: write into staging tables, the real
	 *                              destination being replaced only at the end.
	 * @return array
	 */
	public static function plan_tables( $source, $source_prefix, $target_prefix, $staging = false ) {
		$found = array();

		foreach ( array( Opti_Behavior_DB::TABLE_PREFIX, Opti_Behavior_DB::LEGACY_TABLE_PREFIX ) as $family ) {
			$like = $source->esc_like( $source_prefix . $family ) . '%';

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $source->get_col( $source->prepare( 'SHOW TABLES LIKE %s', $like ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( is_array( $names ) ) {
				$found = array_merge( $found, $names );
			}
		}

		$found = array_values( array_unique( array_filter( array_map( 'strval', $found ) ) ) );
		sort( $found );

		$plan = array();

		foreach ( $found as $name ) {
			$suffix = substr( $name, strlen( $source_prefix ) );

			if ( false === $suffix || '' === $suffix ) {
				continue;
			}

			// On multisite the site prefix already separates the sites; a table
			// of another site (wp_3_optibehavior_*) is not ours to move.
			if ( 0 !== strpos( $name, $source_prefix ) ) {
				continue;
			}

			// OPT-3878: the staging / parked tables of a replace round are work
			// in progress, never data to copy.
			if ( self::is_work_table( $name ) ) {
				continue;
			}

			$final = $target_prefix . $suffix;

			$plan[] = array(
				'name'         => $name,
				'final'        => $final,
				'target'       => $staging ? $final . self::STAGING_SUFFIX : $final,
				'pk'           => self::single_primary_key( $source, $name ),
				'touch_column' => self::touch_column( $source, $name ),
				'wide'         => self::is_wide( $source, $name ) ? 1 : 0,
				'rows_est'     => self::estimate_rows( $source, $name ),
				'rows_done'    => 0,
				'cursor'       => '',
				'cleared'      => 0,
				'catchup'      => 0,
				'passes'       => 0,
				'pass_rows'    => 0,
				'pass_at'      => 0,
				'touch_since'  => 0,
				'started_at'   => time(),
				'pk_max'       => '',
				'offset_note'  => 0,
				'done'         => 0,
			);
		}

		return $plan;
	}

	/**
	 * Create the tables in the target database, with the same definition.
	 *
	 * @param wpdb  $source Source connection.
	 * @param wpdb  $target Target connection.
	 * @param array $tables Plan.
	 * @return true|WP_Error
	 */
	private static function create_target_tables( $source, $target, $tables, $may_empty = false ) {
		if ( ! $may_empty ) {
			$busy = self::target_tables_with_rows( $target, $tables );
			if ( ! empty( $busy ) ) {
				$first = $busy[0];

				return new WP_Error(
					'target_not_empty',
					sprintf(
						/* translators: 1: table name, 2: number of rows, 3: database name. */
						__( '%1$s already holds %2$s rows in %3$s: nothing was copied or deleted. Empty or rename those tables (or use "Delete the old tables" after a finished copy), then start again.', 'opti-behavior' ),
						$first['table'],
						number_format_i18n( $first['rows'] ),
						self::database_name_of( $target )
					),
					$busy
				);
			}
		}

		foreach ( $tables as $table ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $source->get_row( 'SHOW CREATE TABLE ' . self::quote_table( (string) $table['name'] ), ARRAY_N );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( ! is_array( $row ) || empty( $row[1] ) ) {
				/* translators: %s: table name. */
				return new WP_Error( 'no_definition', sprintf( __( 'Could not read the definition of %s.', 'opti-behavior' ), $table['name'] ) );
			}

			$create = (string) $row[1];

			// Replace only the name right after CREATE TABLE, never anything
			// else in the definition (a column could carry the same word).
			$create = preg_replace(
				'/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?' . preg_quote( (string) $table['name'], '/' ) . '`?/i',
				'CREATE TABLE IF NOT EXISTS ' . self::quote_table( (string) $table['target'] ),
				$create,
				1
			);

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$target->query( $create );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( ! empty( $target->last_error ) ) {
				/* translators: 1: table name, 2: database error. */
				return new WP_Error( 'create_failed', sprintf( __( 'Could not create %1$s: %2$s', 'opti-behavior' ), $table['target'], (string) $target->last_error ) );
			}
		}

		return true;
	}

	/**
	 * Destination tables that already hold rows (OPT-3704).
	 *
	 * @param wpdb  $target Target connection.
	 * @param array $tables Plan.
	 * @return array List of {table, rows}, empty when every destination is free.
	 */
	private static function target_tables_with_rows( $target, $tables ) {
		$busy = array();

		foreach ( $tables as $table ) {
			// The real destination, even while the plan writes into a staging
			// table (OPT-3878).
			$into = isset( $table['final'] ) ? (string) $table['final'] : (string) $table['target'];

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists = $target->get_var( $target->prepare( 'SHOW TABLES LIKE %s', $target->esc_like( $into ) ) );
			if ( empty( $exists ) ) {
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				continue;
			}

			$rows = (int) $target->get_var( 'SELECT COUNT(*) FROM ' . self::quote_table( $into ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( $rows > 0 ) {
				$busy[] = array(
					'table' => $into,
					'rows'  => $rows,
				);
			}
		}

		return $busy;
	}

	/**
	 * Name of the database a connection is on (for the messages).
	 *
	 * @param wpdb $db Connection.
	 * @return string
	 */
	private static function database_name_of( $db ) {
		$name = isset( $db->dbname ) ? (string) $db->dbname : '';

		return '' !== $name ? $name : ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' );
	}

	/**
	 * Is this start a second try towards the destination of the last attempt?
	 *
	 * Only then may half-written destination tables be emptied: they are the
	 * leftovers of that attempt (OPT-3704).
	 *
	 * @param array  $state     State before this start.
	 * @param string $direction Direction asked for.
	 * @param array  $creds     Target credentials ('to_separate').
	 * @return bool
	 */
	private static function retrying_same_target( $state, $direction, $creds ) {
		if ( empty( $state['direction'] ) || $direction !== $state['direction'] ) {
			return false;
		}

		// A finished copy has nothing left to retry: its destination is in use.
		if ( ! in_array( (string) $state['status'], array( 'error', 'cancelled', 'paused', 'running' ), true ) ) {
			return false;
		}

		if ( 'to_wp' === $direction ) {
			return true;
		}

		$before = isset( $state['target'] ) && is_array( $state['target'] ) ? $state['target'] : array();
		$name   = isset( $before['name'] ) ? (string) $before['name'] : '';
		$host   = isset( $before['host'] ) ? (string) $before['host'] : '';
		$prefix = isset( $before['prefix'] ) ? (string) $before['prefix'] : '';

		return '' !== $name
			&& $name === (string) $creds['name']
			&& $host === (string) $creds['host']
			&& $prefix === (string) $creds['prefix'];
	}

	/**
	 * Is this one of the tables a replace round works with (OPT-3878)?
	 *
	 * @param string $name Table name.
	 * @return bool
	 */
	private static function is_work_table( $name ) {
		foreach ( array( self::STAGING_SUFFIX, self::BACKUP_SUFFIX ) as $mark ) {
			$at = strlen( $name ) - strlen( $mark );

			if ( $at > 0 && substr( $name, $at ) === $mark ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The question waiting for an answer before old tables are replaced.
	 *
	 * @return array {direction, tables, rows, moved_at, label} or an empty array.
	 */
	public static function leftover_question() {
		$saved = get_option( self::QUESTION_OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Forget that question (answered, or the move it belonged to is over).
	 */
	public static function forget_leftover_question() {
		delete_option( self::QUESTION_OPTION );
	}

	/**
	 * Are the destination tables that already hold rows the old tables THIS
	 * plugin left behind at the end of an earlier move (OPT-3878)?
	 *
	 * Only then may the screen offer to replace them: they are a copy of data
	 * the plugin itself moved away from, and the current tables hold the same
	 * data, newer. Anything else is somebody else's data and the refusal of
	 * OPT-3704 stays.
	 *
	 * @param array  $busy         Destination tables with rows ({table, rows}).
	 * @param array  $state        State before this start.
	 * @param string $target_label Database the copy would write into.
	 * @return array {tables, rows, moved_at, label} or an empty array.
	 */
	private static function known_leftovers( $busy, $state, $target_label ) {
		if ( empty( $state['switched'] ) || empty( $state['old_tables']['tables'] ) ) {
			return array();
		}

		// The move that left them must have come FROM the database we are now
		// copying back into.
		$label = isset( $state['old_tables']['label'] ) ? (string) $state['old_tables']['label'] : '';
		if ( '' === $label || $label !== (string) $target_label ) {
			return array();
		}

		$known = array_map( 'strval', (array) $state['old_tables']['tables'] );
		$rows  = 0;

		foreach ( $busy as $item ) {
			if ( ! in_array( (string) $item['table'], $known, true ) ) {
				return array();
			}

			$rows += (int) $item['rows'];
		}

		return array(
			'tables'   => count( $busy ),
			'rows'     => $rows,
			'moved_at' => (int) $state['finished_at'],
			'label'    => $label,
		);
	}

	/**
	 * What the screen says about those old tables, without a raw table name
	 * (OPT-3878, HX: "message brut, aucun choix").
	 *
	 * @param array $found {tables, rows, moved_at, label}.
	 * @return string
	 */
	private static function leftover_sentence( $found ) {
		$when = (int) $found['moved_at'] > 0
			? date_i18n( get_option( 'date_format' ), (int) $found['moved_at'] )
			: '';

		if ( '' !== $when ) {
			return sprintf(
				/* translators: 1: number of tables, 2: database name, 3: date of the earlier move, 4: number of rows. */
				__( 'This database (%2$s) still holds the %1$s tables this plugin left there when your data moved out on %3$s (%4$s rows). They are an old copy: your current data is newer.', 'opti-behavior' ),
				number_format_i18n( (int) $found['tables'] ),
				(string) $found['label'],
				$when,
				number_format_i18n( (int) $found['rows'] )
			);
		}

		return sprintf(
			/* translators: 1: number of tables, 2: database name, 3: number of rows. */
			__( 'This database (%2$s) still holds the %1$s tables this plugin left there when your data moved out (%3$s rows). They are an old copy: your current data is newer.', 'opti-behavior' ),
			number_format_i18n( (int) $found['tables'] ),
			(string) $found['label'],
			number_format_i18n( (int) $found['rows'] )
		);
	}

	/**
	 * Drop the staging tables of an earlier replace round, if any are left.
	 *
	 * They never hold data of their own: a round that did not reach its swap
	 * left a half-filled copy, which is started again from scratch.
	 *
	 * @param wpdb  $target Target connection.
	 * @param array $tables Plan (staging names in 'target').
	 */
	private static function drop_staging_tables( $target, $tables ) {
		foreach ( $tables as $table ) {
			$staging = (string) $table['target'];

			if ( ! self::is_work_table( $staging ) ) {
				continue;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$target->query( 'DROP TABLE IF EXISTS ' . self::quote_table( $staging ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Drop the staging tables of the copy just cancelled (OPT-4150).
	 *
	 * Only when no batch holds the lock: a round still writing into them is
	 * left alone, and the next start() sweeps what remains.
	 *
	 * @param array $state State of the cancelled copy.
	 * @return int Staging tables of the plan that were dropped.
	 */
	private static function drop_cancelled_staging( $state ) {
		$staged = array();

		foreach ( (array) $state['tables'] as $table ) {
			$into = isset( $table['target'] ) ? (string) $table['target'] : '';
			$at   = strlen( $into ) - strlen( self::STAGING_SUFFIX );

			if ( $at > 0 && substr( $into, $at ) === self::STAGING_SUFFIX ) {
				$staged[] = $table;
			}
		}

		if ( empty( $staged ) || empty( $state['direction'] ) || ! self::claim_lock() ) {
			return 0;
		}

		$ends = self::endpoints( $state );

		if ( ! is_wp_error( $ends ) ) {
			self::drop_staging_tables( $ends['target'], $staged );
		}

		self::release_endpoints();
		self::release_lock();

		return is_wp_error( $ends ) ? 0 : count( $staged );
	}

	/**
	 * Drop every staging table of this plugin left in the destination
	 * (OPT-4150).
	 *
	 * Only names `<prefix>optibehavior_…_obnew` / `<prefix>opti_behavior_…_obnew`:
	 * never a final table, never a parked `_obold` copy, never a source table.
	 * Called by start() only, when no copy runs.
	 *
	 * @param wpdb   $target        Destination connection.
	 * @param string $target_prefix Table prefix in the destination.
	 * @param array  $keep          Table names that must never be dropped.
	 * @return int Tables dropped.
	 */
	private static function drop_orphan_staging( $target, $target_prefix, $keep = array() ) {
		$keep    = array_map( 'strval', (array) $keep );
		$dropped = 0;
		$mark    = self::STAGING_SUFFIX;

		foreach ( array( Opti_Behavior_DB::TABLE_PREFIX, Opti_Behavior_DB::LEGACY_TABLE_PREFIX ) as $family ) {
			$start = (string) $target_prefix . $family;
			$like  = $target->esc_like( $start ) . '%' . $target->esc_like( $mark );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$names = $target->get_col( $target->prepare( 'SHOW TABLES LIKE %s', $like ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

			foreach ( (array) $names as $name ) {
				$name = (string) $name;
				$at   = strlen( $name ) - strlen( $mark );

				if ( 0 !== strpos( $name, $start )
					|| $at <= strlen( $start )
					|| substr( $name, $at ) !== $mark
					|| in_array( $name, $keep, true ) ) {
					continue;
				}

				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$target->query( 'DROP TABLE IF EXISTS ' . self::quote_table( $name ) );
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

				++$dropped;
			}
		}

		return $dropped;
	}

	/**
	 * Put the staging tables in place of the old ones (OPT-3878).
	 *
	 * Runs only after `verify()` agreed on every row count, and before the
	 * site is switched: each table is swapped in one `RENAME TABLE`, the old
	 * copy is parked under `_obold` and dropped only once every swap worked.
	 * A failure leaves the site on the database it uses now.
	 *
	 * @param wpdb  $target Target connection.
	 * @param array $tables Plan.
	 * @return true|WP_Error
	 */
	private static function swap_staging_tables( $target, $tables ) {
		$parked = array();

		foreach ( $tables as $table ) {
			$final   = isset( $table['final'] ) ? (string) $table['final'] : (string) $table['target'];
			$staging = (string) $table['target'];

			if ( $staging === $final ) {
				continue;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$target->last_error = '';
			$exists             = $target->get_var( $target->prepare( 'SHOW TABLES LIKE %s', $target->esc_like( $final ) ) );

			if ( empty( $exists ) ) {
				$done = $target->query( 'RENAME TABLE ' . self::quote_table( $staging ) . ' TO ' . self::quote_table( $final ) );
			} else {
				$backup = $final . self::BACKUP_SUFFIX;
				$target->query( 'DROP TABLE IF EXISTS ' . self::quote_table( $backup ) );
				$target->last_error = '';
				$done               = $target->query(
					'RENAME TABLE ' . self::quote_table( $final ) . ' TO ' . self::quote_table( $backup )
					. ', ' . self::quote_table( $staging ) . ' TO ' . self::quote_table( $final )
				);

				if ( false !== $done ) {
					$parked[] = $backup;
				}
			}
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( false === $done ) {
				$error = isset( $target->last_error ) ? (string) $target->last_error : '';

				return new WP_Error(
					'swap_failed',
					sprintf(
						/* translators: 1: number of tables already in place, 2: database error. */
						__( 'The new tables could not take the place of the old ones (%1$s were already in place): %2$s. Nothing was switched: your site keeps using the database it uses now.', 'opti-behavior' ),
						number_format_i18n( count( $parked ) ),
						$error
					)
				);
			}
		}

		// Every swap worked: the old copies are not needed any more.
		foreach ( $parked as $backup ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$target->query( 'DROP TABLE IF EXISTS ' . self::quote_table( $backup ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return true;
	}

	/**
	 * Empty one destination table before its first chunk is written.
	 *
	 * Safe: the source is never touched, so a process killed here loses
	 * nothing - the next batch empties the same table again (the cursor is
	 * still at the start) and copies it from scratch.
	 *
	 * @param wpdb   $target Target connection.
	 * @param string $into   Target table name.
	 * @return true|WP_Error
	 */
	private static function empty_target_table( $target, $into ) {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$target->last_error = '';
		$done               = $target->query( 'TRUNCATE TABLE ' . self::quote_table( $into ) );

		if ( false === $done ) {
			// TRUNCATE needs DROP rights; DELETE is slower but always allowed.
			$target->last_error = '';
			$done               = $target->query( 'DELETE FROM ' . self::quote_table( $into ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $done ) {
			$error = isset( $target->last_error ) ? (string) $target->last_error : '';

			/* translators: 1: table name, 2: database error. */
			return new WP_Error( 'empty_failed', sprintf( __( 'Could not empty %1$s before copying into it: %2$s', 'opti-behavior' ), $into, $error ) );
		}

		return true;
	}

	/**
	 * Name of the primary key when it is a single column, '' otherwise.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return string
	 */
	private static function single_primary_key( $db, $table ) {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keys = $db->get_results( 'SHOW KEYS FROM ' . self::quote_table( $table ) . " WHERE Key_name = 'PRIMARY'", ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $keys ) || 1 !== count( $keys ) ) {
			return '';
		}

		return isset( $keys[0]['Column_name'] ) ? (string) $keys[0]['Column_name'] : '';
	}

	/**
	 * A column that changes when a row is updated, '' when there is none.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return string
	 */
	private static function touch_column( $db, $table ) {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$columns = $db->get_col( 'SHOW COLUMNS FROM ' . self::quote_table( $table ), 0 );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $columns ) ) {
			return '';
		}

		$columns = array_map( 'strtolower', array_map( 'strval', $columns ) );

		foreach ( self::TOUCH_COLUMNS as $candidate ) {
			if ( in_array( $candidate, $columns, true ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Rows of a table, the cheap way (the estimate of the server): a COUNT(*)
	 * on a 100-million-row table is a minute of locked table.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return int
	 */
	public static function estimate_rows( $db, $table ) {
		$status = self::table_status( $db, $table );

		return isset( $status['Rows'] ) ? (int) $status['Rows'] : 0;
	}

	/**
	 * Are the rows of this table wide (JSON payloads)? Then fewer per chunk.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return bool
	 */
	private static function is_wide( $db, $table ) {
		$status = self::table_status( $db, $table );

		if ( empty( $status['Avg_row_length'] ) ) {
			return false;
		}

		return (int) $status['Avg_row_length'] >= self::WIDE_ROW_BYTES;
	}

	/**
	 * `SHOW TABLE STATUS` of one table, on the connection it lives on.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return array
	 */
	private static function table_status( $db, $table ) {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $db->get_row( $db->prepare( 'SHOW TABLE STATUS LIKE %s', $db->esc_like( $table ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? $row : array();
	}

	/* ------------------------------------------------------------------ */
	/* Finishing                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * All tables copied: one last catch-up, a row-count check, then the switch.
	 *
	 * @param array $ends  Endpoints.
	 * @param array $state State.
	 * @return true|WP_Error
	 */
	private static function finish_and_switch( $ends, $state ) {
		$checked = self::verify( $ends, $state );

		if ( is_wp_error( $checked ) ) {
			// OPT-3566: under traffic the last check almost always finds a table
			// a few rows short - the visitors wrote them while the copy ran. The
			// late tables go back to catch-up and the job keeps running, instead
			// of ending in the terminal error that used to throw away hours of
			// copying (seen at 99 % after 1 h 35).
			if ( 'verify_short' === $checked->get_error_code() && self::reopen_short_tables( $state, $checked ) ) {
				return $checked;
			}

			self::stop_after_verify( $state, $checked->get_error_message() );

			return $checked;
		}

		// OPT-3878: a replace round wrote into staging tables. Every row is
		// there and counted: the staging tables now take the place of the old
		// ones, which are dropped only once every swap worked.
		if ( ! empty( $state['replace_final'] ) ) {
			$swapped = self::swap_staging_tables( $ends['target'], $state['tables'] );

			if ( is_wp_error( $swapped ) ) {
				self::stop_after_verify( $state, $swapped->get_error_message() );

				return $swapped;
			}
		}

		$old = array(
			'label'  => (string) $state['source_label'],
			'tables' => wp_list_pluck( $state['tables'], 'name' ),
		);

		// OPT-3704: the ONLY place that changes the database the site uses. Every
		// row is copied and the counts were just verified.
		if ( 'to_separate' === $state['direction'] ) {
			$creds           = self::stored_creds( $state );
			$creds['prefix'] = isset( $state['target']['prefix'] ) ? (string) $state['target']['prefix'] : '';
			$saved           = Opti_Behavior_DB::activate_separate( $creds );
		} else {
			$saved = Opti_Behavior_DB::activate_wp();
		}

		if ( is_wp_error( $saved ) ) {
			$state['status']      = 'error';
			$state['last_error']  = $saved->get_error_message();
			$state['finished_at'] = time();
			self::save_state( $state );

			return $saved;
		}

		if ( class_exists( 'Opti_Behavior_DB_Buffer' ) ) {
			// The new database answers (verify() just read it): nothing should be
			// waiting, but a journal left by an earlier outage is replayed now.
			Opti_Behavior_DB_Buffer::flush_cache();
			Opti_Behavior_DB_Buffer::replay( 5 );
		}

		$state['status']      = 'done';
		$state['switched']    = true;
		$state['finished_at'] = time();
		$state['old_tables']  = $old;
		// Everything is copied and the switch is made: no leftover message from a
		// retry or a catch-up round may stay next to "Finished" (OPT-3568 D-1).
		$state['last_error']  = '';
		$state['errors']      = 0;
		$state['error_since'] = 0;
		$state['retry_at']    = 0;
		self::save_state( $state );
		Opti_Behavior_Background_Budget::refresh_jobs_flag();

		self::log(
			sprintf(
				/* translators: 1: rows copied, 2: minutes, 3: destination. */
				__( 'Table copy finished: %1$s rows in %2$s min, the plugin now reads %3$s.', 'opti-behavior' ),
				number_format_i18n( (int) $state['rows_done'] ),
				number_format_i18n( max( 1, (int) round( ( time() - (int) $state['started_at'] ) / 60 ) ) ),
				(string) $state['target_label']
			),
			array( 'status' => 'completed' )
		);

		return true;
	}

	/**
	 * Send the tables the final check found short back to catch-up and keep the
	 * job running (OPT-3566).
	 *
	 * Rows written by the live site during the copy are the normal case, not a
	 * failure: the loop ends when the counts agree, which they do as soon as a
	 * catch-up round is shorter than the gap it has to close. Bounded by
	 * VERIFY_ROUNDS so a site written to faster than it can be read still ends
	 * with the clear message instead of looping for ever.
	 *
	 * @param array    $state   State (saved here when the tables are reopened).
	 * @param WP_Error $checked What the final check said.
	 * @return bool True when the job was put back to work.
	 */
	private static function reopen_short_tables( &$state, $checked ) {
		if ( 'verify_short' !== $checked->get_error_code() ) {
			return false;
		}

		$data  = $checked->get_error_data();
		$short = is_array( $data ) && isset( $data['tables'] ) ? (array) $data['tables'] : array();

		if ( ! $short || (int) $state['verify_tries'] >= self::VERIFY_ROUNDS ) {
			return false;
		}

		$state['verify_tries'] = (int) $state['verify_tries'] + 1;
		$first                  = null;

		foreach ( $short as $index ) {
			$index = (int) $index;

			if ( ! isset( $state['tables'][ $index ] ) ) {
				continue;
			}

			$state['tables'][ $index ]['done']    = 0;
			$state['tables'][ $index ]['catchup'] = 1;
			self::open_catchup_pass( $state['tables'][ $index ] );

			if ( null === $first || $index < $first ) {
				$first = $index;
			}
		}

		if ( null === $first ) {
			return false;
		}

		// The batch loop only walks forward: it must start again at the first
		// table it has to catch up.
		$state['index']  = $first;
		$state['status'] = 'running';
		// Not an error: the live site wrote rows while the copy ran and the job
		// is going back for them. It stays in the log as a warning, but it must
		// not land in last_error, which the settings page paints red ("the copy
		// is not complete, nothing was switched") both during the catch-up
		// rounds and next to the final "Finished" line (OPT-3568 D-1).
		$state['last_error'] = '';
		self::save_state( $state );
		Opti_Behavior_Background_Budget::refresh_jobs_flag();

		self::log(
			$checked->get_error_message(),
			array(
				'status'   => 'retry',
				'warnings' => array( $checked->get_error_message() ),
			)
		);
		self::schedule_next( 10 );

		return true;
	}

	/**
	 * Stop the job when the final check cannot be satisfied (counts unreadable,
	 * or the tables are still short after VERIFY_ROUNDS catch-up rounds).
	 *
	 * @param array  $state   State.
	 * @param string $message Why.
	 */
	private static function stop_after_verify( $state, $message ) {
		self::log(
			$message,
			array(
				'status'   => 'failed',
				'warnings' => array( $message ),
			)
		);
		self::fail( $message );
	}

	/**
	 * Last pass before the switch: the target must hold at least as many rows
	 * as the source for every table.
	 *
	 * @param array $ends  Endpoints.
	 * @param array $state State.
	 * @return true|WP_Error
	 */
	private static function verify( $ends, $state ) {
		$short   = array();
		$message = '';

		foreach ( $state['tables'] as $index => $table ) {
			$source_rows = self::count_rows( $ends['source'], (string) $table['name'] );
			$target_rows = self::count_rows( $ends['target'], (string) $table['target'] );

			if ( null === $source_rows || null === $target_rows ) {
				/* translators: %s: table name. */
				return new WP_Error( 'verify_failed', sprintf( __( 'Could not count the rows of %s on both databases.', 'opti-behavior' ), $table['name'] ) );
			}

			if ( $target_rows < $source_rows ) {
				// Every late table is listed, not only the first one: they all go
				// back to catch-up in one round (OPT-3566).
				$short[] = (int) $index;

				if ( '' === $message ) {
					$message = sprintf(
						/* translators: 1: table name, 2: rows in the new database, 3: rows in the old one. */
						__( '%1$s holds %2$s rows in the new database and %3$s in the old one: the copy is not complete, nothing was switched.', 'opti-behavior' ),
						$table['name'],
						number_format_i18n( $target_rows ),
						number_format_i18n( $source_rows )
					);
				}
			}
		}

		if ( $short ) {
			return new WP_Error( 'verify_short', $message, array( 'tables' => $short ) );
		}

		return true;
	}

	/**
	 * Exact row count, null when the query failed.
	 *
	 * @param wpdb   $db    Connection.
	 * @param string $table Table.
	 * @return int|null
	 */
	private static function count_rows( $db, $table ) {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $db->get_var( 'SELECT COUNT(*) FROM ' . self::quote_table( $table ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $count ) {
			return null;
		}

		return (int) $count;
	}

	/**
	 * Drop the tables left in the old database, after an explicit click.
	 *
	 * @return array|WP_Error {dropped, failed}
	 */
	public static function drop_old_tables() {
		$state = self::state();

		if ( empty( $state['switched'] ) || empty( $state['old_tables']['tables'] ) ) {
			return new WP_Error( 'nothing_to_drop', __( 'There is no old copy to delete.', 'opti-behavior' ) );
		}

		$ends = self::endpoints( $state );
		if ( is_wp_error( $ends ) ) {
			return $ends;
		}

		$dropped = 0;
		$failed  = 0;

		foreach ( (array) $state['old_tables']['tables'] as $name ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ends['source']->query( 'DROP TABLE IF EXISTS ' . self::quote_table( (string) $name ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( empty( $ends['source']->last_error ) ) {
				++$dropped;
			} else {
				++$failed;
			}
		}

		$state['old_tables'] = array();
		self::save_state( $state );

		// OPT-3591: this click opened a connection too.
		self::release_endpoints();

		return array(
			'dropped' => $dropped,
			'failed'  => $failed,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * The two connections of the running migration.
	 *
	 * @param array $state State.
	 * @return array|WP_Error {source, target}
	 */
	private static function endpoints( $state ) {
		global $wpdb;

		// Which second database this round needs: a parked connection (OPT-3599)
		// may only be reused for the very same one, or a job whose credentials
		// changed mid-copy would keep talking to the old server.
		if ( 'to_separate' === $state['direction'] ) {
			$creds = self::stored_creds( $state );
		} else {
			$creds = Opti_Behavior_DB::settings();

			// After the switch the saved mode is 'wp' and the credentials of the
			// old separate database are still in the option: they are what we read.
			if ( empty( $creds['host'] ) && ! empty( $state['target'] ) ) {
				$creds = self::stored_creds( $state );
			}
		}

		$key = self::endpoints_key( (string) $state['direction'], $creds );

		// OPT-3591: one connection for the whole round, reused if endpoints() is
		// asked twice. OPT-3599: and kept for the next round of the same process.
		if ( is_array( self::$open_endpoints )
			&& $key === (string) self::$open_endpoints['key'] ) {
			$kept = self::$open_endpoints['connection'];
			if ( $kept instanceof Opti_Behavior_DB_Connection && $kept->check_connection( false ) ) {
				return self::$open_endpoints['ends'];
			}

			self::release_endpoints();
		} elseif ( is_array( self::$open_endpoints ) ) {
			// Another database (or another direction): the parked one is useless.
			self::release_endpoints();
		}

		if ( 'to_separate' === $state['direction'] ) {
			$target = Opti_Behavior_DB::open( $creds );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			// After the switch the plugin reads the separate database: the old
			// copy is in the WordPress one, which is always $wpdb.
			return self::keep_endpoints(
				$key,
				$state['direction'],
				$target,
				array(
					'source' => $wpdb,
					'target' => $target,
				)
			);
		}

		$source = Opti_Behavior_DB::open( $creds );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		return self::keep_endpoints(
			$key,
			$state['direction'],
			$source,
			array(
				'source' => $source,
				'target' => $wpdb,
			)
		);
	}

	/**
	 * Identity of the second database a round talks to (OPT-3599).
	 *
	 * A connection is only parked for the next round when the next round needs
	 * exactly the same one: same direction, same host, same database, same user,
	 * same password.
	 *
	 * @param string $direction Migration direction.
	 * @param array  $creds     Credentials used to open it.
	 * @return string
	 */
	private static function endpoints_key( $direction, $creds ) {
		$creds = is_array( $creds ) ? $creds : array();

		return md5(
			$direction . '|'
			. ( isset( $creds['host'] ) ? (string) $creds['host'] : '' ) . '|'
			. ( isset( $creds['name'] ) ? (string) $creds['name'] : '' ) . '|'
			. ( isset( $creds['user'] ) ? (string) $creds['user'] : '' ) . '|'
			. ( isset( $creds['password'] ) ? (string) $creds['password'] : '' )
		);
	}

	/**
	 * Remember the connection of this round so it is reused, not reopened
	 * (OPT-3591).
	 *
	 * @param string                       $key        Identity of the second database.
	 * @param string                       $direction  Migration direction.
	 * @param Opti_Behavior_DB_Connection  $connection The extra connection.
	 * @param array                        $ends       {source, target}.
	 * @return array The endpoints, unchanged.
	 */
	private static function keep_endpoints( $key, $direction, $connection, $ends ) {
		self::$open_endpoints = array(
			'key'        => (string) $key,
			'direction'  => (string) $direction,
			'connection' => $connection,
			'ends'       => $ends,
		);

		return $ends;
	}

	/**
	 * Keep the connection of the round open for the NEXT round of the same
	 * process (OPT-3599).
	 *
	 * Closing it at the end of every round was clean on the MySQL side but cost
	 * memory PHP never gives back: mysqli/mysqlnd keeps per-connection buffers
	 * sized on the biggest packet the connection carried, and closing does not
	 * return them to the process. Measured on the probe tables: one open/close
	 * carrying a 300 KB packet leaves ~900 KB behind, the same connection reused
	 * for eight of them leaves nothing. That was the 0.45 to 4 MB a round the
	 * copy grew by, until the memory guard stopped it for good.
	 *
	 * So a round that simply ran out of time parks its connection instead:
	 * endpoints() reuses it (and drops it if the server closed it), one
	 * connection per process, and release_endpoints() still hard-closes it when
	 * the job ends, when a chunk failed or when the process shuts down.
	 *
	 * @return bool True when a connection is parked for the next round.
	 */
	private static function park_endpoints() {
		if ( ! is_array( self::$open_endpoints ) ) {
			return false;
		}

		// A process that ends while a connection is parked must not leave it
		// sleeping on the second database: the shutdown guard closes it.
		if ( ! self::$shutdown_hooked ) {
			self::$shutdown_hooked = true;
			if ( function_exists( 'add_action' ) ) {
				add_action( 'shutdown', array( __CLASS__, 'close_parked_endpoints' ), 1 );
			}
			register_shutdown_function( array( __CLASS__, 'close_parked_endpoints' ) );
		}

		return true;
	}

	/**
	 * Close the connection parked between two rounds (OPT-3599).
	 *
	 * Public because it is the shutdown guard of park_endpoints().
	 *
	 * @return bool True when a connection was really closed.
	 */
	public static function close_parked_endpoints() {
		return self::release_endpoints();
	}

	/**
	 * Close the connection of the round, whatever happened (OPT-3591).
	 *
	 * Called on every way out of a round that must not keep it - job finished,
	 * chunk failed, lock lost, process shutting down - because a background job
	 * runs hundreds of rounds inside the same process: one connection left per
	 * round used to reach the MySQL ceiling ("Too many connections") and take
	 * the whole site down with it.
	 *
	 * @return bool True when a connection was really closed.
	 */
	private static function release_endpoints() {
		if ( ! is_array( self::$open_endpoints ) ) {
			return false;
		}

		$connection           = self::$open_endpoints['connection'];
		self::$open_endpoints = null;

		return Opti_Behavior_DB::close( $connection );
	}

	/**
	 * Credentials of the migration, password decrypted.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function stored_creds( $state ) {
		$creds = isset( $state['target'] ) && is_array( $state['target'] ) ? $state['target'] : array();

		if ( ! empty( $creds['password'] ) ) {
			$creds['password'] = (string) Opti_Behavior_DB::decrypt( (string) $creds['password'] );
		} else {
			$settings          = Opti_Behavior_DB::settings();
			$creds['password'] = isset( $settings['password'] ) ? (string) $settings['password'] : '';
		}

		return $creds;
	}

	/**
	 * The credentials as they are stored in the state: password encrypted, like
	 * everywhere else in the plugin.
	 *
	 * @param array $creds Credentials.
	 * @return array
	 */
	private static function hide_password( $creds ) {
		if ( ! empty( $creds['password'] ) ) {
			$creds['password'] = Opti_Behavior_DB::encrypt( (string) $creds['password'] );
		}

		return $creds;
	}

	/**
	 * Trim and complete a set of credentials.
	 *
	 * @param array $creds Credentials.
	 * @return array
	 */
	private static function normalize_creds( $creds ) {
		$out = array(
			'host'     => isset( $creds['host'] ) ? trim( (string) $creds['host'] ) : '',
			'name'     => isset( $creds['name'] ) ? trim( (string) $creds['name'] ) : '',
			'user'     => isset( $creds['user'] ) ? trim( (string) $creds['user'] ) : '',
			'password' => isset( $creds['password'] ) ? (string) $creds['password'] : '',
			'prefix'   => isset( $creds['prefix'] ) ? trim( (string) $creds['prefix'] ) : '',
		);

		// An empty password means "the one already saved", like the form does.
		if ( '' === $out['password'] ) {
			$settings = Opti_Behavior_DB::settings();
			if ( ! empty( $settings['password'] ) ) {
				$out['password'] = (string) $settings['password'];
			}
		}

		return $out;
	}

	/**
	 * Table prefix a set of credentials means (same rule as the router).
	 *
	 * @param array $creds Credentials.
	 * @return string
	 */
	private static function prefix_of( $creds ) {
		global $wpdb;

		$prefix = isset( $creds['prefix'] ) ? trim( (string) $creds['prefix'] ) : '';

		if ( '' === $prefix ) {
			return $wpdb->prefix;
		}

		if ( is_multisite() && ! is_main_site() ) {
			$prefix .= get_current_blog_id() . '_';
		}

		return $prefix;
	}

	/**
	 * Does this host look like the server WordPress itself uses?
	 *
	 * @param array $creds Credentials.
	 * @return bool
	 */
	private static function same_server( $creds ) {
		$host = isset( $creds['host'] ) ? strtolower( trim( (string) $creds['host'] ) ) : '';
		$mine = strtolower( (string) DB_HOST );

		if ( $host === $mine ) {
			return true;
		}

		$local = array( 'localhost', '127.0.0.1', 'localhost:3306', '127.0.0.1:3306' );

		return in_array( $host, $local, true ) && in_array( $mine, $local, true );
	}

	/**
	 * Quote a table name for a statement (backticks, nothing else allowed).
	 *
	 * @param string $table Table.
	 * @return string
	 */
	private static function quote_table( $table ) {
		return '`' . preg_replace( '/[^A-Za-z0-9_$]/', '', (string) $table ) . '`';
	}

	/**
	 * After a failure that may well be passing (connection refused, server
	 * busy): book the next try, and only give up after a whole day of them.
	 *
	 * Shared by the two failure roads of run_batch() - opening the databases
	 * and copying a chunk - so a refused connection cannot end a migration that
	 * a chunk error would have survived (OPT-3566).
	 *
	 * @param array  $state   State, already saved with errors/error_since/retry_at.
	 * @param string $message Database error.
	 * @param int    $wait    Seconds before the next try.
	 */
	private static function wait_or_give_up( $state, $message, $wait ) {
		if ( time() - (int) $state['error_since'] >= self::ERROR_GIVE_UP ) {
			self::log(
				sprintf(
					/* translators: %s: database error. */
					__( 'Migration stopped after a day of failures: %s', 'opti-behavior' ),
					$message
				),
				array( 'status' => 'failed' )
			);
			self::fail( $message );

			return;
		}

		self::log(
			sprintf(
				/* translators: 1: database error, 2: minutes before the next try. */
				__( 'Copy failed (%1$s). Next try in %2$s min.', 'opti-behavior' ),
				$message,
				number_format_i18n( max( 1, (int) round( $wait / 60 ) ) )
			),
			array(
				'status'   => 'retry',
				'warnings' => array( $message ),
			)
		);
		self::schedule_next( $wait );
	}

	/**
	 * Stop the migration on an error; the data is untouched, nothing switched.
	 *
	 * @param string $message Why.
	 */
	private static function fail( $message ) {
		$state                = self::state();
		$state['status']      = 'error';
		$state['last_error']  = (string) $message;
		$state['finished_at'] = time();
		self::save_state( $state );
		Opti_Behavior_Background_Budget::refresh_jobs_flag();

		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}
	}

	/**
	 * Take the batch lock. Shared with the data-folder move: the two never run
	 * at the same time (one disk, one database, one time budget).
	 *
	 * @return bool
	 */
	private static function claim_lock() {
		if ( class_exists( 'Opti_Behavior_Storage_Migration' ) && get_transient( Opti_Behavior_Storage_Migration::LOCK ) ) {
			return false;
		}

		// Atomic: get-then-set let two cron runs of the same second both pass.
		return Opti_Behavior_Background_Budget::claim_lock( self::LOCK, self::LOCK_TTL );
	}

	/**
	 * Release the batch lock.
	 */
	private static function release_lock() {
		Opti_Behavior_Background_Budget::release_lock( self::LOCK );
		delete_transient( self::LOCK );
	}

	/**
	 * True when the previous batch was killed: the state still says "running"
	 * but nobody holds the lock and nothing moved for a few minutes.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function crash_detected( $state ) {
		if ( 'running' !== $state['status'] || empty( $state['updated_at'] ) ) {
			return false;
		}

		if ( Opti_Behavior_Background_Budget::lock_held( self::LOCK ) ) {
			return false;
		}

		return ( time() - (int) $state['updated_at'] ) > 300;
	}

	/**
	 * Put the next batch back on the clock (used after an error).
	 *
	 * @param int $seconds Wait.
	 */
	private static function schedule_next( $seconds ) {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}

		wp_schedule_single_event( time() + max( 1, (int) $seconds ), self::CRON_HOOK );
	}

	/**
	 * One readable line in the Clean-up History.
	 *
	 * @param string $note    Sentence for the user.
	 * @param array  $details {status, warnings[]}.
	 */
	private static function log( $note, $details = array() ) {
		if ( ! class_exists( 'Opti_Behavior_Background_Budget' ) ) {
			return;
		}

		Opti_Behavior_Background_Budget::log( self::LOG_TYPE, $note, $details );
	}
}
