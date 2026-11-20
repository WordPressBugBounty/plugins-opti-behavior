<?php
/**
 * Smart Insights: real preview of the locked Page X-Ray tab.
 *
 * Without Pro the Page X-Ray tab shows the three most visited pages of the
 * period with a health score and the headline of their first problem, built
 * from the data the free plugin collects (visits, bounce, scroll depth,
 * clicks, funnels). The full report (why, what to do, recordings, the other
 * problems, the other pages) stays in Pro.
 *
 * The score uses the SAME formula as the Pro dossier, restricted to the
 * problem types Free can measure: on a page whose only problems are of these
 * types, the preview and the dossier show the same score.
 *
 * @package OptiBehavior
 * @since   1.10.0.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Smart_Insights_Page_Preview {

	/**
	 * Cache lifetime, same as the Pro tab (CACHE_TTL).
	 */
	const CACHE_TTL    = 600;
	const CACHE_PREFIX = 'opti_behavior_si_preview_';
	// Part of the cache key: bump when the stored shape or a rule changes.
	const DATA_VERSION = 1;

	/**
	 * Pages shown, and the visits a page needs to be shown.
	 */
	const MAX_PAGES  = 3;
	const MIN_VISITS = 20;
	// Top rows read before URL variants are folded and archives dropped.
	const CANDIDATES = 40;

	/**
	 * Time budget (ms) the WHOLE preview may hold the MySQL connection.
	 *
	 * OPT-3492: on a big install (4.4 M pageviews) the preview queries ran past
	 * 18 min, so wp-admin > Smart Insights never answered — the preview is built
	 * at render time by the locked Page X-Ray tab. As in Traffic (OPT-3393) the
	 * budget cannot make a query fast, it turns an endless page into a handled
	 * answer: the screen serves the last preview it managed to compute, or the
	 * empty state, and never caches an incomplete result.
	 *
	 * @since 1.11.1
	 */
	const SQL_BUDGET_MS = 10000;

	/**
	 * Cron hook that builds the preview out of the screen (OPT-3550).
	 *
	 * On a 3.6 GB `pageviews` table the list query needs more than the screen's
	 * 10 s budget (measured 78 s over 2.2 M views of the period), so the screen
	 * can only say "not counted yet" and hand the work to a background pass that
	 * runs unbudgeted and fills the cache. Next load reads the cache in ms.
	 */
	const WARM_HOOK = 'opti_behavior_si_preview_warm';

	/**
	 * How long the "a background pass is on it" marker lives.
	 *
	 * Long enough for the pass to finish on a huge table, short enough that a
	 * lost cron event does not block the next try for ever.
	 */
	const WARMING_TTL = 900;

	/**
	 * Start of the current build (microtime), 0 when no build is running.
	 *
	 * @var float
	 */
	private static $budget_start = 0.0;

	/**
	 * True when a query of the current build was cut by the budget.
	 *
	 * @var bool
	 */
	private static $budget_hit = false;

	/**
	 * Previews already built in this request, by cache key.
	 *
	 * The screen asks for the preview twice (the tab and its print header). An
	 * answer the budget cut is not cached, so without this the second call
	 * would start the whole build again (OPT-3492).
	 *
	 * @var array
	 */
	private static $memo = array();

	// Must match Pro Page_Xray: CLUSTER_OTHERS_SHARE, MIN_SESSIONS_BEHAVIOUR, CLICK_EVENTS, ROW_MIN_CLICKS.
	const CLUSTER_OTHERS_SHARE   = 0.25;
	const MIN_SESSIONS_BEHAVIOUR = 20;
	const CLICK_EVENTS           = '16, 17';
	const ROW_MIN_CLICKS         = 10;

	/**
	 * Problem types Free can measure alone, with their score weight.
	 * Must match Pro get_types() (same weights) for these types.
	 *
	 * @return array type => weight.
	 */
	public static function get_types() {
		return array(
			'funnel_drop'      => 25,
			'high_bounce'      => 20,
			'clicks_on_static' => 15,
			'low_scroll'       => 10,
		);
	}

	/**
	 * Root-cause cluster of a type. Must match Pro get_clusters() for the
	 * types of get_types(); a type outside a cluster is its own cluster.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function cluster_of( $type ) {
		$clusters = array(
			'low_scroll'       => 'goal',
			'clicks_on_static' => 'clicks',
		);

		return isset( $clusters[ $type ] ) ? $clusters[ $type ] : (string) $type;
	}

	/**
	 * Drop the cached previews when the Smart Insights rules change.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'opti_behavior_smart_insights_rules_upgraded', array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Delete every cached preview.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$memo = array();
		if ( function_exists( 'opti_behavior_delete_transients_by_prefix' ) ) {
			opti_behavior_delete_transients_by_prefix( array( self::CACHE_PREFIX ) );
		}
	}

	/**
	 * The preview: at most MAX_PAGES pages with at least MIN_VISITS visits,
	 * most visited first.
	 *
	 * @param array $args `period`, `start_date`, `end_date`, `exclude_spam`.
	 * @return array { pages: [ { page_id, title, path, sessions, score, health, provisional, top_title } ], range: { from, to } }
	 */
	public static function get_preview( $args = array() ) {
		$context = self::build_context( $args );
		$key     = self::cache_key( $args );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['pages'] ) ) {
			self::$memo[ $key ] = $cached;

			return $cached;
		}

		// OPT-3550: a background pass is already counting this period. Never run
		// the same minutes-long aggregate behind it (the QA load test saw the
		// same query started three times by three screens): say "not counted
		// yet", or serve the last complete copy if there is one.
		if ( ! self::is_background() && get_transient( $key . '_warming' ) ) {
			$answer             = self::pending_answer( $key, $context );
			self::$memo[ $key ] = $answer;

			return $answer;
		}

		// OPT-3550: on a table this big the list query cannot finish inside the
		// screen's budget (78 s measured over 2.2 M views of the period), so the
		// screen does not even start it: it says "being counted" at once and the
		// background pass does the counting. A normal install still counts here.
		if ( ! self::is_background() && self::too_big_for_the_screen() ) {
			self::schedule_warm( $args );
			$answer             = self::pending_answer( $key, $context );
			self::$memo[ $key ] = $answer;

			return $answer;
		}

		$result = array(
			'pages' => array(),
			'range' => array(
				'from' => $context['date_from'],
				'to'   => $context['date_to'],
			),
		);
		$complete = true;
		self::budget_start();
		$lock  = 'ob_si_prev_' . substr( md5( $key ), 0, 20 );
		$state = self::lock_acquire( $lock );
		if ( 'busy' === $state ) {
			// Another process holds the build: read what it wrote, or answer
			// "not counted yet" — never count the same period twice in parallel.
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['pages'] ) ) {
				self::$memo[ $key ] = $cached;

				return $cached;
			}
			$answer             = self::pending_answer( $key, $context );
			self::$memo[ $key ] = $answer;

			return $answer;
		}
		try {
			$result['pages'] = self::build_pages( $context );
		} catch ( Throwable $e ) {
			$result['pages'] = array();
			$complete        = false;
		} finally {
			self::lock_release( $lock, $state );
		}
		if ( self::budget_exceeded() ) {
			$complete = false;
		}

		// OPT-3492: an incomplete answer is never cached (it would freeze an
		// empty screen for CACHE_TTL). The page shows the last complete preview
		// if there is one, otherwise says so — OPT-3550: an empty list with no
		// message reads as "Smart Insights does not work" — and the counting is
		// handed to a background pass that may run as long as it needs.
		if ( ! $complete ) {
			self::schedule_warm( $args );
			$answer             = self::pending_answer( $key, $context );
			self::$memo[ $key ] = $answer;

			return $answer;
		}

		set_transient( $key, $result, self::CACHE_TTL );
		self::set_last_good( $key, $result );
		delete_transient( $key . '_warming' );
		self::$memo[ $key ] = $result;

		return $result;
	}

	/**
	 * The answer of a build that could not be counted in time (OPT-3550).
	 *
	 * The last complete copy when there is one (figures, marked `stale`),
	 * otherwise an empty list marked `pending`: the screen must say "being
	 * counted", never show an empty list as if there were no data.
	 *
	 * @since 1.11.1
	 * @param string $key     Cache key.
	 * @param array  $context Build context.
	 * @return array
	 */
	private static function pending_answer( $key, $context ) {
		$last = self::get_last_good( $key );
		if ( is_array( $last ) && isset( $last['pages'] ) ) {
			$last['stale'] = true;

			return $last;
		}

		return array(
			'pages'   => array(),
			'range'   => array(
				'from' => $context['date_from'],
				'to'   => $context['date_to'],
			),
			'pending' => true,
		);
	}

	/**
	 * Whether `pageviews` is too big to be counted inside a screen (OPT-3550).
	 *
	 * Row estimate of INFORMATION_SCHEMA (free, no scan), kept a few hours.
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	private static function too_big_for_the_screen() {
		/**
		 * Row estimate above which the list is only counted in the background.
		 *
		 * @since 1.11.1
		 * @param int $rows Row estimate of the pageviews table.
		 */
		$limit = (int) apply_filters( 'opti_behavior_smart_insights_preview_inline_row_limit', 500000 );
		if ( $limit <= 0 ) {
			return false;
		}
		$cached = get_transient( self::CACHE_PREFIX . 'rows' );
		if ( false !== $cached ) {
			return (int) $cached > $limit;
		}

		$db    = Opti_Behavior_DB::db();
		$table = Opti_Behavior_DB::table( 'pageviews' );
		$rows  = (int) $db->get_var(
			$db->prepare(
				'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			)
		);
		set_transient( self::CACHE_PREFIX . 'rows', $rows, 6 * HOUR_IN_SECONDS );

		return $rows > $limit;
	}

	/**
	 * Whether this request may count without a budget (cron, WP-CLI, tests).
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	private static function is_background() {
		$background = 'cli' === PHP_SAPI
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );

		/**
		 * Filters whether this request counts as a background pass.
		 *
		 * A background pass counts without a budget and ignores the "being
		 * counted" marker. Tests use it to exercise the screen path from CLI.
		 *
		 * @since 1.11.1
		 * @param bool $background True = cron / CLI.
		 */
		return (bool) apply_filters( 'opti_behavior_smart_insights_preview_background', $background );
	}

	/**
	 * Hand the counting of this period to a background pass (OPT-3550).
	 *
	 * @since 1.11.1
	 * @param array $args Preview args as the screen asked them.
	 * @return void
	 */
	private static function schedule_warm( $args ) {
		if ( self::is_background() ) {
			return;
		}
		$key = self::cache_key( $args );
		set_transient( $key . '_warming', time(), self::WARMING_TTL );
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$payload = array( is_array( $args ) ? $args : array() );
		if ( ! wp_next_scheduled( self::WARM_HOOK, $payload ) ) {
			wp_schedule_single_event( time() + 15, self::WARM_HOOK, $payload );
		}
	}

	/**
	 * Cron pass: count this period without a budget and fill the cache.
	 *
	 * @since 1.11.1
	 * @param array $args Preview args.
	 * @return void
	 */
	public static function run_warm( $args = array() ) {
		$key = self::cache_key( $args );
		unset( self::$memo[ $key ] );
		delete_transient( $key );
		// A cron turn is not a screen: no budget, so the count can finish.
		add_filter( 'opti_behavior_smart_insights_preview_sql_budget_ms', '__return_zero', 99 );
		try {
			self::get_preview( $args );
		} catch ( Throwable $e ) {
			// Next pass tries again; the screen keeps saying "being counted".
			$ignored = $e;
		} finally {
			remove_filter( 'opti_behavior_smart_insights_preview_sql_budget_ms', '__return_zero', 99 );
			delete_transient( $key . '_warming' );
		}
	}

	/**
	 * Take the build lock of one period, when the server has advisory locks.
	 *
	 * @since 1.11.1
	 * @param string $name Lock name.
	 * @return string `got`, `busy` or `unsupported`.
	 */
	private static function lock_acquire( $name ) {
		if ( ! class_exists( 'Opti_Behavior_Heatmap_DB_Lock' ) ) {
			return 'unsupported';
		}
		$wait  = max( 0, (int) apply_filters( 'opti_behavior_smart_insights_preview_lock_wait', 5 ) );
		$state = Opti_Behavior_Heatmap_DB_Lock::acquire( $name, $wait );

		return Opti_Behavior_Heatmap_DB_Lock::BUSY === $state ? 'busy' : $state;
	}

	/**
	 * Release it.
	 *
	 * @since 1.11.1
	 * @param string $name  Lock name.
	 * @param string $state What acquire() answered.
	 * @return void
	 */
	private static function lock_release( $name, $state ) {
		if ( 'unsupported' === $state || 'busy' === $state || ! class_exists( 'Opti_Behavior_Heatmap_DB_Lock' ) ) {
			return;
		}
		Opti_Behavior_Heatmap_DB_Lock::release( $name, $state );
	}

	/**
	 * Transient name of a preview (period + spam scope + language).
	 *
	 * @param array $args See get_preview().
	 * @return string
	 */
	public static function cache_key( $args = array() ) {
		$context = self::build_context( $args );

		return self::CACHE_PREFIX . md5( wp_json_encode( array( self::DATA_VERSION, $context['sql_start'], $context['sql_end'], $context['exclude_spam'], determine_locale() ) ) );
	}

	/**
	 * Resolve the period (same resolver as the Pro tab).
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function build_context( $args ) {
		$args   = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'period'       => 'last30days',
				'start_date'   => '',
				'end_date'     => '',
				'exclude_spam' => true,
			)
		);
		$period = sanitize_key( (string) $args['period'] );
		$today  = current_time( 'Y-m-d' );
		$range  = array(
			'start_date' => gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) ),
			'end_date'   => $today,
			'sql_start'  => gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) ) . ' 00:00:00',
			'sql_end'    => gmdate( 'Y-m-d', strtotime( $today . ' +1 day' ) ) . ' 00:00:00',
		);
		if ( class_exists( 'Opti_Behavior_Stats_Date_Range' ) ) {
			$range = Opti_Behavior_Stats_Date_Range::resolve(
				'' !== $period ? $period : 'last30days',
				sanitize_text_field( (string) $args['start_date'] ),
				sanitize_text_field( (string) $args['end_date'] )
			);
		}

		return array(
			'date_from'    => (string) $range['start_date'],
			'date_to'      => (string) $range['end_date'],
			'sql_start'    => (string) $range['sql_start'],
			'sql_end'      => (string) $range['sql_end'],
			'exclude_spam' => ! empty( $args['exclude_spam'] ),
		);
	}

	/**
	 * Build the page cards.
	 *
	 * @param array $context Context.
	 * @return array
	 */
	private static function build_pages( $context ) {
		$rows = self::query_page_rows( $context );
		if ( empty( $rows ) ) {
			return array();
		}
		$meta = self::query_page_meta( array_keys( $rows ) );

		// One row per page: the variants of one URL are folded into the member
		// with a clean URL (same rule as the Pro list and Traffic Top Pages).
		$groups = array();
		if ( function_exists( 'opti_behavior_page_identity_key' ) && function_exists( 'opti_behavior_page_identity_members' ) ) {
			$reps = array();
			foreach ( $rows as $page_id => $row ) {
				$url = isset( $meta[ $page_id ] ) ? (string) $meta[ $page_id ]['url'] : '';
				$key = '' === $url ? 'id:' . $page_id : opti_behavior_page_identity_key( $url );
				if ( ! isset( $reps[ $key ] ) ) {
					$reps[ $key ] = $page_id;
					continue;
				}
				$current = isset( $meta[ $reps[ $key ] ] ) ? (string) $meta[ $reps[ $key ] ]['url'] : '';
				if ( false !== strpos( $current, '?' ) && false === strpos( $url, '?' ) ) {
					$reps[ $key ] = $page_id;
				}
			}
			$found = (array) opti_behavior_page_identity_members( array_values( $reps ) );
			foreach ( $reps as $rep ) {
				$members        = isset( $found[ $rep ] ) ? array_values( array_filter( array_map( 'absint', (array) $found[ $rep ] ) ) ) : array();
				$groups[ $rep ] = empty( $members ) ? array( $rep ) : $members;
			}
			$rows = self::query_page_rows( $context, $groups );
		} else {
			foreach ( array_keys( $rows ) as $page_id ) {
				$groups[ $page_id ] = array( $page_id );
			}
		}
		uasort(
			$rows,
			function ( $a, $b ) {
				return $b['sessions'] <=> $a['sessions'];
			}
		);

		$picked = array();
		foreach ( $rows as $page_id => $row ) {
			if ( $row['sessions'] < self::MIN_VISITS ) {
				break;
			}
			if ( ! isset( $meta[ $page_id ] ) || ! self::is_listable_url( $meta[ $page_id ]['url'] ) ) {
				continue;
			}
			$picked[ $page_id ] = $row;
			if ( count( $picked ) >= self::MAX_PAGES ) {
				break;
			}
		}
		if ( empty( $picked ) ) {
			return array();
		}

		// OPT-3492: budget already spent on the page rows — the extras would run
		// without any budget left, so the build stops here and get_preview()
		// serves the last complete preview instead of caching a half answer.
		if ( self::budget_total_ms() > 0 && self::budget_remaining_ms() <= 0 ) {
			self::$budget_hit = true;

			return array();
		}

		$site    = self::query_site_row( $context );
		$heat    = self::query_static_clicks( array_intersect_key( $groups, $picked ), $context );
		$funnels = self::funnel_facts( $picked, $meta, $context );
		$pages   = array();
		foreach ( $picked as $page_id => $row ) {
			$facts = self::behaviour_facts( $row, $site );
			if ( isset( $heat[ $page_id ] ) && $row['sessions'] >= self::MIN_SESSIONS_BEHAVIOUR ) {
				$facts[] = array(
					'type'     => 'clicks_on_static',
					'count'    => $heat[ $page_id ]['clicks'],
					'sessions' => min( $row['sessions'], $heat[ $page_id ]['clicks'] ),
					'sample'   => $heat[ $page_id ]['label'],
				);
			}
			if ( isset( $funnels[ $page_id ] ) ) {
				$facts = array_merge( $facts, $funnels[ $page_id ] );
			}
			$problems = self::rank( $facts, $row['sessions'] );
			$score    = self::score( $problems, $row['sessions'] );
			$url      = function_exists( 'opti_behavior_strip_sensitive_query_args' ) ? (string) opti_behavior_strip_sensitive_query_args( $meta[ $page_id ]['url'] ) : (string) $meta[ $page_id ]['url'];
			$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
			$query    = (string) wp_parse_url( $url, PHP_URL_QUERY );
			$path     = ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' );
			$pages[]  = array(
				'page_id'     => (int) $page_id,
				'title'       => '' !== $meta[ $page_id ]['title'] ? $meta[ $page_id ]['title'] : $path,
				'path'        => $path,
				'sessions'    => (int) $row['sessions'],
				'score'       => $score['score'],
				'health'      => $score['health'],
				'provisional' => $score['provisional'],
				'top_title'   => empty( $problems ) ? '' : self::title( $problems[0] ),
			);
		}

		return $pages;
	}

	/**
	 * Bounce and scroll facts of a page: the shared Page_Rules verdicts, as in
	 * the Pro dossier (collect_facts()).
	 *
	 * @param array $row  Page row.
	 * @param array $site Site row.
	 * @return array
	 */
	public static function behaviour_facts( $row, $site ) {
		$facts = array();
		if ( ! class_exists( 'Opti_Behavior_Smart_Insights_Page_Rules' ) ) {
			return $facts;
		}
		$sessions   = (int) $row['sessions'];
		$bounce_pct = $sessions > 0 ? $row['bounce_sessions'] / $sessions * 100 : null;
		$bounce     = Opti_Behavior_Smart_Insights_Page_Rules::bounce( $sessions, $bounce_pct, isset( $site['bounce_rate'] ) ? $site['bounce_rate'] : null );
		if ( $bounce['triggered'] ) {
			$facts[] = array(
				'type'     => 'high_bounce',
				'count'    => (int) $row['bounce_sessions'],
				'sessions' => (int) $row['bounce_sessions'],
				'sample'   => '',
			);
		}
		$scroll = Opti_Behavior_Smart_Insights_Page_Rules::scroll( $sessions, $row['scroll_depth'] > 0 ? $row['scroll_depth'] : null, ! empty( $site['scroll_depth'] ) ? $site['scroll_depth'] : null );
		if ( $scroll['triggered'] ) {
			$facts[] = array(
				'type'     => 'low_scroll',
				'count'    => $sessions,
				'sessions' => (int) round( $sessions * 0.5 ),
				'sample'   => '',
			);
		}

		return $facts;
	}

	/**
	 * Rank facts: most visits touched first, then type weight (Pro rank_problems()).
	 *
	 * @param array $facts    Facts.
	 * @param int   $sessions Page visits.
	 * @return array
	 */
	public static function rank( $facts, $sessions ) {
		$types = self::get_types();
		$cap   = max( 1, (int) $sessions );
		$out   = array();
		foreach ( (array) $facts as $fact ) {
			if ( ! is_array( $fact ) || empty( $fact['type'] ) || ! isset( $types[ $fact['type'] ] ) ) {
				continue;
			}
			$touched         = max( isset( $fact['sessions'] ) ? (int) $fact['sessions'] : 0, 0 );
			$fact['touched'] = min( $cap, $touched > 0 ? $touched : ( isset( $fact['count'] ) ? (int) $fact['count'] : 0 ) );
			$fact['weight']  = $types[ $fact['type'] ];
			$out[]           = $fact;
		}
		usort(
			$out,
			function ( $a, $b ) {
				if ( $a['touched'] !== $b['touched'] ) {
					return $b['touched'] <=> $a['touched'];
				}
				return $b['weight'] <=> $a['weight'];
			}
		);

		return $out;
	}

	/**
	 * Health score (0-100). Must match Pro Page_Xray::score(): each problem
	 * removes its weight scaled by the share of visits it touched (full weight
	 * from half of the visits, a quarter at least), halved under the
	 * provisional threshold; a cluster costs its heaviest problem plus
	 * CLUSTER_OTHERS_SHARE of the others.
	 *
	 * @param array $problems Ranked problems.
	 * @param int   $sessions Page visits.
	 * @return array { score, health, provisional }
	 */
	public static function score( $problems, $sessions ) {
		$visits      = max( 0, (int) $sessions );
		$sessions    = max( 1, $visits );
		$provisional = class_exists( 'Opti_Behavior_Smart_Insights_Scorer' ) ? Opti_Behavior_Smart_Insights_Scorer::is_provisional( $visits ) : $visits < 30;
		$clusters    = array();
		foreach ( (array) $problems as $problem ) {
			$share  = min( 1, $problem['touched'] / $sessions );
			$factor = max( 0.25, min( 1, $share * 2 ) );
			$p      = $problem['weight'] * $factor;
			if ( $provisional ) {
				$p *= 0.5;
			}
			$clusters[ self::cluster_of( (string) $problem['type'] ) ][] = $p;
		}
		$penalty = 0;
		foreach ( $clusters as $items ) {
			rsort( $items );
			foreach ( $items as $k => $p ) {
				$penalty += 0 === $k ? $p : $p * self::CLUSTER_OTHERS_SHARE;
			}
		}
		$score = (int) max( 0, round( 100 - $penalty ) );
		if ( $score >= 80 ) {
			$health = 'good';
		} elseif ( $score >= 50 ) {
			$health = 'watch';
		} else {
			$health = 'fix';
		}

		return array(
			'score'       => $score,
			'health'      => $health,
			'provisional' => $provisional,
		);
	}

	/**
	 * Health label (same words as the Pro dossier).
	 *
	 * @param string $health good|watch|fix.
	 * @return string
	 */
	public static function health_label( $health ) {
		switch ( $health ) {
			case 'good':
				return __( 'Healthy', 'opti-behavior' );
			case 'watch':
				return __( 'Watch', 'opti-behavior' );
		}

		return __( 'Fix', 'opti-behavior' );
	}

	/**
	 * Headline of a problem (same words as the Pro dossier).
	 *
	 * @param array $problem Problem.
	 * @return string
	 */
	public static function title( $problem ) {
		$sample = isset( $problem['sample'] ) ? (string) $problem['sample'] : '';
		switch ( isset( $problem['type'] ) ? $problem['type'] : '' ) {
			case 'funnel_drop':
				/* translators: %s: funnel name. */
				return sprintf( __( 'Visitors drop out of the funnel “%s” here', 'opti-behavior' ), $sample );
			case 'clicks_on_static':
				/* translators: %s: element text. */
				return sprintf( __( 'Visitors click on “%s”, which does nothing', 'opti-behavior' ), $sample );
			case 'high_bounce':
				return __( 'Visitors leave right away', 'opti-behavior' );
			case 'low_scroll':
				return __( 'Visitors stop scrolling early', 'opti-behavior' );
		}

		return '';
	}

	/**
	 * Whether a URL is a page (not an archive, a search or a paginated URL),
	 * as in the Pro list.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_listable_url( $url ) {
		if ( class_exists( 'Opti_Behavior_Heatmap_Page_Type_Prune' ) && method_exists( 'Opti_Behavior_Heatmap_Page_Type_Prune', 'classify_url' ) ) {
			try {
				return 'keep' === Opti_Behavior_Heatmap_Page_Type_Prune::classify_url( (string) $url, true );
			} catch ( Throwable $e ) {
				return true;
			}
		}

		return true;
	}

	/**
	 * Budget (ms) for the whole preview, filterable.
	 *
	 * @since 1.11.1
	 * @return int Milliseconds; 0 = no budget.
	 */
	private static function budget_total_ms() {
		/**
		 * Time budget (ms) the whole preview may spend in MySQL.
		 *
		 * @since 1.11.1
		 * @param int $ms Default SQL_BUDGET_MS.
		 */
		return max( 0, (int) apply_filters( 'opti_behavior_smart_insights_preview_sql_budget_ms', self::SQL_BUDGET_MS ) );
	}

	/**
	 * Open a build: the budget clock starts now.
	 *
	 * @since 1.11.1
	 * @return void
	 */
	private static function budget_start() {
		self::$budget_start = microtime( true );
		self::$budget_hit   = false;
	}

	/**
	 * Budget left for the next query.
	 *
	 * @since 1.11.1
	 * @return int Milliseconds left; 0 when the budget is spent.
	 */
	private static function budget_remaining_ms() {
		$total = self::budget_total_ms();
		if ( $total <= 0 ) {
			return 0;
		}
		$spent = (int) round( ( microtime( true ) - self::$budget_start ) * 1000 );

		return max( 0, $total - $spent );
	}

	/**
	 * Optimizer hint of the next query: the budget left, plus an index hint.
	 *
	 * MySQL 5.7.8+ reads `MAX_EXECUTION_TIME` and interrupts the statement by
	 * itself; every other server (MariaDB, MySQL 5.6) sees a plain comment and
	 * runs as before, so the hint is always safe to add. An unknown index name
	 * degrades to a warning (MySQL) or a comment (MariaDB) too, so it is also
	 * safe on an install where the background index worker has not run yet.
	 *
	 * @since 1.11.1
	 * @param string $index Optional `INDEX(alias name)` body, e.g. 'pv idx_pv_time_session'.
	 * @return string Hint with a trailing space, or ''.
	 */
	private static function budget_hint( $index = '' ) {
		$hints = array();
		$left  = self::budget_remaining_ms();
		if ( self::budget_total_ms() > 0 ) {
			$hints[] = 'MAX_EXECUTION_TIME(' . max( 1, $left ) . ')';
		}
		if ( '' !== $index ) {
			$hints[] = 'INDEX(' . $index . ')';
		}

		return empty( $hints ) ? '' : '/*+ ' . implode( ' ', $hints ) . ' */ ';
	}

	/**
	 * Whether the last query was interrupted because it ran past the budget.
	 *
	 * Remembers it for the whole build: an interrupted query means the preview
	 * is incomplete, whatever the following ones answer.
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	private static function budget_exceeded() {
		$db    = Opti_Behavior_DB::db();
		$error = (string) ( isset( $db->last_error ) ? $db->last_error : '' );
		if ( '' !== $error && false !== stripos( $error, 'maximum statement execution time' ) ) {
			self::$budget_hit = true;
		}

		return self::$budget_hit;
	}

	/**
	 * Last complete preview, kept 24 h beside the cache (OPT-3492).
	 *
	 * @since 1.11.1
	 * @param string $key Preview transient key.
	 * @return array|false
	 */
	private static function get_last_good( $key ) {
		return get_transient( $key . '_lg' );
	}

	/**
	 * Store that copy (an empty preview is not worth keeping).
	 *
	 * @since 1.11.1
	 * @param string $key    Preview transient key.
	 * @param array  $result Complete preview.
	 * @return void
	 */
	private static function set_last_good( $key, $result ) {
		if ( empty( $result['pages'] ) ) {
			return;
		}
		/**
		 * How long the last complete preview is kept as a fallback.
		 *
		 * @since 1.11.1
		 * @param int $ttl Seconds (default one day).
		 */
		set_transient( $key . '_lg', $result, (int) apply_filters( 'opti_behavior_smart_insights_preview_last_good_ttl', DAY_IN_SECONDS ) );
	}

	/**
	 * Traffic-scope SQL of the canonical repository (Traffic's universe).
	 *
	 * @param array $context Context.
	 * @return array { sql, params }
	 */
	private static function scope_sql( $context ) {
		if ( class_exists( 'Opti_Behavior_Page_Analytics_Repository' ) ) {
			try {
				$repository = new Opti_Behavior_Page_Analytics_Repository();
				$scope      = $repository->get_traffic_scope_sql( 's', $context['exclude_spam'] ? 'human_sessions' : 'all' );
				if ( is_array( $scope ) && isset( $scope['sql'] ) ) {
					return array(
						'sql'    => (string) $scope['sql'],
						'params' => isset( $scope['params'] ) ? (array) $scope['params'] : array(),
					);
				}
			} catch ( Throwable $e ) {
				// Fall through.
			}
		}

		return array(
			'sql'    => '',
			'params' => array(),
		);
	}

	/**
	 * Visits, bounces and average scroll depth per page over the period.
	 *
	 * @param array      $context Context.
	 * @param array|null $groups  page_id => member ids: one row per page id,
	 *                            counted over its members; null = top CANDIDATES by visits.
	 * @return array page_id => row (visits desc).
	 */
	private static function query_page_rows( $context, $groups = null ) {
		global $wpdb;

		$pageviews = Opti_Behavior_DB::table( 'pageviews' );
		$sessions  = Opti_Behavior_DB::table( 'sessions' );
		$scope     = self::scope_sql( $context );
		// A page view counts only with its session row (Traffic's universe).
		$where  = 'pv.view_time >= %s AND pv.view_time < %s AND s.id IS NOT NULL' . $scope['sql'];
		$params = array_merge( array( $context['sql_start'], $context['sql_end'] ), $scope['params'] );
		$case   = 'pv.page_id';
		$limit  = ' LIMIT ' . (int) self::CANDIDATES;
		$first  = array();
		if ( is_array( $groups ) ) {
			$whens = array();
			$ids   = array();
			foreach ( $groups as $rep => $members ) {
				foreach ( (array) $members as $member ) {
					$member = absint( $member );
					if ( $member > 0 && ! isset( $ids[ $member ] ) ) {
						$ids[ $member ] = true;
						$whens[]        = 'WHEN %d THEN %d';
						$first[]        = $member;
						$first[]        = (int) $rep;
					}
				}
			}
			if ( empty( $whens ) ) {
				return array();
			}
			$ids    = array_keys( $ids );
			$case   = 'CASE pv.page_id ' . implode( ' ', $whens ) . ' END';
			$where .= ' AND pv.page_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params = array_merge( $params, $ids );
			$limit  = '';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Aggregates on plugin tables (names from $wpdb->prefix); the placeholders of the page-id IN() list live in the WHERE fragment and those of the group CASE in the SELECT, all bound through $wpdb->prepare(); scope SQL comes from the canonical repository builder; result cached in a transient by get_preview().
		// OPT-3492: start from pageviews (STRAIGHT_JOIN) on the index that fits
		// the filter — the dated scan without a page list, the page list when
		// the groups are known. Left alone, MySQL starts from `sessions` with no
		// key at all (ALL + temporary + filesort) and the date filter reduces
		// nothing. The hint carries the budget left for this build.
		$hint = self::budget_hint( is_array( $groups ) ? 'pv idx_pv_page_time_sess' : 'pv idx_pv_time_session' );
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT {$hint}STRAIGHT_JOIN {$case} AS gid,
					COUNT(DISTINCT pv.session_id) AS sessions,
					COUNT(DISTINCT CASE WHEN s.is_bounce = 1 AND (s.page_views IS NULL OR s.page_views <= 1) THEN pv.session_id END) AS bounce_sessions,
					COALESCE(AVG(NULLIF(pv.scroll_depth, 0)), 0) AS scroll_depth
				FROM {$pageviews} pv
				LEFT JOIN {$sessions} s ON s.id = pv.session_id
				WHERE {$where}
				GROUP BY gid
				ORDER BY sessions DESC{$limit}",
				array_merge( $first, $params )
			),
			ARRAY_A
		);
		if ( self::budget_exceeded() ) {
			return array();
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = array();
		foreach ( (array) $rows as $r ) {
			if ( (int) $r['gid'] <= 0 ) {
				continue;
			}
			$out[ (int) $r['gid'] ] = array(
				'sessions'        => (int) $r['sessions'],
				'bounce_sessions' => (int) $r['bounce_sessions'],
				'scroll_depth'    => (float) $r['scroll_depth'],
			);
		}

		return $out;
	}

	/**
	 * Site averages over the period (same universe as the page rows).
	 *
	 * @param array $context Context.
	 * @return array { sessions, scroll_depth, bounce_rate } or empty.
	 */
	private static function query_site_row( $context ) {
		global $wpdb;

		$pageviews = Opti_Behavior_DB::table( 'pageviews' );
		$sessions  = Opti_Behavior_DB::table( 'sessions' );
		$scope     = self::scope_sql( $context );
		$where     = 'pv.view_time >= %s AND pv.view_time < %s AND s.id IS NOT NULL' . $scope['sql'];
		$params    = array_merge( array( $context['sql_start'], $context['sql_end'] ), $scope['params'] );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- See query_page_rows().
		// Same plan as query_page_rows(): pageviews first, dated index, budget.
		$hint = self::budget_hint( 'pv idx_pv_time_session' );
		$r    = Opti_Behavior_DB::db()->get_row(
			$wpdb->prepare(
				"SELECT {$hint}STRAIGHT_JOIN COUNT(DISTINCT pv.session_id) AS sessions,
					COUNT(DISTINCT CASE WHEN s.is_bounce = 1 AND (s.page_views IS NULL OR s.page_views <= 1) THEN pv.session_id END) AS bounce_sessions,
					COALESCE(AVG(NULLIF(pv.scroll_depth, 0)), 0) AS scroll_depth
				FROM {$pageviews} pv
				LEFT JOIN {$sessions} s ON s.id = pv.session_id
				WHERE {$where}",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( self::budget_exceeded() || empty( $r ) || (int) $r['sessions'] <= 0 ) {
			return array();
		}

		return array(
			'sessions'     => (int) $r['sessions'],
			'scroll_depth' => (float) $r['scroll_depth'],
			'bounce_rate'  => round( (int) $r['bounce_sessions'] / (int) $r['sessions'] * 100, 1 ),
		);
	}

	/**
	 * URL, title and post id of pages.
	 *
	 * @param array $ids Page ids.
	 * @return array page_id => { url, title }
	 */
	private static function query_page_meta( $ids ) {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$table = Opti_Behavior_DB::table( 'pages' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Lookup on a plugin table; cached by get_preview().
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT id, url, title FROM {$table} WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = array(
				'url'   => (string) $r['url'],
				'title' => trim( wp_strip_all_tags( (string) $r['title'] ) ),
			);
		}

		return $out;
	}

	/**
	 * Per page: the most clicked element when it is not a link or a control
	 * and takes at least 20 % of the clicks (the Pro "clicks on static" rule,
	 * read from the click events Free stores; no page content is read).
	 * Two grouped queries for all pages.
	 *
	 * @param array $groups  page_id => member ids.
	 * @param array $context Context.
	 * @return array page_id => { clicks, label }
	 */
	private static function query_static_clicks( $groups, $context ) {
		global $wpdb;

		$rep_of = array();
		foreach ( (array) $groups as $rep => $members ) {
			foreach ( (array) $members as $member ) {
				$rep_of[ absint( $member ) ] = (int) $rep;
			}
		}
		unset( $rep_of[0] );
		if ( empty( $rep_of ) ) {
			return array();
		}
		$ids      = array_keys( $rep_of );
		$events   = Opti_Behavior_DB::table( 'events' );
		$sessions = Opti_Behavior_DB::table( 'sessions' );
		$scope    = self::scope_sql( $context );
		$where    = 'e.page_id2 IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND e.event IN (' . self::CLICK_EVENTS . ') AND e.insert_at >= %s AND e.insert_at < %s' . $scope['sql'];
		$params   = array_merge( $ids, array( $context['sql_start'], $context['sql_end'] ), $scope['params'] );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Click events (ids 16 / 17) of plugin tables; the page-id IN() placeholders live in the WHERE fragment and are bound through $wpdb->prepare(); scope SQL from the canonical builder; cached by get_preview().
		// OPT-3492: events first (the page-id filter is the selective one) and
		// the budget left for this build.
		$totals = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT " . self::budget_hint() . "STRAIGHT_JOIN e.page_id2 AS pid, COUNT(*) AS total
				FROM {$events} e LEFT JOIN {$sessions} s ON s.id = e.session_id
				WHERE {$where} GROUP BY e.page_id2",
				$params
			),
			ARRAY_A
		);
		if ( self::budget_exceeded() || empty( $totals ) ) {
			return array();
		}
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT " . self::budget_hint() . "STRAIGHT_JOIN e.page_id2 AS pid, COALESCE(NULLIF(e.element_selector, ''), NULLIF(e.element_text, ''), e.element_tag) AS el,
					MAX(e.element_text) AS txt, MAX(LOWER(e.element_tag)) AS tag, MAX(e.element_href) AS href, MAX(LOWER(e.element_type)) AS etype,
					MAX(e.element_class) AS cls, MAX(e.element_id) AS eid, COUNT(*) AS c
				FROM {$events} e LEFT JOIN {$sessions} s ON s.id = e.session_id
				WHERE {$where} AND LOWER(e.element_tag) NOT IN ('html', 'body')
				GROUP BY e.page_id2, el HAVING c >= " . (int) self::ROW_MIN_CLICKS . ' ORDER BY c DESC LIMIT 600',
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( self::budget_exceeded() ) {
			return array();
		}

		// The URL variants of a page answer for the page.
		$total = array();
		foreach ( (array) $totals as $t ) {
			$pid = isset( $rep_of[ (int) $t['pid'] ] ) ? $rep_of[ (int) $t['pid'] ] : 0;
			if ( $pid > 0 ) {
				$total[ $pid ] = ( isset( $total[ $pid ] ) ? $total[ $pid ] : 0 ) + (int) $t['total'];
			}
		}
		$out  = array();
		$seen = array();
		foreach ( (array) $rows as $r ) {
			$pid = isset( $rep_of[ (int) $r['pid'] ] ) ? $rep_of[ (int) $r['pid'] ] : 0;
			if ( $pid <= 0 || isset( $seen[ $pid ] ) || empty( $total[ $pid ] ) ) {
				continue;
			}
			// Cookie / consent banners collect clicks on every page: not a page finding.
			if ( preg_match( '/consent|cookie|gdpr/i', $r['el'] . ' ' . $r['cls'] . ' ' . $r['eid'] ) ) {
				continue;
			}
			// Only the most clicked element of the page is judged.
			$seen[ $pid ] = true;
			$tag          = (string) $r['tag'];
			$etype        = (string) $r['etype'];
			$interactive  = in_array( $tag, array( 'a', 'button', 'input', 'select', 'textarea', 'label', 'summary', 'option' ), true ) || in_array( $etype, array( 'button', 'submit', 'link' ), true ) || '' !== trim( (string) $r['href'] );
			$share        = (int) round( (int) $r['c'] / $total[ $pid ] * 100 );
			if ( $interactive || $share < 20 ) {
				continue;
			}
			$text        = trim( (string) $r['txt'] );
			$out[ $pid ] = array(
				'clicks' => (int) $r['c'],
				'label'  => mb_substr( sanitize_text_field( '' !== $text ? $text : (string) $r['el'] ), 0, 60 ),
			);
		}

		return $out;
	}

	/**
	 * Funnel drop facts: the page is a step of an active funnel, at least 10
	 * visitors reached it and fewer than half went on (the Pro rule).
	 *
	 * @param array $picked  page_id => row.
	 * @param array $meta    page_id => meta.
	 * @param array $context Context.
	 * @return array page_id => facts.
	 */
	private static function funnel_facts( $picked, $meta, $context ) {
		global $wpdb;

		if ( ! class_exists( 'Opti_Behavior_Smart_Insights_Funnel_Aggregator' ) ) {
			return array();
		}
		$table = Opti_Behavior_DB::table( 'opti_behavior_funnels' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe; result cached by get_preview().
		if ( $table !== Opti_Behavior_DB::db()->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Funnel definitions (plugin table, name from $wpdb->prefix); cached by get_preview().
		// OPT-1619: suggested template funnels (not confirmed) are left out.
		$confirmed = class_exists( 'Opti_Behavior_Funnel_Database' ) ? Opti_Behavior_Funnel_Database::confirmed_sql() : '';
		$funnels   = (array) Opti_Behavior_DB::db()->get_results( "SELECT id, name, steps FROM {$table} WHERE COALESCE(status, 'active') IN ('active', ''){$confirmed} LIMIT 200", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( empty( $funnels ) ) {
			return array();
		}

		$matches = array();
		foreach ( $picked as $page_id => $row ) {
			$url = isset( $meta[ $page_id ] ) ? (string) $meta[ $page_id ]['url'] : '';
			foreach ( $funnels as $f ) {
				$steps = json_decode( (string) $f['steps'], true );
				if ( ! is_array( $steps ) || empty( $steps ) ) {
					continue;
				}
				$steps = array_values( $steps );
				foreach ( $steps as $i => $step ) {
					if ( ! is_array( $step ) ) {
						continue;
					}
					$pattern = isset( $step['url_pattern'] ) ? (string) $step['url_pattern'] : ( isset( $step['url'] ) ? (string) $step['url'] : '' );
					$type    = isset( $step['match_type'] ) ? (string) $step['match_type'] : 'contains';
					if ( '' !== $pattern && '*' !== $pattern && self::url_matches( $url, $pattern, $type ) ) {
						$matches[ $page_id ][] = array(
							'id'    => (int) $f['id'],
							'name'  => sanitize_text_field( (string) $f['name'] ),
							'step'  => $i + 1,
							'steps' => count( $steps ),
							'defs'  => $steps,
						);
						break;
					}
				}
			}
		}
		if ( empty( $matches ) ) {
			return array();
		}

		// The aggregator runs its own queries, outside this hint: with no budget
		// left the funnel facts are dropped rather than held (OPT-3492).
		if ( self::budget_total_ms() > 0 && self::budget_remaining_ms() <= 0 ) {
			self::$budget_hit = true;

			return array();
		}

		try {
			$aggregator = new Opti_Behavior_Smart_Insights_Funnel_Aggregator();
			$metrics    = $aggregator->get_funnel_metrics(
				$context['sql_start'],
				$context['date_to'] . ' 23:59:59',
				array(
					'limit'        => 200,
					'exclude_spam' => $context['exclude_spam'],
				)
			);
		} catch ( Throwable $e ) {
			return array();
		}
		$by_id = array();
		foreach ( (array) $metrics as $m ) {
			if ( is_array( $m ) && isset( $m['funnel_id'] ) ) {
				$by_id[ (int) $m['funnel_id'] ] = $m;
			}
		}

		$out = array();
		foreach ( $matches as $page_id => $list ) {
			// Funnels that track the same steps are one finding: the one with
			// the most entries answers (tie: the oldest id).
			$kept = array();
			foreach ( $list as $match ) {
				$m       = isset( $by_id[ $match['id'] ] ) ? $by_id[ $match['id'] ] : null;
				$reached = 0;
				$next    = null;
				foreach ( ( $m && ! empty( $m['steps'] ) ) ? (array) $m['steps'] : array() as $s ) {
					if ( (int) $s['step_number'] === $match['step'] ) {
						$reached = (int) $s['reached'];
					}
					if ( (int) $s['step_number'] === $match['step'] + 1 ) {
						$next = (int) $s['reached'];
					}
				}
				$match['entries'] = $m ? (int) $m['entries'] : 0;
				$match['reached'] = $reached;
				$match['next']    = $next;
				$key              = md5( wp_json_encode( array( $match['step'], Opti_Behavior_Smart_Insights_Funnel_Aggregator::normalize_step_definitions( $match['defs'] ) ) ) );
				if ( isset( $kept[ $key ] ) && ! ( $match['entries'] > $kept[ $key ]['entries'] || ( $match['entries'] === $kept[ $key ]['entries'] && $match['id'] < $kept[ $key ]['id'] ) ) ) {
					continue;
				}
				$kept[ $key ] = $match;
			}
			foreach ( $kept as $match ) {
				$continue = ( null !== $match['next'] && $match['reached'] > 0 ) ? (int) round( $match['next'] / $match['reached'] * 100 ) : null;
				if ( null !== $continue && $match['step'] < $match['steps'] && $match['reached'] >= 10 && $continue < 50 ) {
					$out[ $page_id ][] = array(
						'type'     => 'funnel_drop',
						'count'    => $match['reached'] - (int) $match['next'],
						'sessions' => $match['reached'] - (int) $match['next'],
						'sample'   => $match['name'],
					);
				}
			}
		}

		return $out;
	}

	/**
	 * PHP twin of the funnel tracker's urlMatchesPattern() (as in the Pro dossier).
	 *
	 * @param string $url     Page URL.
	 * @param string $pattern Step pattern.
	 * @param string $type    Match type.
	 * @return bool
	 */
	public static function url_matches( $url, $pattern, $type ) {
		$url     = (string) $url;
		$pattern = (string) $pattern;
		$type    = strtolower( trim( (string) $type ) );
		if ( in_array( $type, array( 'any', 'pageview' ), true ) && '' !== $pattern && '*' !== $pattern ) {
			$type = 'contains';
		}
		switch ( $type ) {
			case 'any':
				return true;
			case 'exact':
				$u = self::exact_key( $url, false !== strpos( $pattern, '?' ) );
				$p = self::exact_key( $pattern, false !== strpos( $pattern, '?' ) );
				if ( '' !== $p['host'] && $u['host'] !== $p['host'] ) {
					return false;
				}
				return $u['path'] === $p['path'];
			case 'contains':
				return false !== stripos( $url, $pattern );
			case 'starts_with':
				return 0 === stripos( $url, $pattern );
			case 'ends_with':
				return '' !== $pattern && strtolower( substr( $url, -strlen( $pattern ) ) ) === strtolower( $pattern );
			case 'regex':
				$re = '~' . str_replace( '~', '\~', $pattern ) . '~';
				return 1 === @preg_match( $re, $url ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- User-supplied pattern; an invalid one simply does not match.
		}

		return false;
	}

	/**
	 * Normalised host + path of a URL or path pattern (exact matching).
	 *
	 * @param string $value      URL or path.
	 * @param bool   $keep_query Whether the query string is part of the key.
	 * @return array { host, path }
	 */
	private static function exact_key( $value, $keep_query ) {
		$value = trim( (string) $value );
		$parts = wp_parse_url( 0 === strpos( $value, '/' ) ? 'http://x' . $value : $value );
		$host  = isset( $parts['host'] ) && 'x' !== $parts['host'] ? strtolower( $parts['host'] ) : '';
		$path  = isset( $parts['path'] ) ? strtolower( rtrim( $parts['path'], '/' ) ) : '';
		if ( '' === $path ) {
			$path = '/';
		}
		if ( $keep_query && ! empty( $parts['query'] ) ) {
			$path .= '?' . strtolower( $parts['query'] );
		}

		return array(
			'host' => $host,
			'path' => $path,
		);
	}
}
