<?php
/**
 * What the API says about the free Pro plan (OPT-3269).
 *
 * `GET /offer` is public, carries no site data and answers
 * `{ success: true, data: { pro_free_monthly_sessions, pro_free_active,
 * trial_days } }`. The Free plugin reads it for ONE reason: to print the right
 * offer, and to stop promising the free Pro plan when it is switched off.
 *
 * It is DISPLAY ONLY. The quota that really applies always comes from the
 * quota / licence answer of the API (Pro side); no Free or Pro code ever
 * compares a counter with this figure.
 *
 * Rules kept from OPT-655 (wordpress.org guideline 7): the call happens only
 * when the admin opted in (or Pro is active), only on an Opti-Behavior admin
 * screen - never on the front end, never on admin-ajax, never from cron - and
 * at most once every 12 hours, success or failure.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Pro_Free_Offer {

	/** Last valid answer (not autoloaded). */
	const OPTION = 'opti_behavior_pro_free_offer';

	/** "Already asked" marker, success or failure. */
	const CACHE_KEY = 'opti_behavior_pro_free_offer_checked';

	/** One call every 12 hours at most. */
	const CACHE_TTL = 43200;

	/** Seconds given to the API. */
	const HTTP_TIMEOUT = 3;

	/** Path of the public offer endpoint. */
	const ENDPOINT = '?request=offer';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_fetch' ), 20 );
	}

	/**
	 * What is known about the offer, right now.
	 *
	 * @return array {
	 *     @type bool $known    False while the API has never answered.
	 *     @type bool $active   Is the free Pro plan being offered?
	 *     @type int  $sessions Recorded sessions a month to print (0 = unknown).
	 * }
	 */
	public static function data() {
		$stored = get_option( self::OPTION, array() );

		/**
		 * Filters the answer of `GET /offer` (test seam).
		 *
		 * Receives and returns the `data` block of the API answer, so a test can
		 * play "the offer is off" without any HTTP call.
		 *
		 * @param array $data { pro_free_active, pro_free_monthly_sessions }.
		 */
		$stored = apply_filters( 'opti_behavior_pro_free_offer', is_array( $stored ) ? $stored : array() );

		return self::clean( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Is the free Pro plan being offered?
	 *
	 * Unknown (never read, no consent, API down from the start) = yes: the
	 * screens keep saying exactly what they said before OPT-3269.
	 *
	 * @return bool
	 */
	public static function is_active() {
		$data = self::data();

		return empty( $data['known'] ) ? true : (bool) $data['active'];
	}

	/**
	 * Sessions a month stated by the API, 0 when it has not said.
	 *
	 * @return int
	 */
	public static function sessions() {
		$data = self::data();

		return (int) $data['sessions'];
	}

	/**
	 * Read the answer once every 12 hours, on our admin screens only.
	 *
	 * @return void
	 */
	public static function maybe_fetch() {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( ! function_exists( 'opti_behavior_is_plugin_admin_context' ) || ! opti_behavior_is_plugin_admin_context() ) {
			return;
		}

		// Nothing leaves the site before the admin opted in (OPT-655).
		if ( ! class_exists( 'Opti_Behavior_Broadcast' ) || ! Opti_Behavior_Broadcast::may_fetch() ) {
			return;
		}

		if ( false !== get_transient( self::CACHE_KEY ) ) {
			return;
		}

		self::fetch();
	}

	/**
	 * Ask the API, keep what is valid.
	 *
	 * A failure is remembered for the same 12 hours: an API that is down must
	 * not add a three-second wait to every admin page. The last valid answer is
	 * kept untouched.
	 *
	 * @return bool True when a valid answer was stored.
	 */
	public static function fetch() {
		// Asked, whatever happens below.
		set_transient( self::CACHE_KEY, time(), self::CACHE_TTL );

		$url = Opti_Behavior_Broadcast::api_base() . self::ENDPOINT;

		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => self::HTTP_TIMEOUT,
				'sslverify' => true,
				// WordPress's default user-agent carries home_url(): send none of the site address.
				'user-agent' => 'Opti-Behavior/' . ( defined( 'OPTI_BEHAVIOR_HEATMAP_VERSION' ) ? OPTI_BEHAVIOR_HEATMAP_VERSION : '0' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['success'] ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return false;
		}

		$data = $body['data'];

		// pro_free_active must be a real boolean: a missing or odd field leaves
		// the last valid answer where it is.
		if ( ! array_key_exists( 'pro_free_active', $data ) || ! is_bool( $data['pro_free_active'] ) ) {
			return false;
		}

		$keep = array(
			'pro_free_active' => (bool) $data['pro_free_active'],
			'fetched_at'      => time(),
		);

		// The figure is optional: a wrong one keeps the figure already known.
		if ( isset( $data['pro_free_monthly_sessions'] ) && is_numeric( $data['pro_free_monthly_sessions'] ) && (int) $data['pro_free_monthly_sessions'] > 0 ) {
			$keep['pro_free_monthly_sessions'] = (int) $data['pro_free_monthly_sessions'];
		} else {
			$known = self::clean( (array) get_option( self::OPTION, array() ) );
			if ( $known['sessions'] > 0 ) {
				$keep['pro_free_monthly_sessions'] = $known['sessions'];
			}
		}

		// Unknown fields of the answer are simply not kept.
		update_option( self::OPTION, $keep, false );

		return true;
	}

	/**
	 * Read one stored / filtered answer.
	 *
	 * @param array $raw Stored answer.
	 * @return array { known, active, sessions, fetched_at }
	 */
	private static function clean( $raw ) {
		$known    = array_key_exists( 'pro_free_active', $raw ) && is_bool( $raw['pro_free_active'] );
		$sessions = 0;

		if ( isset( $raw['pro_free_monthly_sessions'] ) && is_numeric( $raw['pro_free_monthly_sessions'] ) && (int) $raw['pro_free_monthly_sessions'] > 0 ) {
			$sessions = (int) $raw['pro_free_monthly_sessions'];
		}

		return array(
			'known'      => $known,
			'active'     => $known ? (bool) $raw['pro_free_active'] : true,
			'sessions'   => $sessions,
			'fetched_at' => isset( $raw['fetched_at'] ) ? (int) $raw['fetched_at'] : 0,
		);
	}
}
