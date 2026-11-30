<?php
/**
 * WP-CLI commands for the data folder: `wp opti-behavior storage …`.
 *
 * On a large site (hundreds of GB, millions of files) WP-Cron is a slow way to
 * move the files: this runs the same batches in a terminal, without any time
 * limit, and prints the progress.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Storage_CLI {

	/**
	 * Register the command.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		WP_CLI::add_command( 'opti-behavior storage', array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * `wp opti-behavior storage <status|migrate|pause|resume|cancel|where>`
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<seconds>]
	 * : Seconds of work per batch (migrate). Default 20.
	 *
	 * [--max-minutes=<minutes>]
	 * : Stop after that many minutes (migrate). Default: until it is finished.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function dispatch( $args, $assoc_args ) {
		$sub = isset( $args[0] ) ? (string) $args[0] : 'status';

		switch ( $sub ) {
			case 'where':
				WP_CLI::line( 'Data folder: ' . Opti_Behavior_Storage_Location::base_dir() );
				$legacy = Opti_Behavior_Storage_Location::legacy_base_dir();
				if ( '' !== $legacy ) {
					WP_CLI::line( 'Still read:  ' . $legacy );
				}
				if ( Opti_Behavior_Storage_Location::is_locked_by_constant() ) {
					WP_CLI::line( 'Set by OPTI_BEHAVIOR_DATA_DIR in wp-config.php.' );
				}
				return;

			case 'status':
				self::print_status();
				return;

			case 'pause':
				Opti_Behavior_Storage_Migration::pause();
				WP_CLI::success( 'Move paused.' );
				return;

			case 'resume':
				// OPT-3924: never resume a move AWAY from the default folder
				// while the active Pro cannot read another one.
				if ( Opti_Behavior_Storage_Location::writes_outside_default_dir()
					&& ! Opti_Behavior_Storage_Location::pro_can_follow_location() ) {
					WP_CLI::error( Opti_Behavior_Storage_Location::pro_block_message() );
				}
				$resumed = Opti_Behavior_Storage_Migration::resume();
				if ( is_wp_error( $resumed ) ) {
					WP_CLI::error( $resumed->get_error_message() );
				}
				WP_CLI::success( 'Move resumed.' );
				return;

			case 'cancel':
				Opti_Behavior_Storage_Migration::cancel();
				WP_CLI::success( 'Move cancelled. The files left in the previous folder are still read.' );
				return;

			case 'migrate':
				self::migrate( $assoc_args );
				return;

			default:
				WP_CLI::error( 'Unknown sub-command. Use: status, migrate, pause, resume, cancel, where.' );
		}
	}

	/**
	 * Run batches until the move is over.
	 *
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	private static function migrate( $assoc_args ) {
		$batch = isset( $assoc_args['batch'] ) ? max( 2, (int) $assoc_args['batch'] ) : Opti_Behavior_Storage_Migration::BATCH_SECONDS;
		$limit = isset( $assoc_args['max-minutes'] ) ? max( 1, (int) $assoc_args['max-minutes'] ) : 0;
		$until = $limit > 0 ? time() + ( $limit * 60 ) : 0;

		// OPT-3922: same refusal as the Settings screen. A Pro without the
		// path resolver reads the default folder only, so moving the files
		// away would hide every recording. Moving them BACK stays allowed.
		if ( Opti_Behavior_Storage_Location::writes_outside_default_dir()
			&& ! Opti_Behavior_Storage_Location::pro_can_follow_location() ) {
			WP_CLI::error( Opti_Behavior_Storage_Location::pro_block_message() );
		}

		$state = Opti_Behavior_Storage_Migration::state();

		if ( ! in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			$started = Opti_Behavior_Storage_Migration::start();
			if ( is_wp_error( $started ) ) {
				WP_CLI::error( $started->get_error_message() );
			}
			$state = $started;
			WP_CLI::line( 'Moving ' . $state['source'] . ' → ' . $state['target'] );
			WP_CLI::line( 'Estimated: ' . number_format_i18n( $state['files_est'] ) . ' files, ' . size_format( $state['bytes_est'] ) );
		}

		if ( 'paused' === Opti_Behavior_Storage_Migration::state()['status'] ) {
			Opti_Behavior_Storage_Migration::resume();
		}

		// The cron batches would fight for the lock.
		wp_clear_scheduled_hook( Opti_Behavior_Storage_Migration::CRON_HOOK );

		$idle_rounds = 0;
		while ( Opti_Behavior_Storage_Migration::is_running() ) {
			$result = Opti_Behavior_Storage_Migration::run_batch( $batch );

			if ( ! empty( $result['locked'] ) ) {
				WP_CLI::warning( 'Another batch holds the lock. Waiting.' );
				sleep( 5 );
				continue;
			}

			$progress = Opti_Behavior_Storage_Migration::progress();
			WP_CLI::line(
				sprintf(
					'%d%% · %s files · %s of ~%s · errors: %d',
					(int) $progress['percent'],
					number_format_i18n( $progress['files_done'] ),
					size_format( $progress['bytes_done'] ),
					size_format( $progress['bytes_est'] ),
					(int) $progress['errors']
				)
			);

			if ( ! empty( $result['done'] ) ) {
				break;
			}

			// Nothing moved twice in a row and the folder is gone: we are done.
			$idle_rounds = empty( $result['moved'] ) ? $idle_rounds + 1 : 0;
			if ( $idle_rounds >= 3 ) {
				WP_CLI::warning( 'Nothing left to move, but the move did not close itself. Check the folder permissions.' );
				break;
			}

			if ( $until > 0 && time() >= $until ) {
				WP_CLI::warning( 'Time limit reached. Run the command again to continue.' );
				break;
			}
		}

		self::print_status();
	}

	/**
	 * Print the state of the move.
	 *
	 * @return void
	 */
	private static function print_status() {
		$progress = Opti_Behavior_Storage_Migration::progress();

		WP_CLI::line( 'Status:   ' . $progress['status'] );
		if ( 'idle' === $progress['status'] ) {
			WP_CLI::line( 'Data folder: ' . Opti_Behavior_Storage_Location::base_dir() );
			return;
		}

		WP_CLI::line( 'From:     ' . $progress['source'] );
		WP_CLI::line( 'To:       ' . $progress['target'] );
		WP_CLI::line( 'Progress: ' . (int) $progress['percent'] . '% (' . number_format_i18n( $progress['files_done'] ) . ' files, ' . size_format( $progress['bytes_done'] ) . ' of ~' . size_format( $progress['bytes_est'] ) . ')' );
		WP_CLI::line( 'Errors:   ' . (int) $progress['errors'] . ( '' !== $progress['last_error'] ? ' (last: ' . $progress['last_error'] . ')' : '' ) );
	}
}
