<?php
/**
 * Cold recording files: gzip them in small background batches (OPT-3723).
 *
 * Measured on the QA 20 GB set (OPT-3723 step A): recording files written while
 * the "compress" setting is off stay plain JSON for ever, and nothing in the
 * plugin ever compresses them afterwards. A recording of a session that has been
 * closed for more than 24 hours will never be appended to again, so it can be
 * rewritten as `{session_id}_{ts}.json.gz` — the exact format save_recording()
 * writes with compression on, and the one every reader already understands
 * (Opti_Behavior_Heatmap_File_Storage: read_recording_file(), read_recording(),
 * the orphan scanners, the AJAX replay).
 *
 * Safety rules (a lost recording is worse than a large folder):
 *   - only base files `{session_id}_{ts}.json` with NO `.oblog` and NO `.obtmp`
 *     sibling: an append log or a compaction temp means something may still be
 *     writing or merging. `.obidx` (the small counter sidecar) is moved with the
 *     base;
 *   - filename timestamp AND mtime of every file of the group older than 24 h;
 *   - write to a temp file, read it back, gunzip it, compare it byte for byte
 *     with the original before anything is renamed;
 *   - order: temp -> rename to `.json.gz` -> DB row -> delete the plain file.
 *     A crash at any point leaves the DB pointing at a file that exists and is
 *     readable; the next pass reconciles the leftover pair.
 * Bounded like every other background pass: one hour directory at a time, a
 * cursor over `recordings/{YYYY}/{MM}/{DD}/{HH}`, a lock, a time budget from
 * Opti_Behavior_Background_Budget, and one Clean-up History line per pass.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background compression of cold recording files.
 */
class Opti_Behavior_Cold_File_Compressor {

	/** One-off cron hook: first tick (daily kick) and every continuation. */
	const HOOK = 'opti_behavior_cold_file_compress_run';

	/** Cursor + counters of the walk. */
	const STATE_OPTION = 'opti_behavior_cold_compress_state';

	/** Lock name (atomic option lock through Background_Budget). */
	const LOCK_OPTION = 'opti_behavior_cold_compress_lock';

	/** Lock TTL: far above one tick, so a killed PHP process cannot block for long. */
	const LOCK_TTL = 15 * MINUTE_IN_SECONDS;

	/** Clean-up History type. */
	const LOG_TYPE = 'cold-file-compress';

	/** A session closed for less than this is never touched. */
	const MIN_AGE = DAY_IN_SECONDS;

	/** Below this size gzip costs more (block size) than it saves. */
	const MIN_SIZE = 1024;

	/** Hour directories per tick (time budget still wins). */
	const MAX_DIRS = 40;

	/** Seconds per tick, default of Background_Budget::seconds(). */
	const BUDGET_SECONDS = 20;

	/** Delay before the continuation tick. */
	const CONTINUE_DELAY = MINUTE_IN_SECONDS;

	/**
	 * Wire the cron hooks: the daily heatmap pass kicks one tick, the one-off
	 * hook carries that tick and every continuation.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run_tick' ) );
		add_action( 'opti_behavior_heatmap_cron_daily', array( __CLASS__, 'kick' ) );
	}

	/**
	 * Queue one tick (no recurring event of its own: nothing to de-duplicate).
	 *
	 * @return void
	 */
	public static function kick() {
		if ( ! self::is_enabled() || wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::HOOK );
	}

	/**
	 * Whether the pass may run at all.
	 *
	 * Off when recordings do not live in files (nothing to compress) or when the
	 * site disabled it through the filter. The per-write "compression" setting is
	 * deliberately NOT a condition: it describes the cost the site accepts on a
	 * visitor request, not what may happen to a cold file in the background.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( ! function_exists( 'gzcompress' ) || ! function_exists( 'gzuncompress' ) ) {
			return false;
		}
		$settings = get_option( 'opti_behavior_file_storage_settings', array() );
		if ( isset( $settings['storage_mode'] ) && 'database' === $settings['storage_mode'] ) {
			return false;
		}
		return (bool) apply_filters( 'opti_behavior_cold_file_compression', true );
	}

	/**
	 * Stored state (cursor + last pass).
	 *
	 * @return array
	 */
	public static function get_state() {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Persist the state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save_state( array $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Run ONE bounded batch.
	 *
	 * @param array $args Optional overrides: max_dirs, time_budget, min_age, trigger.
	 * @return array Summary (files, bytes_before, bytes_after, reconciled, skipped, failed, cursor).
	 */
	public static function run_tick( $args = array() ) {
		$summary = array(
			'trigger'      => isset( $args['trigger'] ) ? (string) $args['trigger'] : 'background',
			'files'        => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
			'reconciled'   => 0,
			'skipped'      => 0,
			'failed'       => 0,
			'dirs'         => 0,
			'cursor'       => '',
			'done'         => false,
			'notes'        => array(),
		);

		if ( ! self::is_enabled() ) {
			$summary['notes'][] = __( 'Background compression of old recordings is off.', 'opti-behavior' );
			return $summary;
		}

		if ( ! class_exists( 'Opti_Behavior_Heatmap_File_Storage' ) || ! class_exists( 'Opti_Behavior_Background_Budget' ) ) {
			return $summary;
		}

		if ( ! Opti_Behavior_Background_Budget::claim_lock( self::LOCK_OPTION, self::LOCK_TTL ) ) {
			$summary['notes'][] = __( 'A compression pass is already running.', 'opti-behavior' );
			return $summary;
		}

		$state  = self::get_state();
		$cursor = isset( $state['cursor'] ) ? (string) $state['cursor'] : '';

		$max_dirs = isset( $args['max_dirs'] ) ? max( 1, (int) $args['max_dirs'] )
			: max( 1, (int) apply_filters( 'opti_behavior_cold_compress_max_dirs', self::MAX_DIRS ) );
		$min_age  = isset( $args['min_age'] ) ? max( 0, (int) $args['min_age'] )
			: max( 0, (int) apply_filters( 'opti_behavior_cold_compress_min_age', self::MIN_AGE ) );
		$budget   = isset( $args['time_budget'] ) ? (float) $args['time_budget']
			: (float) Opti_Behavior_Background_Budget::seconds( self::BUDGET_SECONDS );

		$storage  = new Opti_Behavior_Heatmap_File_Storage();
		$base_dir = $storage->get_base_dir();
		$root     = $base_dir . 'recordings/';

		$started   = microtime( true );
		$last_done = null;

		if ( is_dir( $root ) ) {
			// +1 so we know whether anything remains after this batch.
			$dirs        = $storage->list_recording_hour_dirs( $cursor, $max_dirs + 1 );
			$more_beyond = count( $dirs ) > $max_dirs;
			if ( $more_beyond ) {
				array_pop( $dirs );
			}

			foreach ( $dirs as $i => $rel_dir ) {
				// Time box BETWEEN directories only: a directory is processed whole,
				// so the cursor never points inside one.
				if ( $i > 0 && ( ( microtime( true ) - $started ) > $budget
					|| Opti_Behavior_Background_Budget::memory_tight()
					|| Opti_Behavior_Background_Budget::load_high() ) ) {
					$more_beyond = true;
					break;
				}
				self::process_dir( $base_dir, $rel_dir, $min_age, $summary );
				++$summary['dirs'];
				$last_done = $rel_dir;
			}

			if ( null === $last_done ) {
				// Nothing was walked: either the tree is exhausted, or the cursor
				// sits past the last hour directory. Both mean "start over".
				$summary['done'] = true;
			} else {
				$summary['done']   = ! $more_beyond;
				$summary['cursor'] = $more_beyond ? (string) $last_done : '';
			}
		} else {
			$summary['done'] = true;
		}

		$state['cursor']   = $summary['cursor'];
		$state['last_run'] = current_time( 'mysql' );
		$state['last']     = $summary;
		self::save_state( $state );

		Opti_Behavior_Background_Budget::release_lock( self::LOCK_OPTION );

		if ( ! $summary['done'] ) {
			self::schedule_continuation();
		}

		self::log( $summary );

		return $summary;
	}

	/**
	 * One hour directory: compress what is cold, reconcile leftovers of an
	 * interrupted pass.
	 *
	 * @param string $base_dir Storage base dir (trailing slash).
	 * @param string $rel_dir  Hour path `YYYY/MM/DD/HH`.
	 * @param int    $min_age  Minimum age in seconds.
	 * @param array  $summary  Summary, by reference.
	 * @return void
	 */
	private static function process_dir( $base_dir, $rel_dir, $min_age, array &$summary ) {
		$abs_dir = $base_dir . 'recordings/' . $rel_dir . '/';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$entries = @scandir( $abs_dir );
		if ( ! is_array( $entries ) ) {
			return;
		}

		$names = array();
		foreach ( $entries as $name ) {
			$names[ $name ] = true;
		}

		$now = time();
		foreach ( $entries as $name ) {
			// Base files only, plain JSON (an already compressed one ends in .gz).
			if ( ! preg_match( '/^(.+)_(\d+)\.json$/', $name, $m ) ) {
				continue;
			}

			$full = $abs_dir . $name;
			if ( ! is_file( $full ) ) {
				continue;
			}

			$session_id = $m[1];
			$rel         = 'recordings/' . $rel_dir . '/' . $name;
			$gz_name     = $name . '.gz';

			// Leftover of an interrupted pass: both forms on disk. The one the DB
			// points at is authoritative; the other one is deleted.
			if ( isset( $names[ $gz_name ] ) ) {
				if ( self::reconcile_pair( $abs_dir, $name, $gz_name, $rel, $summary ) ) {
					++$summary['reconciled'];
				}
				continue;
			}

			// An append log or a compaction temp means the session may still be
			// written or merged: never touch it.
			if ( isset( $names[ $name . Opti_Behavior_Heatmap_File_Storage::APPEND_SUFFIX ] )
				|| isset( $names[ $name . Opti_Behavior_Heatmap_File_Storage::COMPACT_SUFFIX ] ) ) {
				++$summary['skipped'];
				continue;
			}

			$size = (int) filesize( $full );
			if ( $size < self::MIN_SIZE ) {
				++$summary['skipped'];
				continue;
			}

			// Age: the filename timestamp AND the mtime of the base and of its
			// index sidecar must all be past the grace period.
			$aged = ( $now - (int) $m[2] ) >= $min_age && ( $now - (int) filemtime( $full ) ) >= $min_age;
			$idx  = $name . Opti_Behavior_Heatmap_File_Storage::INDEX_SUFFIX;
			if ( $aged && isset( $names[ $idx ] ) && is_file( $abs_dir . $idx ) ) {
				$aged = ( $now - (int) filemtime( $abs_dir . $idx ) ) >= $min_age;
			}
			if ( ! $aged ) {
				++$summary['skipped'];
				continue;
			}

			$result = self::compress_base( $abs_dir, $name, $rel, $session_id, $summary );
			if ( $result ) {
				$names[ $gz_name ] = true;
			}
		}
	}

	/**
	 * Compress one cold base file.
	 *
	 * @param string $abs_dir    Hour directory (trailing slash).
	 * @param string $name       Base filename `{session_id}_{ts}.json`.
	 * @param string $rel        Relative path as stored in the DB.
	 * @param string $session_id Parsed session id.
	 * @param array  $summary    Summary, by reference.
	 * @return bool True when the file is now `.json.gz`.
	 */
	private static function compress_base( $abs_dir, $name, $rel, $session_id, array &$summary ) {
		$full = $abs_dir . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$plain = @file_get_contents( $full );
		if ( false === $plain || '' === $plain ) {
			++$summary['failed'];
			return false;
		}

		// Only a file we can still read as a recording is rewritten: a truncated
		// or already corrupted file is left exactly as it is, for the orphan and
		// integrity passes to report.
		if ( null === json_decode( $plain, true ) ) {
			++$summary['skipped'];
			return false;
		}

		$compressed = gzcompress( $plain, 9 );
		if ( false === $compressed || strlen( $compressed ) >= strlen( $plain ) ) {
			++$summary['skipped'];
			return false;
		}

		$tmp = $full . '.gz' . Opti_Behavior_Heatmap_File_Storage::COMPACT_SUFFIX;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$written = @file_put_contents( $tmp, $compressed, LOCK_EX );
		if ( false === $written || $written !== strlen( $compressed ) ) {
			self::unlink( $tmp );
			++$summary['failed'];
			return false;
		}

		// Read the temp file BACK from disk and gunzip it: proof that what landed
		// on the disk decodes to exactly the bytes we are about to delete.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$back = @file_get_contents( $tmp );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $back || @gzuncompress( $back ) !== $plain ) {
			self::unlink( $tmp );
			++$summary['failed'];
			return false;
		}

		// The small counter sidecar travels with the base (readers build its path
		// from the DB file_path). Copied BEFORE the rename, so the compressed base
		// never exists without its index.
		$idx_name = $name . Opti_Behavior_Heatmap_File_Storage::INDEX_SUFFIX;
		if ( is_file( $abs_dir . $idx_name ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
			$idx_bytes = @file_get_contents( $abs_dir . $idx_name );
			if ( false !== $idx_bytes ) {
				$new_idx = $abs_dir . $name . '.gz' . Opti_Behavior_Heatmap_File_Storage::INDEX_SUFFIX;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
				@file_put_contents( $new_idx, $idx_bytes, LOCK_EX );
			}
		}

		// Atomic inside the directory: readers see either the plain file (DB still
		// points at it) or the compressed one, never a half-written file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $tmp, $full . '.gz' ) ) {
			self::unlink( $tmp );
			++$summary['failed'];
			return false;
		}

		$gz_size = (int) filesize( $full . '.gz' );
		$rows    = self::point_rows_at( $rel, $rel . '.gz', $gz_size, $session_id );
		if ( false === $rows ) {
			// The DB refused the update: keep BOTH files (the plain one is still
			// the one every row points at) and let the next pass reconcile.
			++$summary['failed'];
			return false;
		}

		$plain_size = strlen( $plain );
		self::unlink( $full );
		if ( is_file( $abs_dir . $idx_name ) ) {
			self::unlink( $abs_dir . $idx_name );
		}

		++$summary['files'];
		$summary['bytes_before'] += $plain_size;
		$summary['bytes_after']  += $gz_size;

		return true;
	}

	/**
	 * Leftover pair `x.json` + `x.json.gz` from an interrupted pass: keep the one
	 * the recordings table points at, delete the other.
	 *
	 * @param string $abs_dir Hour directory (trailing slash).
	 * @param string $name    Plain base filename.
	 * @param string $gz_name Compressed base filename.
	 * @param string $rel     Relative path of the plain file.
	 * @param array  $summary Summary, by reference.
	 * @return bool True when something was deleted.
	 */
	private static function reconcile_pair( $abs_dir, $name, $gz_name, $rel, array &$summary ) {
		$gz_full = $abs_dir . $gz_name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		$gz_bytes = @file_get_contents( $gz_full );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$gz_json = ( false === $gz_bytes ) ? false : @gzuncompress( $gz_bytes );
		if ( false === $gz_json || null === json_decode( (string) $gz_json, true ) ) {
			// The compressed copy is unusable: it is the leftover, not the plain file.
			self::unlink( $gz_full );
			$idx = $abs_dir . $gz_name . Opti_Behavior_Heatmap_File_Storage::INDEX_SUFFIX;
			if ( is_file( $idx ) ) {
				self::unlink( $idx );
			}
			return true;
		}

		$plain_rows = self::count_rows_for_path( $rel );
		if ( $plain_rows > 0 ) {
			// Rows still name the plain file: finish the swap instead of undoing it.
			$rows = self::point_rows_at( $rel, $rel . '.gz', (int) filesize( $gz_full ), '' );
			if ( false === $rows ) {
				return false;
			}
		}

		self::unlink( $abs_dir . $name );
		$old_idx = $abs_dir . $name . Opti_Behavior_Heatmap_File_Storage::INDEX_SUFFIX;
		if ( is_file( $old_idx ) ) {
			self::unlink( $old_idx );
		}

		return true;
	}

	/**
	 * Move every recordings row from the plain path to the compressed one.
	 *
	 * @param string $old_rel    Old relative path.
	 * @param string $new_rel    New relative path.
	 * @param int    $size       New file size.
	 * @param string $session_id Session id (unused in SQL, kept for logs).
	 * @return int|false Rows updated, false on a database error.
	 */
	private static function point_rows_at( $old_rel, $new_rel, $size, $session_id ) {
		unset( $session_id );

		if ( ! class_exists( 'Opti_Behavior_DB' ) ) {
			return false;
		}
		$db    = Opti_Behavior_DB::db();
		$table = Opti_Behavior_DB::table( 'recordings' );
		if ( ! $db ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $db->update(
			$table,
			array(
				'file_path' => $new_rel,
				'file_size' => (int) $size,
			),
			array( 'file_path' => $old_rel ),
			array( '%s', '%d' ),
			array( '%s' )
		);

		return ( false === $updated ) ? false : (int) $updated;
	}

	/**
	 * How many recordings rows name this exact relative path.
	 *
	 * @param string $rel Relative path.
	 * @return int
	 */
	private static function count_rows_for_path( $rel ) {
		if ( ! class_exists( 'Opti_Behavior_DB' ) ) {
			return 0;
		}
		$db    = Opti_Behavior_DB::db();
		$table = Opti_Behavior_DB::table( 'recordings' );
		if ( ! $db ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE file_path = %s", $rel ) );
	}

	/**
	 * Delete a file, silently.
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	private static function unlink( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $path );
	}

	/**
	 * Queue the next tick when the walk is not finished.
	 *
	 * @return void
	 */
	private static function schedule_continuation() {
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::HOOK );
	}

	/**
	 * One Clean-up History line per pass that did something.
	 *
	 * @param array $summary Tick summary.
	 * @return void
	 */
	private static function log( array $summary ) {
		if ( ! class_exists( 'Opti_Behavior_Background_Budget' ) || ! method_exists( 'Opti_Behavior_Background_Budget', 'log' ) ) {
			return;
		}
		if ( 0 === (int) $summary['files'] && 0 === (int) $summary['reconciled'] && 0 === (int) $summary['failed'] ) {
			return; // A pass with nothing cold to do stays quiet.
		}

		$saved = max( 0, (int) $summary['bytes_before'] - (int) $summary['bytes_after'] );
		$note  = sprintf(
			/* translators: 1: number of files, 2: megabytes saved */
			__( '%1$s old recordings compressed, %2$s MB saved.', 'opti-behavior' ),
			number_format_i18n( (int) $summary['files'] ),
			number_format_i18n( $saved / MB_IN_BYTES, 1 )
		);

		Opti_Behavior_Background_Budget::log(
			self::LOG_TYPE,
			$note,
			array(
				'status'                    => $summary['done'] ? 'completed' : 'continued',
				'trigger'                   => $summary['trigger'],
				'files'                     => (int) $summary['files'],
				'reconciled'                => (int) $summary['reconciled'],
				'skipped'                   => (int) $summary['skipped'],
				'failed'                    => (int) $summary['failed'],
				'dirs'                      => (int) $summary['dirs'],
				'estimated_bytes_reclaimed' => $saved,
			)
		);
	}

	/**
	 * Lines for the Cleanup Tasks panel.
	 *
	 * @return string[]
	 */
	public static function describe() {
		$state = self::get_state();
		$last  = isset( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : array();
		$lines = array();

		$lines[] = __( 'Recordings of sessions closed more than 24 hours ago are stored compressed (same format as the recorder writes with compression on).', 'opti-behavior' );
		if ( ! empty( $last['files'] ) ) {
			$saved   = max( 0, (int) $last['bytes_before'] - (int) $last['bytes_after'] );
			$lines[] = sprintf(
				/* translators: 1: number of files, 2: megabytes saved */
				__( 'Last pass: %1$s files, %2$s MB saved.', 'opti-behavior' ),
				number_format_i18n( (int) $last['files'] ),
				number_format_i18n( $saved / MB_IN_BYTES, 1 )
			);
		}
		if ( ! empty( $state['cursor'] ) ) {
			$lines[] = __( 'A pass is in progress and resumes where it stopped.', 'opti-behavior' );
		}

		return $lines;
	}
}
