<?php
/**
 * Moves the plugin data folder to a new location, in the background.
 *
 * The owner changes the folder in Settings → Storage. The files are NEVER moved
 * inside that request: `Opti_Behavior_Storage_Location` starts writing into the
 * new folder at once, keeps reading the previous one, and this class empties the
 * previous folder batch by batch (WP-Cron or WP-CLI) until nothing is left.
 *
 * Built for very large installs (100 GB, ~100 million files):
 *   - no full walk of the tree anywhere (the queue consumes itself, the size is
 *     estimated on a sample),
 *   - a time and memory budget per batch,
 *   - the state lives in an option, so a crashed / killed batch resumes,
 *   - a lock so two batches never run at the same time,
 *   - `rename()` of the top-level folders when both folders are on the same
 *     volume (instant), copy + size check + delete otherwise.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Storage_Migration {

	/** Option holding the state of the move. */
	const OPTION = 'opti_behavior_storage_migration';

	/** Cron hook of one batch. */
	const CRON_HOOK = 'opti_behavior_storage_migration_run';

	/** Lock transient (one batch at a time). */
	const LOCK = 'opti_behavior_storage_migration_lock';

	/**
	 * Lock lifetime. Short, and pushed away after every folder (heartbeat), so a
	 * killed batch frees the move fast (OPT-3277).
	 */
	const LOCK_TTL = 120;

	/** Name shown in the Clean-up History. */
	const LOG_TYPE = 'storage-move';

	/** Seconds the first estimate may take before it is finished in the background. */
	const ESTIMATE_SECONDS = 5;

	/** Default time budget of one batch, in seconds (shared background budget). */
	const BATCH_SECONDS = 10;

	/** Folders queued at most (the rest is found again by re-scanning). */
	const QUEUE_MAX = 5000;

	/** Entries read from one folder in one go. */
	const SCAN_CHUNK = 400;

	/** Folders sampled to estimate the total size. */
	const SAMPLE_DIRS = 20;

	/**
	 * Seconds an EXACT walk may take (estimate, and a subtree moved in one
	 * rename). Over that, the sampled figures take over (OPT-3935).
	 */
	const EXACT_SECONDS = 2;

	/** Files an exact walk may count before it gives up (OPT-3935). */
	const EXACT_FILES_MAX = 50000;

	/** Files sampled inside a folder. */
	const SAMPLE_FILES = 50;

	/** Protection files: never counted, deleted last with their folder. */
	const GUARD_FILES = array( 'index.php', '.htaccess', 'web.config' );

	/**
	 * Empty state.
	 *
	 * @return array
	 */
	public static function blank_state() {
		return array(
			'status'      => 'idle', // idle|running|paused|done|cancelled|error.
			'source'      => '',
			'target'      => '',
			'same_volume' => false,
			'queue'       => array(),
			'files_done'  => 0,
			'bytes_done'  => 0,
			'files_est'   => 0,
			'bytes_est'   => 0,
			'est_partial' => 0,     // The first estimate ran out of time: figures are a floor.
			'est_sampled' => 0,     // OPT-3554: the figures come from a sample, not a full walk.
			'counts_approx' => 0,   // OPT-3935: a subtree was too big to count exactly while moving.
			'errors'      => 0,
			'idle_rounds' => 0,
			'last_error'  => '',
			'started_at'  => 0,
			'updated_at'  => 0,
			'finished_at' => 0,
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
	 * @return void
	 */
	private static function save_state( $state ) {
		$state['updated_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The status written by ANOTHER process right now (OPT-3870).
	 *
	 * A round that started while the move was running keeps its own copy of the
	 * state for a few seconds. Saving it at the end used to put 'running' back
	 * over a Pause the owner had just clicked: the button answered, then the bar
	 * started again on its own. The option cache of this request holds our own
	 * value, so it is dropped before reading.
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
	 * True while files still have to be moved.
	 *
	 * @return bool
	 */
	public static function is_running() {
		return 'running' === self::state()['status'];
	}

	/**
	 * True when a move is running or paused (the previous folder is still read).
	 *
	 * @return bool
	 */
	public static function is_active() {
		return in_array( self::state()['status'], array( 'running', 'paused' ), true );
	}

	/**
	 * Register the cron hook. Called on every request (cheap).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron_batch' ) );

		// A killed batch leaves no scheduled event behind: put one back.
		add_action( 'init', array( __CLASS__, 'maybe_reschedule' ), 20 );
	}

	/**
	 * Make sure a running move has its next batch scheduled.
	 *
	 * @return void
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

	/**
	 * Start moving the files of $source into the current data folder.
	 *
	 * @param string $source Previous folder (defaults to the remembered one).
	 * @return array|WP_Error The state, or why it cannot start.
	 */
	public static function start( $source = '' ) {
		$state = self::state();
		if ( 'running' === $state['status'] ) {
			return new WP_Error( 'already_running', __( 'A move is already running.', 'opti-behavior' ) );
		}

		$source = '' === $source ? Opti_Behavior_Storage_Location::legacy_base_dir() : trailingslashit( Opti_Behavior_Storage_Location::normalize( $source ) );
		$target = Opti_Behavior_Storage_Location::base_dir();

		if ( '' === $source || ! is_dir( $source ) ) {
			return new WP_Error( 'no_source', __( 'There is no previous folder to move.', 'opti-behavior' ) );
		}

		if ( '' === $target ) {
			return new WP_Error( 'no_target', __( 'The new folder is not usable.', 'opti-behavior' ) );
		}

		if ( trailingslashit( $source ) === trailingslashit( $target ) ) {
			return new WP_Error( 'same_dir', __( 'The two folders are the same.', 'opti-behavior' ) );
		}

		if ( Opti_Behavior_Storage_Location::is_within( trailingslashit( $source ), trailingslashit( $target ) ) ) {
			return new WP_Error( 'nested', __( 'The new folder is inside the previous one. Choose a folder outside it.', 'opti-behavior' ) );
		}

		if ( ! Opti_Behavior_Storage_Location::ensure_base_dir() ) {
			return new WP_Error( 'target_not_writable', __( 'PHP cannot write in the new folder.', 'opti-behavior' ) );
		}

		$estimate    = self::estimate( $source );
		$same_volume = self::same_volume( $source, $target );

		if ( ! $same_volume ) {
			$free = @disk_free_space( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available on every host.
			if ( is_numeric( $free ) && $free > 0 && $estimate['bytes'] > 0 && $free < ( $estimate['bytes'] * 1.1 ) ) {
				return new WP_Error(
					'no_space',
					sprintf(
						/* translators: 1: estimated size of the data, 2: free space on the target disk. */
						__( 'Not enough free space: about %1$s to move, %2$s free where you are moving them.', 'opti-behavior' ),
						size_format( $estimate['bytes'] ),
						size_format( $free )
					)
				);
			}
		}

		// Keep reading the previous folder until it is empty.
		Opti_Behavior_Storage_Location::set_legacy_dir( $source );

		$state                = self::blank_state();
		$state['status']      = 'running';
		$state['source']      = untrailingslashit( $source );
		$state['target']      = untrailingslashit( $target );
		$state['same_volume'] = $same_volume;
		$state['queue']       = array( '' );
		$state['files_est']   = $estimate['files'];
		$state['bytes_est']   = $estimate['bytes'];
		$state['started_at']  = time();
		$state['est_partial'] = ! empty( $estimate['partial'] ) ? 1 : 0;
		$state['est_sampled'] = ! empty( $estimate['sampled'] ) ? 1 : 0;
		self::save_state( $state );
		Opti_Behavior_Background_Budget::set_jobs_active( true );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		self::log(
			sprintf(
				/* translators: 1: number of files, 2: size, 3: destination folder. */
				__( 'Data folder move started: about %1$s files, %2$s, towards %3$s.', 'opti-behavior' ),
				number_format_i18n( (int) $estimate['files'] ),
				size_format( (int) $estimate['bytes'] ),
				untrailingslashit( $target )
			),
			array( 'status' => 'started' )
		);

		return self::state();
	}

	/**
	 * Stop running batches, keep the position (the previous folder is still read).
	 *
	 * @return array
	 */
	public static function pause() {
		$state = self::state();
		if ( 'running' === $state['status'] ) {
			$state['status'] = 'paused';
			self::save_state( $state );
			wp_clear_scheduled_hook( self::CRON_HOOK );
			self::log(
				sprintf(
					/* translators: %s: files moved so far. */
					__( 'Data folder move paused (%s files moved).', 'opti-behavior' ),
					number_format_i18n( (int) $state['files_done'] )
				),
				array( 'status' => 'paused' )
			);
		}

		return self::state();
	}

	/**
	 * Continue a paused move.
	 *
	 * @return array|WP_Error
	 */
	public static function resume() {
		$state = self::state();
		if ( 'paused' !== $state['status'] ) {
			return new WP_Error( 'not_paused', __( 'No paused move to continue.', 'opti-behavior' ) );
		}

		if ( ! is_dir( $state['source'] ) ) {
			return self::finish( 'done' );
		}

		$state['status'] = 'running';
		self::save_state( $state );
		Opti_Behavior_Background_Budget::set_jobs_active( true );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		self::log( __( 'Data folder move resumed.', 'opti-behavior' ), array( 'status' => 'resumed' ) );

		return self::state();
	}

	/**
	 * Give up the move. Nothing is deleted: what is left in the previous folder
	 * keeps being read.
	 *
	 * @return array
	 */
	public static function cancel() {
		$state = self::state();
		if ( in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			$state['status']      = 'cancelled';
			$state['finished_at'] = time();
			$state['queue']       = array();
			self::save_state( $state );
			Opti_Behavior_Background_Budget::refresh_jobs_flag();
			self::log( __( 'Data folder move cancelled.', 'opti-behavior' ), array( 'status' => 'cancelled' ) );
		}

		return self::state();
	}

	/**
	 * Forget a finished / cancelled move (hides the progress card).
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
	 * Progress, ready for the screen.
	 *
	 * @return array
	 */
	public static function progress() {
		$state = self::state();

		// OPT-3795: a sampled / partial estimate can be smaller than what is
		// already moved. Left as is, the pill froze on "99% done" while the
		// files and megabytes kept growing in front of the user. The estimate
		// then follows what is really done, so the percent keeps moving.
		$about     = ! empty( $state['est_partial'] ) || ! empty( $state['est_sampled'] ) || ! empty( $state['counts_approx'] );
		$bytes_est = (int) $state['bytes_est'];
		$files_est = (int) $state['files_est'];
		if ( $about ) {
			if ( $bytes_est > 0 && $state['bytes_done'] > $bytes_est ) {
				$bytes_est = (int) ceil( $state['bytes_done'] * 1.15 );
			}
			if ( $files_est > 0 && $state['files_done'] > $files_est ) {
				$files_est = (int) ceil( $state['files_done'] * 1.15 );
			}
		}

		$percent = 0;
		if ( $bytes_est > 0 ) {
			$percent = min( 99, (int) floor( ( $state['bytes_done'] / $bytes_est ) * 100 ) );
		} elseif ( $files_est > 0 ) {
			$percent = min( 99, (int) floor( ( $state['files_done'] / $files_est ) * 100 ) );
		}
		if ( in_array( $state['status'], array( 'done', 'cancelled' ), true ) ) {
			$percent = 'done' === $state['status'] ? 100 : $percent;
		}

		$eta  = 0;
		$rate = 0.0;
		if ( 'running' === $state['status'] && $state['bytes_done'] > 0 && $bytes_est > $state['bytes_done'] ) {
			$elapsed = max( 1, time() - (int) $state['started_at'] );
			$rate    = $state['bytes_done'] / $elapsed;

			// OPT-3578: the speed of the last round shows what the mode running
			// now really does (the average since the start lags behind a change).
			if ( ! empty( $state['round_bytes'] ) && ! empty( $state['round_seconds'] )
				&& ! empty( $state['round_at'] ) && ( time() - (int) $state['round_at'] ) < 600 ) {
				$rate = (int) $state['round_bytes'] / max( 0.001, (float) $state['round_seconds'] );
			}

			if ( $rate > 0 ) {
				$eta = (int) round( ( $bytes_est - $state['bytes_done'] ) / $rate );
			}
		}

		$state['percent']       = $percent;
		$state['eta_seconds']   = $eta;
		// OPT-3578: speed of the copy, mode it runs at, and the automatic drop.
		$state['bytes_per_sec'] = (int) round( $rate );
		$state['mode']          = Opti_Behavior_Background_Budget::mode();
		$state['auto_gentle']   = Opti_Behavior_Background_Budget::last_downgrade();
		$state['files_done_h']  = number_format_i18n( $state['files_done'] );
		$state['bytes_done_h']  = size_format( $state['bytes_done'] );
		$state['bytes_est_h']   = size_format( $state['bytes_est'] );
		$state['est_partial']   = ! empty( $state['est_partial'] );
		// OPT-3554: a sampled estimate is an order of magnitude, not a figure —
		// the screen says so instead of presenting it as exact.
		$state['est_sampled']   = ! empty( $state['est_sampled'] );
		// OPT-3935: a subtree counted on a sample while it was moved makes the
		// figures approximate too.
		$state['counts_approx'] = ! empty( $state['counts_approx'] );
		$state['est_about']     = $state['est_partial'] || $state['est_sampled'] || $state['counts_approx'];
		$state['stalled']       = self::looks_stalled();

		return $state;
	}

	/* --------------------------------------------------------------------- */
	/* The worker                                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * One batch, from WP-Cron. Reschedules itself while there is work left.
	 *
	 * @return void
	 */
	public static function run_cron_batch() {
		$result = self::run_batch();

		if ( self::is_running() ) {
			wp_schedule_single_event( time() + ( isset( $result['idle'] ) && $result['idle'] ? 60 : 10 ), self::CRON_HOOK );
		}
	}

	/**
	 * Move files for at most $seconds seconds.
	 *
	 * @param int $seconds Time budget.
	 * @return array {moved, bytes, done, idle, locked}
	 */
	public static function run_batch( $seconds = self::BATCH_SECONDS ) {
		$out = array(
			'moved'  => 0,
			'bytes'  => 0,
			'done'   => false,
			'idle'   => false,
			'locked' => false,
		);

		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			$out['idle'] = true;
			return $out;
		}

		$crashed = self::crash_detected( $state );

		if ( ! self::claim_lock() ) {
			$out['locked'] = true;
			return $out;
		}

		if ( $crashed ) {
			self::log(
				sprintf(
					/* translators: %s: number of files already moved. */
					__( 'Interrupted move picked up again (%s files already moved).', 'opti-behavior' ),
					number_format_i18n( (int) $state['files_done'] )
				),
				array( 'status' => 'resumed' )
			);
		}

		// OPT-3578: once per round, fast mode checks it is not hurting the site.
		Opti_Behavior_Background_Budget::guard_fast_mode( self::LOG_TYPE );

		$source        = trailingslashit( $state['source'] );
		$target        = trailingslashit( $state['target'] );
		$round_started = microtime( true );
		$deadline      = microtime( true ) + Opti_Behavior_Background_Budget::seconds( max( 2, (int) $seconds ) );

		// Bytes one round may copy: twenty seconds of copy() in a row saturate
		// the disk of a shared host, and the visitors wait behind it. The fast
		// mode of OPT-3578 raises that cap (the user accepted slower pages).
		$bytes_cap = (int) apply_filters( 'opti_behavior_storage_migration_bytes_per_batch', 200 * MB_IN_BYTES );
		$bytes_cap = Opti_Behavior_Background_Budget::bytes_per_round( max( 64 * KB_IN_BYTES, $bytes_cap ) );

		$state['mode'] = Opti_Behavior_Background_Budget::mode();

		if ( ! is_dir( $source ) ) {
			self::release_lock();
			self::finish( 'done' );
			$out['done'] = true;
			return $out;
		}

		// A batch killed between two saves can leave the queue empty while the
		// folder still holds files: start again from the root.
		if ( empty( $state['queue'] ) && self::has_payload( $source ) ) {
			$state['queue'] = array( '' );
		}

		// Fast path: both folders on the same volume → move whole top-level
		// folders with rename(), which costs nothing whatever their size.
		if ( ! empty( $state['same_volume'] ) ) {
			$state = self::rename_top_level( $state, $deadline, $out );

			// OPT-3870: a Pause clicked during those renames stops the round.
			if ( 'running' !== $state['status'] ) {
				self::release_lock();

				return $out;
			}
		}

		while ( ! Opti_Behavior_Background_Budget::should_stop( $deadline ) ) {
			$relative = self::next_dir( $state );
			if ( null === $relative ) {
				break;
			}

			$result = self::drain_dir( $state, $relative, $deadline );
			$state  = $result['state'];
			$out['moved'] += $result['moved'];
			$out['bytes'] += $result['bytes'];

			// Checkpoint after every folder drained: a batch killed here comes
			// back to this exact queue, not to the start of the round. The lock
			// is refreshed FIRST: a round frozen longer than LOCK_TTL has lost it
			// to another round, and must not write over that round's state.
			if ( ! Opti_Behavior_Background_Budget::touch_lock( self::LOCK, self::LOCK_TTL ) ) {
				$out['locked'] = true;

				return $out;
			}

			$state = self::save_progress( $state );

			// OPT-3870: Pause / Cancel clicked while this round was copying wins
			// at once — the round stops here instead of finishing its budget and
			// starting the move again behind the owner's back.
			if ( 'running' !== $state['status'] ) {
				self::release_lock();

				return $out;
			}

			if ( $out['bytes'] >= $bytes_cap ) {
				break;
			}

			// Breathe: the disk belongs to the visitors too.
			Opti_Behavior_Background_Budget::pause();
		}

		$state['files_done'] = (int) $state['files_done'];

		// OPT-3578: speed of THIS round, for the screen and for the remaining
		// time (the average since the start would hide a mode just changed).
		if ( (int) $out['bytes'] > 0 ) {
			$state['round_bytes']   = (int) $out['bytes'];
			$state['round_seconds'] = round( max( 0.001, microtime( true ) - $round_started ), 2 );
			$state['round_at']      = time();

			// Kept across moves: the screen needs a speed to estimate the
			// duration of the NEXT move before it starts (OPT-3578 point 1).
			Opti_Behavior_Background_Budget::record_speed( 'bytes', (int) $out['bytes'], (float) $state['round_seconds'] );
		}

		// A batch that moves nothing while files are left means something blocks
		// us (permissions, a folder that cannot be removed): stop after a while
		// instead of spinning, and say so on the screen.
		if ( 0 === $out['moved'] ) {
			$state['idle_rounds'] = isset( $state['idle_rounds'] ) ? (int) $state['idle_rounds'] + 1 : 1;
		} else {
			$state['idle_rounds'] = 0;
		}

		$state = self::save_progress( $state );
		self::release_lock();

		// A Pause (or a Cancel) that landed during this round is already saved:
		// nothing else is decided here.
		if ( 'running' !== $state['status'] ) {
			return $out;
		}

		if ( (int) $state['idle_rounds'] >= 10 && self::has_payload( $source ) ) {
			self::finish( 'error' );
			return $out;
		}

		// Nothing left: the previous folder is empty (guards aside).
		if ( empty( $state['queue'] ) && ! self::has_payload( $source ) ) {
			self::cleanup_source( $source );
			self::finish( 'done' );
			$out['done'] = true;
		} elseif ( 0 === $out['moved'] ) {
			$out['idle'] = true;
		}

		return $out;
	}

	/**
	 * Try `rename()` on each entry of the root of the previous folder.
	 *
	 * @param array $state    State.
	 * @param float $deadline Stop after this timestamp.
	 * @param array $out      Counters, by reference.
	 * @return array State.
	 */
	private static function rename_top_level( $state, $deadline, &$out ) {
		$source = trailingslashit( $state['source'] );
		$target = trailingslashit( $state['target'] );

		$handle = @opendir( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir -- Plugin data folder, no WP_Filesystem at cron time.
		if ( ! $handle ) {
			return $state;
		}

		$seen = 0;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry || in_array( $entry, self::GUARD_FILES, true ) ) {
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}

			$from = $source . $entry;
			$to   = $target . $entry;

			// Only when the destination is free: otherwise the two trees have to
			// be merged file by file (handled by the normal path).
			if ( file_exists( $to ) ) {
				continue;
			}

			$is_dir = is_dir( $from );
			$size   = $is_dir ? 0 : (int) @filesize( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rename, WordPress.WP.AlternativeFunctions.rename_rename -- Same-volume move of one data file: rename() is atomic, WP_Filesystem is not available in a background batch.
				++$seen;
				if ( $is_dir ) {
					// OPT-3935: one rename moves a whole subtree. Counting it as
					// a single file left `files_done` at 77 for 910 moved files
					// and `bytes_done` at a tenth of the real size (QA
					// OPT-3934): the progress bar and the final figures lied.
					// The subtree is already at its destination, so counting it
					// there is a bounded walk; a tree too big for the budget
					// falls back to the sampled figures and says so.
					$counted = self::count_tree_exact( $to, min( $deadline, microtime( true ) + (float) self::EXACT_SECONDS ), self::EXACT_FILES_MAX );
					if ( empty( $counted['complete'] ) ) {
						$sampled          = self::count_dir_sampled( $to );
						$counted['files'] = max( (int) $counted['files'], (int) $sampled['files'] );
						$counted['bytes'] = max( (int) $counted['bytes'], (int) $sampled['bytes'] );

						$state['counts_approx'] = 1;
					}

					$state['files_done'] += max( 1, (int) $counted['files'] );
					$state['bytes_done'] += (int) $counted['bytes'];
					$out['bytes']        += (int) $counted['bytes'];
				} else {
					$state['files_done'] += 1;
					$state['bytes_done'] += $size;
					$out['bytes']        += $size;
				}
				++$out['moved'];
			}
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		if ( $seen > 0 ) {
			$state = self::save_progress( $state );
		}

		return $state;
	}

	/**
	 * The folder to work on: the first one of the queue that still exists.
	 *
	 * @param array $state State, by reference.
	 * @return string|null Relative folder, null when the queue is empty.
	 */
	private static function next_dir( &$state ) {
		while ( ! empty( $state['queue'] ) ) {
			$relative = array_shift( $state['queue'] );
			$absolute = trailingslashit( $state['source'] ) . ltrim( (string) $relative, '/' );
			if ( is_dir( $absolute ) ) {
				// Put it back in front: drain_dir() removes it when it is empty.
				array_unshift( $state['queue'], $relative );
				return (string) $relative;
			}
		}

		return null;
	}

	/**
	 * Move what is in one folder (files first, sub-folders queued).
	 *
	 * The queue consumes itself: a moved file is gone from the source, so a
	 * batch killed in the middle simply finds the rest next time.
	 *
	 * @param array  $state    State.
	 * @param string $relative Folder, relative to the source.
	 * @param float  $deadline Stop after this timestamp.
	 * @return array {state, moved, bytes}
	 */
	private static function drain_dir( $state, $relative, $deadline ) {
		$moved    = 0;
		$bytes    = 0;
		$rel      = '' === $relative ? '' : trailingslashit( ltrim( $relative, '/' ) );
		$from_dir = trailingslashit( $state['source'] ) . $rel;
		$to_dir   = trailingslashit( $state['target'] ) . $rel;

		if ( ! is_dir( $to_dir ) ) {
			wp_mkdir_p( $to_dir );
		}

		$handle = @opendir( $from_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
		if ( ! $handle ) {
			// Unreadable: drop it from the queue, keep the move going.
			array_shift( $state['queue'] );
			++$state['errors'];
			$state['last_error'] = 'opendir failed: ' . $rel;
			return array(
				'state' => $state,
				'moved' => 0,
				'bytes' => 0,
			);
		}

		$seen       = 0;
		$subdirs    = array();
		$empty      = true;
		$guards     = 0;
		$hit_budget = false;

		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $from_dir . $entry;

			if ( is_dir( $path ) ) {
				$empty     = false;
				$subdirs[] = $rel . $entry;
				continue;
			}

			if ( '' === $rel && in_array( $entry, self::GUARD_FILES, true ) ) {
				++$guards;
				continue;
			}

			$empty = false;

			$result = self::move_file( $path, $to_dir . $entry );
			if ( true === $result['ok'] ) {
				++$moved;
				$bytes += $result['bytes'];
				++$state['files_done'];
				$state['bytes_done'] += $result['bytes'];
			} else {
				++$state['errors'];
				$state['last_error'] = $result['error'];
			}

			++$seen;
			if ( $seen >= Opti_Behavior_Background_Budget::chunk( self::SCAN_CHUNK ) || microtime( true ) >= $deadline || self::memory_tight() ) {
				$hit_budget = true;
				break;
			}
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		// Queue the sub-folders (bounded: the rest is found again later).
		if ( ! empty( $subdirs ) && count( $state['queue'] ) < self::QUEUE_MAX ) {
			$room           = self::QUEUE_MAX - count( $state['queue'] );
			$state['queue'] = array_merge( $state['queue'], array_slice( $subdirs, 0, $room ) );
		}

		// The whole folder was read (no budget cut): its files are done.
		if ( ! $hit_budget ) {
			$state['queue'] = array_values( array_diff( $state['queue'], array( $relative ) ) );

			if ( $empty ) {
				// Nothing left in it (the guard files of the root do not count).
				if ( '' !== $rel ) {
					@rmdir( untrailingslashit( $from_dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			} elseif ( count( $state['queue'] ) < self::QUEUE_MAX ) {
				// Sub-folders (or files just moved) are left: look again once the
				// rest of the queue is done, to remove the empty folder.
				$state['queue'][] = $relative;
			}
		}

		return array(
			'state' => $state,
			'moved' => $moved,
			'bytes' => $bytes,
		);
	}

	/**
	 * Copy one file, check its size, then delete the source. `rename()` first
	 * (same volume = instant, no temporary double size).
	 *
	 * @param string $from Source file.
	 * @param string $to   Destination file.
	 * @return array {ok, bytes, error}
	 */
	private static function move_file( $from, $to ) {
		$size = (int) @filesize( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( file_exists( $to ) ) {
			// The new folder already has this file (it was written there while
			// the move was running): the source copy is the old one.
			$target_size = (int) @filesize( $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $target_size >= $size ) {
				wp_delete_file( $from );
				return array(
					'ok'    => true,
					'bytes' => $size,
					'error' => '',
				);
			}
			wp_delete_file( $to );
		}

		if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rename, WordPress.WP.AlternativeFunctions.rename_rename -- Same-volume move of one data file: rename() is atomic, WP_Filesystem is not available in a background batch.
			return array(
				'ok'    => true,
				'bytes' => $size,
				'error' => '',
			);
		}

		if ( ! @copy( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_copy
			return array(
				'ok'    => false,
				'bytes' => 0,
				'error' => 'copy failed: ' . $from,
			);
		}

		clearstatcache( true, $to );
		if ( (int) @filesize( $to ) !== $size ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			// Bad copy: keep the source, drop the half-written file.
			wp_delete_file( $to );
			return array(
				'ok'    => false,
				'bytes' => 0,
				'error' => 'size mismatch: ' . $from,
			);
		}

		wp_delete_file( $from );

		return array(
			'ok'    => true,
			'bytes' => $size,
			'error' => '',
		);
	}

	/**
	 * Close the move.
	 *
	 * @param string $status done|error|cancelled.
	 * @return array
	 */
	private static function finish( $status ) {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		$state                = self::state();
		$state['status']      = $status;
		$state['queue']       = array();
		$state['finished_at'] = time();
		self::save_state( $state );

		if ( 'done' === $status ) {
			// No more reading of the previous folder.
			Opti_Behavior_Storage_Location::clear_legacy_dir();
		}

		Opti_Behavior_Background_Budget::refresh_jobs_flag();

		// OPT-3712: the File Storage card kept the measure taken BEFORE the
		// move (415 B / 3 files while 90 files had moved), because the scan
		// result is cached 12 h. The folder has changed: forget it, the next
		// look at the screen measures the new folder.
		if ( class_exists( 'Opti_Behavior_Stats_File_Scan' ) ) {
			Opti_Behavior_Stats_File_Scan::clear();
		}

		if ( 'error' === $status ) {
			self::log(
				sprintf(
					/* translators: %s: last error. */
					__( 'Data folder move stopped: %s', 'opti-behavior' ),
					(string) $state['last_error']
				),
				array(
					'status'   => 'failed',
					'warnings' => array( (string) $state['last_error'] ),
				)
			);
		} else {
			self::log(
				sprintf(
					/* translators: 1: files moved, 2: size moved, 3: minutes. */
					__( 'Data folder move finished: %1$s files, %2$s, in %3$s min.', 'opti-behavior' ),
					number_format_i18n( (int) $state['files_done'] ),
					size_format( (int) $state['bytes_done'] ),
					number_format_i18n( max( 1, (int) round( ( time() - (int) $state['started_at'] ) / 60 ) ) )
				),
				array( 'status' => 'done' === $status ? 'completed' : sanitize_key( $status ) )
			);
		}

		return self::state();
	}

	/**
	 * Delete the guard files and the folder itself once it is empty.
	 *
	 * @param string $source Previous folder.
	 * @return void
	 */
	private static function cleanup_source( $source ) {
		$source = trailingslashit( $source );
		if ( ! is_dir( $source ) ) {
			return;
		}

		foreach ( self::GUARD_FILES as $name ) {
			if ( is_file( $source . $name ) ) {
				wp_delete_file( $source . $name );
			}
		}

		@rmdir( untrailingslashit( $source ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * True when the folder still holds something to move (guards aside).
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	private static function has_payload( $dir ) {
		$dir    = trailingslashit( $dir );
		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
		if ( ! $handle ) {
			return false;
		}

		$found = false;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry || in_array( $entry, self::GUARD_FILES, true ) ) {
				continue;
			}
			$found = true;
			break;
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		return $found;
	}

	/* --------------------------------------------------------------------- */
	/* Estimate / helpers                                                    */
	/* --------------------------------------------------------------------- */

	/**
	 * Size of a data folder, estimated on a sample: a 100-million-file tree is
	 * never walked in a request.
	 *
	 * Bounded in time as well (ESTIMATE_SECONDS, OPT-3277): on a 20 GB folder
	 * with half a million files, even a sampled walk can pass
	 * `max_execution_time` of the admin request that starts the move. What it
	 * has seen when the time is up is kept, and `partial` says the figure is a
	 * floor ("about").
	 *
	 * @param string $dir Folder.
	 * @return array {files, bytes, sampled, partial}
	 */
	public static function estimate( $dir ) {
		$dir     = trailingslashit( $dir );
		$stop_at = microtime( true ) + (float) self::ESTIMATE_SECONDS;
		$out     = array(
			'files'   => 0,
			'bytes'   => 0,
			'sampled' => false,
			'partial' => false,
		);

		if ( ! is_dir( $dir ) ) {
			return $out;
		}

		// OPT-3935: try an EXACT walk first. A normal install holds a few
		// thousand files and is counted in milliseconds, while the sample below
		// (20 shuffled top folders) gave a different total at every move of the
		// SAME folder: 581, then 847, then 1 124 files for the real 910 of the
		// QA data folder (QA OPT-3934). Only a tree too big for the budget
		// falls back to the sample.
		$exact = self::count_tree_exact( $dir, min( $stop_at, microtime( true ) + (float) self::EXACT_SECONDS ), self::EXACT_FILES_MAX );
		if ( ! empty( $exact['complete'] ) ) {
			$out['files'] = (int) $exact['files'];
			$out['bytes'] = (int) $exact['bytes'];

			return $out;
		}

		$top_dirs  = array();
		$top_files = 0;
		$top_bytes = 0;

		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
		if ( ! $handle ) {
			return $out;
		}
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry || in_array( $entry, self::GUARD_FILES, true ) ) {
				continue;
			}
			if ( is_dir( $dir . $entry ) ) {
				$top_dirs[] = $entry;
			} else {
				++$top_files;
				$top_bytes += (int) @filesize( $dir . $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			if ( microtime( true ) >= $stop_at ) {
				$out['partial'] = true;
				break;
			}
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		$out['files'] = $top_files;
		$out['bytes'] = $top_bytes;

		if ( empty( $top_dirs ) ) {
			return $out;
		}

		$sample = $top_dirs;
		if ( count( $sample ) > self::SAMPLE_DIRS ) {
			shuffle( $sample );
			$sample          = array_slice( $sample, 0, self::SAMPLE_DIRS );
			$out['sampled']  = true;
		}

		$sample_files = 0;
		$sample_bytes = 0;
		$sampled_dirs = 0;
		foreach ( $sample as $sub ) {
			$counted       = self::count_dir_sampled( $dir . $sub );
			$sample_files += $counted['files'];
			$sample_bytes += $counted['bytes'];
			++$sampled_dirs;

			if ( microtime( true ) >= $stop_at ) {
				$out['partial'] = true;
				break;
			}
		}

		$sample = array_slice( $sample, 0, max( 1, $sampled_dirs ) );

		$factor        = count( $top_dirs ) / max( 1, count( $sample ) );
		$out['files'] += (int) round( $sample_files * $factor );
		$out['bytes'] += (int) round( $sample_bytes * $factor );

		return $out;
	}

	/**
	 * Count one folder (recursive, but each level capped) for the estimate.
	 *
	 * @param string $dir   Folder.
	 * @param int    $depth Current depth.
	 * @return array {files, bytes}
	 */
	private static function count_dir_sampled( $dir, $depth = 0 ) {
		$out = array(
			'files' => 0,
			'bytes' => 0,
		);

		if ( $depth > 3 ) {
			return $out;
		}

		$dir    = trailingslashit( $dir );
		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
		if ( ! $handle ) {
			return $out;
		}

		$files    = 0;
		$bytes    = 0;
		$seen     = 0;
		$subdirs  = array();
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			if ( is_dir( $dir . $entry ) ) {
				$subdirs[] = $entry;
				continue;
			}
			++$files;
			$bytes += (int) @filesize( $dir . $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			++$seen;
			if ( $seen >= self::SAMPLE_FILES ) {
				break;
			}
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		// Partial read: scale this folder on the files seen.
		if ( $seen >= self::SAMPLE_FILES ) {
			$total = self::quick_count( $dir );
			if ( $total > $files ) {
				$bytes = (int) round( ( $bytes / max( 1, $files ) ) * $total );
				$files = $total;
			}
		}

		$out['files'] = $files;
		$out['bytes'] = $bytes;

		$sub_sample = $subdirs;
		if ( count( $sub_sample ) > self::SAMPLE_DIRS ) {
			shuffle( $sub_sample );
			$sub_sample = array_slice( $sub_sample, 0, self::SAMPLE_DIRS );
		}

		// OPT-3554: the scale factor applies to the SAMPLED SUBFOLDERS only.
		// It used to multiply `$out` as a whole — the files of this folder and
		// the subfolders already counted were scaled a second time, which is
		// what made the 20 GB / 82 303-file folder of the load test come out at
		// 48 GB / 183 974 files (x2,2).
		$sub_files = 0;
		$sub_bytes = 0;
		foreach ( $sub_sample as $sub ) {
			$counted    = self::count_dir_sampled( $dir . $sub, $depth + 1 );
			$sub_files += $counted['files'];
			$sub_bytes += $counted['bytes'];
		}
		if ( $sub_sample ) {
			$factor     = count( $subdirs ) / count( $sub_sample );
			$sub_files  = (int) round( $sub_files * $factor );
			$sub_bytes  = (int) round( $sub_bytes * $factor );
		}
		$out['files'] += $sub_files;
		$out['bytes'] += $sub_bytes;

		return $out;
	}

	/**
	 * Exact files + bytes of a whole tree, bounded in time and in entries
	 * (OPT-3935).
	 *
	 * Used for the first estimate and for a subtree moved by a single
	 * `rename()`. `complete` is false when the deadline or the entry cap stops
	 * the walk: the caller then falls back to the sampled figures, which is an
	 * order of magnitude instead of a count.
	 *
	 * @param string $dir     Folder.
	 * @param float  $stop_at Stop after this timestamp.
	 * @param int    $limit   Files counted at most.
	 * @return array {files, bytes, complete}
	 */
	private static function count_tree_exact( $dir, $stop_at, $limit ) {
		$out = array(
			'files'    => 0,
			'bytes'    => 0,
			'complete' => true,
		);

		$root = trailingslashit( $dir );
		if ( ! is_dir( $root ) ) {
			return $out;
		}

		$stack = array( $root );
		while ( ! empty( $stack ) ) {
			$current = array_pop( $stack );

			$handle = @opendir( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
			if ( ! $handle ) {
				continue;
			}

			while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				// The protection files of the root are never moved, never counted.
				if ( $current === $root && in_array( $entry, self::GUARD_FILES, true ) ) {
					continue;
				}

				$path = $current . $entry;
				if ( is_dir( $path ) ) {
					$stack[] = trailingslashit( $path );
					continue;
				}

				++$out['files'];
				$out['bytes'] += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				if ( $out['files'] >= (int) $limit || microtime( true ) >= $stop_at ) {
					$out['complete'] = false;
					closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir
					return $out;
				}
			}
			closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

			if ( microtime( true ) >= $stop_at ) {
				$out['complete'] = empty( $stack );
				return $out;
			}
		}

		return $out;
	}

	/**
	 * Number of entries of a folder, without stat()ing each one.
	 *
	 * @param string $dir Folder.
	 * @return int
	 */
	private static function quick_count( $dir ) {
		$handle = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_opendir
		if ( ! $handle ) {
			return 0;
		}

		// OPT-3554: entries are not all files. The old count returned every
		// entry, so a folder holding subfolders had its file count (and, through
		// the average file size, its byte count) inflated. The first 2 000
		// entries are checked, and their file ratio applies to the rest — one
		// stat per entry on the whole tree would cost more than the move itself.
		$count      = 0;
		$checked    = 0;
		$files_seen = 0;
		while ( false !== ( $entry = readdir( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.Found, WordPress.WP.AlternativeFunctions.file_system_operations_readdir
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			++$count;
			if ( $checked < 2000 ) {
				++$checked;
				if ( ! is_dir( trailingslashit( $dir ) . $entry ) ) {
					++$files_seen;
				}
			}
			if ( $count > 200000 ) {
				break;
			}
		}
		closedir( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_closedir

		if ( $checked > 0 && $files_seen < $checked ) {
			$count = (int) round( $count * ( $files_seen / $checked ) );
		}

		return $count;
	}

	/**
	 * True when both folders are on the same volume (then `rename()` is instant).
	 *
	 * @param string $a First folder.
	 * @param string $b Second folder.
	 * @return bool
	 */
	public static function same_volume( $a, $b ) {
		$a = untrailingslashit( Opti_Behavior_Storage_Location::normalize( $a ) );
		$b = untrailingslashit( Opti_Behavior_Storage_Location::normalize( $b ) );

		// Windows: the drive letter decides.
		if ( preg_match( '#^([a-zA-Z]):/#', $a . '/', $ma ) && preg_match( '#^([a-zA-Z]):/#', $b . '/', $mb ) ) {
			return strtolower( $ma[1] ) === strtolower( $mb[1] );
		}

		$stat_a = @stat( $a ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$stat_b = @stat( is_dir( $b ) ? $b : dirname( $b ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_array( $stat_a ) || ! is_array( $stat_b ) ) {
			return false;
		}

		return isset( $stat_a['dev'], $stat_b['dev'] ) && $stat_a['dev'] === $stat_b['dev'];
	}

	/**
	 * True when PHP is close to its memory limit (stop the batch).
	 *
	 * @return bool
	 */
	private static function memory_tight() {
		return Opti_Behavior_Background_Budget::memory_tight();
	}

	/**
	 * Take the lock, atomically (get-then-set let two cron runs of the same
	 * second both pass). Expires on its own if a batch dies; the owner pushes it
	 * away after every folder.
	 *
	 * @return bool
	 */
	private static function claim_lock() {
		// One heavy background job at a time. The table migration keeps its lock
		// in an option (through Background_Budget), not in a transient any more:
		// the old get_transient() check never found anything.
		if ( class_exists( 'Opti_Behavior_DB_Table_Migration' )
			&& Opti_Behavior_Background_Budget::lock_held( Opti_Behavior_DB_Table_Migration::LOCK ) ) {
			return false;
		}

		return Opti_Behavior_Background_Budget::claim_lock( self::LOCK, self::LOCK_TTL );
	}

	/**
	 * Release the lock.
	 *
	 * @return void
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
	 * True when a running move has not moved anything for a quarter of an hour:
	 * on a site with `DISABLE_WP_CRON` and no system cron, the batches simply
	 * never run.
	 *
	 * @return bool
	 */
	public static function looks_stalled() {
		$state = self::state();

		if ( 'running' !== $state['status'] || empty( $state['updated_at'] ) ) {
			return false;
		}

		return ( time() - (int) $state['updated_at'] ) > 900;
	}

	/**
	 * One readable line in the Clean-up History.
	 *
	 * @param string $note    Sentence for the user.
	 * @param array  $details {status, warnings[]}.
	 * @return void
	 */
	private static function log( $note, $details = array() ) {
		if ( ! class_exists( 'Opti_Behavior_Background_Budget' ) ) {
			return;
		}

		Opti_Behavior_Background_Budget::log( self::LOG_TYPE, $note, $details );
	}
}
