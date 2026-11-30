<?php
/**
 * Reverse-proxy / CDN detection (OPT-3822).
 *
 * A CDN or reverse proxy whose exit address is PUBLIC (Hostinger hcdn,
 * QUIC.cloud, Bunny, Fastly, Sucuri, Ezoic…) is not a Cloudflare edge and is
 * not a private address, so `Opti_Behavior_IP_Exclusion::get_visitor_ip()`
 * keeps REMOTE_ADDR: every visitor shares the edge IP, the anonymous identity
 * sha256( IP + UA + site + daily salt ) collapses them into ONE visitor_id and
 * the site reports a handful of visitors instead of hundreds.
 *
 * Forwarding headers stay untrusted by default (WordPress.org security review
 * of 1.9.2: any caller can invent an X-Forwarded-For). This class only
 * *detects* the situation and lets the Setup check propose the setting
 * "My site is behind a CDN / reverse proxy"; it never turns it on.
 *
 * Signal: a forwarding header is present, REMOTE_ADDR is public and always the
 * same, and the header announces several different client IPs. The client IPs
 * are stored hashed (never raw), at most MAX_CLIENTS of them, and one write per
 * LOCK_WINDOW seconds at most.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detect that the site sits behind a public-exit reverse proxy.
 *
 * @since 1.11.1
 */
class Opti_Behavior_Proxy_Detector {

	/**
	 * Probe option (no autoload): what the forwarding headers showed so far.
	 *
	 * @var string
	 */
	const OPTION = 'opti_behavior_proxy_probe';

	/**
	 * Throttle transient: one probe write per window at most.
	 *
	 * @var string
	 */
	const LOCK = 'ob_proxy_probe_lock';

	/**
	 * Seconds between two probe writes.
	 *
	 * @var int
	 */
	const LOCK_WINDOW = 60;

	/**
	 * Distinct announced clients needed before the Setup check speaks.
	 *
	 * @var int
	 */
	const MIN_CLIENTS = 3;

	/**
	 * Hashes kept in the option (enough for MIN_CLIENTS, bounded growth).
	 *
	 * @var int
	 */
	const MAX_CLIENTS = 8;

	/**
	 * Probe already done in this request.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Record what the forwarding headers of this request show.
	 *
	 * Called from Opti_Behavior_IP_Exclusion::get_visitor_ip() only when the
	 * setting is OFF and REMOTE_ADDR is a public address that is neither a
	 * Cloudflare edge nor private: the exact case where visitors collapse.
	 *
	 * @param string $remote    REMOTE_ADDR (validated, public).
	 * @param string $announced Client IP announced by X-Forwarded-For /
	 *                          X-Real-IP (validated, may be '').
	 * @return void
	 */
	public static function note_request( $remote, $announced ) {
		if ( self::$done ) {
			return;
		}
		self::$done = true;

		$remote    = (string) $remote;
		$announced = (string) $announced;
		if ( '' === $remote || '' === $announced || $remote === $announced ) {
			return;
		}
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'set_transient' ) ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, self::LOCK_WINDOW );

		$probe = self::read();
		if ( $probe['remote'] !== $remote ) {
			// A different exit address: start over (one edge per site is the
			// signal; several public peers mean no single collapsing proxy).
			$probe = array(
				'remote'  => $remote,
				'clients' => array(),
				'hits'    => 0,
			);
		}

		$hash = self::client_hash( $announced );
		if ( ! in_array( $hash, $probe['clients'], true ) && count( $probe['clients'] ) < self::MAX_CLIENTS ) {
			$probe['clients'][] = $hash;
		}
		++$probe['hits'];
		$probe['updated'] = time();

		update_option( self::OPTION, $probe, false );
	}

	/**
	 * Whether the site looks like it is behind a public-exit reverse proxy.
	 *
	 * @return bool
	 */
	public static function detected() {
		$probe = self::read();
		return '' !== $probe['remote'] && count( $probe['clients'] ) >= self::MIN_CLIENTS;
	}

	/**
	 * Probe status for screens and tests.
	 *
	 * @return array{detected:bool,remote:string,clients:int,hits:int,updated:int}
	 */
	public static function status() {
		$probe = self::read();
		return array(
			'detected' => self::detected(),
			'remote'   => $probe['remote'],
			'clients'  => count( $probe['clients'] ),
			'hits'     => (int) $probe['hits'],
			'updated'  => (int) $probe['updated'],
		);
	}

	/**
	 * Setup check row: proposes the setting, never turns it on.
	 *
	 * @return array|null Row (state, title, text, url, label) or null.
	 */
	public static function setup_check_row() {
		if ( ! class_exists( 'Opti_Behavior_IP_Exclusion' ) || Opti_Behavior_IP_Exclusion::trusts_proxy_headers() ) {
			return null;
		}
		if ( ! self::detected() ) {
			return null;
		}
		$probe = self::read();
		return array(
			'warn',
			__( 'Your visitors all share one address', 'opti-behavior' ),
			sprintf(
				/* translators: %s: IP address of the CDN / proxy in front of the site. */
				__( 'Every visit reaches WordPress from %s, so Opti-Behavior counts your visitors as one person. A CDN or reverse proxy is in front of your site: turn on "My site is behind a CDN or reverse proxy" in Settings to count them one by one.', 'opti-behavior' ),
				$probe['remote']
			),
			self::settings_url(),
			__( 'Open the setting', 'opti-behavior' ),
		);
	}

	/**
	 * Allow one more probe write now, keeping what was already learnt.
	 *
	 * Only the throttle is cleared, never the collected clients (tests, CLI).
	 *
	 * @return void
	 */
	public static function flush_throttle() {
		self::$done = false;
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Forget the probe (setting turned on, tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$done = false;
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::OPTION );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * The stored probe, always in the expected shape.
	 *
	 * @return array{remote:string,clients:array,hits:int,updated:int}
	 */
	private static function read() {
		$probe = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		if ( ! is_array( $probe ) ) {
			$probe = array();
		}
		$clients = isset( $probe['clients'] ) && is_array( $probe['clients'] ) ? array_values( array_filter( $probe['clients'], 'is_string' ) ) : array();
		return array(
			'remote'  => isset( $probe['remote'] ) && is_string( $probe['remote'] ) ? $probe['remote'] : '',
			'clients' => array_slice( $clients, 0, self::MAX_CLIENTS ),
			'hits'    => isset( $probe['hits'] ) ? (int) $probe['hits'] : 0,
			'updated' => isset( $probe['updated'] ) ? (int) $probe['updated'] : 0,
		);
	}

	/**
	 * Short hash of an announced client IP (never stored raw).
	 *
	 * @param string $ip Client IP.
	 * @return string
	 */
	private static function client_hash( $ip ) {
		return substr( sha1( 'ob-proxy|' . $ip ), 0, 12 );
	}

	/**
	 * Settings URL of the Traffic & Behavior tab, on the proxy setting.
	 *
	 * @return string
	 */
	private static function settings_url() {
		if ( ! function_exists( 'admin_url' ) ) {
			return '';
		}
		return admin_url( 'admin.php?page=opti-behavior-settings&settings_tab=traffic-behavior' ) . '#ob-trust-proxy';
	}
}
