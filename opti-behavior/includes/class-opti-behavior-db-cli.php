<?php
/**
 * WP-CLI commands for the plugin database: `wp opti-behavior db …`.
 *
 * Moving 2.5 million rows through WP-Cron takes hours of ten-second batches;
 * in a terminal the same batches run back to back with no time limit, and the
 * progress is printed. Also replays the file journal (the writes kept while a
 * separate database was unreachable).
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_DB_CLI {

	/**
	 * Register the command.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		WP_CLI::add_command( 'opti-behavior db', array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * `wp opti-behavior db <status|migrate|pause|resume|cancel|where|buffer|drop-old>`
	 *
	 * ## OPTIONS
	 *
	 * [--to=<separate|wp>]
	 * : Where the tables must end up (migrate). Default: separate.
	 *
	 * [--host=<host>]
	 * : Target host (migrate --to=separate). Default: the saved one.
	 *
	 * [--name=<database>]
	 * : Target database name.
	 *
	 * [--user=<user>]
	 * : Target user.
	 *
	 * [--password=<password>]
	 * : Target password. Default: the saved one.
	 *
	 * [--prefix=<prefix>]
	 * : Table prefix in the target database. Default: the WordPress one.
	 *
	 * [--batch=<seconds>]
	 * : Seconds of work per batch (migrate). Default 20.
	 *
	 * [--max-minutes=<minutes>]
	 * : Stop after that many minutes. Default: until it is finished.
	 *
	 * [--replace-old]
	 * : Replace the old plugin tables left in the target by a previous move
	 * (migrate). The copy goes into new tables first and only takes their place
	 * once every row arrived; without this flag the migration refuses to start
	 * when the target already holds plugin tables.
	 *
	 * [--yes]
	 * : No confirmation question (drop-old).
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function dispatch( $args, $assoc_args ) {
		$sub = isset( $args[0] ) ? (string) $args[0] : 'status';

		switch ( $sub ) {
			case 'status':
				self::print_status();
				break;

			case 'where':
				WP_CLI::line( 'Database: ' . Opti_Behavior_DB::name() );
				WP_CLI::line( 'Prefix:   ' . Opti_Behavior_DB::prefix() . 'optibehavior_*' );
				WP_CLI::line( 'Mode:     ' . ( Opti_Behavior_DB::is_separate() ? 'separate database' : 'WordPress database' ) );
				if ( Opti_Behavior_DB::is_locked_by_constant() ) {
					WP_CLI::line( 'Set by the OPTI_BEHAVIOR_DB_* constants in wp-config.php.' );
				}
				if ( Opti_Behavior_DB::is_separate() && Opti_Behavior_DB::is_down() ) {
					WP_CLI::warning( 'That database is not answering right now.' );
				}
				break;

			case 'migrate':
				self::migrate( $assoc_args );
				break;

			case 'pause':
				$paused = Opti_Behavior_DB_Table_Migration::pause();
				if ( is_wp_error( $paused ) ) {
					WP_CLI::error( $paused->get_error_message() );
				}
				WP_CLI::success( 'Migration paused. Nothing was switched.' );
				break;

			case 'resume':
				$resumed = Opti_Behavior_DB_Table_Migration::resume();
				if ( is_wp_error( $resumed ) ) {
					WP_CLI::error( $resumed->get_error_message() );
				}
				WP_CLI::success( 'Migration resumed.' );
				break;

			case 'cancel':
				Opti_Behavior_DB_Table_Migration::cancel();
				WP_CLI::success( 'Migration cancelled. The plugin still uses the database it used before; the half-written copy was left in place.' );
				break;

			case 'buffer':
				self::buffer( $args, $assoc_args );
				break;

			case 'drop-old':
				self::drop_old( $assoc_args );
				break;

			default:
				WP_CLI::error( 'Unknown sub-command. Use: status, migrate, pause, resume, cancel, where, buffer, drop-old.' );
		}
	}

	/**
	 * Run the migration batches until it is finished.
	 *
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	private static function migrate( $assoc_args ) {
		$batch   = isset( $assoc_args['batch'] ) ? max( 2, (int) $assoc_args['batch'] ) : Opti_Behavior_DB_Table_Migration::BATCH_SECONDS;
		$minutes = isset( $assoc_args['max-minutes'] ) ? max( 1, (int) $assoc_args['max-minutes'] ) : 0;
		$stop_at = $minutes > 0 ? time() + ( $minutes * 60 ) : 0;
		$state   = Opti_Behavior_DB_Table_Migration::state();

		if ( ! Opti_Behavior_DB_Table_Migration::is_active() ) {
			$to        = isset( $assoc_args['to'] ) ? (string) $assoc_args['to'] : 'separate';
			$direction = 'wp' === $to ? 'to_wp' : 'to_separate';

			$creds = array();
			foreach ( array( 'host', 'name', 'user', 'password', 'prefix' ) as $key ) {
				if ( isset( $assoc_args[ $key ] ) ) {
					$creds[ $key ] = (string) $assoc_args[ $key ];
				}
			}

			if ( 'to_separate' === $direction && ( empty( $creds['host'] ) || empty( $creds['name'] ) || empty( $creds['user'] ) ) ) {
				$saved = Opti_Behavior_DB::settings();
				foreach ( array( 'host', 'name', 'user', 'password', 'prefix' ) as $key ) {
					if ( empty( $creds[ $key ] ) && ! empty( $saved[ $key ] ) ) {
						$creds[ $key ] = (string) $saved[ $key ];
					}
				}
			}

			// OPT-3878: same answer as the screen's "Replace these old tables",
			// for a big site driven from a terminal.
			$started = Opti_Behavior_DB_Table_Migration::start(
				$direction,
				$creds,
				array( 'replace_leftovers' => ! empty( $assoc_args['replace-old'] ) )
			);
			if ( is_wp_error( $started ) ) {
				WP_CLI::error( $started->get_error_message() );
			}

			$state = $started;
			WP_CLI::line( 'Copying ' . count( $state['tables'] ) . ' tables: ' . $state['source_label'] . ' → ' . $state['target_label'] );
			WP_CLI::line( 'Estimated: ' . number_format_i18n( (int) $state['rows_est'] ) . ' rows.' );
		} else {
			if ( 'paused' === $state['status'] ) {
				Opti_Behavior_DB_Table_Migration::resume();
			}
			WP_CLI::line( 'Continuing the migration already started.' );
		}

		while ( true ) {
			$result = Opti_Behavior_DB_Table_Migration::run_batch( $batch );

			if ( ! empty( $result['locked'] ) ) {
				WP_CLI::warning( 'Another batch holds the lock (WP-Cron, or the data-folder move). Waiting.' );
				sleep( 5 );
				continue;
			}

			$progress = Opti_Behavior_DB_Table_Migration::progress();

			WP_CLI::line(
				$progress['percent'] . '% · ' . number_format_i18n( $progress['rows_done'] ) . ' / ~' . number_format_i18n( $progress['rows_est'] )
				. ' rows · table ' . $progress['tables_done'] . '/' . $progress['tables']
				. ( '' !== $progress['current'] ? ' (' . $progress['current'] . ')' : '' )
			);

			if ( ! empty( $result['error'] ) ) {
				WP_CLI::warning( $result['error'] );
			}

			if ( in_array( $progress['status'], array( 'done', 'error', 'cancelled' ), true ) ) {
				break;
			}

			if ( 'running' !== $progress['status'] ) {
				WP_CLI::warning( 'Migration status: ' . $progress['status'] . '. Stopping.' );
				break;
			}

			if ( $stop_at > 0 && time() >= $stop_at ) {
				WP_CLI::warning( 'Time limit reached. Run the command again to continue.' );
				return;
			}
		}

		$progress = Opti_Behavior_DB_Table_Migration::progress();

		if ( 'done' === $progress['status'] ) {
			WP_CLI::success(
				'The plugin now uses ' . $progress['target_label'] . '. '
				. number_format_i18n( $progress['rows_done'] ) . ' rows copied. '
				. 'The old tables are still there: `wp opti-behavior db drop-old` deletes them.'
			);

			return;
		}

		WP_CLI::error( 'Migration ' . $progress['status'] . '. ' . $progress['last_error'] );
	}

	/**
	 * `buffer status|replay|discard`.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	private static function buffer( $args, $assoc_args ) {
		$action = isset( $args[1] ) ? (string) $args[1] : 'status';
		$state  = Opti_Behavior_DB_Buffer::state();

		if ( 'status' === $action ) {
			WP_CLI::line( 'Waiting:  ' . number_format_i18n( (int) $state['rows'] ) . ' writes (' . size_format( (int) $state['bytes'] ) . ')' );
			WP_CLI::line( 'Replayed: ' . number_format_i18n( (int) $state['replayed'] ) . ', failed: ' . number_format_i18n( (int) $state['failed'] ) . ', lost: ' . number_format_i18n( (int) $state['dropped'] ) );
			WP_CLI::line( 'Folder:   ' . Opti_Behavior_DB_Buffer::dir( false ) );

			return;
		}

		if ( 'replay' === $action ) {
			$minutes = isset( $assoc_args['max-minutes'] ) ? max( 1, (int) $assoc_args['max-minutes'] ) : 0;
			$stop_at = $minutes > 0 ? time() + ( $minutes * 60 ) : 0;

			while ( true ) {
				$result = Opti_Behavior_DB_Buffer::replay( 20 );
				WP_CLI::line( 'Sent ' . number_format_i18n( (int) $result['done'] ) . ', failed ' . number_format_i18n( (int) $result['failed'] ) . ', left ' . number_format_i18n( (int) $result['remaining'] ) . ' (' . $result['state'] . ')' );

				if ( in_array( $result['state'], array( 'empty', 'no-folder', 'database-down', 'busy' ), true ) ) {
					break;
				}

				if ( $stop_at > 0 && time() >= $stop_at ) {
					WP_CLI::warning( 'Time limit reached. Run the command again to continue.' );
					break;
				}
			}

			return;
		}

		if ( 'discard' === $action ) {
			if ( empty( $assoc_args['yes'] ) ) {
				WP_CLI::confirm( 'Throw away ' . number_format_i18n( (int) $state['rows'] ) . ' buffered writes? They cannot be recovered.' );
			}

			$removed = Opti_Behavior_DB_Buffer::discard();
			WP_CLI::success( $removed . ' journal file(s) deleted.' );

			return;
		}

		WP_CLI::error( 'Unknown sub-command. Use: buffer status, buffer replay, buffer discard.' );
	}

	/**
	 * Drop the tables left in the database the plugin migrated away from.
	 *
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	private static function drop_old( $assoc_args ) {
		$progress = Opti_Behavior_DB_Table_Migration::progress();

		if ( empty( $progress['old_tables'] ) ) {
			WP_CLI::error( 'There is no old copy to delete.' );
		}

		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( 'Delete ' . (int) $progress['old_tables'] . ' tables from ' . $progress['source_label'] . '? The plugin reads ' . $progress['target_label'] . ' now.' );
		}

		$result = Opti_Behavior_DB_Table_Migration::drop_old_tables();

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( $result['dropped'] . ' tables deleted, ' . $result['failed'] . ' failed.' );
	}

	/**
	 * Print where the tables are and what the migration is doing.
	 *
	 * @return void
	 */
	private static function print_status() {
		$progress = Opti_Behavior_DB_Table_Migration::progress();
		$buffer   = Opti_Behavior_DB_Buffer::state();

		WP_CLI::line( 'Database: ' . Opti_Behavior_DB::name() . ' (' . ( Opti_Behavior_DB::is_separate() ? 'separate' : 'WordPress' ) . ')' );
		WP_CLI::line( 'Migration: ' . $progress['status'] );

		if ( 'idle' !== $progress['status'] ) {
			WP_CLI::line( 'From:     ' . $progress['source_label'] );
			WP_CLI::line( 'To:       ' . $progress['target_label'] );
			WP_CLI::line( 'Progress: ' . (int) $progress['percent'] . '% (' . number_format_i18n( $progress['rows_done'] ) . ' of ~' . number_format_i18n( $progress['rows_est'] ) . ' rows, table ' . $progress['tables_done'] . '/' . $progress['tables'] . ')' );
			WP_CLI::line( 'Errors:   ' . (int) $progress['errors'] . ( '' !== $progress['last_error'] ? ' (last: ' . $progress['last_error'] . ')' : '' ) );

			if ( ! empty( $progress['old_tables'] ) ) {
				WP_CLI::line( 'Old copy: ' . (int) $progress['old_tables'] . ' tables still in ' . $progress['source_label'] . ' (`db drop-old` deletes them).' );
			}
		}

		if ( (int) $buffer['rows'] > 0 || (int) $buffer['dropped'] > 0 ) {
			WP_CLI::line( 'Buffer:   ' . number_format_i18n( (int) $buffer['rows'] ) . ' writes waiting (' . size_format( (int) $buffer['bytes'] ) . '), ' . number_format_i18n( (int) $buffer['dropped'] ) . ' lost.' );
		}
	}
}
