<?php
/**
 * "Update available" banner on Opti-Behavior screens (OPT-4432).
 *
 * Reads ONLY the update data WordPress already keeps (site transient
 * `update_plugins`): no network call is added. Shown on the plugin's own
 * admin screens, to users who can update plugins, until they dismiss it for
 * that version (it comes back for the next version).
 *
 * @package Opti_Behavior
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Opti_Behavior_Update_Notice
 */
class Opti_Behavior_Update_Notice {

	/**
	 * User meta key: the version the user dismissed the banner for.
	 */
	const DISMISS_META_KEY = 'opti_behavior_update_notice_dismissed';

	/**
	 * AJAX action + nonce action of the dismiss button.
	 */
	const AJAX_ACTION = 'opti_behavior_dismiss_update_notice';

	/**
	 * Changelog page linked by "What's new".
	 */
	const CHANGELOG_URL = 'https://optiuser.com/opti-behavior/changelog/';

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Hook the banner (admin only).
	 *
	 * @return self
	 */
	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_notices', array( $this, 'display' ), 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_dismiss' ) );
	}

	/**
	 * Free plugin basename (folder/Opti-Behavior.php).
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( OPTI_BEHAVIOR_HEATMAP_PLUGIN_DIR . 'Opti-Behavior.php' );
	}

	/**
	 * Installed Free version.
	 *
	 * @return string
	 */
	public static function current_version() {
		return defined( 'OPTI_BEHAVIOR_HEATMAP_VERSION' ) ? (string) OPTI_BEHAVIOR_HEATMAP_VERSION : '';
	}

	/**
	 * Newer Free version known to WordPress, or '' when none.
	 *
	 * @return string
	 */
	public static function available_version() {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) ) {
			return '';
		}
		$basename = self::basename();
		if ( ! isset( $updates->response[ $basename ] ) ) {
			return '';
		}
		$item    = (object) $updates->response[ $basename ];
		$new     = isset( $item->new_version ) ? (string) $item->new_version : '';
		$current = self::current_version();
		if ( '' === $new || '' === $current || ! preg_match( '/^[0-9][0-9A-Za-z.\-]*$/', $new ) ) {
			return '';
		}
		return version_compare( $new, $current, '>' ) ? $new : '';
	}

	/**
	 * True on an Opti-Behavior admin screen (same test as the broadcast banner).
	 *
	 * @return bool
	 */
	private function is_plugin_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && ! empty( $screen->id ) && false !== strpos( $screen->id, 'opti-behavior' );
	}

	/**
	 * Version to show for the current user, or '' when nothing to show.
	 *
	 * @return string
	 */
	public function version_to_show() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return '';
		}
		$new = self::available_version();
		if ( '' === $new ) {
			return '';
		}
		$dismissed = (string) get_user_meta( get_current_user_id(), self::DISMISS_META_KEY, true );
		return $dismissed === $new ? '' : $new;
	}

	/**
	 * Standard WordPress "update this plugin" link (nonced).
	 *
	 * @return string
	 */
	public static function update_url() {
		$basename = self::basename();
		$path     = 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $basename );
		$url      = is_multisite() ? network_admin_url( $path ) : self_admin_url( $path );
		return wp_nonce_url( $url, 'upgrade-plugin_' . $basename );
	}

	/**
	 * Print the banner (admin_notices).
	 *
	 * @return void
	 */
	public function display() {
		if ( ! $this->is_plugin_screen() ) {
			return;
		}
		$new = $this->version_to_show();
		if ( '' === $new ) {
			return;
		}
		$message = sprintf(
			/* translators: 1: new plugin version, 2: installed plugin version */
			__( 'Opti-Behavior %1$s is available. You are using %2$s. Updates include data and security fixes.', 'opti-behavior' ),
			$new,
			self::current_version()
		);
		?>
		<div class="opti-behavior-broadcast-banner opti-behavior-version-banner" data-version="<?php echo esc_attr( $new ); ?>" style="background:#1e40af;color:#ffffff;">
			<div class="opti-behavior-broadcast-inner">
				<div class="opti-behavior-broadcast-content">
					<p><?php echo esc_html( $message ); ?></p>
				</div>
				<a href="<?php echo esc_url( self::update_url() ); ?>" class="opti-behavior-broadcast-cta"><?php esc_html_e( 'Update now', 'opti-behavior' ); ?></a>
				<a href="<?php echo esc_url( self::CHANGELOG_URL ); ?>" class="opti-behavior-broadcast-cta" target="_blank" rel="noopener noreferrer"><?php esc_html_e( "What's new", 'opti-behavior' ); ?></a>
				<button type="button" class="opti-behavior-version-banner-dismiss" data-version="<?php echo esc_attr( $new ); ?>" title="<?php esc_attr_e( 'Dismiss', 'opti-behavior' ); ?>">
					<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Dismiss button style + script, only when the banner will show.
	 *
	 * The banner itself uses the broadcast banner classes (styles printed by
	 * Opti_Behavior_Broadcast on the same screens).
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! $this->is_plugin_screen() || '' === $this->version_to_show() ) {
			return;
		}
		$css = '.opti-behavior-version-banner .opti-behavior-broadcast-inner{flex-wrap:wrap;}'
			. '.opti-behavior-version-banner-dismiss{background:none;border:none;color:inherit;cursor:pointer;padding:4px;opacity:.7;flex-shrink:0;display:flex !important;visibility:visible !important;}'
			. '.opti-behavior-version-banner-dismiss:hover{opacity:1;}';
		wp_register_style( 'opti-behavior-update-notice', false, array(), OPTI_BEHAVIOR_HEATMAP_VERSION );
		wp_enqueue_style( 'opti-behavior-update-notice' );
		wp_add_inline_style( 'opti-behavior-update-notice', $css );

		$js = 'document.addEventListener("DOMContentLoaded",function(){'
			. 'document.querySelectorAll(".opti-behavior-version-banner-dismiss").forEach(function(btn){'
			. 'btn.addEventListener("click",function(){'
			. 'var b=this.closest(".opti-behavior-version-banner");if(b){b.remove();}'
			. 'var f=new FormData();f.append("action",' . wp_json_encode( self::AJAX_ACTION ) . ');'
			. 'f.append("version",this.getAttribute("data-version")||"");'
			. 'f.append("nonce",' . wp_json_encode( wp_create_nonce( self::AJAX_ACTION ) ) . ');'
			. 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin",keepalive:true});'
			. '});});});';
		wp_register_script( 'opti-behavior-update-notice', false, array(), OPTI_BEHAVIOR_HEATMAP_VERSION, true );
		wp_enqueue_script( 'opti-behavior-update-notice' );
		wp_add_inline_script( 'opti-behavior-update-notice', $js );
	}

	/**
	 * AJAX: remember the dismissed version for the current user.
	 *
	 * @return void
	 */
	public function ajax_dismiss() {
		if ( ! check_ajax_referer( self::AJAX_ACTION, 'nonce', false ) ) {
			wp_send_json_error( 'Invalid nonce', 403 );
		}
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_send_json_error( 'Unauthorized', 403 );
		}
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		if ( '' === $version || ! preg_match( '/^[0-9][0-9A-Za-z.\-]*$/', $version ) || strlen( $version ) > 32 ) {
			wp_send_json_error( 'Invalid version', 400 );
		}
		update_user_meta( get_current_user_id(), self::DISMISS_META_KEY, $version );
		wp_send_json_success( array( 'dismissed' => $version ) );
	}
}
