<?php
/**
 * Tracker Heartbeat — silent-kill detection for frontend tracking scripts.
 *
 * A page-optimizer/cache plugin (WP Rocket Combine JS, Autoptimize, etc.) can
 * merge or otherwise mangle a tracking script's source so it never executes,
 * with ZERO console errors and zero network requests — a completely silent
 * data-loss failure (see report.md Bug #3: Combine JS killed funnel-tracker.js
 * and ab-test-tracker.js while the site kept receiving normal page-view
 * traffic).
 *
 * This class detects that condition WITHOUT adding any new frontend code:
 * for each registered tracking module it compares "the module is enabled and
 * the site had traffic in the last 24h" (existing `optibehavior_pageviews`
 * table, populated by the always-on heatmap/page-view beacon) against "the
 * module's own event table received at least one row in the last 24h" using
 * data that already exists for every module (funnel/AB/heatmap tables here,
 * Pro's recording/errors/form-interaction tables via the same registry
 * pattern used by `opti_behavior_protected_scripts`).
 *
 * Extension point: `opti_behavior_tracker_modules` filter — Pro (or any
 * add-on) registers its own modules the same way it registers protected
 * scripts with Opti_Behavior_Optimizer_Compat.
 *
 * Constraints honored:
 * - No PII: only COUNT(*) aggregates and static module labels are ever read.
 * - Negligible overhead: at most one lightweight COUNT query per module, and
 *   only once per CHECK_INTERVAL (cached in a transient) — never per request.
 * - No notice spam: transient result cache + a dismiss action with a 7-day
 *   backoff (mirrors Opti_Behavior_Review_Banner's remind/hide pattern).
 * - Zero-traffic sites never alert: the whole check short-circuits when the
 *   site received no page views in the window, so a quiet site can't produce
 *   a false "tracker is dead" positive.
 *
 * @package opti-behavior
 * @since   1.7.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight COUNT(*) aggregates only, cached in a transient; all table names are constructed from $wpdb->prefix and hardcoded identifiers, no user input.
class Opti_Behavior_Tracker_Heartbeat {

	/**
	 * Singleton instance.
	 *
	 * @since 1.7.1
	 * @var Opti_Behavior_Tracker_Heartbeat|null
	 */
	private static $instance = null;

	/**
	 * Double-registration guard.
	 *
	 * @since 1.7.1
	 * @var bool
	 */
	private static $booted = false;

	/** Transient key caching the last computed mismatch list. */
	const TRANSIENT_RESULT = 'opti_behavior_heartbeat_result';

	/** How often the (cheap but non-free) DB comparison is recomputed. */
	const CHECK_INTERVAL = 6 * HOUR_IN_SECONDS;

	/** Lookback window used for both the traffic and the per-module counts. */
	const WINDOW_SECONDS = DAY_IN_SECONDS;

	/** Option storing the "don't show again until" unix timestamp. */
	const OPTION_DISMISSED_UNTIL = 'opti_behavior_heartbeat_dismissed_until';

	/** How long a dismissal silences the notice for. */
	const DISMISS_BACKOFF = 7 * DAY_IN_SECONDS;

	/** admin-post action name used by the dismiss link. */
	const ACTION_NAME = 'opti_behavior_heartbeat_dismiss';

	/** Nonce action name for the dismiss link. */
	const NONCE_ACTION = 'opti_behavior_heartbeat_dismiss';

	/**
	 * Documentation link shown in the notice.
	 *
	 * Points at the "tracking not working" checklist (verified HTTP 200 on
	 * 2026-10-03): Setup check, cache, consent, spam, excluded IPs, WP-Cron,
	 * debug. Also the help link of the Setup check rows (Setup_Guide).
	 * /support/ redirects to the contact form, so it is not a help page.
	 */
	const DOC_URL = 'https://optiuser.com/docs/tracking-not-working-checklist/';

	/**
	 * Collection test (OPT-1943): last result, autoload no.
	 * { at, page (HTTP code, 0 = no answer), scripts { key: yes|no|na }, reception ok|failed }.
	 */
	const OPTION_PROBE = 'opti_behavior_heartbeat_probe';

	/** admin-post action of the "Test collection" button. */
	const PROBE_ACTION = 'opti_behavior_heartbeat_probe';

	/** Single WP-Cron event: the test run in the background when a module is quiet. */
	const PROBE_CRON = 'opti_behavior_heartbeat_probe_run';

	/** admin-ajax action answered to a visitor (the reception test posts to it). */
	const PING_ACTION = 'opti_behavior_collect_ping';

	/** Answer of the ping: the reception test passes only when it comes back. */
	const PING_ANSWER = 'ob-collect-ok';

	/** A test older than this says nothing any more. */
	const PROBE_MAX_AGE = 2 * DAY_IN_SECONDS;

	/**
	 * What Free knows of each module (OPT-1943), Pro ones included so an older
	 * Pro needs no change: table + date column of its events (history), file
	 * name of its tracker, and whether that tracker is on every page (a
	 * missing script then means it is blocked; funnel / A/B trackers load
	 * only where a funnel or a test runs).
	 */
	const KNOWN = array(
		'funnel'            => array( 'opti_behavior_funnel_tracking', 'last_activity', 'funnel-tracker', false ),
		'ab_test'           => array( 'optibehavior_ab_impressions', 'created_at', 'ab-test-tracker', false ),
		'heatmap'           => array( 'optibehavior_events', 'insert_at', 'opti-behavior-heatmap-simple', true ),
		'session_recording' => array( 'optibehavior_recordings', 'start_time', 'session-recorder', true ),
		'errors_tracking'   => array( 'optibehavior_errors', 'occurred_at', 'errors-tracker', true ),
		'form_analytics'    => array( 'optibehavior_form_interactions', 'created_at', 'form-analytics-tracker', true ),
	);

	/**
	 * Per-request cache of the resolved module registry.
	 *
	 * @since 1.7.1
	 * @var array|null
	 */
	private $modules = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @since 1.7.1
	 * @return Opti_Behavior_Tracker_Heartbeat
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Bootstrap once. Idempotent.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public static function init() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		self::instance()->register_hooks();
	}

	/**
	 * Private constructor — use init()/instance().
	 *
	 * @since 1.7.1
	 */
	private function __construct() {}

	/**
	 * Register admin-only hooks. No frontend hooks are added at all.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	private function register_hooks() {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_' . self::ACTION_NAME, array( $this, 'handle_dismiss' ) );
		add_action( 'admin_post_' . self::PROBE_ACTION, array( $this, 'handle_probe' ) );
		add_action( self::PROBE_CRON, array( $this, 'run_probe' ) );
		add_action( 'wp_ajax_nopriv_' . self::PING_ACTION, array( __CLASS__, 'answer_ping' ) );
		add_action( 'wp_ajax_' . self::PING_ACTION, array( __CLASS__, 'answer_ping' ) );
	}

	// -------------------------------------------------------------------------
	// Module registry
	// -------------------------------------------------------------------------

	/**
	 * Resolve the module registry (lazy, cached per request).
	 *
	 * Merges Free's built-in modules (funnel, A/B testing, heatmap) through
	 * the `opti_behavior_tracker_modules` filter so Pro can contribute its own
	 * (session recording, errors tracking, form analytics) — same extension
	 * pattern as `opti_behavior_protected_scripts`.
	 *
	 * Each module is:
	 * array {
	 *     @type string   $key         Unique module key (for logging/testing).
	 *     @type string   $label       Human-readable label shown in the notice.
	 *     @type callable $is_enabled  bool fn(): whether the module is currently
	 *                                 active (and entitled, for Pro modules) —
	 *                                 disabled modules are never flagged.
	 *     @type callable $event_count int fn( string $since_mysql_datetime ):
	 *                                 COUNT(*) of the module's own events since
	 *                                 the given cutoff.
	 * }
	 *
	 * @since 1.7.1
	 * @return array[]
	 */
	private function get_modules() {
		if ( null !== $this->modules ) {
			return $this->modules;
		}

		$defaults = $this->default_modules();

		/**
		 * Filter the registry of tracker modules checked for silent failures.
		 *
		 * @since 1.7.1
		 * @param array[] $defaults Free's built-in module descriptors.
		 */
		$registry = apply_filters( 'opti_behavior_tracker_modules', $defaults );

		$this->modules = $this->normalize_modules( $registry );

		return $this->modules;
	}

	/**
	 * Free's built-in module descriptors.
	 *
	 * @since 1.7.1
	 * @return array[]
	 */
	private function default_modules() {
		return array(
			array(
				'key'         => 'funnel',
				'label'       => __( 'Funnel Tracking', 'opti-behavior' ),
				'is_enabled'  => array( $this, 'funnel_enabled' ),
				'event_count' => array( $this, 'funnel_event_count' ),
			),
			array(
				'key'         => 'ab_test',
				'label'       => __( 'A/B Testing', 'opti-behavior' ),
				'is_enabled'  => array( $this, 'ab_test_enabled' ),
				'event_count' => array( $this, 'ab_test_event_count' ),
			),
			array(
				'key'         => 'heatmap',
				'label'       => __( 'Heatmap Tracking', 'opti-behavior' ),
				'is_enabled'  => '__return_true',
				'event_count' => array( $this, 'heatmap_event_count' ),
			),
		);
	}

	/**
	 * Validate/normalize a (possibly filter-mangled) module registry.
	 *
	 * @since 1.7.1
	 * @param mixed $registry Raw registry from the filter.
	 * @return array[] Only well-formed module descriptors.
	 */
	private function normalize_modules( $registry ) {
		if ( ! is_array( $registry ) ) {
			return array();
		}

		$valid = array();
		foreach ( $registry as $module ) {
			if ( ! is_array( $module ) ) {
				continue;
			}
			if ( empty( $module['key'] ) || empty( $module['label'] ) ) {
				continue;
			}
			if ( ! isset( $module['is_enabled'] ) || ! is_callable( $module['is_enabled'] ) ) {
				continue;
			}
			if ( ! isset( $module['event_count'] ) || ! is_callable( $module['event_count'] ) ) {
				continue;
			}
			$valid[] = $module;
		}

		return $valid;
	}

	// -------------------------------------------------------------------------
	// Free module callbacks
	// -------------------------------------------------------------------------

	/**
	 * Whether at least one Funnel is Active.
	 *
	 * @since 1.7.1
	 * @return bool
	 */
	public function funnel_enabled() {
		global $wpdb;
		$table = Opti_Behavior_DB::table( 'opti_behavior_funnels' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table name from $wpdb->prefix; no dynamic values.
		return (int) Opti_Behavior_DB::db()->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'active'" ) > 0;
	}

	/**
	 * Count funnel-tracking rows (entries or step progressions) since cutoff.
	 *
	 * @since 1.7.1
	 * @param string $since MySQL datetime cutoff.
	 * @return int
	 */
	public function funnel_event_count( $since ) {
		global $wpdb;
		$table = Opti_Behavior_DB::table( 'opti_behavior_funnel_tracking' );
		return (int) Opti_Behavior_DB::db()->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table name from $wpdb->prefix; values bound via prepare().
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE entry_time >= %s OR last_activity >= %s", $since, $since )
		);
	}

	/**
	 * Whether at least one A/B test is Running.
	 *
	 * @since 1.7.1
	 * @return bool
	 */
	public function ab_test_enabled() {
		if ( class_exists( 'Opti_Behavior_AB_Test_Database' ) ) {
			return Opti_Behavior_AB_Test_Database::get_running_tests_count() > 0;
		}
		return false;
	}

	/**
	 * Count A/B impressions (visitor exposures) since cutoff.
	 *
	 * @since 1.7.1
	 * @param string $since MySQL datetime cutoff.
	 * @return int
	 */
	public function ab_test_event_count( $since ) {
		global $wpdb;
		$table = Opti_Behavior_DB::table( 'ab_impressions' );
		return (int) Opti_Behavior_DB::db()->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table name from $wpdb->prefix; value bound via prepare().
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $since )
		);
	}

	/**
	 * Heatmap tracking has no dedicated on/off toggle in Free — it is a core
	 * always-on feature, so it is always considered "enabled".
	 *
	 * @since 1.7.1
	 * @return bool
	 */
	public function heatmap_enabled() {
		return true;
	}

	/**
	 * Count heatmap click/interaction events since cutoff.
	 *
	 * @since 1.7.1
	 * @param string $since MySQL datetime cutoff.
	 * @return int
	 */
	public function heatmap_event_count( $since ) {
		global $wpdb;
		$table = Opti_Behavior_DB::table( 'events' );
		return (int) Opti_Behavior_DB::db()->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table name from $wpdb->prefix; value bound via prepare().
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE insert_at >= %s", $since )
		);
	}

	// -------------------------------------------------------------------------
	// Traffic denominator
	// -------------------------------------------------------------------------

	/**
	 * Count page views since cutoff — the "did the site have traffic at all"
	 * denominator shared by every module, so a quiet site never false-positives.
	 *
	 * @since 1.7.1
	 * @param string $since MySQL datetime cutoff.
	 * @return int
	 */
	public static function traffic_count( $since ) {
		global $wpdb;
		$table = Opti_Behavior_DB::table( 'pageviews' );
		return (int) Opti_Behavior_DB::db()->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table name from $wpdb->prefix; value bound via prepare().
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE view_time >= %s", $since )
		);
	}

	// -------------------------------------------------------------------------
	// Evaluation
	// -------------------------------------------------------------------------

	/**
	 * Run the comparison for every enabled module using the real (wall-clock)
	 * lookback window.
	 *
	 * @since 1.7.1
	 * @return string[] Labels of modules that look silently dead, or empty.
	 */
	public function evaluate() {
		$since_ts = current_time( 'timestamp' ) - self::WINDOW_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- window arithmetic against site-local `current_time( 'mysql' )` columns, not a nonce/cache-buster.
		$since    = gmdate( 'Y-m-d H:i:s', $since_ts );

		return $this->evaluate_since( $since );
	}

	/**
	 * Run the comparison for every enabled module against an injected cutoff.
	 *
	 * Split out of evaluate() solely so tests can supply a deterministic
	 * cutoff (e.g. a near-future timestamp to simulate "zero events since
	 * X") without depending on real wall-clock traffic. Production code
	 * always goes through evaluate().
	 *
	 * @since 1.7.1
	 * @param string $since MySQL datetime cutoff.
	 * @return string[] Labels of modules that look silently dead, or empty.
	 */
	public function evaluate_since( $since ) {
		// No traffic at all in the window: never alert (can't distinguish
		// "tracker dead" from "nobody visited"), per plan requirement.
		if ( self::traffic_count( $since ) <= 0 ) {
			return array();
		}

		$mismatches = array();
		foreach ( $this->get_modules() as $module ) {
			if ( ! call_user_func( $module['is_enabled'] ) ) {
				continue;
			}
			$count = (int) call_user_func( $module['event_count'], $since );
			if ( $count <= 0 ) {
				$mismatches[] = $module['label'];
			}
		}

		return $mismatches;
	}

	/**
	 * Evaluate with a transient cache so the DB comparison runs at most once
	 * per CHECK_INTERVAL regardless of admin traffic.
	 *
	 * Public: the "How it works" setup check reads it.
	 *
	 * @since 1.7.1
	 * @return string[]
	 */
	public function get_cached_mismatches() {
		$cached = get_transient( self::TRANSIENT_RESULT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$mismatches = $this->evaluate();
		set_transient( self::TRANSIENT_RESULT, $mismatches, self::CHECK_INTERVAL );

		// A quiet module is only a suspicion (OPT-1943): test the collection
		// in the background, never during the admin request.
		if ( $mismatches && null === self::get_probe() && ! wp_next_scheduled( self::PROBE_CRON ) ) {
			wp_schedule_single_event( time(), self::PROBE_CRON );
		}

		return $mismatches;
	}

	// -------------------------------------------------------------------------
	// Collection diagnosis (OPT-1943): a suspicion is not a failure.
	// -------------------------------------------------------------------------

	/**
	 * Diagnosis of every quiet module, 4 separate facts each.
	 *
	 * @since 1.10.0
	 * @return array[] { key, label, last_event (site-local datetime, '' = never),
	 *                   recent (events in 24 h), script yes|no|na|untested,
	 *                   reception ok|failed|untested, state blocked|quiet }.
	 */
	public function get_diagnosis() {
		$labels = $this->get_cached_mismatches();
		if ( empty( $labels ) ) {
			return array();
		}
		$probe = self::get_probe();
		$rows  = array();
		foreach ( $this->get_modules() as $module ) {
			if ( ! in_array( $module['label'], $labels, true ) ) {
				continue;
			}
			$rows[] = self::diagnose(
				$module['key'],
				$module['label'],
				$this->last_event( $module ),
				$probe
			);
		}

		return $rows;
	}

	/**
	 * One module (pure): blocked only when the test saw its script missing
	 * or the reception refused; else a quiet module (no visitor used it).
	 *
	 * @since 1.10.0
	 * @param string     $key        Module key.
	 * @param string     $label      Module label.
	 * @param string     $last_event Last event, site-local datetime ('' = none).
	 * @param array|null $probe      get_probe() result.
	 * @return array
	 */
	public static function diagnose( $key, $label, $last_event, $probe ) {
		$script    = 'untested';
		$reception = 'untested';
		if ( is_array( $probe ) ) {
			$script    = isset( $probe['scripts'][ $key ] ) ? (string) $probe['scripts'][ $key ] : 'na';
			$reception = isset( $probe['reception'] ) ? (string) $probe['reception'] : 'untested';
		}

		return array(
			'key'        => (string) $key,
			'label'      => (string) $label,
			'last_event' => (string) $last_event,
			'recent'     => 0,
			'script'     => $script,
			'reception'  => $reception,
			'state'      => ( 'no' === $script || 'failed' === $reception ) ? 'blocked' : 'quiet',
		);
	}

	/**
	 * Labels of the modules whose block is confirmed by the test.
	 *
	 * @since 1.10.0
	 * @return string[]
	 */
	public function get_confirmed_blocks() {
		$labels = array();
		foreach ( $this->get_diagnosis() as $row ) {
			if ( 'blocked' === $row['state'] ) {
				$labels[] = $row['label'];
			}
		}

		return $labels;
	}

	/**
	 * Date of the module's newest event (history), '' when none or unknown.
	 * Newest row by primary key: no scan of a big events table.
	 *
	 * @since 1.10.0
	 * @param array $module Module descriptor.
	 * @return string Site-local datetime.
	 */
	private function last_event( $module ) {
		if ( isset( $module['last_event'] ) && is_callable( $module['last_event'] ) ) {
			return (string) call_user_func( $module['last_event'] );
		}
		if ( ! isset( self::KNOWN[ $module['key'] ] ) ) {
			return '';
		}
		global $wpdb;
		list( $table, $column ) = self::KNOWN[ $module['key'] ];
		$table                  = esc_sql( $wpdb->prefix . $table );
		$column                 = esc_sql( $column );
		$suppress               = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Hard-coded plugin table and column names from $wpdb->prefix, escaped above; no dynamic values.
		$last = Opti_Behavior_DB::db_for( $table )->get_var( "SELECT {$column} FROM {$table} ORDER BY id DESC LIMIT 1" );
		$wpdb->suppress_errors( $suppress );

		return $last ? (string) $last : '';
	}

	/**
	 * Last collection test, null when none or older than PROBE_MAX_AGE.
	 *
	 * @since 1.10.0
	 * @return array|null
	 */
	public static function get_probe() {
		$probe = get_option( self::OPTION_PROBE, null );
		if ( ! is_array( $probe ) || empty( $probe['at'] ) || (int) $probe['at'] < time() - self::PROBE_MAX_AGE ) {
			return null;
		}

		return $probe;
	}

	/**
	 * Collection test, as a visitor: (1) the home page served without any
	 * cookie (page cache included) carries each tracker, (2) admin-ajax, where
	 * every tracker sends, answers a visitor. Stores and returns the result.
	 *
	 * @since 1.10.0
	 * @return array
	 */
	public function run_probe() {
		$args = array(
			'timeout'     => 10,
			'redirection' => 3,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter of loopback requests.
			'cookies'     => array(),
			'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 Opti-Behavior-Check',
		);
		$page = wp_remote_get( home_url( '/' ), $args );
		$code = is_wp_error( $page ) ? 0 : (int) wp_remote_retrieve_response_code( $page );
		$html = ( $code >= 200 && $code < 400 ) ? (string) wp_remote_retrieve_body( $page ) : '';
		$ping = wp_remote_post( admin_url( 'admin-ajax.php' ), $args + array( 'body' => array( 'action' => self::PING_ACTION ) ) );

		$probe = array(
			'at'        => time(),
			'page'      => $code,
			'scripts'   => self::scripts_seen( '' === $html ? null : $html, wp_list_pluck( $this->get_modules(), 'key' ) ),
			'reception' => ( ! is_wp_error( $ping ) && 200 === (int) wp_remote_retrieve_response_code( $ping ) && false !== strpos( (string) wp_remote_retrieve_body( $ping ), self::PING_ANSWER ) ) ? 'ok' : 'failed',
		);
		update_option( self::OPTION_PROBE, $probe, false );

		return $probe;
	}

	/**
	 * Which trackers the page carries (pure). yes = file named in the page;
	 * no = absent although it loads on every page; na = absent, but it loads
	 * only where a funnel / a test runs, or the module is unknown, or the
	 * page could not be read (null).
	 *
	 * @since 1.10.0
	 * @param string|null $html Page HTML, null = not read.
	 * @param string[]    $keys Module keys.
	 * @return array key => yes|no|na
	 */
	public static function scripts_seen( $html, $keys ) {
		$seen = array();
		foreach ( $keys as $key ) {
			if ( null === $html || ! isset( self::KNOWN[ $key ] ) ) {
				$seen[ $key ] = 'na';
				continue;
			}
			if ( false !== stripos( $html, self::KNOWN[ $key ][2] ) ) {
				$seen[ $key ] = 'yes';
			} else {
				$seen[ $key ] = self::KNOWN[ $key ][3] ? 'no' : 'na';
			}
		}

		return $seen;
	}

	/**
	 * Visitor end of the reception test.
	 *
	 * @since 1.10.0
	 * @return void
	 */
	public static function answer_ping() {
		wp_send_json_success( self::PING_ANSWER );
	}

	/**
	 * "Test collection" button: runs the test now, back to the screen.
	 *
	 * @since 1.10.0
	 * @return void
	 */
	public function handle_probe() {
		check_admin_referer( self::PROBE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to perform this action.', 'opti-behavior' ),
				esc_html__( 'Unauthorized', 'opti-behavior' ),
				array( 'response' => 403 )
			);
		}
		$this->run_probe();
		$redirect_url = wp_get_referer();
		wp_safe_redirect( $redirect_url ? $redirect_url : admin_url() );
		exit;
	}

	/**
	 * Address of the "Test collection" button.
	 *
	 * @since 1.10.0
	 * @return string
	 */
	public static function probe_url() {
		return wp_nonce_url( add_query_arg( array( 'action' => self::PROBE_ACTION ), admin_url( 'admin-post.php' ) ), self::PROBE_ACTION );
	}

	/**
	 * The 4 facts of a module in one line (plain text).
	 *
	 * @since 1.10.0
	 * @param array $row diagnose() row.
	 * @return string
	 */
	public static function diagnosis_text( $row ) {
		$last    = '' === $row['last_event'] ? __( 'never', 'opti-behavior' ) : date_i18n( get_option( 'date_format' ), strtotime( $row['last_event'] ) );
		$scripts = array(
			'yes'      => __( 'yes', 'opti-behavior' ),
			'no'       => __( 'no', 'opti-behavior' ),
			'na'       => __( 'not on the home page', 'opti-behavior' ),
			'untested' => __( 'not tested yet', 'opti-behavior' ),
		);
		$tests   = array(
			'ok'       => __( 'OK', 'opti-behavior' ),
			'failed'   => __( 'failed', 'opti-behavior' ),
			'untested' => __( 'not tested yet', 'opti-behavior' ),
		);

		return sprintf(
			/* translators: 1: module name, 2: date of its last event (or "never"), 3: tracker seen on the page (yes / no / …), 4: result of the reception test, 5: events in the last 24 hours. */
			__( '%1$s — last event: %2$s · script on the page: %3$s · reception test: %4$s · last 24 h: %5$s events.', 'opti-behavior' ),
			$row['label'],
			$last,
			isset( $scripts[ $row['script'] ] ) ? $scripts[ $row['script'] ] : $scripts['na'],
			isset( $tests[ $row['reception'] ] ) ? $tests[ $row['reception'] ] : $tests['untested'],
			number_format_i18n( (int) $row['recent'] )
		);
	}

	// -------------------------------------------------------------------------
	// Culprit optimizer detection (best-effort — for notice copy only, never
	// affects whether the notice fires).
	// -------------------------------------------------------------------------

	/**
	 * Detect the most likely active optimizer/cache plugin, for notice copy.
	 *
	 * Kept for backwards compatibility: returns only the FIRST detected
	 * plugin (or '' when none). New callers should prefer
	 * detect_culprit_plugins(), which returns every active optimizer so the
	 * notice can name all of them on multi-optimizer sites.
	 *
	 * @since 1.7.1
	 * @return string Human-readable plugin name, or '' if none detected.
	 */
	public function detect_culprit_plugin() {
		$culprits = $this->detect_culprit_plugins();
		return $culprits ? $culprits[0] : '';
	}

	/**
	 * Detect ALL active optimizer/cache plugins, for notice copy.
	 *
	 * Dual detection per plugin, either signal suffices:
	 *  1. Runtime marker (version constant / main class) — WP Rocket
	 *     (`WP_ROCKET_VERSION`) and LiteSpeed Cache (`LSCWP_V`) verified
	 *     against plugin sources in this install; the rest are each plugin's
	 *     well-known stable marker. Plugins with no stable public runtime
	 *     marker rely on basename detection alone.
	 *  2. Plugin basename present in the `active_plugins` option (plus
	 *     network-activated plugins on multisite) — canonical WordPress.org
	 *     directory slugs, stable public identifiers that do not require
	 *     source verification. This makes detection robust even if a plugin
	 *     renames an internal constant/class.
	 * On a false/missed detection the notice simply falls back to a generic
	 * "a caching or optimization plugin" phrase — detection is cosmetic, not
	 * load-bearing.
	 *
	 * @since 1.7.1
	 * @return string[] Human-readable plugin names, empty array if none detected.
	 */
	public function detect_culprit_plugins() {
		// label => array( marker-callback, plugin basename(s) — string or array ).
		$checks = array(
			'WP Rocket'            => array(
				static function () {
					return defined( 'WP_ROCKET_VERSION' );
				},
				'wp-rocket/wp-rocket.php',
			),
			'LiteSpeed Cache'      => array(
				static function () {
					return defined( 'LSCWP_V' );
				},
				'litespeed-cache/litespeed-cache.php',
			),
			'Autoptimize'          => array(
				static function () {
					return class_exists( 'autoptimizeMain' );
				},
				'autoptimize/autoptimize.php',
			),
			'SiteGround Optimizer' => array(
				static function () {
					return class_exists( 'SiteGround_Optimizer\Loader\Loader' );
				},
				'sg-cachepress/sg-cachepress.php',
			),
			'Perfmatters'          => array(
				static function () {
					return defined( 'PERFMATTERS_VERSION' );
				},
				'perfmatters/perfmatters.php',
			),
			'WP-Optimize'          => array(
				static function () {
					return class_exists( 'WP_Optimize' );
				},
				'wp-optimize/wp-optimize.php',
			),
			'Jetpack Boost'        => array(
				static function () {
					return class_exists( 'Automattic\Jetpack_Boost\Jetpack_Boost' );
				},
				'jetpack-boost/jetpack-boost.php',
			),
			'W3 Total Cache'       => array(
				static function () {
					return defined( 'W3TC_VERSION' );
				},
				'w3-total-cache/w3-total-cache.php',
			),
			'Breeze'               => array(
				static function () {
					return defined( 'BREEZE_VERSION' );
				},
				'breeze/breeze.php',
			),
			'FlyingPress'          => array(
				static function () {
					return defined( 'FLYING_PRESS_VERSION' );
				},
				'flying-press/flying-press.php',
			),
			'WP Fastest Cache'     => array(
				static function () {
					return class_exists( 'WpFastestCache' );
				},
				'wp-fastest-cache/wpFastestCache.php',
			),
			'WP Super Cache'       => array(
				static function () {
					return defined( 'WPCACHEHOME' );
				},
				'wp-super-cache/wp-cache.php',
			),
			'Cache Enabler'        => array(
				static function () {
					return class_exists( 'Cache_Enabler' );
				},
				'cache-enabler/cache-enabler.php',
			),
			'Hummingbird'          => array(
				static function () {
					return defined( 'WPHB_VERSION' );
				},
				// Free (wp.org) and Pro (WPMU DEV) folder names.
				array( 'hummingbird-performance/wp-hummingbird.php', 'wp-hummingbird/wp-hummingbird.php' ),
			),
			'Swift Performance'    => array(
				static function () {
					return class_exists( 'Swift_Performance' ) || class_exists( 'Swift_Performance_Lite' );
				},
				// Lite (wp.org) and Pro folder names.
				array( 'swift-performance-lite/performance.php', 'swift-performance/performance.php' ),
			),
			'NitroPack'            => array(
				static function () {
					return defined( 'NITROPACK_VERSION' );
				},
				'nitropack/main.php',
			),
			'Asset CleanUp'        => array(
				static function () {
					return defined( 'WPACU_PLUGIN_VERSION' );
				},
				'wp-asset-clean-up/wpacu.php',
			),
			'Speed Booster Pack'   => array(
				static function () {
					return defined( 'SBP_VERSION' );
				},
				'speed-booster-pack/speed-booster-pack.php',
			),
			// No stable public runtime marker documented for the two below —
			// basename detection alone (dual-detection degrades gracefully).
			'Flying Scripts'       => array(
				static function () {
					return false;
				},
				'flying-scripts/flying-scripts.php',
			),
			'WP Meteor'            => array(
				static function () {
					return false;
				},
				'wp-meteor/wp-meteor.php',
			),
		);

		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$network_active = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active_plugins = array_merge( $active_plugins, array_keys( $network_active ) );
		}

		$detected = array();
		foreach ( $checks as $label => $check ) {
			$basenames = is_array( $check[1] ) ? $check[1] : array( $check[1] );
			if ( call_user_func( $check[0] ) || array_intersect( $basenames, $active_plugins ) ) {
				$detected[] = $label;
			}
		}

		return $detected;
	}

	// -------------------------------------------------------------------------
	// Admin notice
	// -------------------------------------------------------------------------

	/**
	 * Whether the notice is currently suppressed by a prior dismissal.
	 *
	 * Factored out (rather than inlined in render_notice()) so the backoff
	 * behaviour is directly unit-testable without needing an admin request.
	 *
	 * @since 1.7.1
	 * @return bool
	 */
	public static function is_dismissed() {
		return (int) get_option( self::OPTION_DISMISSED_UNTIL, 0 ) > time();
	}

	/**
	 * Render the dismissible admin notice when a mismatch is detected.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function render_notice() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( self::is_dismissed() ) {
			return;
		}

		// Only a block confirmed by the collection test (OPT-1943): a module
		// without events on a quiet site is said in the Setup check, not here.
		$mismatches = $this->get_confirmed_blocks();
		if ( empty( $mismatches ) ) {
			return;
		}

		$culprits    = $this->detect_culprit_plugins();
		$module_list = implode( ', ', array_map( 'sanitize_text_field', $mismatches ) );

		$dismiss_url = wp_nonce_url(
			add_query_arg(
				array( 'action' => self::ACTION_NAME ),
				admin_url( 'admin-post.php' )
			),
			self::NONCE_ACTION
		);
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'Opti-Behavior: tracking may be silently blocked', 'opti-behavior' ); ?></strong>
			</p>
			<p>
				<?php
				if ( count( $culprits ) > 1 ) {
					printf(
						/* translators: 1: comma-separated list of module labels, 2: comma-separated list of detected optimizer/cache plugin names. */
						esc_html__( 'Your site received visitors in the last 24 hours, but %1$s recorded zero events in that time. This usually means one of your caching or optimization plugins (%2$s) is stripping or merging the tracking script before it can run — with no visible error.', 'opti-behavior' ),
						'<strong>' . esc_html( $module_list ) . '</strong>',
						'<strong>' . esc_html( implode( ', ', $culprits ) ) . '</strong>'
					);
				} else {
					$culprit = $culprits ? $culprits[0] : __( 'a caching or optimization plugin', 'opti-behavior' );
					printf(
						/* translators: 1: comma-separated list of module labels, 2: likely optimizer/cache plugin name. */
						esc_html__( 'Your site received visitors in the last 24 hours, but %1$s recorded zero events in that time. This usually means %2$s is stripping or merging the tracking script before it can run — with no visible error.', 'opti-behavior' ),
						'<strong>' . esc_html( $module_list ) . '</strong>',
						'<strong>' . esc_html( $culprit ) . '</strong>'
					);
				}
				?>
			</p>
			<?php foreach ( $this->get_diagnosis() as $row ) : ?>
				<?php if ( 'blocked' === $row['state'] ) : ?>
					<p><small><?php echo esc_html( self::diagnosis_text( $row ) ); ?></small></p>
				<?php endif; ?>
			<?php endforeach; ?>
			<p>
				<a href="<?php echo esc_url( self::DOC_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Learn how to fix this', 'opti-behavior' ); ?>
				</a>
				&nbsp;|&nbsp;
				<a href="<?php echo esc_url( $dismiss_url ); ?>">
					<?php esc_html_e( 'Dismiss for 7 days', 'opti-behavior' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle the "Dismiss for 7 days" admin-post action.
	 *
	 * @since 1.7.1
	 * @return void
	 */
	public function handle_dismiss() {
		check_admin_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to perform this action.', 'opti-behavior' ),
				esc_html__( 'Unauthorized', 'opti-behavior' ),
				array( 'response' => 403 )
			);
		}

		update_option( self::OPTION_DISMISSED_UNTIL, (string) ( time() + self::DISMISS_BACKOFF ), false );

		$redirect_url = wp_get_referer();
		if ( ! $redirect_url ) {
			$redirect_url = admin_url();
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}
}
