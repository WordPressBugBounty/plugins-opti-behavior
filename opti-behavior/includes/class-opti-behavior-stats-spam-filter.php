<?php
/**
 * Shared stats spam filter helpers.
 *
 * @package opti-behavior
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralizes the traffic exclusion rules used by reporting pages.
 */
class Opti_Behavior_Stats_Spam_Filter {

	/**
	 * Get normalized Traffic Behavior settings.
	 *
	 * @return array
	 */
	public static function settings() {
		$settings = get_option(
			'opti_behavior_traffic_settings',
			array(
				'spam_detection_enabled'      => true,
				'spam_duration_threshold'     => 3,
				'spam_min_scrolls_threshold'  => 0,
				'spam_min_clicks_threshold'   => 1,
			)
		);

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		return wp_parse_args(
			$settings,
			array(
				'spam_detection_enabled'      => true,
				'spam_duration_threshold'     => 3,
				'spam_min_scrolls_threshold'  => 0,
				'spam_min_clicks_threshold'   => 1,
			)
		);
	}

	/**
	 * Return true when global spam exclusion is enabled.
	 *
	 * The Traffic Behavior settings page is the product-wide source of truth:
	 * enabled means reporting pages exclude spam according to the shared policy;
	 * disabled means reporting pages include all sessions.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$settings = self::settings();

		return ! array_key_exists( 'spam_detection_enabled', $settings ) || ! empty( $settings['spam_detection_enabled'] );
	}

	/**
	 * Resolve reporting spam exclusion state.
	 *
	 * A null value means "follow the Traffic Behavior setting". Explicit true
	 * and false values are per-request reporting overrides.
	 *
	 * @param bool|null $exclude_spam Optional reporting override.
	 * @return bool
	 */
	public static function should_exclude( $exclude_spam = null ) {
		// When spam detection is globally disabled the feature is off everywhere:
		// exclusion is a no-op regardless of any per-request override, so reporting
		// includes every session. Without this guard a screen-level exclude_spam=1
		// toggle would still filter sessions while the product-wide setting is
		// disabled, diverging from surfaces that honor the disabled default.
		if ( ! self::is_enabled() ) {
			return false;
		}

		if ( null === $exclude_spam ) {
			return true;
		}

		return (bool) $exclude_spam;
	}

	/**
	 * Traffic types that should be excluded when spam filtering is enabled.
	 *
	 * @return array
	 */
	public static function excluded_traffic_types() {
		return array( 'spam', 'bot', 'automated' );
	}

	/**
	 * Configured session duration threshold in seconds.
	 *
	 * @return int
	 */
	public static function duration_threshold() {
		$settings = self::settings();
		return isset( $settings['spam_duration_threshold'] ) ? max( 0, intval( $settings['spam_duration_threshold'] ) ) : 3;
	}

	/**
	 * Configured minimum scroll threshold.
	 *
	 * @return int
	 */
	public static function min_scrolls_threshold() {
		$settings = self::settings();
		return isset( $settings['spam_min_scrolls_threshold'] ) ? max( 0, intval( $settings['spam_min_scrolls_threshold'] ) ) : 0;
	}

	/**
	 * Class / id / selector fragments of cookie and consent banners (the built-in
	 * banner, Complianz, CookieYes, Cookiebot, OneTrust, Borlabs…). Same idea as
	 * the Page X-Ray click list, which already drops these elements. `cky-` only
	 * as a class / id start (never "sticky-"). SQL twin in the heatmap ingest
	 * `reconcile_session_page_click_count()` — keep both patterns identical.
	 */
	const CONSENT_ELEMENT_REGEX = '/consent|cookie|gdpr|cmplz|onetrust|(^|[ .#])cky-/i';

	/**
	 * Is a clicked element part of a cookie / consent banner?
	 *
	 * Such a click is not engagement with the page: the recorder only starts
	 * after it, so the replay shows 0 clicks while the session counter said 1
	 * and the session passed the minimum-clicks threshold as human.
	 *
	 * @param string[] $parts Element class, id and selector (empty values ignored).
	 * @return bool
	 */
	public static function is_consent_element( $parts ) {
		$text = implode( ' ', array_filter( array_map( 'strval', (array) $parts ), 'strlen' ) );

		return '' !== $text && 1 === preg_match( self::CONSENT_ELEMENT_REGEX, $text );
	}

	/**
	 * Configured minimum click threshold.
	 *
	 * @return int
	 */
	public static function min_clicks_threshold() {
		$settings = self::settings();
		return isset( $settings['spam_min_clicks_threshold'] ) ? max( 0, intval( $settings['spam_min_clicks_threshold'] ) ) : 1;
	}

	/**
	 * Build a stable cache-key fragment for the active spam policy.
	 *
	 * @return string
	 */
	public static function cache_key( $exclude_spam = null ) {
		if ( ! self::should_exclude( $exclude_spam ) ) {
			return 'spam_filter_disabled_include_all';
		}

		// `ref1`: since OPT-562 a visit with an external referrer passes the
		// thresholds (see has_external_referrer()); older cached figures are stale.
		// `ref2`: since OPT-2810 a visit from a referrer spam domain is spam
		// whatever its engagement, and the active list is part of the policy.
		return 'spam_filter_enabled_' . self::duration_threshold() . '_' . self::min_scrolls_threshold() . '_' . self::min_clicks_threshold() . '_' . implode( '_', self::excluded_traffic_types() ) . '_ref2_' . substr( md5( implode( ',', self::spam_referrer_hosts() ) ), 0, 8 );
	}

	/**
	 * Normalize a host name the way the referrer rule compares hosts.
	 *
	 * Lowercase, one leading `www.` removed, and only plain DNS labels
	 * (a-z, 0-9, hyphen, dots between labels). Anything else returns ''.
	 * The SQL twin in external_referrer_sql() applies the same steps.
	 *
	 * @param string $host Host name.
	 * @return string Normalized host, or '' when it is not a valid host.
	 */
	public static function normalize_host( $host ) {
		$host = strtolower( (string) $host );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = (string) substr( $host, 4 );
		}

		return 1 === preg_match( '/^[a-z0-9-]+([.][a-z0-9-]+)*$/', $host ) ? $host : '';
	}

	/**
	 * Hosts that belong to this site (home_url() and site_url(), no `www.`).
	 *
	 * Their sub-domains are internal too (see has_external_referrer()).
	 *
	 * @return string[]
	 */
	public static function site_hosts() {
		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $url ) {
			$host = self::normalize_host( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$hosts[ $host ] = $host;
			}
		}

		/**
		 * Filter the hosts treated as this site by the referrer spam rule.
		 *
		 * @param string[] $hosts Normalized hosts (lowercase, no `www.`).
		 */
		$hosts = (array) apply_filters( 'opti_behavior_spam_site_hosts', array_values( $hosts ) );

		return array_values( array_filter( array_unique( array_map( array( __CLASS__, 'normalize_host' ), $hosts ) ), 'strlen' ) );
	}

	/**
	 * Host of a stored referrer, read exactly like the SQL twin.
	 *
	 * Only http / https. Authority = text after the first `://`, cut at the
	 * first `/`, `?` or `#`; user info (`…@`) and port dropped. So
	 * `https://evil.com/?u=mysite.com` is `evil.com`.
	 *
	 * @param string $referrer Stored referrer URL.
	 * @return string Normalized host, or ''.
	 */
	public static function referrer_host( $referrer ) {
		$referrer = strtolower( trim( (string) $referrer, ' ' ) );
		if ( 0 !== strpos( $referrer, 'http://' ) && 0 !== strpos( $referrer, 'https://' ) ) {
			return '';
		}

		$rest      = (string) substr( $referrer, strpos( $referrer, '://' ) + 3 );
		$parts     = preg_split( '/[\/?#]/', $rest, 2 );
		$authority = (string) $parts[0];
		$at        = strrpos( $authority, '@' );
		if ( false !== $at ) {
			$authority = (string) substr( $authority, $at + 1 );
		}
		$host = explode( ':', $authority, 2 );

		return self::normalize_host( $host[0] );
	}

	/**
	 * Referrer spam domains: the list shipped with the plugin plus the site's own.
	 *
	 * Sources, in this order: `includes/data/referrer-spam.txt` (our list, read
	 * locally, never downloaded), the "Extra spam domains" setting of the Traffic
	 * tab (one per line), then the filter. Every entry passes normalize_host(),
	 * so the result only holds plain lowercase hosts without `www.`.
	 *
	 * @since 1.11.0
	 * @return string[] Normalized hosts (may be empty).
	 */
	public static function spam_referrer_hosts() {
		if ( null !== self::$spam_referrer_hosts ) {
			return self::$spam_referrer_hosts;
		}

		$hosts = array();
		foreach ( self::read_packaged_spam_referrers() as $host ) {
			$hosts[] = $host;
		}

		$settings = self::settings();
		if ( isset( $settings['spam_referrer_hosts'] ) ) {
			$extra = is_array( $settings['spam_referrer_hosts'] )
				? $settings['spam_referrer_hosts']
				: preg_split( '/\r\n|\r|\n/', (string) $settings['spam_referrer_hosts'] );
			foreach ( (array) $extra as $line ) {
				$hosts[] = $line;
			}
		}

		/**
		 * Filter the referrer spam domains.
		 *
		 * @since 1.11.0
		 * @param string[] $hosts Hosts from the packaged list and the setting.
		 */
		$hosts = (array) apply_filters( 'opti_behavior_spam_referrer_hosts', $hosts );

		$clean = array();
		foreach ( $hosts as $host ) {
			$host = self::normalize_host( self::strip_host_decoration( $host ) );
			if ( '' !== $host ) {
				$clean[ $host ] = $host;
			}
		}

		self::$spam_referrer_hosts = array_values( $clean );

		return self::$spam_referrer_hosts;
	}

	/**
	 * Memo of spam_referrer_hosts() (one read per request).
	 *
	 * @var string[]|null
	 */
	private static $spam_referrer_hosts = null;

	/**
	 * Drop the memo (settings save, tests).
	 *
	 * @since 1.11.0
	 * @return void
	 */
	public static function flush_spam_referrer_hosts() {
		self::$spam_referrer_hosts = null;
	}

	/**
	 * Read the packaged list, one domain per line, `#` comments ignored.
	 *
	 * @return string[] Raw lines (normalized by the caller).
	 */
	private static function read_packaged_spam_referrers() {
		$path = dirname( __DIR__ ) . '/includes/data/referrer-spam.txt';
		if ( ! is_readable( $path ) ) {
			$path = __DIR__ . '/data/referrer-spam.txt';
		}
		if ( ! is_readable( $path ) ) {
			return array();
		}

		$lines = (array) @file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing / unreadable data file must never break tracking.
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$out[] = $line;
		}

		return $out;
	}

	/**
	 * Accept a pasted entry that carries a scheme, a path or a leading dot.
	 *
	 * `https://evil.com/path` → `evil.com`, `.evil.com` → `evil.com`. Anything
	 * still not a plain host is dropped by normalize_host().
	 *
	 * @param string $entry One list / setting line.
	 * @return string
	 */
	private static function strip_host_decoration( $entry ) {
		$entry = strtolower( trim( (string) $entry ) );
		if ( '' === $entry ) {
			return '';
		}

		$scheme = strpos( $entry, '://' );
		if ( false !== $scheme ) {
			$entry = (string) substr( $entry, $scheme + 3 );
		}
		$entry = (string) preg_replace( '/[\/?#].*$/', '', $entry );
		$entry = (string) preg_replace( '/^[.]+/', '', $entry );
		$at    = strrpos( $entry, '@' );
		if ( false !== $at ) {
			$entry = (string) substr( $entry, $at + 1 );
		}
		$entry = explode( ':', $entry, 2 );

		return (string) $entry[0];
	}

	/**
	 * Is this normalized host a referrer spam domain (exact or sub-domain)?
	 *
	 * @since 1.11.0
	 * @param string $host Host passed through normalize_host().
	 * @return bool
	 */
	public static function is_spam_referrer_host( $host ) {
		$host = self::normalize_host( $host );
		if ( '' === $host ) {
			return false;
		}

		foreach ( self::spam_referrer_hosts() as $spam_host ) {
			if ( $host === $spam_host || substr( $host, -( strlen( $spam_host ) + 1 ) ) === '.' . $spam_host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Does a stored referrer come from a referrer spam domain?
	 *
	 * @since 1.11.0
	 * @param string|null $referrer Stored `sessions.referrer`.
	 * @return bool
	 */
	public static function is_spam_referrer( $referrer ) {
		return self::is_spam_referrer_host( self::referrer_host( $referrer ) );
	}

	/**
	 * Does a session come from another site (search engine, social network, link)?
	 *
	 * True when the referrer is an http(s) URL with a valid host that is not
	 * this site nor one of its sub-domains. Such a visit is never spam: the
	 * duration / scroll / click thresholds only judge visits without a
	 * referring site (direct, unknown or internal). Bot / automated sessions
	 * keep their own type (callers check that first).
	 *
	 * @param string|null $referrer Stored `sessions.referrer`.
	 * @return bool
	 */
	public static function has_external_referrer( $referrer ) {
		$host = self::referrer_host( $referrer );
		if ( '' === $host ) {
			return false;
		}

		// A known referrer spam domain is not a referring site: it never lifts
		// the thresholds, and evaluate_classification() flags it spam outright.
		if ( self::is_spam_referrer_host( $host ) ) {
			return false;
		}

		foreach ( self::site_hosts() as $site_host ) {
			if ( $host === $site_host || substr( $host, -( strlen( $site_host ) + 1 ) ) === '.' . $site_host ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * SQL twin of has_external_referrer() for a sessions-table alias.
	 *
	 * Boolean expression, never NULL (a missing session row = false). Uses no
	 * `%` so it can sit inside a $wpdb->prepare() query. Compares the parsed
	 * host, never a sub-string of the URL.
	 *
	 * @param string $alias Sessions table alias ('' = bare column).
	 * @return string SQL condition in parentheses.
	 */
	public static function external_referrer_sql( $alias = 's' ) {
		$alias  = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		$prefix = $alias ? $alias . '.' : '';

		$ref  = "LOWER(TRIM(COALESCE({$prefix}referrer, '')))";
		$host = self::referrer_host_sql( $alias );

		$conditions = array(
			"(LEFT({$ref}, 7) = 'http://' OR LEFT({$ref}, 8) = 'https://')",
			"{$host} REGEXP '^[a-z0-9-]+([.][a-z0-9-]+)*$'",
		);
		// Site hosts passed normalize_host(): [a-z0-9.-] only, safe as literals.
		foreach ( self::site_hosts() as $site_host ) {
			$conditions[] = "{$host} <> '{$site_host}'";
			$conditions[] = "RIGHT({$host}, " . ( strlen( $site_host ) + 1 ) . ") <> '.{$site_host}'";
		}

		// A referrer spam domain is never a referring site (SQL twin of
		// has_external_referrer()).
		$spam_sql = self::spam_referrer_sql( $alias );
		if ( '(0)' !== $spam_sql ) {
			$conditions[] = 'NOT ' . $spam_sql;
		}

		return '(' . implode( ' AND ', $conditions ) . ')';
	}

	/**
	 * Host expression of a stored referrer (SQL twin of referrer_host()).
	 *
	 * Lowercased, authority after the first `://` cut at `/ ? #`, user info and
	 * port dropped, one leading `www.` removed. No `%`, so it can sit inside a
	 * $wpdb->prepare() query.
	 *
	 * @since 1.11.0
	 * @param string $alias Sessions table alias ('' = bare column).
	 * @return string SQL expression.
	 */
	public static function referrer_host_sql( $alias = 's' ) {
		$alias  = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		$prefix = $alias ? $alias . '.' : '';

		$ref  = "LOWER(TRIM(COALESCE({$prefix}referrer, '')))";
		$rest = "SUBSTRING({$ref}, LOCATE('://', {$ref}) + 3)";
		$auth = "SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX({$rest}, '/', 1), '?', 1), '#', 1)";
		$raw  = "SUBSTRING_INDEX(SUBSTRING_INDEX({$auth}, '@', -1), ':', 1)";

		return "(CASE WHEN LEFT({$raw}, 4) = 'www.' THEN SUBSTRING({$raw}, 5) ELSE {$raw} END)";
	}

	/**
	 * SQL twin of is_spam_referrer(): the referrer host is a spam domain.
	 *
	 * Exact host or sub-domain, compared on the parsed host, never on a
	 * sub-string of the URL. The hosts come from spam_referrer_hosts(), so they
	 * passed normalize_host() ([a-z0-9.-] only) and are safe as SQL literals.
	 * Empty list = `(0)` (never true), so nothing changes on a site that emptied
	 * the list through the filter.
	 *
	 * @since 1.11.0
	 * @param string $alias Sessions table alias ('' = bare column).
	 * @return string SQL condition in parentheses.
	 */
	public static function spam_referrer_sql( $alias = 's' ) {
		$hosts = self::spam_referrer_hosts();
		if ( empty( $hosts ) ) {
			return '(0)';
		}

		$host = self::referrer_host_sql( $alias );
		$list = "'" . implode( "','", $hosts ) . "'";

		// Exact host, or any sub-domain: the last 2 / 3 / 4 labels of the host
		// are tested against the same list, so one IN per depth covers
		// `a.b.spam.tld` without one LIKE per domain.
		$tests = array( "{$host} IN ({$list})" );
		for ( $labels = 2; $labels <= 4; $labels++ ) {
			$tests[] = "SUBSTRING_INDEX({$host}, '.', -{$labels}) IN ({$list})";
		}

		return '((' . implode( ') OR (', $tests ) . '))';
	}

	/**
	 * Wrap a threshold condition so referred visits always pass it.
	 *
	 * @param string $threshold_sql Condition "duration >= … AND …" (no leading AND).
	 * @param string $alias         Sessions table alias.
	 * @return string SQL condition in parentheses.
	 */
	public static function referrer_or_thresholds_sql( $threshold_sql, $alias = 's' ) {
		$human = '(' . self::external_referrer_sql( $alias ) . ' OR (' . $threshold_sql . '))';

		// A referrer spam domain never passes, whatever its engagement: readers
		// drop it even before the stored verdict is repaired (OPT-2810).
		$spam_sql = self::spam_referrer_sql( $alias );
		if ( '(0)' === $spam_sql ) {
			return $human;
		}

		return '(NOT ' . $spam_sql . ' AND ' . $human . ')';
	}

	/**
	 * Build the duration expression for a sessions table alias.
	 *
	 * @param string $alias Sessions table alias.
	 * @return string SQL expression.
	 */
	public static function duration_sql( $alias = 's' ) {
		$alias = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		$prefix = $alias ? $alias . '.' : '';

		return "GREATEST(COALESCE({$prefix}duration, 0), COALESCE(TIMESTAMPDIFF(SECOND, {$prefix}start_time, COALESCE({$prefix}end_time, {$prefix}start_time)), 0))";
	}

	/**
	 * Build the canonical recordings/report duration expression.
	 *
	 * Use the largest reliable duration source. Recording rows can lag behind
	 * the Free heartbeat/session duration when mobile unload or incremental
	 * saves arrive out of order, so a stale recording duration must not make a
	 * real engaged session look short to spam filtering.
	 *
	 * @param string $recording_alias Recordings table alias.
	 * @param string $session_alias   Sessions table alias.
	 * @return string SQL expression.
	 */
	public static function recording_duration_sql( $recording_alias = 'r', $session_alias = 's' ) {
		$recording_alias = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $recording_alias );
		$recording_prefix = $recording_alias ? $recording_alias . '.' : '';
		$session_duration = self::duration_sql( $session_alias );

		return "GREATEST(COALESCE({$recording_prefix}duration, 0), {$session_duration})";
	}

	/**
	 * Build a SQL fragment for excluding spam/bot/automated traffic.
	 *
	 * @param string $alias       Table alias.
	 * @param string $column      Traffic type column.
	 * @param string    $conjunction  SQL conjunction, usually AND.
	 * @param bool|null $exclude_spam Optional reporting override. Null follows the
	 *                                global Traffic Behavior toggle; an explicit
	 *                                boolean is a per-request override that wins
	 *                                even while the global toggle is off (used by
	 *                                the recordings-surface contract, RF-47F).
	 * @return string
	 */
	public static function traffic_type_sql( $alias = 's', $column = 'traffic_type', $conjunction = 'AND', $exclude_spam = null ) {
		$apply = ( null === $exclude_spam ) ? self::should_exclude() : (bool) $exclude_spam;

		if ( ! $apply ) {
			return '';
		}

		$alias       = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $alias );
		$column      = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
		$conjunction = strtoupper( trim( (string) $conjunction ) );
		$conjunction = in_array( $conjunction, array( 'AND', 'WHERE' ), true ) ? $conjunction : 'AND';
		$qualified   = $alias ? "{$alias}.{$column}" : $column;
		$values      = "'" . implode( "','", array_map( 'esc_sql', self::excluded_traffic_types() ) ) . "'";

		return " {$conjunction} ({$qualified} IS NULL OR {$qualified} = '' OR {$qualified} NOT IN ({$values}))";
	}

	/**
	 * Build a shared sessions-table spam policy fragment.
	 *
	 * This is the canonical report-page policy for session-grain metrics. Exclusion
	 * keys strictly on the STORED traffic_type that the classifier already persisted
	 * (ingest heartbeat / session-end beacon / post-event save / repair migration)
	 * using the robust multi-source engagement contract in classify_session(). It
	 * returns an empty fragment when spam detection is disabled so the caller
	 * includes all sessions.
	 *
	 * Reporting must honor that stored verdict and must NOT re-derive its own verdict
	 * at query time. The previous implementation re-evaluated duration/scroll/click
	 * here using an events-only (16/17, 32/33) signal that lagged behind the canonical
	 * classifier: a human-flagged session whose heatmap click events had not yet
	 * flushed — or that engaged via session_pages counters rather than raw events, or
	 * an admin's own browsing session — was silently excluded even though its stored
	 * traffic_type was 'human'. That produced the report divergence where the count
	 * tiles / funnels dropped sessions the traffic_classification widget still counted
	 * as human. Keying only on the stored flag guarantees every surface (count tiles,
	 * funnels, avg tiles, repository counts, traffic_classification widget, Pro
	 * surfaces) agrees on which sessions are excluded.
	 *
	 * @param string    $session_alias Sessions table alias.
	 * @param string    $conjunction   SQL conjunction, usually AND.
	 * @param bool|null $exclude_spam  Optional reporting override.
	 * @return string SQL fragment beginning with the requested conjunction.
	 */
	public static function session_sql( $session_alias = 's', $conjunction = 'AND', $exclude_spam = null ) {
		if ( ! self::should_exclude( $exclude_spam ) ) {
			return '';
		}

		return self::traffic_type_sql( $session_alias, 'traffic_type', $conjunction, true );
	}

	/**
	 * Build recordings-specific threshold SQL fragments.
	 *
	 * @param string $recording_alias Recordings table alias.
	 * @param string $session_alias   Sessions table alias.
	 * @param string    $scroll_alias    Derived scroll table alias.
	 * @param bool|null $exclude_spam    Optional reporting override.
	 * @return array
	 */
	public static function recordings_threshold_sql( $recording_alias = 'r', $session_alias = 's', $scroll_alias = 'spam_scrolls', $exclude_spam = null ) {
		global $wpdb;

		// Recordings-surface override contract: a null request follows the global
		// Traffic Behavior toggle (via should_exclude()), but an explicit per-request
		// boolean always wins. The recordings list exposes its own exclude_spam
		// control, so an admin who explicitly requests threshold filtering must get
		// it even while the product-wide spam_detection_enabled toggle is off
		// (RF-47F; this mirrors the Pro get_recordings_spam_filter_sql() fallback
		// semantics that this canonical helper replaced). Explicit false likewise
		// disables filtering. Session-grain reporting (session_sql) intentionally
		// keeps the stricter disabled-means-off-everywhere policy.
		$apply_thresholds = ( null === $exclude_spam ) ? self::should_exclude() : (bool) $exclude_spam;

		if ( ! $apply_thresholds ) {
			return array(
				'join'      => '',
				'where'     => '',
				'values'    => array(),
				'cache_key' => self::cache_key( $exclude_spam ),
			);
		}

		$recording_alias = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $recording_alias );
		$session_alias   = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $session_alias );
		$scroll_alias    = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $scroll_alias );
		$scroll_alias    = $scroll_alias ? $scroll_alias : 'spam_scrolls';

		$recording_prefix  = $recording_alias ? $recording_alias . '.' : '';
		$recording_session = $recording_prefix . 'session_id';
		$recording_clicks  = $recording_prefix . 'click_count';
		$page_alias        = $scroll_alias . '_pages';
		$event_alias       = $scroll_alias . '_events';
		$spam_duration     = self::duration_threshold();
		$spam_scrolls      = self::min_scrolls_threshold();
		$spam_clicks       = self::min_clicks_threshold();
		$duration_sql      = "GREATEST(" . self::recording_duration_sql( $recording_alias, $session_alias ) . ", COALESCE({$page_alias}.duration, 0))";
		$traffic_where     = self::traffic_type_sql( $session_alias, 'traffic_type', 'AND', true );

		// Engagement gate must never misread a heatmap-only human session as spam.
		// The per-page beacon counters (session_pages.clicks_count / scroll_depth) can
		// read 0 for a session whose interactions were recorded only through the heatmap
		// tracker, while the real heatmap events (16/17 clicks, 32/33 scrolls) prove the
		// engagement. GREATEST(existing contract, real heatmap event count) keeps the
		// original counter-based value as the primary source and only ever RAISES it with
		// the observed events. It is monotonic upward, so the gate can admit more genuine
		// sessions but can never newly exclude one that passed before; working sessions
		// whose beacon counters already meet or exceed their event counts are unchanged.
		$scroll_sql        = "GREATEST(
			(CASE WHEN COALESCE({$page_alias}.page_count, 0) > 0 THEN COALESCE({$page_alias}.scroll_count, 0) ELSE COALESCE({$event_alias}.scroll_count, 0) END),
			COALESCE({$event_alias}.scroll_count, 0)
		)";
		// The recording's own click_count is a first-class engagement source, not a
		// last-resort fallback. Before 1.9.0.7 it was only consulted when the session
		// had NO heatmap-event row at all, so a session that produced scroll events
		// but no click events scored 0 clicks and was excluded as spam even though its
		// recording had recorded real clicks — this zeroed the recorded-sessions KPI
		// scope (DKPI-003). GREATEST() keeps the existing counter-based value as the
		// primary source and only ever RAISES it, so the gate can admit more genuine
		// sessions but can never newly exclude one that passed before.
		$click_sql         = "GREATEST(
			(CASE WHEN COALESCE({$page_alias}.page_count, 0) > 0 THEN COALESCE({$page_alias}.click_count, 0) WHEN {$event_alias}.session_id IS NULL THEN COALESCE({$recording_clicks}, 0) ELSE COALESCE({$event_alias}.click_count, 0) END),
			COALESCE({$event_alias}.click_count, 0),
			COALESCE({$recording_clicks}, 0)
		)";

		// Ghost-session tolerance: the WHERE below must NOT require a sessions-table
		// row ({$session_id} IS NOT NULL). A recording's session row can be missing
		// (cleanup/retention deleted sessions while recordings + session_pages
		// remain, or the row was never ingested). The engagement contract is
		// already multi-source (recordings, session_pages, heatmap events), so a
		// missing session row must fall through to those fallbacks instead of
		// being treated as spam. Requiring s.id previously excluded EVERY
		// recording when the sessions table lost rows, zeroing the heatmap DETAIL
		// page (0 sessions / 0 clicks) while the heatmap LIST — which counts from
		// session_pages — still showed the sessions. The stored-verdict exclusion
		// still applies whenever the session row exists (traffic_type NOT IN
		// spam/bot/... — that clause is NULL-tolerant by construction).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Returns derived-table SQL fragments using fixed plugin table names and sanitized aliases.
		$fragments = array(
			'join'      => " LEFT JOIN (
					SELECT
						session_id,
						COUNT(*) AS page_count,
						MAX(COALESCE(duration, 0)) AS duration,
						SUM(CASE WHEN COALESCE(scroll_depth, 0) > 0 THEN 1 ELSE 0 END) AS scroll_count,
						SUM(COALESCE(clicks_count, 0)) AS click_count
					FROM " . Opti_Behavior_DB::table( 'session_pages' ) . "
					GROUP BY session_id
				) {$page_alias} ON {$recording_session} = {$page_alias}.session_id
				LEFT JOIN (
					" . Opti_Behavior_Heatmap_Engagement_Counters::session_counts_subquery_sql() . "
				) {$event_alias} ON {$recording_session} = {$event_alias}.session_id",
			'where'     => "(1=1
				{$traffic_where}
				AND " . self::referrer_or_thresholds_sql( "{$duration_sql} >= %d
				AND {$scroll_sql} >= %d
				AND {$click_sql} >= %d", $session_alias ) . ')',
			'values'    => array( $spam_duration, $spam_scrolls, $spam_clicks ),
			'cache_key' => self::cache_key( true ),
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $fragments;
	}

	/**
	 * Read the canonical multi-source engagement metrics for one session.
	 *
	 * Single source of truth for both the ingest (heartbeat) and refresh
	 * classification paths. Prefers session-page timeline counts, then legacy
	 * heatmap event aggregates, then recording metadata, and always takes the
	 * largest reliable duration source (recording, session, wall-clock, page).
	 *
	 * @param string $session_id Session ID.
	 * @return array|null Normalized metrics { traffic_type, spam_reason, referrer, duration, scrolls, clicks }, or null when the session row is missing.
	 */
	public static function get_session_classification_metrics( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( (string) $session_id );
		if ( '' === $session_id ) {
			return null;
		}

		// Static derived-table SQL (fixed plugin table names only); with `true` it
		// carries exactly one `%s` — the 4th placeholder of the prepare() below.
		$events_sql = Opti_Behavior_Heatmap_Engagement_Counters::session_counts_subquery_sql( true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uses fixed plugin tables from $wpdb->prefix; $events_sql is a static fragment holding the 4th %s; session IDs are passed through placeholders.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table names come from Opti_Behavior_DB::table(), never from input; every value is bound by prepare().
		$row = Opti_Behavior_DB::db()->get_row(
			$wpdb->prepare(
				"SELECT
					s.id,
					COALESCE(s.traffic_type, '') AS traffic_type,
					s.spam_reason,
					COALESCE(s.referrer, '') AS referrer,
					GREATEST(
						COALESCE(r.recording_duration, 0),
						COALESCE(s.duration, 0),
						COALESCE(TIMESTAMPDIFF(SECOND, s.start_time, COALESCE(s.end_time, s.start_time)), 0),
						COALESCE(sp.page_duration, 0)
					) AS duration_seconds,
					COALESCE(sp.page_count, 0) AS page_count,
					COALESCE(sp.scroll_count, 0) AS page_scroll_count,
					COALESCE(sp.click_count, 0) AS page_click_count,
					COALESCE(ev.has_events, 0) AS has_event_counts,
					COALESCE(ev.scroll_count, 0) AS event_scroll_count,
					COALESCE(ev.click_count, 0) AS event_click_count,
					COALESCE(r.click_count, 0) AS recording_click_count
				FROM " . Opti_Behavior_DB::table( 'sessions' ) . " s
				LEFT JOIN (
					SELECT session_id, MAX(COALESCE(duration, 0)) AS recording_duration, MAX(COALESCE(click_count, 0)) AS click_count
					FROM " . Opti_Behavior_DB::table( 'recordings' ) . "
					WHERE session_id = %s
					GROUP BY session_id
				) r ON s.id = r.session_id
				LEFT JOIN (
					SELECT
						session_id,
						COUNT(*) AS page_count,
						MAX(COALESCE(duration, 0)) AS page_duration,
						SUM(CASE WHEN COALESCE(scroll_depth, 0) > 0 THEN 1 ELSE 0 END) AS scroll_count,
						SUM(COALESCE(clicks_count, 0)) AS click_count
					FROM " . Opti_Behavior_DB::table( 'session_pages' ) . "
					WHERE session_id = %s
					GROUP BY session_id
				) sp ON s.id = sp.session_id
				LEFT JOIN (
					{$events_sql}
				) ev ON s.id = ev.session_id
				WHERE s.id = %s
				LIMIT 1",
				$session_id,
				$session_id,
				$session_id,
				$session_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! $row ) {
			return null;
		}

		$duration     = max( 0, (int) $row->duration_seconds );
		// Parity with recordings_threshold_sql(): the scroll count is the MAX of
		// the two sources, never the page-based one alone. `page_scroll_count` is
		// the number of PAGES with scroll_depth > 0, so a single-page visit can
		// never exceed 1 there and was always flagged `few_scrolls` under the
		// default threshold of 2 — even with real scroll events recorded (seen:
		// 7 scrolls to 100 % depth, 27 clicks, still `few_scrolls`). Like the click
		// fan-in below, max() can only ADMIT more sessions as human.
		$scroll_count = max( (int) $row->page_scroll_count, (int) $row->event_scroll_count );

		// Engagement-gate parity with recordings_threshold_sql() (2026-08-16
		// incident fix): the click count is the MAX across every reliable
		// source — session_pages beacon counters, heatmap click events (16/17),
		// and recording metadata — never an either/or fallback. The old
		// fallback chain read 0 clicks for sessions whose only click evidence
		// lived in a source the chain skipped (e.g. a session_pages row with
		// clicks_count = 0 masked real heatmap 16/17 events), so genuinely
		// engaged sessions were flagged `few_clicks` spam and then mass-deleted
		// by the spam cleanup tiers. max() is monotonic upward: it can only
		// ADMIT more sessions as human, never newly classify one as spam, so a
		// session with ANY real click can never be flagged `few_clicks`.
		$click_count = max(
			(int) $row->page_click_count,
			(int) $row->event_click_count,
			(int) $row->recording_click_count
		);

		// Extension point for click evidence that lives outside the core session
		// tables. A form engagement (field focus/typing/select + submission) is
		// proof of a real click, but that evidence lives in PRO-only form tables
		// this FREE filter must not hard-reference. PRO hooks this to admit form
		// sessions as human, keyed on the session's OWN unique id. Combined with
		// max() it is monotonic upward like the source fan-in above: it can only
		// ADMIT more sessions as human, never newly flag one as spam — so a
		// session that touched a form can never be classified `few_clicks`.
		$click_count = max(
			$click_count,
			(int) apply_filters( 'opti_behavior_session_click_evidence', 0, $session_id )
		);

		return array(
			'traffic_type' => (string) $row->traffic_type,
			'spam_reason'  => $row->spam_reason,
			'referrer'     => (string) $row->referrer,
			'duration'     => $duration,
			'scrolls'      => $scroll_count,
			'clicks'       => $click_count,
		);
	}

	/**
	 * Evaluate the spam verdict for engagement metrics against active thresholds.
	 *
	 * Pure decision function (no I/O). A session is human only when it satisfies
	 * ALL configured duration, scroll, and click thresholds; otherwise it is spam
	 * and the failing criteria form the spam reason.
	 *
	 * A visit that arrived from another site (has_external_referrer()) is
	 * always human: the thresholds only judge direct / unknown / internal
	 * visits (OPT-562). A null referrer keeps the threshold-only behaviour for
	 * callers that do not pass it.
	 *
	 * @param int         $duration     Duration in seconds.
	 * @param int         $scroll_count Scroll count.
	 * @param int         $click_count  Click count.
	 * @param string|null $referrer     Optional stored session referrer.
	 * @return array { type: 'human'|'spam', reason: string|null, reasons: string[], referred: bool }
	 */
	public static function evaluate_classification( $duration, $scroll_count, $click_count, $referrer = null ) {
		// A referrer spam domain is spam whatever the duration and the clicks.
		if ( null !== $referrer && self::is_spam_referrer( $referrer ) ) {
			return array(
				'type'     => 'spam',
				'reason'   => 'spam_referrer',
				'reasons'  => array( 'spam_referrer' ),
				'referred' => false,
			);
		}

		if ( null !== $referrer && self::has_external_referrer( $referrer ) ) {
			return array(
				'type'     => 'human',
				'reason'   => null,
				'reasons'  => array(),
				'referred' => true,
			);
		}

		$reasons = array();

		if ( (int) $duration < self::duration_threshold() ) {
			$reasons[] = 'short_duration';
		}
		if ( (int) $scroll_count < self::min_scrolls_threshold() ) {
			$reasons[] = 'few_scrolls';
		}
		if ( (int) $click_count < self::min_clicks_threshold() ) {
			$reasons[] = 'few_clicks';
		}

		return array(
			'type'     => empty( $reasons ) ? 'human' : 'spam',
			'reason'   => empty( $reasons ) ? null : implode( ',', $reasons ),
			'reasons'  => $reasons,
			'referred' => false,
		);
	}

	/**
	 * One-time repair of sessions mis-flagged `few_scrolls` (1.9.1 incident).
	 *
	 * Cron hook + state option. State: { started, done, cursor, processed, changed }.
	 */
	const FEW_SCROLLS_REPAIR_HOOK   = 'opti_behavior_spam_few_scrolls_repair';
	const FEW_SCROLLS_REPAIR_OPTION = 'opti_behavior_spam_few_scrolls_repair';

	/**
	 * One-time repair of stored spam sessions that came from another site
	 * (OPT-562: a referred visit is never spam). The daily spam purge deletes
	 * spam rows, so this runs on its own instead of waiting for a Recalculate.
	 */
	const REFERRER_REPAIR_HOOK   = 'opti_behavior_spam_referrer_repair';
	const REFERRER_REPAIR_OPTION = 'opti_behavior_spam_referrer_repair';

	/**
	 * Wire the one-time repairs (called once from the core bootstrap).
	 *
	 * @since 1.9.1.1
	 * @return void
	 */
	public static function register_repair_hooks() {
		add_action( self::FEW_SCROLLS_REPAIR_HOOK, array( __CLASS__, 'run_few_scrolls_repair_tick' ) );
		add_action( 'init', array( __CLASS__, 'maybe_start_few_scrolls_repair' ), 31 );
		add_action( self::REFERRER_REPAIR_HOOK, array( __CLASS__, 'run_referrer_repair_tick' ) );
		add_action( 'init', array( __CLASS__, 'maybe_start_referrer_repair' ), 31 );
		add_action( self::SPAM_REFERRER_REPAIR_HOOK, array( __CLASS__, 'run_spam_referrer_repair_tick' ) );
		add_action( 'init', array( __CLASS__, 'maybe_start_spam_referrer_repair' ), 31 );
	}

	/**
	 * One-time repair of stored sessions that came from a referrer spam domain
	 * (OPT-2810). The other repairs only read `traffic_type = 'spam'` rows: this
	 * one works the other way round (human / unclassified → spam).
	 */
	const SPAM_REFERRER_REPAIR_HOOK   = 'opti_behavior_spam_referrer_list_repair';
	const SPAM_REFERRER_REPAIR_OPTION = 'opti_behavior_spam_referrer_list_repair';

	/**
	 * Queue the spam-referrer repair once per site.
	 *
	 * @since 1.11.0
	 * @return void
	 */
	public static function maybe_start_spam_referrer_repair() {
		self::maybe_start_repair( self::SPAM_REFERRER_REPAIR_HOOK, self::SPAM_REFERRER_REPAIR_OPTION );
	}

	/**
	 * Run one time-boxed pass of the spam-referrer repair.
	 *
	 * @since 1.11.0
	 * @param float|null $budget_seconds Optional time budget (tests); default 15 s.
	 * @return array Final state for this pass.
	 */
	public static function run_spam_referrer_repair_tick( $budget_seconds = null ) {
		$state = get_option( self::SPAM_REFERRER_REPAIR_OPTION );
		if ( ! is_array( $state ) ) {
			$state = array( 'started' => time(), 'done' => 0, 'cursor' => null, 'processed' => 0, 'changed' => 0 );
		}
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		// classify_session() is a no-op while spam detection is off: check again
		// tomorrow instead of marking the repair done against unread rows.
		if ( ! self::is_enabled() ) {
			if ( ! wp_next_scheduled( self::SPAM_REFERRER_REPAIR_HOOK ) ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, self::SPAM_REFERRER_REPAIR_HOOK );
			}
			return $state;
		}

		// Nothing to look for: an empty list (filter) finishes the repair.
		if ( empty( self::spam_referrer_hosts() ) ) {
			$state['done']     = 1;
			$state['finished'] = time();
			$state['cursor']   = null;
			update_option( self::SPAM_REFERRER_REPAIR_OPTION, $state, 'yes' );
			return $state;
		}

		$budget   = is_numeric( $budget_seconds ) ? (float) $budget_seconds : 15.0;
		$deadline = microtime( true ) + max( 1.0, $budget );

		do {
			$batch = self::reclassify_spam_referrer_sessions_batch(
				array(
					'limit'  => 200,
					'cursor' => isset( $state['cursor'] ) ? $state['cursor'] : null,
				)
			);

			$state['processed'] = (int) $state['processed'] + (int) $batch['processed'];
			$state['changed']   = (int) $state['changed'] + (int) $batch['changed'];
			$state['cursor']    = $batch['cursor'];

			if ( ! empty( $batch['done'] ) ) {
				$state['done']     = 1;
				$state['finished'] = time();
				$state['cursor']   = null;
				break;
			}
		} while ( microtime( true ) < $deadline );

		update_option( self::SPAM_REFERRER_REPAIR_OPTION, $state, 'yes' );

		if ( empty( $state['done'] ) ) {
			if ( ! wp_next_scheduled( self::SPAM_REFERRER_REPAIR_HOOK ) ) {
				wp_schedule_single_event( time() + 60, self::SPAM_REFERRER_REPAIR_HOOK );
			}
		} elseif ( (int) $state['changed'] > 0 ) {
			self::clear_traffic_classification_caches();
		}

		return $state;
	}

	/**
	 * One batch of stored human / unclassified sessions whose referrer is a
	 * referrer spam domain, re-run through classify_session() (→ spam).
	 *
	 * Bot / automated rows are left alone (classify_session() protects them and
	 * the WHERE clause leaves them out).
	 *
	 * @since 1.11.0
	 * @param array $args { limit, cursor }.
	 * @return array { processed, changed, done, cursor }
	 */
	public static function reclassify_spam_referrer_sessions_batch( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, array( 'limit' => 100, 'cursor' => null ) );

		$limit  = max( 1, (int) $args['limit'] );
		$cursor = is_array( $args['cursor'] ) ? $args['cursor'] : null;

		$sessions = Opti_Behavior_DB::table( 'sessions' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Safety check before a data-repair scan.
		if ( Opti_Behavior_DB::db()->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions ) ) !== $sessions ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => null );
		}

		$spam_sql = self::spam_referrer_sql( '' );
		if ( '(0)' === $spam_sql ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => null );
		}

		$where  = "(traffic_type IS NULL OR traffic_type NOT IN ('spam','bot','automated')) AND " . $spam_sql;
		$params = array();

		if ( $cursor && isset( $cursor['time'], $cursor['id'] ) ) {
			$where   .= ' AND (start_time < %s OR (start_time = %s AND id < %s))';
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['id'];
		}

		$params[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed plugin table from $wpdb->prefix; the WHERE clause is literal SQL (hosts normalized to [a-z0-9.-]) plus %s/%d placeholders bound through $wpdb->prepare.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time data-repair scan; no caching needed.
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT id, start_time FROM {$sessions} WHERE {$where} ORDER BY start_time DESC, id DESC LIMIT %d",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $rows ) ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => $cursor );
		}

		$changed = 0;
		$last    = $cursor;
		foreach ( $rows as $row ) {
			$res = self::classify_session( $row->id );
			if ( ! empty( $res['changed'] ) ) {
				++$changed;
			}
			$last = array(
				'time' => (string) $row->start_time,
				'id'   => (string) $row->id,
			);
		}

		$done = count( $rows ) < $limit;

		if ( $done && $changed > 0 ) {
			self::clear_traffic_classification_caches();
		}

		return array(
			'processed' => count( $rows ),
			'changed'   => $changed,
			'done'      => $done,
			'cursor'    => $last,
		);
	}

	/**
	 * Queue the referrer repair once per site (same rules as the few_scrolls one).
	 *
	 * @return void
	 */
	public static function maybe_start_referrer_repair() {
		self::maybe_start_repair( self::REFERRER_REPAIR_HOOK, self::REFERRER_REPAIR_OPTION );
	}

	/**
	 * Run one time-boxed pass of the referrer repair: spam rows with an
	 * external referrer go back through classify_session() (→ human).
	 *
	 * @param float|null $budget_seconds Optional time budget (tests); default 15 s.
	 * @return array Final state for this pass.
	 */
	public static function run_referrer_repair_tick( $budget_seconds = null ) {
		return self::run_repair_tick(
			self::REFERRER_REPAIR_HOOK,
			self::REFERRER_REPAIR_OPTION,
			array( 'external_referrer_only' => true ),
			$budget_seconds
		);
	}

	/**
	 * Queue the repair once per site, and re-queue it if its cron event was lost.
	 *
	 * 1.9.1 flagged every session `few_scrolls` whenever the Traffic settings were
	 * saved on a lean-events site with a scroll threshold of 1 or more (see
	 * mark_spam_sessions()). Fixing the marker stops new damage but leaves those
	 * rows flagged, so every reporting page keeps hiding them. This re-checks
	 * exactly that population with the canonical per-session classifier: rows that
	 * genuinely fail the thresholds keep their verdict, the rest return to human.
	 * Admin / cron / CLI requests only — never a visitor page view.
	 *
	 * @since 1.9.1.1
	 * @return void
	 */
	public static function maybe_start_few_scrolls_repair() {
		self::maybe_start_repair( self::FEW_SCROLLS_REPAIR_HOOK, self::FEW_SCROLLS_REPAIR_OPTION );
	}

	/**
	 * Queue a one-time repair once per site; re-queue it if its event was lost.
	 * Admin / cron / CLI requests only — never a visitor page view.
	 *
	 * @param string $hook   Cron hook.
	 * @param string $option State option.
	 * @return void
	 */
	private static function maybe_start_repair( $hook, $option ) {
		if ( wp_doing_ajax() || ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}

		$state = get_option( $option );
		if ( is_array( $state ) && ! empty( $state['done'] ) ) {
			return;
		}

		if ( ! is_array( $state ) ) {
			$state = array(
				'started'   => time(),
				'done'      => 0,
				'cursor'    => null,
				'processed' => 0,
				'changed'   => 0,
			);
			if ( ! add_option( $option, $state, '', 'yes' ) ) {
				return; // Another request won the race and owns the schedule.
			}
		}

		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + 30, $hook );
		}
	}

	/**
	 * Run one time-boxed pass of the `few_scrolls` repair.
	 *
	 * @since 1.9.1.1
	 * @param float|null $budget_seconds Optional time budget (tests); default 15 s.
	 * @return array Final state for this pass.
	 */
	public static function run_few_scrolls_repair_tick( $budget_seconds = null ) {
		return self::run_repair_tick(
			self::FEW_SCROLLS_REPAIR_HOOK,
			self::FEW_SCROLLS_REPAIR_OPTION,
			array( 'reason_like' => 'few_scrolls' ),
			$budget_seconds
		);
	}

	/**
	 * One time-boxed pass of a one-time repair over stored spam rows.
	 *
	 * @param string     $hook           Cron hook (re-queued while not done).
	 * @param string     $option         State option.
	 * @param array      $scope          Extra reclassify_flagged_sessions_batch() args.
	 * @param float|null $budget_seconds Optional time budget; default 15 s.
	 * @return array Final state for this pass.
	 */
	private static function run_repair_tick( $hook, $option, $scope, $budget_seconds = null ) {
		$state = get_option( $option );
		if ( ! is_array( $state ) ) {
			$state = array( 'started' => time(), 'done' => 0, 'cursor' => null, 'processed' => 0, 'changed' => 0 );
		}
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		// classify_session() is a no-op while spam detection is off; stored spam
		// verdicts hide nothing in that mode either. Check again tomorrow instead of
		// marking the repair done against rows it could not evaluate.
		if ( ! self::is_enabled() ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, $hook );
			}
			return $state;
		}

		$budget   = is_numeric( $budget_seconds ) ? (float) $budget_seconds : 15.0;
		$deadline = microtime( true ) + max( 1.0, $budget );

		do {
			$batch = self::reclassify_flagged_sessions_batch(
				array_merge(
					(array) $scope,
					array(
						'limit'       => 200,
						'window_days' => 0,
						'cursor'      => isset( $state['cursor'] ) ? $state['cursor'] : null,
					)
				)
			);

			$state['processed'] = (int) $state['processed'] + (int) $batch['processed'];
			$state['changed']   = (int) $state['changed'] + (int) $batch['changed'];
			$state['cursor']    = $batch['cursor'];

			if ( ! empty( $batch['done'] ) ) {
				$state['done']     = 1;
				$state['finished'] = time();
				$state['cursor']   = null;
				break;
			}
		} while ( microtime( true ) < $deadline );

		update_option( $option, $state, 'yes' );

		if ( empty( $state['done'] ) ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_single_event( time() + 60, $hook );
			}
		} elseif ( (int) $state['changed'] > 0 ) {
			self::clear_traffic_classification_caches();
		}

		return $state;
	}

	/**
	 * Bulk-mark spam among sessions that are currently human / unclassified.
	 *
	 * Single SQL implementation behind every bulk recalculation (the settings
	 * "Recalculate" batches, the on-save recalculation and the scheduled spam
	 * cleanup). It reads the same multi-source engagement contract as
	 * get_session_classification_metrics() and recordings_threshold_sql():
	 *   duration = GREATEST(recording, session, wall clock, longest page)
	 *   scrolls  = GREATEST(pages scrolled, scroll counter / events)
	 *   clicks   = GREATEST(page beacons, click counter / events, recording)
	 *
	 * The two older bulk copies counted scrolls and clicks ONLY from
	 * optibehavior_events (event IN (32,33) / (16,17)). Lean events mode stopped
	 * writing scroll rows there, so every recalculation read 0 scrolls for every
	 * session and — with a scroll threshold of 1 or more — flagged the whole
	 * sessions table `few_scrolls` spam (seen on a live site: every recording
	 * hidden by "Exclude spam" right after a recalculation). The scheduled copy
	 * then feeds the spam cleanup tier, which deletes what it flagged.
	 *
	 * @since 1.9.1.1
	 * @param string[]|null $session_ids Sessions to evaluate; null = every human / unclassified session.
	 * @param array|null    $thresholds  Optional { duration, scrolls, clicks }; defaults to the saved settings.
	 * @return int|false Rows flagged spam, or false on a database error.
	 */
	public static function mark_spam_sessions( $session_ids = null, $thresholds = null ) {
		global $wpdb;

		if ( is_array( $session_ids ) ) {
			$session_ids = array_values( array_filter( array_map( 'strval', $session_ids ), 'strlen' ) );
			if ( empty( $session_ids ) ) {
				return 0;
			}
		} else {
			$session_ids = null;
		}

		$thresholds = is_array( $thresholds ) ? $thresholds : array();
		$duration   = isset( $thresholds['duration'] ) ? max( 0, (int) $thresholds['duration'] ) : self::duration_threshold();
		$scrolls    = isset( $thresholds['scrolls'] ) ? max( 0, (int) $thresholds['scrolls'] ) : self::min_scrolls_threshold();
		$clicks     = isset( $thresholds['clicks'] ) ? max( 0, (int) $thresholds['clicks'] ) : self::min_clicks_threshold();

		$sessions   = Opti_Behavior_DB::table( 'sessions' );
		$pages      = Opti_Behavior_DB::table( 'session_pages' );
		$recordings = Opti_Behavior_DB::table( 'recordings' );
		$events     = Opti_Behavior_DB::table( 'events' );

		$in_sql    = '';
		$in_values = array();
		if ( null !== $session_ids ) {
			$in_sql    = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
			$in_values = $session_ids;
		}

		$values = array();

		// Counter / event source. Lean mode reads the per-session counters (a plain
		// SELECT the optimizer merges); legacy mode aggregates the events table,
		// scoped to the batch so it never scans every event per batch.
		if ( Opti_Behavior_Heatmap_Engagement_Counters::is_lean() ) {
			$event_sql = Opti_Behavior_Heatmap_Engagement_Counters::session_counts_subquery_sql();
		} else {
			$event_where = '';
			if ( '' !== $in_sql ) {
				$event_where = " AND session_id IN ({$in_sql})";
				$values      = array_merge( $values, $in_values );
			}
			$event_sql = "SELECT session_id,
					SUM(CASE WHEN event IN (16,17) THEN 1 ELSE 0 END) AS click_count,
					SUM(CASE WHEN event IN (32,33) THEN 1 ELSE 0 END) AS scroll_count
				FROM {$events}
				WHERE event IN (16,17,32,33){$event_where}
				GROUP BY session_id";
		}

		$scope_where = '';
		if ( '' !== $in_sql ) {
			$scope_where = " WHERE session_id IN ({$in_sql})";
		}

		$page_sql = "SELECT session_id,
				MAX(COALESCE(duration, 0)) AS duration,
				SUM(CASE WHEN COALESCE(scroll_depth, 0) > 0 THEN 1 ELSE 0 END) AS scroll_count,
				SUM(COALESCE(clicks_count, 0)) AS click_count
			FROM {$pages}{$scope_where}
			GROUP BY session_id";
		if ( '' !== $in_sql ) {
			$values = array_merge( $values, $in_values );
		}

		$recording_sql = "SELECT session_id,
				MAX(COALESCE(duration, 0)) AS duration,
				MAX(COALESCE(click_count, 0)) AS click_count
			FROM {$recordings}{$scope_where}
			GROUP BY session_id";
		if ( '' !== $in_sql ) {
			$values = array_merge( $values, $in_values );
		}

		$duration_sql = "GREATEST(
				COALESCE(sr.duration, 0),
				COALESCE(s.duration, 0),
				COALESCE(TIMESTAMPDIFF(SECOND, s.start_time, COALESCE(s.end_time, s.start_time)), 0),
				COALESCE(sp.duration, 0)
			)";
		$scroll_sql   = 'GREATEST(COALESCE(sp.scroll_count, 0), COALESCE(ev.scroll_count, 0))';
		$click_sql    = 'GREATEST(COALESCE(sp.click_count, 0), COALESCE(ev.click_count, 0), COALESCE(sr.click_count, 0))';

		$target_where = '';
		if ( '' !== $in_sql ) {
			$target_where = "s.id IN ({$in_sql}) AND ";
		}

		// A visit referred by another site is never marked spam (OPT-562) —
		// unless that site is a referrer spam domain, which is spam whatever its
		// engagement (OPT-2810). `(0)` when the list is empty.
		$referred_sql = self::external_referrer_sql( 's' );
		$spam_ref_sql = self::spam_referrer_sql( 's' );

		// Placeholder order follows the SQL text: the three derived tables (bound
		// above), the spam_reason CASEs, the id scope, then the verdict.
		$values = array_merge( $values, array( $duration, $scrolls, $clicks ) );
		if ( '' !== $in_sql ) {
			$values = array_merge( $values, $in_values );
		}
		$values = array_merge( $values, array( $duration, $scrolls, $clicks ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed plugin tables from $wpdb->prefix; every value (session ids, thresholds) is bound through $wpdb->prepare(); bulk classification write, caching not applicable.
		$updated = Opti_Behavior_DB::db()->query(
			$wpdb->prepare(
				"UPDATE {$sessions} s
				 LEFT JOIN ( {$event_sql} ) ev ON s.id = ev.session_id
				 LEFT JOIN ( {$page_sql} ) sp ON s.id = sp.session_id
				 LEFT JOIN ( {$recording_sql} ) sr ON s.id = sr.session_id
				 SET s.traffic_type = 'spam',
				     s.spam_reason = CASE WHEN {$spam_ref_sql} THEN 'spam_referrer' ELSE CONCAT_WS(',',
				         CASE WHEN {$duration_sql} < %d THEN 'short_duration' ELSE NULL END,
				         CASE WHEN {$scroll_sql} < %d THEN 'few_scrolls' ELSE NULL END,
				         CASE WHEN {$click_sql} < %d THEN 'few_clicks' ELSE NULL END
				     ) END
				 WHERE {$target_where}(s.traffic_type IS NULL OR s.traffic_type = '' OR s.traffic_type = 'human')
				   AND (
				       {$spam_ref_sql}
				       OR (
				           NOT {$referred_sql}
				           AND (
				               {$duration_sql} < %d
				               OR {$scroll_sql} < %d
				               OR {$click_sql} < %d
				           )
				       )
				   )",
				$values
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return false === $updated ? false : (int) $updated;
	}

	/**
	 * Canonical session classifier shared by the ingest and refresh paths.
	 *
	 * Reads the robust multi-source engagement contract, evaluates the verdict,
	 * and persists it. Bot/automated sessions are protected and never touched.
	 *
	 * The optional `allow_spam_verdict` argument supports the session lifecycle:
	 * when false, a *new* spam verdict is not persisted (it may be a transient
	 * pre-flush window before heatmap click/scroll events land) — only an eager
	 * downgrade to human is written, and finalizing the spam verdict is left to a
	 * later caller (session-end / post-event re-classification). It defaults to
	 * true so refresh/back-compat callers keep the original finalizing behavior.
	 *
	 * @param string $session_id Session ID.
	 * @param array  $args       Optional { allow_spam_verdict: bool }.
	 * @return array Result metadata.
	 */
	public static function classify_session( $session_id, $args = array() ) {
		global $wpdb;

		$session_id = sanitize_text_field( (string) $session_id );
		if ( '' === $session_id ) {
			return array( 'changed' => false, 'reason' => 'empty_session_id' );
		}

		if ( ! self::is_enabled() ) {
			return array( 'changed' => false, 'reason' => 'spam_detection_disabled' );
		}

		$args = wp_parse_args(
			$args,
			array(
				'allow_spam_verdict' => true,
			)
		);

		$metrics = self::get_session_classification_metrics( $session_id );
		if ( null === $metrics ) {
			return array( 'changed' => false, 'reason' => 'session_not_found' );
		}

		if ( in_array( $metrics['traffic_type'], array( 'bot', 'automated' ), true ) ) {
			return array( 'changed' => false, 'reason' => 'protected_traffic_type' );
		}

		$verdict    = self::evaluate_classification( $metrics['duration'], $metrics['scrolls'], $metrics['clicks'], $metrics['referrer'] );
		$new_type   = $verdict['type'];
		$new_reason = $verdict['reason'];
		$old_type   = '' === $metrics['traffic_type'] ? 'human' : $metrics['traffic_type'];

		$result_metrics = array(
			'duration' => $metrics['duration'],
			'scrolls'  => $metrics['scrolls'],
			'clicks'   => $metrics['clicks'],
		);

		// Lifecycle guard: while a session is still active a fresh spam verdict may
		// be a transient window before heatmap click/scroll events flush. Callers
		// that pass allow_spam_verdict=false only apply an eager downgrade-to-human
		// and defer the spam verdict to a finalizing re-classification.
		if ( 'spam' === $new_type && empty( $args['allow_spam_verdict'] ) && 'spam' !== $old_type ) {
			return array(
				'changed' => false,
				'reason'  => 'spam_verdict_deferred',
				'type'    => $old_type,
				'metrics' => $result_metrics,
			);
		}

		if ( $old_type === $new_type && (string) $new_reason === (string) $metrics['spam_reason'] ) {
			return array(
				'changed' => false,
				'reason'  => 'classification_unchanged',
				'type'    => $new_type,
				'metrics' => $result_metrics,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Intentional analytics session classification update on a fixed plugin table.
		Opti_Behavior_DB::db()->update(
			Opti_Behavior_DB::table( 'sessions' ),
			array(
				'traffic_type' => $new_type,
				'spam_reason'  => $new_reason,
			),
			array( 'id' => $session_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		self::clear_traffic_classification_caches();

		return array(
			'changed' => true,
			'type'    => $new_type,
			'reason'  => $new_reason,
			'metrics' => $result_metrics,
		);
	}

	/**
	 * Recalculate one session's spam classification (Pro back-compat alias).
	 *
	 * Thin alias for classify_session(); retained because the Pro session-recording
	 * save path calls this method name. New callers should use classify_session().
	 *
	 * @param string $session_id Session ID.
	 * @return array Result metadata.
	 */
	public static function refresh_recording_session_classification( $session_id ) {
		return self::classify_session( $session_id );
	}

	/**
	 * Finalize a session's spam verdict at session-end, honoring a short grace
	 * window for in-flight click/scroll evidence.
	 *
	 * The frontend tracker's finalizeSession() (bound to 'pagehide'/'beforeunload')
	 * fires the event-queue flush (sendData(true)) and the session-end heartbeat
	 * (sendSessionEnd(), which carries is_final=1 and lands here) via two
	 * independent sendBeacon/keepalive-fetch requests. The spec/beacon delivery
	 * guarantee covers eventual arrival, NOT ordering: the is_final heartbeat can
	 * reach the server and be processed before the sibling event-flush request's
	 * INSERTs have committed. Classifying immediately in that case can lock in a
	 * spam verdict for a session that was genuinely engaged.
	 *
	 * This method closes that window: when an immediate (pre-wait) verdict would
	 * be 'spam', it polls the live engagement metrics for up to $grace_seconds,
	 * re-checking every $poll_interval_seconds, and returns as soon as the
	 * evidence already satisfies every threshold (no need to keep waiting) or the
	 * grace window is exhausted — then delegates to classify_session() (which
	 * re-reads metrics itself) to persist the final verdict. Sessions that are
	 * already clearly human, already flagged spam, not found, or protected
	 * (bot/automated) short-circuit immediately with no wait. This request is a
	 * fire-and-forget beacon the browser does not wait on, so blocking the PHP
	 * worker for up to a few seconds here has no user-facing latency cost.
	 *
	 * Independent of and complementary to the unconditional self-heal already in
	 * classify_session()/ajax_opti_behavior_heatmap(): events that land even
	 * later than this grace window still trigger a downgrade-to-human
	 * reclassification the next time they're processed; this method only
	 * shortens the common case so the verdict is usually correct immediately at
	 * session end instead of relying on a later correction.
	 *
	 * @param string $session_id           Session ID.
	 * @param int    $grace_seconds        Max total wait, in seconds. Default 3.
	 * @param float  $poll_interval_seconds Wait between re-checks, in seconds. Default 0.25.
	 * @return array Result metadata (same shape as classify_session()).
	 */
	public static function finalize_session_with_grace_window( $session_id, $grace_seconds = 3, $poll_interval_seconds = 0.25 ) {
		if ( ! self::is_enabled() ) {
			return array( 'changed' => false, 'reason' => 'spam_detection_disabled' );
		}

		$metrics = self::get_session_classification_metrics( $session_id );
		if ( null === $metrics ) {
			return array( 'changed' => false, 'reason' => 'session_not_found' );
		}

		if ( in_array( $metrics['traffic_type'], array( 'bot', 'automated' ), true ) ) {
			return array( 'changed' => false, 'reason' => 'protected_traffic_type' );
		}

		$verdict = self::evaluate_classification( $metrics['duration'], $metrics['scrolls'], $metrics['clicks'], $metrics['referrer'] );

		if ( 'spam' === $verdict['type'] ) {
			$poll_interval_us = max( 1000, (int) round( $poll_interval_seconds * 1000000 ) );
			$deadline         = microtime( true ) + max( 0, (float) $grace_seconds );

			while ( microtime( true ) < $deadline ) {
				usleep( $poll_interval_us );

				$metrics = self::get_session_classification_metrics( $session_id );
				if ( null === $metrics ) {
					break;
				}

				$verdict = self::evaluate_classification( $metrics['duration'], $metrics['scrolls'], $metrics['clicks'], $metrics['referrer'] );
				if ( 'human' === $verdict['type'] ) {
					break;
				}
			}
		}

		return self::classify_session( $session_id, array( 'allow_spam_verdict' => true ) );
	}

	/**
	 * Re-classify a batch of previously flagged spam sessions (one-time repair).
	 *
	 * Data-repair helper for the permanent-stick case: a session whose last
	 * heartbeat preceded the final heatmap click/scroll flush keeps a stale
	 * `spam` flag because the Free ingest lifecycle never re-evaluates it. This
	 * re-runs the canonical classifier (finalizing verdict) over recently-flagged
	 * `spam` rows in start_time-descending, id-stable batches so it is safe on
	 * large tables. Only `spam` rows are scanned; bot/automated rows are never
	 * touched (classify_session also protects them). Genuinely-spam sessions stay
	 * spam because the classifier re-evaluates their real engagement metrics.
	 *
	 * The (start_time, id) compound cursor makes each batch strictly resume after
	 * the previous one, so equal-timestamp boundary rows are never skipped or
	 * double-counted across batches.
	 *
	 * Recovery targeting (2026-08-16 mass-deletion incident, Phase C): the
	 * optional `reason_like` argument restricts the scan to spam rows whose
	 * stored `spam_reason` contains the given token (e.g. `few_clicks`), so a
	 * Danger-Zone "Re-evaluate spam flags" pass only touches the population the
	 * broken click-count derivation could have mis-flagged, instead of paying
	 * a full-metrics re-read for every genuinely-spam row. The classifier
	 * itself stays canonical: rows that still fail the thresholds keep their
	 * spam verdict, rows that now pass are downgraded to human.
	 *
	 * @param array $args {
	 *     Optional.
	 *     @type int        $limit       Max sessions per batch. Default 100.
	 *     @type int        $window_days Only sessions started within N days (0 = no window). Default 30.
	 *     @type array|null $cursor      { time, id } lower bound from a prior batch.
	 *     @type string     $reason_like Only spam rows whose spam_reason contains this token ('' = all). Default ''.
	 *     @type bool       $external_referrer_only Only spam rows referred by another site. Default false.
	 * }
	 * @return array {
	 *     @type int         $processed Sessions scanned this batch.
	 *     @type int         $changed   Sessions whose classification flipped.
	 *     @type bool        $done      Whether the scan is exhausted.
	 *     @type array|null  $cursor    { time, id } to resume the next batch.
	 * }
	 */
	public static function reclassify_flagged_sessions_batch( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'limit'       => 100,
				'window_days' => 30,
				'cursor'      => null,
				'reason_like' => '',
				// Only spam rows that came from another site (referrer repair).
				'external_referrer_only' => false,
			)
		);

		$limit       = max( 1, (int) $args['limit'] );
		$window      = max( 0, (int) $args['window_days'] );
		$cursor      = is_array( $args['cursor'] ) ? $args['cursor'] : null;
		$reason_like = sanitize_text_field( (string) $args['reason_like'] );

		$sessions = Opti_Behavior_DB::table( 'sessions' );

		// Guard: sessions table missing → nothing to repair.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Safety check before a data-repair scan.
		if ( Opti_Behavior_DB::db()->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions ) ) !== $sessions ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => null );
		}

		$where  = "traffic_type = 'spam'";
		$params = array();

		if ( '' !== $reason_like ) {
			$where   .= ' AND spam_reason LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $reason_like ) . '%';
		}

		if ( ! empty( $args['external_referrer_only'] ) ) {
			$where .= ' AND ' . self::external_referrer_sql( '' );
		}

		if ( $window > 0 ) {
			$where   .= ' AND start_time >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', time() - $window * DAY_IN_SECONDS );
		}

		if ( $cursor && isset( $cursor['time'], $cursor['id'] ) ) {
			$where   .= ' AND (start_time < %s OR (start_time = %s AND id < %s))';
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['id'];
		}

		$params[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed plugin table from $wpdb->prefix; the WHERE clause is composed of literal SQL plus %s/%d placeholders bound through $wpdb->prepare.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time data-repair scan; no caching needed.
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT id, start_time FROM {$sessions} WHERE {$where} ORDER BY start_time DESC, id DESC LIMIT %d",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $rows ) ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => $cursor );
		}

		$changed = 0;
		$last    = $cursor;
		foreach ( $rows as $row ) {
			$res = self::classify_session( $row->id );
			if ( ! empty( $res['changed'] ) ) {
				++$changed;
			}
			$last = array(
				'time' => (string) $row->start_time,
				'id'   => (string) $row->id,
			);
		}

		$done = count( $rows ) < $limit;

		// classify_session() already clears caches per flip; ensure a final clear
		// on completion so any residual report transients are invalidated.
		if ( $done && $changed > 0 ) {
			self::clear_traffic_classification_caches();
		}

		return array(
			'processed' => count( $rows ),
			'changed'   => $changed,
			'done'      => $done,
			'cursor'    => $last,
		);
	}

	/**
	 * Finalize ended-but-never-classified sessions (server-side safety net).
	 *
	 * The classification lifecycle is client-driven: sessions are inserted with
	 * the column default `traffic_type='human'`, periodic heartbeats defer any
	 * fresh spam verdict (allow_spam_verdict=false), and the spam verdict is only
	 * persisted when the browser delivers the `is_final=1` session-end beacon.
	 * When that beacon is lost (background-tab timer throttling, tab discard or
	 * kill, browser crash, network loss — all common on mobile), the session is
	 * frozen on the default `human` forever and every reporting surface counts it
	 * as real traffic, even a zero-click session that the configured thresholds
	 * say is spam. reclassify_flagged_sessions_batch() cannot repair this: it
	 * scans `traffic_type='spam'` rows only (spam -> human direction).
	 *
	 * This sweep closes the gap. It scans sessions that are clearly over
	 * (COALESCE(end_time, start_time) older than the caller's `stale_before`
	 * cutoff, so live sessions keep their deferred-verdict behavior) and still
	 * carry an unfinalized type (NULL / '' / 'human'), and re-runs the canonical
	 * finalizing classifier on each. classify_session() is deterministic and
	 * idempotent over the stored engagement evidence: genuinely engaged sessions
	 * come back 'classification_unchanged' (no write) while click-less/short
	 * sessions flip to spam with their real reasons. Bot/automated rows are never
	 * selected (and classify_session() protects them anyway). Late-arriving
	 * events can still self-heal a swept session back to human via the existing
	 * downgrade-only ingest path.
	 *
	 * The optional `since` lower bound lets the caller sweep each ended session
	 * exactly once (watermark pattern): end_time only ever moves forward while a
	 * session is alive and freezes when it dies, so scanning
	 * [since, stale_before) windows never misses or double-processes a session.
	 *
	 * @param array $args {
	 *     Optional.
	 *     @type int         $limit        Max sessions per batch. Default 100.
	 *     @type int         $window_days  Only sessions started within N days (0 = no window). Default 30.
	 *     @type string|null $stale_before Only sessions ended strictly before this datetime
	 *                                     (current_time('mysql') clock basis). Defaults to now - 30 minutes.
	 *     @type string|null $since        Only sessions ended at/after this datetime (watermark). Default none.
	 *     @type array|null  $cursor       { time, id } lower bound from a prior batch.
	 * }
	 * @return array {
	 *     @type int        $processed Sessions scanned this batch.
	 *     @type int        $changed   Sessions whose classification flipped.
	 *     @type bool       $done      Whether the scan is exhausted.
	 *     @type array|null $cursor    { time, id } to resume the next batch.
	 * }
	 */
	public static function finalize_stale_sessions_batch( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'limit'        => 100,
				'window_days'  => 30,
				'stale_before' => null,
				'since'        => null,
				'cursor'       => null,
			)
		);

		// Feature off: nothing to finalize, reporting includes every session anyway.
		if ( ! self::is_enabled() ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => null );
		}

		$limit  = max( 1, (int) $args['limit'] );
		$window = max( 0, (int) $args['window_days'] );
		$cursor = is_array( $args['cursor'] ) ? $args['cursor'] : null;

		// Staleness cutoff uses the same current_time('mysql') clock basis that
		// stamps start_time/end_time at ingest, so PHP/DB clock skew cannot make
		// live sessions look stale (or stale sessions look live).
		$stale_before = is_string( $args['stale_before'] ) && '' !== $args['stale_before']
			? $args['stale_before']
			: gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - 30 * MINUTE_IN_SECONDS );

		$sessions = Opti_Behavior_DB::table( 'sessions' );

		// Guard: sessions table missing → nothing to sweep.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Safety check before a data-repair scan.
		if ( Opti_Behavior_DB::db()->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions ) ) !== $sessions ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => null );
		}

		// Unfinalized types only: NULL / '' / the column-default 'human'.
		// spam/bot/automated verdicts are final for this sweep's purposes.
		$where  = "(traffic_type IS NULL OR traffic_type IN ('', 'human'))
			AND COALESCE(end_time, start_time) < %s";
		$params = array( (string) $stale_before );

		if ( is_string( $args['since'] ) && '' !== $args['since'] ) {
			$where   .= ' AND COALESCE(end_time, start_time) >= %s';
			$params[] = (string) $args['since'];
		}

		if ( $window > 0 ) {
			$where   .= ' AND start_time >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', time() - $window * DAY_IN_SECONDS );
		}

		if ( $cursor && isset( $cursor['time'], $cursor['id'] ) ) {
			$where   .= ' AND (start_time < %s OR (start_time = %s AND id < %s))';
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['time'];
			$params[] = (string) $cursor['id'];
		}

		$params[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed plugin table from $wpdb->prefix; the WHERE clause is composed of literal SQL plus %s/%d placeholders bound through $wpdb->prepare.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Data-repair sweep; no caching needed.
		$rows = Opti_Behavior_DB::db()->get_results(
			$wpdb->prepare(
				"SELECT id, start_time FROM {$sessions} WHERE {$where} ORDER BY start_time DESC, id DESC LIMIT %d",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $rows ) ) {
			return array( 'processed' => 0, 'changed' => 0, 'done' => true, 'cursor' => $cursor );
		}

		$changed = 0;
		$last    = $cursor;
		// OPT-3409: this batch was bounded by ROWS only (100), never by time.
		// Measured on the 3 GB copy (qa/opt3409/finalize-stale-profile.php):
		// 0.0167 s per session on average, but 0.369 s for the worst one, so a
		// batch can legitimately cost ~37 s — and wp-cron runs several hooks
		// inside the same 120 s process. The deadline stops the batch BETWEEN
		// two sessions (never inside one): the cursor is returned, the caller
		// persists it and chains the continuation, so no session is skipped.
		$deadline = class_exists( 'Opti_Behavior_Background_Budget' )
			? Opti_Behavior_Background_Budget::deadline( 10 )
			: microtime( true ) + 10;
		$stopped  = false;
		$scanned  = 0;
		foreach ( $rows as $row ) {
			if ( $scanned > 0 && microtime( true ) >= $deadline ) {
				$stopped = true;
				break;
			}
			++$scanned;
			// Finalizing verdict: the session is over, no more evidence is coming
			// through the normal lifecycle (late events still self-heal downward).
			$res = self::classify_session( $row->id, array( 'allow_spam_verdict' => true ) );
			if ( ! empty( $res['changed'] ) ) {
				++$changed;
			}
			$last = array(
				'time' => (string) $row->start_time,
				'id'   => (string) $row->id,
			);
		}

		// A batch stopped by the deadline is never "done": the caller keeps the
		// cursor and chains the remainder.
		$done = ! $stopped && count( $rows ) < $limit;

		// classify_session() already clears caches per flip; ensure a final clear
		// on completion so any residual report transients are invalidated.
		if ( $done && $changed > 0 ) {
			self::clear_traffic_classification_caches();
		}

		return array(
			'processed' => $scanned,
			'stopped'   => $stopped,
			'changed'   => $changed,
			'done'      => $done,
			'cursor'    => $last,
		);
	}

	/**
	 * Clear traffic-classification report caches after a spam status change.
	 *
	 * @return void
	 */
	public static function clear_traffic_classification_caches() {
		global $wpdb;

		// Fixed-name transients: delete_transient() is a no-op (no query) when
		// the key is not cached/stored, and deletes by exact name otherwise.
		foreach ( array( 'opti_behavior_frontend_stats_today', 'opti_behavior_frontend_stats_last7days', 'opti_behavior_frontend_stats_last30days' ) as $transient ) {
			delete_transient( $transient );
		}

		// Hashed traffic_class_* keys are dashboard widget caches: they embed
		// the dashboard cache generation, so the flush below reaches them
		// without any `LIKE` query on wp_options (2026-10-08: the former
		// prefix sweep ran on the visitor tracking path and shared hosts
		// reported it as MySQL abuse).

		// Bug #3 (Part B) fix: the dashboard's Sessions/Visitors/Page Views KPI
		// cards read from a SEPARATE 900s-TTL transient family
		// (`dashboard_traffic_series`, see get_dashboard_traffic_timeseries() in
		// class-opti-behavior-heatmap-dashboard.php) that embeds the spam-exclusion
		// policy in its cache key but previously had NO invalidation path tied to
		// a session's classification changing — only its own 900s TTL ever expired
		// it. That let a just-corrected session (spam -> human, or vice versa)
		// keep showing stale counts on those KPI cards for up to 15 minutes while
		// the same payload's uncached Avg Session Time / Avg Scroll Depth cards
		// updated on the very next 30s refresh, producing a visibly inconsistent
		// dashboard. Every actual classification change reaches this method, so
		// clearing the dashboard caches here closes the gap for all callers
		// (ajax_heartbeat finalize, handle_heatmap_event self-heal downgrade,
		// reclassify_flagged_sessions_batch()) in one place. Throttled: these
		// callers run on tracking requests; a skipped flush is replayed by the
		// next admin request before any dashboard read.
		if ( function_exists( 'opti_behavior_invalidate_dashboard_caches_throttled' ) ) {
			opti_behavior_invalidate_dashboard_caches_throttled();
		}
	}
}
