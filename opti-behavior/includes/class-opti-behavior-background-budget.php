<?php
/**
 * Time, memory and load budget shared by the background jobs.
 *
 * The table migration, the data-folder move and the clean-up tasks all do the
 * same thing: work in small chunks, stop before they hurt the live site, and
 * write one readable line in the Clean-up History. That common part lives here
 * so the three of them behave the same way on a big install (3 GB database,
 * 20 GB data folder, real traffic).
 *
 * @package Opti_Behavior
 * @since   1.10.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Background_Budget {

	/** Seconds of work in one round, before the filter. */
	const SECONDS_DEFAULT = 10;

	/** Pause between two chunks, in milliseconds, before the filter. */
	const PAUSE_MS_DEFAULT = 200;

	/** Share of memory_limit above which a round stops. */
	const MEMORY_SHARE = 0.8;

	/**
	 * Memory a round wants to keep free, in bytes (OPT-3599).
	 *
	 * The 80 % share alone could never work on a real site: a WordPress with ten
	 * big plugins (WooCommerce, LearnDash, MemberPress...) already uses 180 MB of
	 * a 256 MB limit as soon as it is loaded, so every background round saw
	 * "memory tight" before copying a single row and the copy stayed at 6 % for
	 * ever. What matters is not the share already used, it is the room LEFT for
	 * one chunk: 32 MB is far more than a chunk of rows, its INSERT statement and
	 * the pieces around them need.
	 */
	const MEMORY_RESERVE_BYTES = 33554432;

	/**
	 * A chunk only gets the fast multiplier while twice the reserve is free: a
	 * big chunk is the one thing that can hit the limit between two guard
	 * checks. Two, not more: a 256 MB site that uses 180 MB to boot has 70 MB
	 * free and must still be allowed to run fast.
	 */
	const MEMORY_FAST_RESERVE_FACTOR = 2;

	/* ------------------------------------------------------------------ */
	/* Two speeds, chosen by the user (OPT-3578, HX 13/11)                */
	/* ------------------------------------------------------------------ */

	/**
	 * Autoloaded option holding the speed the user picked for the background
	 * copies: 'gentle' (default) or 'fast'. Autoloaded because every round and
	 * every pause asks for it.
	 */
	const MODE_OPTION = 'opti_behavior_background_mode';

	/** Visitors first: small chunks, long pauses (the historical behaviour). */
	const MODE_GENTLE = 'gentle';

	/** Copy first: bigger chunks, short pauses, longer rounds. */
	const MODE_FAST = 'fast';

	/** Seconds of work in one round in fast mode. */
	const FAST_SECONDS = 25;

	/** Pause between two chunks in fast mode, in milliseconds. */
	const FAST_PAUSE_MS = 20;

	/** How much bigger a chunk is in fast mode. */
	const FAST_CHUNK_FACTOR = 3;

	/**
	 * A single write slower than this means the database is struggling: fast
	 * mode goes back to gentle by itself (OPT-3578 point 3).
	 */
	const SLOW_WRITE_SECONDS = 3.0;

	/**
	 * Non-autoloaded note of the last automatic drop back to gentle:
	 * `{at, why}`. Read by the Storage screen to explain it, deleted when the
	 * user picks a mode again.
	 */
	const DOWNGRADE_OPTION = 'opti_behavior_background_mode_auto';

	/**
	 * Request memo of the mode (it is asked many times per round).
	 *
	 * @var string|null
	 */
	private static $mode = null;

	/**
	 * Speed the background copies run at.
	 *
	 * @return string MODE_GENTLE or MODE_FAST.
	 */
	public static function mode() {
		if ( null === self::$mode ) {
			$stored = (string) get_option( self::MODE_OPTION, self::MODE_GENTLE );

			self::$mode = self::MODE_FAST === $stored ? self::MODE_FAST : self::MODE_GENTLE;
		}

		/**
		 * Filters the speed of the background copies (test seam).
		 *
		 * @param string $mode 'gentle' or 'fast'.
		 */
		$mode = (string) apply_filters( 'opti_behavior_background_mode', self::$mode );

		return self::MODE_FAST === $mode ? self::MODE_FAST : self::MODE_GENTLE;
	}

	/**
	 * True when the user asked for the fast copy.
	 *
	 * @return bool
	 */
	public static function is_fast() {
		return self::MODE_FAST === self::mode();
	}

	/**
	 * Save the speed the user picked. Takes effect on the very next round: the
	 * job keeps its cursors, nothing is restarted (OPT-3578 point 2).
	 *
	 * @param string $mode  'gentle' or 'fast'.
	 * @param bool   $by_user A person picked it (clears the automatic note).
	 * @return string The mode that was stored.
	 */
	public static function set_mode( $mode, $by_user = true ) {
		$mode = self::MODE_FAST === (string) $mode ? self::MODE_FAST : self::MODE_GENTLE;

		self::$mode = $mode;

		// Autoloaded on purpose: read by every round and by the pauses.
		if ( false === add_option( self::MODE_OPTION, $mode, '', 'yes' ) ) {
			update_option( self::MODE_OPTION, $mode, true );
		}

		if ( $by_user ) {
			delete_option( self::DOWNGRADE_OPTION );
		}

		return $mode;
	}

	/**
	 * Rows (or files) one chunk may take, mode included.
	 *
	 * @param int $default Chunk of the gentle mode.
	 * @return int
	 */
	public static function chunk( $default ) {
		$default = max( 1, (int) $default );

		if ( ! self::is_fast() ) {
			return $default;
		}

		// OPT-3599: little room left = the normal chunk, not three of them. The
		// round keeps running (slower) instead of stopping on "memory tight".
		$free = self::memory_free();
		if ( $free >= 0 && $free < ( self::memory_reserve() * self::MEMORY_FAST_RESERVE_FACTOR ) ) {
			return $default;
		}

		return (int) ( $default * self::FAST_CHUNK_FACTOR );
	}

	/**
	 * Bytes one round may copy, mode included.
	 *
	 * @param int $default Cap of the gentle mode, in bytes.
	 * @return int
	 */
	public static function bytes_per_round( $default ) {
		$default = max( 65536, (int) $default );

		return self::is_fast() ? (int) ( $default * self::FAST_CHUNK_FACTOR ) : $default;
	}

	/**
	 * Drop back to the gentle mode when the site is paying for the fast one
	 * (OPT-3578 point 3): machine already loaded, PHP close to its memory
	 * limit, a write that took seconds, or the database refusing connections
	 * (OPT-3566 D7). The copy itself NEVER stops: only the speed changes.
	 *
	 * @param string $why   What was noticed: 'load', 'memory', 'slow_write', 'db_refused'.
	 * @param string $type  Log family of the caller ('db-migration', 'storage-move').
	 * @return bool True when the mode was just dropped.
	 */
	public static function downgrade( $why, $type = 'db-migration' ) {
		if ( ! self::is_fast() ) {
			return false;
		}

		self::set_mode( self::MODE_GENTLE, false );

		update_option(
			self::DOWNGRADE_OPTION,
			array(
				'at'  => time(),
				'why' => sanitize_key( (string) $why ),
			),
			false
		);

		self::log(
			(string) $type,
			__( 'Fast copy switched back to the gentle speed: the site was slowing down. The copy carries on.', 'opti-behavior' ),
			array(
				'status'  => 'warning',
				'trigger' => 'background',
			)
		);

		return true;
	}

	/**
	 * Look at the live signals and drop the fast mode if one of them is bad.
	 *
	 * Called once per round by the jobs, never per chunk.
	 *
	 * @param string $type Log family of the caller.
	 * @return bool True when the mode was dropped.
	 */
	public static function guard_fast_mode( $type = 'db-migration' ) {
		if ( ! self::is_fast() ) {
			return false;
		}

		if ( self::load_high() ) {
			return self::downgrade( 'load', $type );
		}

		if ( self::memory_tight() ) {
			return self::downgrade( 'memory', $type );
		}

		return false;
	}

	/**
	 * Tell the budget how long a single write took; a very slow one drops the
	 * fast mode (the database is the thing the visitors share with the copy).
	 *
	 * @param float  $seconds Duration of the write.
	 * @param string $type    Log family of the caller.
	 * @return bool True when the mode was dropped.
	 */
	public static function report_write_time( $seconds, $type = 'db-migration' ) {
		if ( (float) $seconds < self::SLOW_WRITE_SECONDS ) {
			return false;
		}

		return self::downgrade( 'slow_write', $type );
	}

	/**
	 * The last automatic drop back to gentle, or array() when there is none.
	 *
	 * @return array {at: int, why: string}
	 */
	public static function last_downgrade() {
		$note = get_option( self::DOWNGRADE_OPTION, array() );
		if ( ! is_array( $note ) || empty( $note['at'] ) ) {
			return array();
		}

		return array(
			'at'  => (int) $note['at'],
			'why' => isset( $note['why'] ) ? (string) $note['why'] : '',
		);
	}

	/**
	 * Forget the memo of the mode (tests, and after a save).
	 */
	public static function flush_mode_cache() {
		self::$mode = null;
	}

	/* ------------------------------------------------------------------ */
	/* How long will it take? (OPT-3578 point 1)                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Non-autoloaded option with the speed we really saw, per unit and per mode:
	 * `{rows: {gentle: float, fast: float}, bytes: {...}}`.
	 *
	 * Read only by the Storage screen, written once per round.
	 */
	const SPEED_OPTION = 'opti_behavior_background_speed';

	/**
	 * Rows per second of a gentle table copy before we ever measured this site.
	 *
	 * Measured by the QA on a 3.6 GB / 4.9 M row copy with 20 visitors browsing
	 * (OPT-3270): 160-168 rows/s. Replaced by this site's own figure as soon as
	 * one round has run.
	 */
	const BASE_ROWS_PER_SEC = 170;

	/**
	 * Bytes per second of a gentle folder move before we ever measured it.
	 *
	 * Deliberately low: a round copies for ten seconds then waits ten seconds,
	 * and shared hosting disks are slow while visitors are being served. Over-
	 * estimating the speed would promise an hour and take four.
	 */
	const BASE_BYTES_PER_SEC = 4194304;

	/**
	 * Remember how fast the last round really was, for the estimates shown
	 * before the next copy starts.
	 *
	 * Smoothed: one unusual round (a huge file, a lock) must not move the
	 * estimate by itself, but a mode change has to show up in a round or two.
	 *
	 * @param string $kind    'rows' or 'bytes'.
	 * @param int    $units   Rows (or bytes) done in the round.
	 * @param float  $seconds How long the round took.
	 * @return void
	 */
	public static function record_speed( $kind, $units, $seconds ) {
		$kind    = 'bytes' === (string) $kind ? 'bytes' : 'rows';
		$units   = (int) $units;
		$seconds = (float) $seconds;

		if ( $units <= 0 || $seconds < 1.0 ) {
			return;
		}

		$rate = $units / $seconds;
		$all  = get_option( self::SPEED_OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$mode = self::mode();
		$old  = isset( $all[ $kind ][ $mode ] ) ? (float) $all[ $kind ][ $mode ] : 0.0;

		if ( ! isset( $all[ $kind ] ) || ! is_array( $all[ $kind ] ) ) {
			$all[ $kind ] = array();
		}

		if ( $old > 0 ) {
			// One round can be ten times the usual (a table of tiny rows, a
			// folder of thumbnails): it may pull the figure, never replace it.
			// Half to double per round still lets a mode change (x3) show up
			// in two rounds.
			$rate = min( $old * 2, max( $old / 2, $rate ) );

			$all[ $kind ][ $mode ] = round( ( $old * 0.6 ) + ( $rate * 0.4 ), 2 );
		} else {
			$all[ $kind ][ $mode ] = round( $rate, 2 );
		}

		update_option( self::SPEED_OPTION, $all, false );
	}

	/**
	 * Speed to use for an estimate: this site's own figure when we have one, the
	 * other mode's figure scaled by the fast factor when we only have that, and
	 * the baseline above when the copy has never run here.
	 *
	 * @param string $kind 'rows' or 'bytes'.
	 * @param string $mode Mode to estimate (default: the current one).
	 * @return float Units per second, always > 0.
	 */
	public static function speed( $kind, $mode = '' ) {
		$kind = 'bytes' === (string) $kind ? 'bytes' : 'rows';
		$mode = self::MODE_FAST === (string) $mode || self::MODE_GENTLE === (string) $mode ? (string) $mode : self::mode();
		$base = 'bytes' === $kind ? (float) self::BASE_BYTES_PER_SEC : (float) self::BASE_ROWS_PER_SEC;

		$all  = get_option( self::SPEED_OPTION, array() );
		$seen = is_array( $all ) && isset( $all[ $kind ] ) && is_array( $all[ $kind ] ) ? $all[ $kind ] : array();

		if ( ! empty( $seen[ $mode ] ) && (float) $seen[ $mode ] > 0 ) {
			return (float) $seen[ $mode ];
		}

		$other = self::MODE_FAST === $mode ? self::MODE_GENTLE : self::MODE_FAST;
		if ( ! empty( $seen[ $other ] ) && (float) $seen[ $other ] > 0 ) {
			$rate = (float) $seen[ $other ];

			return self::MODE_FAST === $mode
				? $rate * self::FAST_CHUNK_FACTOR
				: $rate / self::FAST_CHUNK_FACTOR;
		}

		return self::MODE_FAST === $mode ? $base * self::FAST_CHUNK_FACTOR : $base;
	}

	/**
	 * True when the estimate rests on a speed measured on THIS site (so the
	 * screen can say "about" rather than promise).
	 *
	 * @param string $kind 'rows' or 'bytes'.
	 * @return bool
	 */
	public static function speed_is_measured( $kind ) {
		$kind = 'bytes' === (string) $kind ? 'bytes' : 'rows';
		$all  = get_option( self::SPEED_OPTION, array() );

		if ( ! is_array( $all ) || empty( $all[ $kind ] ) || ! is_array( $all[ $kind ] ) ) {
			return false;
		}

		foreach ( $all[ $kind ] as $rate ) {
			if ( (float) $rate > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How long a copy of that size should take in that mode, in seconds.
	 *
	 * @param string $kind  'rows' or 'bytes'.
	 * @param int    $units Rows (or bytes) left to copy.
	 * @param string $mode  Mode to estimate (default: the current one).
	 * @return int Seconds, 0 when there is nothing to copy.
	 */
	public static function estimate_seconds( $kind, $units, $mode = '' ) {
		$units = (int) $units;
		if ( $units <= 0 ) {
			return 0;
		}

		$rate = self::speed( $kind, $mode );

		return (int) max( 1, round( $units / max( 0.001, $rate ) ) );
	}

	/**
	 * Forget the measured speeds (uninstall, and the tests).
	 */
	public static function forget_speed() {
		delete_option( self::SPEED_OPTION );
	}

	/** Where the readable log lives (the Clean-up History of the admin). */
	const LOG_OPTION = 'opti_behavior_cleanup_logs';

	/** Entries kept in that log (same limit as Smart_Cleanup_Service). */
	const LOG_LIMIT = 50;

	/**
	 * Autoloaded 0/1 flag: is any background job running right now?
	 *
	 * The two migrations used to read their own (non-autoloaded) state option on
	 * every single request, including the visitors' page views: one extra SQL
	 * query per class and per page view on a busy site. This flag comes with
	 * `alloptions`, so the question costs nothing.
	 */
	const JOBS_FLAG = 'opti_behavior_bg_jobs_active';

	/**
	 * True when a background job may be running (and only then is it worth
	 * reading its state).
	 *
	 * @return bool
	 */
	public static function jobs_active() {
		return 1 === (int) get_option( self::JOBS_FLAG, 0 );
	}

	/**
	 * Say whether a background job is running. Called by start / pause / resume
	 * / cancel / finish of the jobs, never on a visitor request.
	 *
	 * @param bool $active Is one running?
	 */
	public static function set_jobs_active( $active ) {
		$value = $active ? 1 : 0;

		if ( (int) get_option( self::JOBS_FLAG, -1 ) === $value ) {
			return;
		}

		// Autoloaded on purpose: it is read on every request.
		if ( false === add_option( self::JOBS_FLAG, $value, '', 'yes' ) ) {
			update_option( self::JOBS_FLAG, $value, true );
		}
	}

	/**
	 * Recompute the flag from the jobs themselves (one job finishing must not
	 * switch it off while the other still works).
	 */
	public static function refresh_jobs_flag() {
		$active = false;

		if ( class_exists( 'Opti_Behavior_Storage_Migration' ) && Opti_Behavior_Storage_Migration::is_active() ) {
			$active = true;
		}

		if ( ! $active && class_exists( 'Opti_Behavior_DB_Table_Migration' ) && Opti_Behavior_DB_Table_Migration::is_active() ) {
			$active = true;
		}

		self::set_jobs_active( $active );
	}

	/**
	 * True when this request may look after the background jobs (put a missing
	 * cron event back). Never on a visitor page view, never on the tracker's
	 * admin-ajax calls: those must not pay for a job nobody can see.
	 *
	 * @return bool
	 */
	public static function may_reschedule() {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		if ( ! is_admin() ) {
			return false;
		}

		// admin-ajax.php is "admin" for WordPress: it is where the tracker sends
		// its beacons.
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}

		return self::jobs_active();
	}

	/**
	 * Seconds of work one round may take.
	 *
	 * @param int $default Wanted budget (the caller's own constant).
	 * @return int Between 2 and 25.
	 */
	public static function seconds( $default = self::SECONDS_DEFAULT ) {
		$default = (int) $default;

		// Fast mode (OPT-3578): longer rounds, so less time is lost between two
		// cron runs. A watched round keeps the budget the screen asked for
		// (OPT-3870): a 20-second answer eats the 2.5 s rhythm of the bar and the
		// next rounds are skipped while it is still in flight.
		if ( self::is_fast() && ! self::$watched_round ) {
			$default = max( $default, self::FAST_SECONDS );
		}

		$seconds = (int) apply_filters( 'opti_behavior_background_seconds', $default );

		return max( 2, min( 25, $seconds ) );
	}

	/**
	 * Deadline of a round.
	 *
	 * @param int $default Wanted budget in seconds.
	 * @return float microtime value to stop at.
	 */
	public static function deadline( $default = self::SECONDS_DEFAULT ) {
		return microtime( true ) + self::seconds( $default );
	}

	/**
	 * True when this round must stop now: out of time, close to the memory
	 * limit, or the server is already loaded by the live traffic.
	 *
	 * @param float $deadline microtime value the round must not pass.
	 * @return bool
	 */
	public static function should_stop( $deadline ) {
		return '' !== self::stop_now( $deadline );
	}

	/**
	 * Must this round stop, and why, measured ONCE (OPT-3599).
	 *
	 * stop_reason() asks the machine again, after the fact: a memory spike that
	 * stopped the round is often already released by then, the reason came back
	 * empty, and a caller looking at it kept calling an empty round (77 % of a
	 * CPU core, copy frozen). A round must keep the answer of the moment it
	 * stopped.
	 *
	 * @param float $deadline microtime value the round must not pass.
	 * @return string '', 'time', 'memory' or 'load'.
	 */
	public static function stop_now( $deadline ) {
		if ( microtime( true ) >= (float) $deadline ) {
			return 'time';
		}

		if ( self::memory_tight() ) {
			return 'memory';
		}

		// OPT-3870: the load gate protects the VISITORS of a site whose cron runs
		// in the background. A round asked by the owner, who is watching the
		// progress bar right now, must still move something: on a shared host
		// `sys_getloadavg()` reports the whole machine, so the gate was closed
		// round after round and the bar stayed at 0 % with nothing to read.
		if ( ! self::$watched_round && self::load_high() ) {
			return 'load';
		}

		return '';
	}

	/**
	 * A round asked by a screen the owner is looking at (OPT-3870).
	 *
	 * Watched rounds keep the time and memory limits — they must answer fast and
	 * never crash the request — but they do not give up because of the load of
	 * the machine, and they do not sleep between two chunks.
	 *
	 * @var bool
	 */
	private static $watched_round = false;

	/**
	 * Mark (or unmark) the round this request is about to run as watched.
	 *
	 * @param bool $on True while the round runs.
	 * @return void
	 */
	public static function watch_round( $on = true ) {
		self::$watched_round = (bool) $on;
	}

	/**
	 * Is the current round watched by the owner (OPT-3870)?
	 *
	 * @return bool
	 */
	public static function is_watched_round() {
		return self::$watched_round;
	}

	/**
	 * Why the round stopped (for the log), after should_stop() said yes.
	 *
	 * @param float $deadline Deadline of the round.
	 * @return string 'time', 'memory', 'load' or ''.
	 */
	public static function stop_reason( $deadline ) {
		if ( self::memory_tight() ) {
			return 'memory';
		}

		if ( self::load_high() ) {
			return 'load';
		}

		if ( microtime( true ) >= (float) $deadline ) {
			return 'time';
		}

		return '';
	}

	/**
	 * Breathe between two chunks: the visitors' queries get the server back.
	 */
	public static function pause() {
		// OPT-3870: a watched round has a few seconds at most; sleeping inside it
		// only means fewer files moved before the answer goes back to the screen.
		if ( self::$watched_round ) {
			return;
		}

		$default = self::is_fast() ? self::FAST_PAUSE_MS : self::PAUSE_MS_DEFAULT;
		$ms      = (int) apply_filters( 'opti_behavior_background_pause_ms', $default );
		$ms = max( 0, min( 2000, $ms ) );

		if ( $ms > 0 ) {
			usleep( $ms * 1000 );
		}
	}

	/**
	 * True when PHP is close to its memory limit: there is not enough room left
	 * for one more chunk (OPT-3599 - what is already used does not matter, the
	 * bootstrap of a big site owns most of it and never gives it back).
	 *
	 * @return bool
	 */
	public static function memory_tight() {
		$free = self::memory_free();
		if ( $free < 0 ) {
			return false; // No limit: nothing to protect.
		}

		return $free < self::memory_reserve();
	}

	/**
	 * Memory PHP may still allocate, in bytes (-1 when there is no limit).
	 *
	 * @return int
	 */
	public static function memory_free() {
		$limit = self::memory_limit();
		if ( $limit <= 0 ) {
			return -1;
		}

		return max( 0, $limit - memory_get_usage( true ) );
	}

	/**
	 * memory_limit in bytes (0 when unlimited or unknown).
	 *
	 * @return int
	 */
	public static function memory_limit() {
		$raw = (string) ini_get( 'memory_limit' );
		if ( '' === $raw || '-1' === trim( $raw ) ) {
			return 0;
		}

		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( $raw ) : 0;

		return $limit > 0 ? (int) $limit : 0;
	}

	/**
	 * Memory a round keeps free for the rest of the request, in bytes.
	 *
	 * Never more than 40 % of the limit: on a 64 MB host the fixed 32 MB would
	 * mean "always tight", and a copy that never runs is worse than a small one.
	 *
	 * @return int
	 */
	public static function memory_reserve() {
		$limit   = self::memory_limit();
		$default = self::MEMORY_RESERVE_BYTES;

		if ( $limit > 0 ) {
			$default = (int) min( $default, $limit * 0.4 );
		}

		/**
		 * Filters the memory a background round keeps free, in bytes.
		 *
		 * @param int $default Reserve in bytes.
		 */
		$reserve = (int) apply_filters( 'opti_behavior_background_memory_reserve', $default );

		return max( 2097152, $reserve );
	}

	/**
	 * True when the machine is already busy (one-minute load above the number
	 * of CPUs). Unknown load (Windows, disabled function) is never "busy".
	 *
	 * @return bool
	 */
	public static function load_high() {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}

		$load = sys_getloadavg();
		if ( ! is_array( $load ) || ! isset( $load[0] ) || ! is_numeric( $load[0] ) ) {
			return false;
		}

		$cpus = self::cpu_count();

		return (float) $load[0] > (float) $cpus;
	}

	/**
	 * Number of CPUs, as far as PHP can tell (1 when unknown).
	 *
	 * @return int
	 */
	public static function cpu_count() {
		$cpus = 0;

		if ( isset( $_SERVER['NUMBER_OF_PROCESSORS'] ) ) {
			$cpus = (int) sanitize_text_field( wp_unslash( $_SERVER['NUMBER_OF_PROCESSORS'] ) );
		}

		if ( $cpus <= 0 && is_readable( '/proc/cpuinfo' ) ) {
			$info = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( is_string( $info ) ) {
				$cpus = preg_match_all( '/^processor\s*:/m', $info );
			}
		}

		return max( 1, (int) $cpus );
	}

	/**
	 * Write one readable line in the Clean-up History (admin > Maintenance).
	 *
	 * One entry per round, never one per chunk: the limit of the history is
	 * shared with the clean-up tasks.
	 *
	 * @param string $type    Task name, e.g. 'db-migration', 'storage-migration'.
	 * @param string $note    Short sentence shown to the user.
	 * @param array  $details Optional {status, trigger, rows, warnings[], notes[]}.
	 */
	public static function log( $type, $note, $details = array() ) {
		if ( ! function_exists( 'get_option' ) ) {
			return;
		}

		$logs = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		$notes = array();
		if ( '' !== (string) $note ) {
			$notes[] = sanitize_text_field( (string) $note );
		}
		if ( isset( $details['notes'] ) && is_array( $details['notes'] ) ) {
			foreach ( $details['notes'] as $extra ) {
				$notes[] = sanitize_text_field( (string) $extra );
			}
		}

		$timestamp = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$entry = array(
			'timestamp'                 => $timestamp,
			'type'                      => sanitize_text_field( (string) $type ),
			'sessions_deleted'          => 0,
			'events_deleted'            => 0,
			'files_deleted'             => 0,
			'orphaned_visitors_deleted' => 0,
			'rows_by_table'             => isset( $details['rows_by_table'] ) && is_array( $details['rows_by_table'] ) ? array_map( 'absint', $details['rows_by_table'] ) : array(),
			// OPT-3721: a space-reclaim line names the table it rebuilt and how
			// many bytes went back to the disk; every other caller stays at 0.
			'optimized_tables'          => isset( $details['optimized_tables'] ) && is_array( $details['optimized_tables'] )
				? array_values( array_map( 'sanitize_text_field', $details['optimized_tables'] ) )
				: array(),
			'estimated_bytes_reclaimed' => isset( $details['estimated_bytes_reclaimed'] ) ? absint( $details['estimated_bytes_reclaimed'] ) : 0,
			'status'                    => isset( $details['status'] ) ? sanitize_key( (string) $details['status'] ) : 'completed',
			'trigger'                   => isset( $details['trigger'] ) ? sanitize_key( (string) $details['trigger'] ) : 'background',
			'warnings'                  => isset( $details['warnings'] ) && is_array( $details['warnings'] ) ? array_values( array_map( 'sanitize_text_field', $details['warnings'] ) ) : array(),
			'notes'                     => array_values( $notes ),
		);

		// OPT-3700: the note of a paused round carries the turn number and the
		// rows deleted so far, so two rounds of the SAME pass never had the same
		// signature and a 42-turn purge wrote 42 lines. When the caller says what
		// the line is about ('outcome' of a retention turn, or an explicit
		// 'fold_key'), the signature uses that instead of the note: the rounds of
		// one pass fold into the newest line (repeat_count / first_timestamp) and
		// the 'finished' line stays a separate entry.
		$fold_key = '';
		if ( isset( $details['fold_key'] ) && '' !== (string) $details['fold_key'] ) {
			$fold_key = sanitize_key( (string) $details['fold_key'] );
		} elseif ( isset( $details['outcome'] ) && '' !== (string) $details['outcome'] ) {
			$fold_key = sanitize_key( (string) $details['outcome'] );
		}

		$entry['signature']       = '' !== $fold_key
			? md5( wp_json_encode( array( $entry['type'], $entry['status'], 'fold:' . $fold_key, $entry['warnings'] ) ) )
			: md5( wp_json_encode( array( $entry['type'], $entry['status'], $entry['notes'], $entry['warnings'] ) ) );
		$entry['repeat_count']    = 1;
		$entry['first_timestamp'] = $entry['timestamp'];

		$previous = isset( $logs[0] ) && is_array( $logs[0] ) ? $logs[0] : array();

		// The same message twice in a row (a round that copied nothing, a retry
		// that waits) folds instead of filling the history.
		if ( ! empty( $previous['signature'] ) && $previous['signature'] === $entry['signature'] ) {
			$entry['repeat_count'] = max( 1, absint( isset( $previous['repeat_count'] ) ? $previous['repeat_count'] : 1 ) ) + 1;

			if ( ! empty( $previous['first_timestamp'] ) ) {
				$entry['first_timestamp'] = $previous['first_timestamp'];
			} elseif ( ! empty( $previous['timestamp'] ) ) {
				$entry['first_timestamp'] = $previous['timestamp'];
			}

			$logs[0] = $entry;
		} else {
			array_unshift( $logs, $entry );
		}

		// OPT-3700: ONE cut for both writers of the journal. The per-type share
		// of Opti_Behavior_Smart_Cleanup_Service::trim_cleanup_logs() applies to
		// the background tasks too (a long purge no longer evicts the other
		// types). Plain slice only if the Free service is somehow unavailable.
		if ( class_exists( 'Opti_Behavior_Smart_Cleanup_Service' )
			&& method_exists( 'Opti_Behavior_Smart_Cleanup_Service', 'trim_cleanup_logs' ) ) {
			$logs = Opti_Behavior_Smart_Cleanup_Service::trim_cleanup_logs( $logs );
		} else {
			$logs = array_slice( $logs, 0, self::LOG_LIMIT );
		}

		update_option( self::LOG_OPTION, $logs, false );
	}

	/* ------------------------------------------------------------------ */
	/* Atomic lock (two cron runs at the same second must not both pass)  */
	/* ------------------------------------------------------------------ */

	/**
	 * Locks this PHP process owns: option name => value claim_lock() wrote.
	 *
	 * Only the round that took a lock may push its expiry further away. Without
	 * this, a round frozen for more than the lock lifetime (a slow query, a
	 * suspended process) woke up and extended the lock another round had taken
	 * over in the meantime, so two rounds worked on the same data.
	 *
	 * @var array<string,int>
	 */
	private static $owned_locks = array();

	/**
	 * Take a lock, atomically: add_option() fails when the row already exists,
	 * so only one of two simultaneous rounds gets it. An expired lock (a killed
	 * process) is taken over.
	 *
	 * @param string $name Option name of the lock.
	 * @param int    $ttl  Lifetime in seconds.
	 * @return bool True when this process owns the lock.
	 */
	public static function claim_lock( $name, $ttl ) {
		$name = (string) $name;
		$ttl  = max( 10, (int) $ttl );
		$now  = time();

		// add_option() is a single INSERT: concurrent callers cannot both win.
		if ( add_option( $name, $now + $ttl, '', 'no' ) ) {
			self::$owned_locks[ $name ] = $now + $ttl;
			return true;
		}

		$until = (int) get_option( $name, 0 );

		if ( $until > $now ) {
			return false;
		}

		// Expired: take it over, but only if nobody else did it first.
		if ( ! self::steal_lock( $name, $until, $now + $ttl ) ) {
			return false;
		}

		self::$owned_locks[ $name ] = $now + $ttl;

		return true;
	}

	/**
	 * Replace a lock value, only if it is still the expected one: an expired
	 * lock taken over, or the heartbeat of the round that owns it.
	 *
	 * @param string $name     Option name.
	 * @param int    $expected Value read before.
	 * @param int    $until    New value.
	 * @return bool
	 */
	private static function steal_lock( $name, $expected, $until ) {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->options ) ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $until,
				$name,
				(string) $expected
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 1 !== (int) $updated ) {
			return false;
		}

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		return true;
	}

	/**
	 * Push the expiry of a lock we own further away (heartbeat after a chunk):
	 * the lock stays short, so a crash frees it fast, without the round losing
	 * it while it works.
	 *
	 * Only the owner may do it: the UPDATE is conditional on the value this
	 * process wrote (same trick as steal_lock()). A round that lost its lock
	 * gets false and must stop without writing its state.
	 *
	 * @param string $name Option name of the lock.
	 * @param int    $ttl  Lifetime in seconds.
	 * @return bool True when this process still owns the lock.
	 */
	public static function touch_lock( $name, $ttl ) {
		$name = (string) $name;
		$ttl  = max( 10, (int) $ttl );

		if ( ! isset( self::$owned_locks[ $name ] ) ) {
			return false;
		}

		$expected = (int) self::$owned_locks[ $name ];
		$until    = time() + $ttl;

		// Same second, same lifetime: one second more, so the conditional UPDATE
		// really changes the row. MySQL reports the rows it CHANGED, and writing
		// the same value again would look like "the lock is not ours any more".
		if ( $until === $expected ) {
			++$until;
		}

		if ( ! self::steal_lock( $name, $expected, $until ) ) {
			unset( self::$owned_locks[ $name ] );
			return false;
		}

		self::$owned_locks[ $name ] = $until;

		return true;
	}

	/**
	 * True when a lock is held by a living round.
	 *
	 * @param string $name Option name of the lock.
	 * @return bool
	 */
	public static function lock_held( $name ) {
		$until = (int) get_option( (string) $name, 0 );

		return $until > time();
	}

	/**
	 * Release a lock.
	 *
	 * @param string $name Option name of the lock.
	 */
	public static function release_lock( $name ) {
		unset( self::$owned_locks[ (string) $name ] );

		delete_option( (string) $name );
	}

	/**
	 * Wait before the next try, after an error: 1, 5, 15 then 60 minutes.
	 *
	 * @param int $errors Failures in a row.
	 * @return int Seconds.
	 */
	public static function retry_delay( $errors ) {
		$steps = array( 60, 300, 900, 3600 );
		$index = max( 1, (int) $errors ) - 1;

		if ( $index >= count( $steps ) ) {
			$index = count( $steps ) - 1;
		}

		return (int) $steps[ $index ];
	}
}
