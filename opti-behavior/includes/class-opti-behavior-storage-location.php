<?php
/**
 * Storage location resolver.
 *
 * Single source of truth for the directory that holds every file the plugin
 * writes (heatmap JSON, session recordings, event logs, X-Ray shots, geo
 * database...). By default that is `uploads/opti-behavior-data/`, but the site
 * owner can move it anywhere on disk — including OUTSIDE the WordPress root —
 * so the data does not end up in their site backups.
 *
 * Nothing else in Free or Pro may hardcode `opti-behavior-data`: every caller
 * asks this class. Paths stored in the database stay RELATIVE to the base dir.
 *
 * Precedence:
 *   1. constant `OPTI_BEHAVIOR_DATA_DIR` (wp-config.php, hosts / agencies),
 *   2. option `opti_behavior_storage_location` (Settings → Storage),
 *   3. `uploads/opti-behavior-data/` (default).
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_Storage_Location {

	/** Option holding the chosen location. */
	const OPTION = 'opti_behavior_storage_location';

	/** Folder name appended to the uploads dir in default mode. */
	const DIR_NAME = 'opti-behavior-data';

	/** Runtime cache of the resolved base dir, per blog. */
	private static $base_dir_cache = array();

	/**
	 * Saved settings.
	 *
	 * @return array {mode, path, legacy_path}
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array(
			'mode'        => ( isset( $saved['mode'] ) && 'custom' === $saved['mode'] ) ? 'custom' : 'default',
			'path'        => isset( $saved['path'] ) ? (string) $saved['path'] : '',
			'legacy_path' => isset( $saved['legacy_path'] ) ? (string) $saved['legacy_path'] : '',
		);
	}

	/**
	 * Custom dir forced by wp-config, '' when the constant is absent.
	 *
	 * @return string
	 */
	public static function constant_dir() {
		if ( ! defined( 'OPTI_BEHAVIOR_DATA_DIR' ) ) {
			return '';
		}

		$dir = trim( (string) constant( 'OPTI_BEHAVIOR_DATA_DIR' ) );

		return '' === $dir ? '' : self::normalize( $dir );
	}

	/**
	 * True when wp-config decides: the Settings field must be read-only.
	 *
	 * @return bool
	 */
	public static function is_locked_by_constant() {
		return '' !== self::constant_dir();
	}

	/**
	 * Version of the Pro plugin now active, '' when Pro is not loaded.
	 *
	 * @since 1.11.1
	 * @return string
	 */
	public static function pro_version_label() {
		return defined( 'OptiBehavior_PRO_VERSION' ) ? (string) OptiBehavior_PRO_VERSION : '';
	}

	/**
	 * True when the Pro plugin can read data outside the default folder.
	 *
	 * Pro before 1.11.1 reads `uploads/opti-behavior-data/` hardcoded: after a
	 * move its Recordings list finds no file and shows nothing, even though
	 * every session is still in the database (OPT-3922, real site 17/11).
	 *
	 * Decided by CAPABILITY, never by a version number (OPT-3924): both
	 * editions were renumbered in the past and a hotfix build like `1.11.0.1`
	 * sorts below `1.11.1`, so a version gate lies. The proof the Pro code
	 * follows this class is its path resolver `opti_behavior_pro_data_read_path()`
	 * (Pro `includes/helpers-pro-storage.php`, loaded by
	 * `opti_behavior_pro_load_data_helpers()` whatever the licence state).
	 *
	 * That loader runs in `opti_behavior_pro_init()`, hooked on `init`
	 * priority 11, so before `init` has finished firing the answer would be
	 * wrong. In that window this helper refuses to conclude and answers false;
	 * no caller runs that early, so nothing is blocked and nothing is written.
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	public static function pro_can_follow_location() {
		$pro_version = self::pro_version_label();

		if ( ! did_action( 'init' ) || doing_action( 'init' ) ) {
			// Too early: the Pro helpers may not be loaded yet.
			$can = false;
		} elseif ( '' === $pro_version ) {
			$can = true; // Free alone owns the folder.
		} else {
			$can = function_exists( 'opti_behavior_pro_data_read_path' );
		}

		/**
		 * Whether the active Pro plugin can read data outside the default
		 * folder (OPT-3922).
		 *
		 * @since 1.11.1
		 * @param bool   $can         True when a custom folder is safe.
		 * @param string $pro_version Version of the active Pro, '' when absent.
		 */
		return (bool) apply_filters( 'opti_behavior_pro_can_follow_location', $can, $pro_version );
	}

	/**
	 * Why a move away from the default folder is refused, in the owner's words.
	 *
	 * The same sentence on the screen, on the server and in WP-CLI (OPT-3924).
	 *
	 * @since 1.11.1
	 * @return string
	 */
	public static function pro_block_message() {
		return __( 'Update Opti-Behavior Pro first, otherwise your recordings will no longer be displayed.', 'opti-behavior' );
	}

	/**
	 * True when NEW files are written outside the default folder (the target of
	 * a move). A move back to the default folder answers false.
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	public static function writes_outside_default_dir() {
		$default = self::default_base_dir();
		if ( '' === $default ) {
			return false;
		}

		return trailingslashit( self::base_dir() ) !== trailingslashit( $default );
	}

	/**
	 * True when data (current or previous folder) sits outside the default
	 * folder, whatever decided it (option, constant, pending migration).
	 *
	 * @since 1.11.1
	 * @return bool
	 */
	public static function is_outside_default_dir() {
		$default = self::default_base_dir();
		if ( '' === $default ) {
			return false;
		}
		$default = trailingslashit( $default );

		if ( trailingslashit( self::base_dir() ) !== $default ) {
			return true;
		}

		$legacy = self::legacy_base_dir();

		return '' !== $legacy && trailingslashit( $legacy ) !== $default;
	}

	/**
	 * The default location, `uploads/opti-behavior-data/`.
	 *
	 * On multisite `wp_upload_dir()` is already per-site, so nothing else to do.
	 *
	 * @return string Trailing-slashed path, '' if uploads is unavailable.
	 */
	public static function default_base_dir() {
		$upload_dir = wp_upload_dir( null, false );
		if ( empty( $upload_dir['basedir'] ) ) {
			return '';
		}

		return trailingslashit( self::normalize( $upload_dir['basedir'] ) ) . self::DIR_NAME . '/';
	}

	/**
	 * Where the plugin writes right now.
	 *
	 * @return string Trailing-slashed absolute path.
	 */
	public static function base_dir() {
		$blog_id = self::blog_key();
		if ( isset( self::$base_dir_cache[ $blog_id ] ) ) {
			return self::$base_dir_cache[ $blog_id ];
		}

		$dir = self::constant_dir();

		if ( '' === $dir ) {
			$settings = self::get_settings();
			if ( 'custom' === $settings['mode'] && '' !== $settings['path'] ) {
				$dir = self::normalize( $settings['path'] );
			}
		}

		if ( '' === $dir ) {
			$resolved = self::default_base_dir();
		} else {
			$resolved = trailingslashit( $dir );
			// One sub-folder per site: a custom path is shared by the network.
			if ( is_multisite() ) {
				$resolved .= 'site-' . get_current_blog_id() . '/';
			}
		}

		self::$base_dir_cache[ $blog_id ] = $resolved;

		return $resolved;
	}

	/**
	 * Previous location kept for reading (migration in progress, or the owner
	 * chose to leave the old data where it was). '' when there is none.
	 *
	 * @return string
	 */
	public static function legacy_base_dir() {
		$settings = self::get_settings();
		if ( '' === $settings['legacy_path'] ) {
			return '';
		}

		$legacy = trailingslashit( self::normalize( $settings['legacy_path'] ) );
		if ( $legacy === self::base_dir() ) {
			return '';
		}

		return $legacy;
	}

	/**
	 * Every directory a reader must look into, in order (new first).
	 *
	 * @return string[]
	 */
	public static function read_dirs() {
		$dirs = array();

		$base = self::base_dir();
		if ( '' !== $base ) {
			$dirs[] = $base;
		}

		$legacy = self::legacy_base_dir();
		if ( '' !== $legacy && ! in_array( $legacy, $dirs, true ) ) {
			$dirs[] = $legacy;
		}

		return $dirs;
	}

	/**
	 * True while data may live in two places (migration or "leave old data").
	 *
	 * @return bool
	 */
	public static function has_legacy_dir() {
		return '' !== self::legacy_base_dir();
	}

	/**
	 * Absolute path of a relative file/dir for READING: the first one that
	 * exists, new location first. Falls back to the new location so callers
	 * always get a usable path.
	 *
	 * @param string $relative Path relative to the base dir.
	 * @return string
	 */
	public static function resolve_read_path( $relative ) {
		$relative = ltrim( (string) $relative, '/\\' );

		foreach ( self::read_dirs() as $dir ) {
			$candidate = $dir . $relative;
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return self::base_dir() . $relative;
	}

	/**
	 * Absolute path of a relative file/dir for WRITING (always the new location).
	 *
	 * @param string $relative Path relative to the base dir.
	 * @return string
	 */
	public static function path( $relative = '' ) {
		return self::base_dir() . ltrim( (string) $relative, '/\\' );
	}

	/**
	 * True when the data dir still sits inside wp-content/uploads.
	 *
	 * @return bool
	 */
	public static function is_inside_uploads() {
		$default = self::default_base_dir();
		if ( '' === $default ) {
			return false;
		}

		$upload_dir = wp_upload_dir( null, false );
		if ( empty( $upload_dir['basedir'] ) ) {
			return false;
		}

		return self::is_within( trailingslashit( self::normalize( $upload_dir['basedir'] ) ), self::base_dir() );
	}

	/**
	 * Public URL of the data dir, or '' when the files are not reachable by URL
	 * (custom dir outside the uploads folder). Callers that got '' MUST serve
	 * the file through PHP instead of linking to it.
	 *
	 * @return string
	 */
	public static function base_url() {
		if ( ! self::is_inside_uploads() ) {
			return '';
		}

		$upload_dir = wp_upload_dir( null, false );
		if ( empty( $upload_dir['baseurl'] ) || empty( $upload_dir['basedir'] ) ) {
			return '';
		}

		$basedir = trailingslashit( self::normalize( $upload_dir['basedir'] ) );
		$suffix  = substr( self::base_dir(), strlen( $basedir ) );

		return trailingslashit( $upload_dir['baseurl'] ) . $suffix;
	}

	/**
	 * Create the base dir (if needed) and drop the protection files in it.
	 *
	 * @return bool True when the dir exists and is writable.
	 */
	public static function ensure_base_dir() {
		$dir = self::base_dir();
		if ( '' === $dir ) {
			return false;
		}

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		if ( ! is_dir( $dir ) ) {
			return false;
		}

		self::write_protection_files( $dir );

		return wp_is_writable( $dir );
	}

	/**
	 * index.php / .htaccess / web.config so the folder cannot be browsed or
	 * its JSON downloaded when it happens to be web-reachable.
	 *
	 * @param string $dir Directory (trailing slash optional).
	 * @return void
	 */
	public static function write_protection_files( $dir ) {
		$dir = trailingslashit( $dir );
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Opti-Behavior Data Protection\n"
				. "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n"
				. "    <security>\n      <authorization>\n        <deny users=\"*\" />\n      </authorization>\n"
				. "    </security>\n  </system.webServer>\n</configuration>\n",
		);

		foreach ( $files as $name => $content ) {
			$file = $dir . $name;
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Check a path typed by the user before saving it.
	 *
	 * @param string $path Absolute path.
	 * @return string|WP_Error Normalized path without trailing slash, or the reason it is refused.
	 */
	public static function validate_custom_path( $path ) {
		$path = self::normalize( trim( (string) $path ) );

		if ( '' === $path ) {
			return new WP_Error( 'empty', __( 'Enter the full path of the folder where the plugin should store its files.', 'opti-behavior' ) );
		}

		if ( ! self::is_absolute( $path ) ) {
			return new WP_Error( 'relative', __( 'The path must be absolute, for example /var/opti-behavior-data or D:/data/opti-behavior.', 'opti-behavior' ) );
		}

		if ( preg_match( '#\.\.(/|$)#', $path ) ) {
			return new WP_Error( 'traversal', __( 'The path cannot contain "..".', 'opti-behavior' ) );
		}

		$path     = untrailingslashit( $path );
		$with_sep = trailingslashit( $path );

		// Refused places: the plugins folder, WordPress core folders, the root of the disk.
		$forbidden = array(
			'plugins' => trailingslashit( self::normalize( WP_PLUGIN_DIR ) ),
			'core'    => trailingslashit( self::normalize( ABSPATH ) . 'wp-includes' ),
			'admin'   => trailingslashit( self::normalize( ABSPATH ) . 'wp-admin' ),
		);
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$forbidden['mu'] = trailingslashit( self::normalize( WPMU_PLUGIN_DIR ) );
		}

		foreach ( $forbidden as $dir ) {
			if ( $with_sep === $dir || self::is_within( $dir, $with_sep ) ) {
				return new WP_Error( 'forbidden', __( 'This folder belongs to WordPress or to the plugins. Choose another one — your data would be deleted by an update.', 'opti-behavior' ) );
			}
		}

		if ( self::is_filesystem_root( $path ) ) {
			return new WP_Error( 'root', __( 'Choose a dedicated folder, not the root of the disk.', 'opti-behavior' ) );
		}

		foreach ( self::system_dirs() as $dir ) {
			if ( $with_sep === $dir || self::is_within( $dir, $with_sep ) ) {
				return new WP_Error( 'system', __( 'This is a system folder. Choose a dedicated folder for the plugin data.', 'opti-behavior' ) );
			}
		}

		$basedir = self::open_basedir_violation( $path );
		if ( '' !== $basedir ) {
			/* translators: %s: value of the open_basedir PHP setting. */
			return new WP_Error( 'open_basedir', sprintf( __( 'PHP is not allowed to read this folder (open_basedir = %s). Choose a folder inside it.', 'opti-behavior' ), $basedir ) );
		}

		// Existing? must be a writable directory. Missing? its parent must let us create it.
		if ( file_exists( $path ) ) {
			if ( ! is_dir( $path ) ) {
				return new WP_Error( 'not_a_dir', __( 'This path is a file, not a folder.', 'opti-behavior' ) );
			}
			if ( ! wp_is_writable( $path ) ) {
				return new WP_Error( 'not_writable', __( 'The folder exists but PHP cannot write in it. Check its permissions (owner and 755).', 'opti-behavior' ) );
			}
		} else {
			$parent = dirname( $path );
			if ( ! is_dir( $parent ) ) {
				return new WP_Error( 'no_parent', __( 'The parent folder does not exist. Create it first, or pick an existing folder.', 'opti-behavior' ) );
			}
			if ( ! wp_is_writable( $parent ) ) {
				return new WP_Error( 'parent_not_writable', __( 'PHP cannot create a folder there. Check the permissions of the parent folder.', 'opti-behavior' ) );
			}
		}

		return $path;
	}

	/**
	 * Save a new location.
	 *
	 * The previous location is remembered as `legacy_path` so readers keep
	 * finding the old files until the migration has moved them.
	 *
	 * @param string $mode        'default' or 'custom'.
	 * @param string $path        Absolute path when $mode is 'custom'.
	 * @param bool   $keep_legacy Keep reading the previous location.
	 * @return array|WP_Error New settings, or the reason the path was refused.
	 */
	public static function save_location( $mode, $path = '', $keep_legacy = true ) {
		if ( self::is_locked_by_constant() ) {
			return new WP_Error( 'locked', __( 'The storage folder is set in wp-config.php (OPTI_BEHAVIOR_DATA_DIR) and cannot be changed here.', 'opti-behavior' ) );
		}

		// OPT-3922: an old Pro would stop finding the recordings. Coming back
		// to the default folder stays allowed: that is the cure.
		if ( 'custom' === $mode && ! self::pro_can_follow_location() ) {
			return new WP_Error( 'pro_too_old', self::pro_block_message() );
		}

		$previous = self::base_dir();
		$settings = self::get_settings();

		if ( 'custom' === $mode ) {
			$validated = self::validate_custom_path( $path );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			$settings['mode'] = 'custom';
			$settings['path'] = $validated;
		} else {
			$settings['mode'] = 'default';
			$settings['path'] = '';
		}

		self::$base_dir_cache = array();
		// Resolve the new base with the pending settings in place.
		$pending = $settings;
		$pending['legacy_path'] = $keep_legacy ? untrailingslashit( $previous ) : '';
		update_option( self::OPTION, $pending, false );
		self::$base_dir_cache = array();

		$new_base = self::base_dir();
		if ( trailingslashit( $new_base ) === trailingslashit( $previous ) ) {
			// Nothing moved: no legacy dir to read.
			$pending['legacy_path'] = '';
			update_option( self::OPTION, $pending, false );
			self::$base_dir_cache = array();
		} else {
			self::ensure_base_dir();
		}

		return self::get_settings();
	}

	/**
	 * Forget the previous location (migration finished, or the owner cancelled
	 * and we stop reading it).
	 *
	 * @return void
	 */
	public static function clear_legacy_dir() {
		$settings                = self::get_settings();
		$settings['legacy_path'] = '';
		update_option( self::OPTION, $settings, false );
		self::$base_dir_cache = array();
	}

	/**
	 * Remember a previous location to keep reading (used by the migration).
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	public static function set_legacy_dir( $path ) {
		$settings                = self::get_settings();
		$settings['legacy_path'] = untrailingslashit( self::normalize( (string) $path ) );
		update_option( self::OPTION, $settings, false );
		self::$base_dir_cache = array();
	}

	/**
	 * Drop the runtime cache (tests, after a blog switch).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$base_dir_cache = array();
	}

	/* --------------------------------------------------------------------- */
	/* Helpers                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Forward slashes, no double slashes, no trailing slash mess.
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	public static function normalize( $path ) {
		$path = trim( (string) $path );
		$path = str_replace( '\\', '/', $path );
		// Collapse repeated slashes, but keep a leading "//" (UNC share).
		$path = preg_replace( '#(?<=.)//+#', '/', $path );

		return $path;
	}

	/**
	 * True when $child is inside $parent (both normalized, parent slashed).
	 *
	 * @param string $parent Parent dir with trailing slash.
	 * @param string $child  Candidate path.
	 * @return bool
	 */
	public static function is_within( $parent, $child ) {
		$parent = trailingslashit( self::normalize( $parent ) );
		$child  = trailingslashit( self::normalize( $child ) );

		return 0 === strpos( $child, $parent );
	}

	/**
	 * Absolute path? (unix /..., windows C:/..., UNC //server/share).
	 *
	 * @param string $path Normalized path.
	 * @return bool
	 */
	private static function is_absolute( $path ) {
		return (bool) preg_match( '#^(/|[A-Za-z]:/|//[^/])#', $path );
	}

	/**
	 * Root of a disk (/ or C:/ or //server/).
	 *
	 * @param string $path Normalized path without trailing slash.
	 * @return bool
	 */
	private static function is_filesystem_root( $path ) {
		return (bool) preg_match( '#^(/|[A-Za-z]:)$#', $path );
	}

	/**
	 * Folders no site should write plugin data into.
	 *
	 * @return string[] Trailing-slashed paths.
	 */
	private static function system_dirs() {
		$dirs = array( '/bin/', '/sbin/', '/boot/', '/dev/', '/etc/', '/lib/', '/proc/', '/sys/', '/usr/bin/', '/usr/sbin/' );

		if ( 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) ) ) {
			$windir = getenv( 'SystemRoot' );
			if ( $windir ) {
				$dirs[] = trailingslashit( self::normalize( $windir ) );
			}
			$dirs[] = 'C:/Windows/';
		}

		return $dirs;
	}

	/**
	 * '' when PHP may use $path, otherwise the open_basedir value.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private static function open_basedir_violation( $path ) {
		$setting = ini_get( 'open_basedir' );
		if ( ! $setting ) {
			return '';
		}

		$allowed = preg_split( '#[;:]#', $setting );
		foreach ( (array) $allowed as $dir ) {
			$dir = trim( (string) $dir );
			if ( '' === $dir ) {
				continue;
			}
			if ( self::is_within( $dir, $path ) ) {
				return '';
			}
		}

		return $setting;
	}

	/**
	 * Cache key for the current site.
	 *
	 * @return string
	 */
	private static function blog_key() {
		return function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '0';
	}
}
