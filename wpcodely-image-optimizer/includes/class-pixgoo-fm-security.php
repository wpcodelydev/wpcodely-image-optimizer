<?php
/**
 * WPCodely Advanced File Manager Security Gatekeeper
 *
 * Core architecture and security handler for the WPCodely File Manager module.
 * Provides strict path resolution, traversal attack prevention, capability gating,
 * sensitive file protection, transient rate limiting, and CSRF / nonce validation.
 *
 * @package    WPCodely
 * @subpackage FileManager
 * @since      1.0.0
 * @author     Senior WP Developer
 * @license    GPL-2.0+
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// 1. Define PIXGOO_FM_ROOT as the real path of the WordPress root (configurable to public_html or parent of ABSPATH).
if ( ! defined( 'PIXGOO_FM_ROOT' ) ) {
	$pixgoo_detected_root = ABSPATH;

	// Check if custom root is filtered or public_html is parent directory
	if ( function_exists( 'apply_filters' ) ) {
		$pixgoo_detected_root = (string) apply_filters( 'pixgoo_fm_custom_root_path', $pixgoo_detected_root );
	}

	// Resolve realpath and fallback to normalized ABSPATH if needed
	$pixgoo_real_root = realpath( $pixgoo_detected_root );
	if ( false === $pixgoo_real_root || empty( $pixgoo_real_root ) ) {
		$pixgoo_real_root = rtrim( $pixgoo_detected_root, '/\\' );
	}

	// Normalize directory separators
	$pixgoo_normalized_root = function_exists( 'wp_normalize_path' ) 
		? wp_normalize_path( (string) $pixgoo_real_root ) 
		: str_replace( '\\', '/', (string) $pixgoo_real_root );

	define( 'PIXGOO_FM_ROOT', rtrim( $pixgoo_normalized_root, '/' ) );
}


/**
 * Class PixGoo_FM_Security
 *
 * Enforces strict security boundaries, path resolution, and access permissions for WPCodely file operations.
 */
class PixGoo_FM_Security {

	/**
	 * Option name for File Manager global configuration settings.
	 */
	public const OPTION_SETTINGS = 'pixgoo_fm_settings';

	/**
	 * Option name for File Manager security audit and access logs.
	 */
	public const OPTION_AUDIT_LOG = 'pixgoo_fm_audit_log';

	/**
	 * Transient prefix for temporary file locks and rate-limiting tokens.
	 */
	public const TRANSIENT_PREFIX = 'pixgoo_fm_';

	/**
	 * Nonce action string for File Manager AJAX requests.
	 */
	public const NONCE_ACTION = 'pixgoo_fm_nonce';

	/**
	 * Custom capability string required to manage files.
	 */
	public const CAPABILITY_ACCESS = 'pixgoo_fm_access';

	/**
	 * Whitelist of file extensions allowed for viewing/editing in the code editor.
	 *
	 * @var string[]
	 */
	protected static array $editable_extensions = array(
		'php',
		'js',
		'css',
		'html',
		'htm',
		'txt',
		'json',
		'xml',
		'md',
		'ini',
		'conf',
		'htaccess',
		'sql',
		'log',
		'yml',
		'yaml',
		'env',
		'csv',
		'sh',
		'svg',
	);

	/**
	 * Whitelist of file extensions allowed for uploading via File Manager.
	 *
	 * @var string[]
	 */
	protected static array $allowed_upload_extensions = array(
		'jpg',
		'jpeg',
		'png',
		'gif',
		'webp',
		'avif',
		'svg',
		'bmp',
		'ico',
		'pdf',
		'zip',
		'txt',
		'csv',
		'json',
		'doc',
		'docx',
		'xls',
		'xlsx',
		'mp4',
		'mp3',
		'webm',
	);

	/**
	 * List of dangerous/executable extensions blocked anywhere in filenames (double extensions).
	 *
	 * @var string[]
	 */
	protected static array $executable_extensions = array(
		'php',
		'php3',
		'php4',
		'php5',
		'php7',
		'php8',
		'phps',
		'phtm',
		'phtml',
		'pht',
		'phar',
		'inc',
		'cgi',
		'asp',
		'aspx',
		'jsp',
		'jspx',
		'shtml',
		'exe',
		'sh',
		'py',
		'pl',
		'rb',
		'htaccess',
		'config',
	);

	/**
	 * Maximum allowed file size for uploads in bytes (50 MB).
	 */
	public const MAX_UPLOAD_SIZE_BYTES = 52428800;

	/**
	 * Maximum allowed size of a single uploaded file, in bytes.
	 *
	 * Comes from Settings > File Manager > Maximum Upload Size (1-2048 MB).
	 * Falls back to the built-in 50 MB limit if the setting is missing.
	 *
	 * @return int
	 */
	public static function get_max_upload_bytes(): int {
		$mb = 0;
		if ( class_exists( 'PixGoo_Settings' ) ) {
			$settings = PixGoo_Settings::instance()->get_settings();
			$mb       = isset( $settings['fileManagerMaxUploadMB'] ) ? (int) $settings['fileManagerMaxUploadMB'] : 0;
		}
		if ( $mb < 1 ) {
			return self::MAX_UPLOAD_SIZE_BYTES;
		}
		return min( $mb, 2048 ) * 1048576;
	}

	/**
	 * List of protected/critical system files that require explicit unlock flag to edit.
	 *
	 * @var string[]
	 */
	protected static array $protected_files = array(
		'wp-config.php',
		'.htaccess',
		'web.config',
		'index.php',
		'index.html',
		'index.htm',
		'.env',
		'.git',
		'.user.ini',
	);

	/**
	 * The private File Manager folder chosen in Settings, as an absolute normalized path.
	 * Returns an empty string when none is set or the saved value is not valid.
	 *
	 * @param string $scope Current root scope option value.
	 * @return string
	 */
	public static function get_private_root( string $scope = '' ): string {
		static $cache = array();

		if ( ! class_exists( 'PixGoo_Settings' ) ) {
			return '';
		}
		$settings = PixGoo_Settings::instance()->get_settings();
		$raw      = isset( $settings['fileManagerPrivateFolderAccess'] ) ? trim( (string) $settings['fileManagerPrivateFolderAccess'] ) : '';
		if ( '' === $raw ) {
			return '';
		}

		$key = $scope . '|' . $raw;
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = self::resolve_private_folder( $raw, $scope );
		}
		return $cache[ $key ];
	}

	/**
	 * Turn a private folder setting into a real, normalized directory path.
	 *
	 * The folder must exist and lie inside wp-content, or inside the site folder when the
	 * File Manager has been switched to full public_html access. Anything else returns ''.
	 *
	 * @param string $raw   Folder as typed in Settings (relative to the site folder, or absolute).
	 * @param string $scope Root scope option value ('wp-content', 'public_html' or 'full').
	 * @return string
	 */
	public static function resolve_private_folder( string $raw, string $scope = '' ): string {
		$raw = trim( str_replace( '\\', '/', $raw ) );
		if ( '' === $raw || false !== strpos( $raw, '..' ) || false !== strpos( $raw, "\0" ) ) {
			return '';
		}

		// The folder picker returns paths like '/wp-content/uploads/clients', so a path is first tried
		// relative to the site folder, and only then (if it looks absolute) as a full server path.
		$is_absolute = ( '/' === substr( $raw, 0, 1 ) ) || ( 1 === preg_match( '#^[A-Za-z]:/#', $raw ) );
		$candidates  = array( trailingslashit( ABSPATH ) . ltrim( $raw, '/' ) );
		if ( $is_absolute ) {
			$candidates[] = $raw;
		}

		$real = false;
		foreach ( $candidates as $candidate ) {
			$resolved = realpath( $candidate );
			if ( false !== $resolved && is_dir( $resolved ) ) {
				$real = $resolved;
				break;
			}
		}
		if ( false === $real ) {
			return '';
		}

		$base_dir  = ( 'full' === $scope || 'public_html' === $scope )
			? ABSPATH
			: ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' );
		$real_base = realpath( $base_dir );
		if ( false === $real_base ) {
			return '';
		}

		$norm_real = trailingslashit( wp_normalize_path( (string) $real ) );
		$norm_base = trailingslashit( wp_normalize_path( (string) $real_base ) );
		if ( 0 !== strpos( $norm_real, $norm_base ) ) {
			return '';
		}

		return rtrim( $norm_real, '/' );
	}

	/**
	 * Get the normalized root path for the WPCodely File Manager.
	 *
	 * Respects the 'pixgoo_fm_root_scope' setting:
	 * - 'wp-content' (default, safer): Restricts file manager strictly to WP_CONTENT_DIR.
	 * - 'full' or 'public_html' (advanced): Allows access to full ABSPATH / public_html root.
	 *
	 * @return string Normalized root path without trailing slash.
	 */
	public static function get_root(): string {
		$scope = get_option( 'pixgoo_fm_root_scope', 'wp-content' );

		// Optional private folder from Settings > File Manager (only used when it is valid and allowed).
		$private_root = self::get_private_root( (string) $scope );
		if ( '' !== $private_root ) {
			return $private_root;
		}

		// Restrict root scope to wp-content unless explicitly set to 'full' or 'public_html'
		if ( 'full' !== $scope && 'public_html' !== $scope ) {
			$content_dir  = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
			$real_content = realpath( $content_dir );
			if ( false !== $real_content ) {
				$content_dir = $real_content;
			}
			return function_exists( 'wp_normalize_path' ) 
				? rtrim( wp_normalize_path( (string) $content_dir ), '/' ) 
				: rtrim( str_replace( '\\', '/', (string) $content_dir ), '/' );
		}

		if ( defined( 'PIXGOO_FM_ROOT' ) && ! empty( PIXGOO_FM_ROOT ) ) {
			return (string) PIXGOO_FM_ROOT;
		}

		$root = realpath( ABSPATH );
		if ( false === $root ) {
			$root = ABSPATH;
		}

		return function_exists( 'wp_normalize_path' ) 
			? rtrim( wp_normalize_path( (string) $root ), '/' ) 
			: rtrim( str_replace( '\\', '/', (string) $root ), '/' );
	}

	/**
	 * Checks if an absolute or relative path lies strictly inside the allowed root directory.
	 *
	 * Resolves symlinks safely via realpath. If a symlink points outside the root, returns false.
	 *
	 * @param string $path Absolute or relative path.
	 * @return bool True if strictly within root, false otherwise.
	 */
	public static function is_within_root( string $path ): bool {
		$root = self::get_root();

		$target = $path;
		if ( 0 !== strpos( $path, '/' ) && 1 !== strpos( $path, ':' ) ) {
			$target = $root . DIRECTORY_SEPARATOR . ltrim( $path, '/\\' );
		}

		$resolved = realpath( $target );
		if ( false === $resolved ) {
			$parent   = dirname( $target );
			$resolved = realpath( $parent );
			if ( false === $resolved ) {
				return false;
			}
		}

		$normalized_resolved = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $resolved ) : str_replace( '\\', '/', $resolved );
		$normalized_root     = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $root ) : str_replace( '\\', '/', $root );

		$normalized_resolved = rtrim( $normalized_resolved, '/' );
		$normalized_root     = rtrim( $normalized_root, '/' );

		if ( $normalized_resolved === $normalized_root ) {
			return true;
		}

		return 0 === strpos( $normalized_resolved, $normalized_root . '/' );
	}

	/**
	 * Rate-limit check for write/modification actions using WordPress transients.
	 * Key format: pixgoo_fm_ratelimit_{user_id}
	 * Maximum 60 write actions per minute per user to block scripted abuse.
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user ID.
	 * @return bool True if within rate limit, false if rate limit exceeded.
	 */
	public static function check_rate_limit( ?int $user_id = null ): bool {
		if ( empty( $user_id ) && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		$user_id       = (int) ( $user_id ?: 1 );
		$transient_key = 'pixgoo_fm_ratelimit_' . $user_id;

		$current_count = (int) get_transient( $transient_key );

		if ( false === $current_count || $current_count <= 0 ) {
			set_transient( $transient_key, 1, 60 );
			return true;
		}

		if ( $current_count >= 60 ) {
			return false;
		}

		set_transient( $transient_key, $current_count + 1, 60 );
		return true;
	}

	/**
	 * Dedicated rate-limit check for file uploads using WordPress transients.
	 * Key format: pixgoo_fm_ratelimit_upload_{user_id}
	 * Maximum 300 new file upload streams per minute per user.
	 *
	 * Intermediate chunks for an ongoing chunked upload stream (chunk_index > 0)
	 * are exempted from consuming new upload tokens so that large files requiring
	 * many small chunks on restrictive hosts are not prematurely throttled.
	 *
	 * @param int|null $user_id     Optional user ID.
	 * @param int      $chunk_index Current 0-based chunk index.
	 * @return bool True if within upload rate limit, false if rate limit exceeded.
	 */
	public static function check_upload_rate_limit( ?int $user_id = null, int $chunk_index = 0 ): bool {
		// Exempt intermediate chunks (chunk 1, 2, ... N) from consuming upload rate limit slots
		if ( $chunk_index > 0 ) {
			return true;
		}

		if ( empty( $user_id ) && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		$user_id       = (int) ( $user_id ?: 1 );
		$transient_key = 'pixgoo_fm_ratelimit_upload_' . $user_id;

		$current_count = (int) get_transient( $transient_key );

		if ( false === $current_count || $current_count <= 0 ) {
			set_transient( $transient_key, 1, 60 );
			return true;
		}

		if ( $current_count >= 300 ) {
			return false;
		}

		set_transient( $transient_key, $current_count + 1, 60 );
		return true;
	}

	/**
	 * Rate-limit check specifically for recursive global search requests.
	 *
	 * Limits recursive searches to 20 per minute per user with a 1.0-second cooldown
	 * between consecutive scans to protect server disk I/O and prevent resource exhaustion.
	 *
	 * @param int|null $user_id Optional user ID.
	 * @return bool True if within rate limit, false if exceeded.
	 */
	public static function check_search_rate_limit( ?int $user_id = null ): bool {
		if ( empty( $user_id ) && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		$user_id = (int) ( $user_id ?: 1 );
		$now     = microtime( true );

		// 1. Minimum 1.0s cooldown check between consecutive searches
		$cooldown_key = 'pixgoo_fm_search_last_' . $user_id;
		$last_search  = (float) get_transient( $cooldown_key );

		if ( false !== $last_search && ( $now - $last_search ) < 0.95 ) {
			return false;
		}
		set_transient( $cooldown_key, $now, 10 );

		// 2. Maximum 20 searches per 60-second window
		$transient_key = 'pixgoo_fm_search_rate_' . $user_id;
		$current_count = (int) get_transient( $transient_key );

		if ( false === $current_count || $current_count <= 0 ) {
			set_transient( $transient_key, 1, 60 );
			return true;
		}

		if ( $current_count >= 20 ) {
			return false;
		}

		set_transient( $transient_key, $current_count + 1, 60 );
		return true;
	}

	/**
	 * Sanitizes a file or directory name, preserving spaces while blocking dangerous characters and path traversal.
	 *
	 * @param string $name Raw folder or file name.
	 * @return string Sanitized folder or file name.
	 */
	public static function sanitize_item_name( string $name ): string {
		$name = trim( $name );
		$name = preg_replace( '/[\x00-\x1F\x7F]/', '', $name );
		$name = str_replace( array( '/', '\\', '..' ), '', $name );
		$name = preg_replace( '/[^a-zA-Z0-9_\-\.\s\(\)\p{L}\p{N}]/u', '', $name );
		return trim( $name, " .\t\n\r\0\x0B" );
	}

	/**
	 * Resolves a relative path against PIXGOO_FM_ROOT, verifies realpath, and blocks directory traversal.
	 *
	 * Joins relative_path to PIXGOO_FM_ROOT, runs realpath(), and verifies the resolved path
	 * still starts strictly within PIXGOO_FM_ROOT to prevent ../ directory traversal or symlink escapes.
	 *
	 * @param string $relative_path Relative path from the file manager root.
	 * @return string|false Resolved absolute path if valid and secure, false if invalid or traversal detected.
	 */
	public static function resolve_path( string $relative_path ) {
		$root = self::get_root();

		// Clean up leading slashes and backslashes
		$clean_relative = ltrim( str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $relative_path ), DIRECTORY_SEPARATOR );

		// Target candidate path
		$target_path = empty( $clean_relative ) ? $root : $root . DIRECTORY_SEPARATOR . $clean_relative;

		// Resolve canonicalized absolute path
		$resolved = realpath( $target_path );
		if ( false === $resolved ) {
			return false;
		}

		// Normalize paths for consistent cross-platform string prefix checking
		$normalized_resolved = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $resolved ) : str_replace( '\\', '/', $resolved );
		$normalized_root     = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $root ) : str_replace( '\\', '/', $root );

		$normalized_resolved = rtrim( $normalized_resolved, '/' );
		$normalized_root     = rtrim( $normalized_root, '/' );

		// Exact match with root
		if ( $normalized_resolved === $normalized_root ) {
			return $normalized_resolved;
		}

		// Must start with root followed immediately by directory separator
		$root_prefix = $normalized_root . '/';
		if ( 0 !== strpos( $normalized_resolved, $root_prefix ) ) {
			return false;
		}

		return $normalized_resolved;
	}

	/**
	 * The File Manager root folder, written relative to the WordPress site folder.
	 *
	 * Examples: 'wp-content' (default root), '' (full site access), 'wp-content/uploads/clients' (private folder).
	 * Folder-access rules and hidden paths are written relative to the site folder ('wp-content/uploads'),
	 * while every File Manager request uses paths relative to the root ('uploads'). This prefix links the two.
	 *
	 * @return string
	 */
	public static function get_root_relative_prefix(): string {
		static $cache = array();

		$root = rtrim( wp_normalize_path( self::get_root() ), '/' );
		if ( isset( $cache[ $root ] ) ) {
			return $cache[ $root ];
		}

		$abs    = rtrim( wp_normalize_path( ABSPATH ), '/' );
		$prefix = '';
		if ( '' !== $abs && $root !== $abs && 0 === strpos( $root . '/', $abs . '/' ) ) {
			$prefix = trim( substr( $root, strlen( $abs ) ), '/' );
		}

		$cache[ $root ] = $prefix;
		return $prefix;
	}

	/**
	 * Turn a site-folder-relative path ('wp-content/uploads/a') into a root-relative one ('uploads/a').
	 * Returns null when the path is not inside the current root.
	 *
	 * @param string $site_path Path relative to the WordPress site folder.
	 * @return string|null
	 */
	public static function to_root_relative( string $site_path ): ?string {
		$path   = trim( wp_normalize_path( $site_path ), '/' );
		$prefix = self::get_root_relative_prefix();

		if ( '' === $prefix ) {
			return $path;
		}
		if ( $path === $prefix ) {
			return '';
		}
		if ( 0 === strpos( $path, $prefix . '/' ) ) {
			return substr( $path, strlen( $prefix ) + 1 );
		}
		return null;
	}

	/**
	 * Normalize the folder of a Folder Access rule to the root-relative form used when matching requests.
	 * A rule already written root-relative ('uploads/a') is kept as it is, so older rules keep working.
	 *
	 * @param string $raw_folder Folder as stored in the rule.
	 * @return string
	 */
	public static function normalize_rule_folder( string $raw_folder ): string {
		$clean     = trim( wp_normalize_path( $raw_folder ), '/' );
		$converted = self::to_root_relative( $clean );
		return null === $converted ? $clean : $converted;
	}

	/**
	 * Checks if the user has permission to manage/access files in File Manager.
	 *
	 * Allows access if the user has manage_options capability OR if they have at least one applicable ACL rule.
	 *
	 * @param int|null $user_id Optional user ID. Defaults to get_current_user_id().
	 * @return bool True if authorized, false otherwise.
	 */
	public static function can_user_manage( ?int $user_id = null ): bool {
		if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();
		}
		$user_id = (int) ( $user_id ?: 0 );

		if ( $user_id <= 0 ) {
			return false;
		}

		// File Manager is off (not on the Professional plan, or the Administrator switched it off): nobody may use it.
		if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::file_manager_active__premium_only() ) {
			return false;
		}

		$can_manage = false;

		// 1. Admin bypass: user has manage_options capability
		if ( function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' ) ) {
			$can_manage = true;
		} elseif ( function_exists( 'user_can' ) && user_can( $user_id, self::CAPABILITY_ACCESS ) ) {
			$can_manage = true;
		} elseif ( self::has_applicable_acl_rules( $user_id ) ) {
			// 2. ACL rule coverage: user has at least one applicable rule
			$can_manage = true;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
			/**
			 * Filter whether the current user is allowed to access and manage the WPCodely File Manager.
			 *
			 * @param bool          $can_manage Whether user can manage.
			 * @param \WP_User|null $user       User object.
			 */
			$can_manage = (bool) apply_filters( 'pixgoo_fm_can_user_manage', $can_manage, $user );
		}

		return $can_manage;
	}

	/**
	 * Checks if a user has at least one applicable ACL rule (by role or user ID).
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user ID.
	 * @return bool True if user has any applicable ACL rule, false otherwise.
	 */
	public static function has_applicable_acl_rules( ?int $user_id = null ): bool {
		if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();
		}
		$user_id = (int) ( $user_id ?: 0 );
		if ( $user_id <= 0 ) {
			return false;
		}

		$user_roles = array();
		$user_login = '';
		if ( function_exists( 'get_userdata' ) ) {
			$userdata = get_userdata( $user_id );
			if ( $userdata ) {
				if ( ! empty( $userdata->roles ) && is_array( $userdata->roles ) ) {
					$user_roles = array_values( array_map( 'strval', $userdata->roles ) );
				}
				if ( ! empty( $userdata->user_login ) ) {
					$user_login = (string) $userdata->user_login;
				}
			}
		}

		$all_rules = class_exists( 'PixGoo_FM_ACL' ) ? PixGoo_FM_ACL::get_all_rules() : array();
		foreach ( $all_rules as $rule ) {
			$stype = (string) ( $rule['subject_type'] ?? '' );
			$sid   = (string) ( $rule['subject_id'] ?? '' );

			if ( 'role' === $stype && in_array( $sid, $user_roles, true ) ) {
				return true;
			}
			// numeric subject ids match user IDs only (login collision hardening)
			if ( 'user' === $stype && self::user_subject_matches( $sid, $user_id, $user_login ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the pruned, outermost allowed folder paths for a user.
	 *
	 * Filters effective rules with permission >= 'view', trims paths,
	 * and prunes redundant nested sub-paths (only keeping the outermost ancestor).
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user ID.
	 * @return string[] List of canonical FM-root-relative outermost allowed folder paths.
	 */
	public static function get_user_allowed_folders( ?int $user_id = null ): array {
		if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();
		}
		$user_id = (int) ( $user_id ?: 0 );

		if ( $user_id <= 0 ) {
			return array();
		}

		// Ensure effective rules for user are loaded
		self::check_folder_permission( '', 'view', $user_id );
		$rules = self::$user_rules_cache[ $user_id ] ?? array();

		$allowed_paths = array();
		foreach ( $rules as $rule ) {
			$perm_ord = self::permission_level_ordinal( (string) ( $rule['permission_level'] ?? '' ) );
			if ( $perm_ord >= 1 ) {
				$raw_folder      = isset( $rule['folder_path'] ) ? (string) $rule['folder_path'] : '';
				$norm_folder     = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $raw_folder ) : str_replace( '\\', '/', $raw_folder );
				$clean           = self::normalize_rule_folder( $raw_folder );
				$allowed_paths[] = $clean;
			}
		}

		$allowed_paths = array_values( array_unique( $allowed_paths ) );

		// Sort by path length ascending so outermost ancestors come first
		usort( $allowed_paths, function( string $a, string $b ): int {
			return strlen( $a ) <=> strlen( $b );
		} );

		// Prune redundant nested paths
		$outermost = array();
		foreach ( $allowed_paths as $path ) {
			$is_nested = false;
			foreach ( $outermost as $parent ) {
				if ( '' === $parent || 0 === strpos( $path, $parent . '/' ) ) {
					$is_nested = true;
					break;
				}
			}
			if ( ! $is_nested ) {
				$outermost[] = $path;
			}
		}

		return $outermost;
	}

	/**
	 * Checks if a path falls inside or matches any of the Global Cloaked Pathways.
	 *
	 * Setting stored under option 'fileManagerGlobalHiddenPaths' (or PixGoo_Settings).
	 * Respects strict path segment boundaries and is case-insensitive.
	 *
	 * @param string $path Relative or canonical path.
	 * @return bool True if cloaked/hidden, false otherwise.
	 */
	public static function is_path_cloaked( string $path ): bool {
		$raw = null;
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			if ( class_exists( 'PixGoo_Settings' ) ) {
				$settings = PixGoo_Settings::instance()->get_settings();
				$raw      = $settings['fileManagerGlobalHiddenPaths'] ?? '';
			}
		}
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			$raw = 'wp-config.php|.htaccess|.env|.git|wp-content/themes|wp-content/plugins|wp-content/uploads/wpcodely-image-optimizer';
		}

		$norm_path          = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$segments           = explode( '/', $norm_path );
		$canonical_segments = array();

		foreach ( $segments as $seg ) {
			if ( '..' === $seg ) {
				return true; // Fail-closed: traversal paths are treated as cloaked
			}
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			$canonical_segments[] = $seg;
		}

		$clean_path = implode( '/', $canonical_segments );

		if ( '' === $clean_path ) {
			return false;
		}

		$clean_path_lower = strtolower( $clean_path );
		$basename_lower   = strtolower( basename( $clean_path ) );

		$patterns = explode( '|', (string) $raw );
		foreach ( $patterns as $pattern ) {
			$pat = trim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $pattern ) : str_replace( '\\', '/', $pattern ), '/' );
			if ( '' === $pat ) {
				continue;
			}

			$pat_lower = strtolower( $pat );

			// A pattern is written relative to the site folder ('wp-content/themes') but requests use paths relative
			// to the File Manager root ('themes'), so check both forms.
			$pattern_forms = array( $pat_lower );
			$root_form     = self::to_root_relative( $pat );
			if ( null !== $root_form && '' !== $root_form ) {
				$pattern_forms[] = strtolower( $root_form );
			}

			// Exact match or inside cloaked directory (respects path segment boundary)
			foreach ( $pattern_forms as $form ) {
				if ( $clean_path_lower === $form || 0 === strpos( $clean_path_lower, $form . '/' ) ) {
					return true;
				}
			}

			// If pattern is a single file name (e.g. wp-config.php, .env, .htaccess)
			if ( $basename_lower === $pat_lower ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if a filename or path matches any of the Global Read-Only Locked Extensions.
	 *
	 * Setting stored under option 'fileManagerGlobalLockedExtensions' (or PixGoo_Settings).
	 * Case-insensitive, handles both bare filenames and full paths, and detects multi-dot bypass attempts.
	 *
	 * @param string $filename_or_path Filename or path to inspect.
	 * @return bool True if extension is locked/read-only, false otherwise.
	 */
	public static function is_extension_locked( string $filename_or_path ): bool {
		$raw = null;
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			if ( class_exists( 'PixGoo_Settings' ) ) {
				$settings = PixGoo_Settings::instance()->get_settings();
				$raw      = $settings['fileManagerGlobalLockedExtensions'] ?? '';
			}
		}
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			$raw = '.php|.htaccess|.env|.sh|.sql';
		}

		$filename = strtolower( basename( $filename_or_path ) );
		if ( '' === $filename ) {
			return false;
		}

		$patterns    = explode( '|', (string) $raw );
		$locked_exts = array();

		foreach ( $patterns as $pat ) {
			$clean = strtolower( trim( $pat ) );
			if ( '' === $clean ) {
				continue;
			}
			$locked_exts[] = $clean;
			$locked_exts[] = ltrim( $clean, '.' );
		}
		// Executable / script extensions are always locked, whatever list is saved in Settings.
		// (Callers only apply this lock to non-administrators.)
		foreach ( self::get_executable_extensions_list() as $executable_ext ) {
			$locked_exts[] = $executable_ext;
		}
		$locked_exts = array_values( array_unique( $locked_exts ) );

		// Check full filename match (e.g. .htaccess, .env)
		if ( in_array( $filename, $locked_exts, true ) || in_array( '.' . $filename, $locked_exts, true ) ) {
			return true;
		}

		// Check standard file extension
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( '' !== $ext && in_array( $ext, $locked_exts, true ) ) {
			return true;
		}

		// Check all segments after the first dot for embedded locked extensions / double-extension tricks (e.g. malicious.php.jpg)
		$parts = explode( '.', $filename );
		if ( count( $parts ) > 1 ) {
			for ( $i = 1; $i < count( $parts ); $i++ ) {
				if ( '' !== $parts[ $i ] && in_array( $parts[ $i ], $locked_exts, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Returns array of configured Global Read-Only Locked Extensions without leading dots.
	 *
	 * @return string[]
	 */
	public static function get_locked_extensions_list(): array {
		$raw = null;
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			if ( class_exists( 'PixGoo_Settings' ) ) {
				$settings = PixGoo_Settings::instance()->get_settings();
				$raw      = $settings['fileManagerGlobalLockedExtensions'] ?? '';
			}
		}
		if ( null === $raw || '' === trim( (string) $raw ) ) {
			$raw = '.php|.htaccess|.env|.sh|.sql';
		}

		$patterns    = explode( '|', (string) $raw );
		$locked_exts = array();

		foreach ( $patterns as $pat ) {
			$clean = strtolower( trim( $pat ) );
			if ( '' === $clean ) {
				continue;
			}
			$locked_exts[] = ltrim( $clean, '.' );
		}

		return array_values( array_unique( array_merge( $locked_exts, self::get_executable_extensions_list() ) ) );
	}

	/**
	 * Executable / script extensions (lowercase, without a dot) that are always locked for non-administrators,
	 * in addition to the list saved in Settings. Same list the upload check uses.
	 *
	 * @return string[]
	 */
	public static function get_executable_extensions_list(): array {
		$list = self::$executable_extensions;
		if ( function_exists( 'apply_filters' ) ) {
			$list = (array) apply_filters( 'pixgoo_fm_executable_extensions', $list );
		}

		$clean = array();
		foreach ( $list as $ext ) {
			$ext = strtolower( ltrim( trim( (string) $ext ), '.' ) );
			if ( '' !== $ext ) {
				$clean[] = $ext;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Determines if a file is a protected/critical configuration or system file.
	 *
	 * Protected files: wp-config.php, .htaccess, .env, .git, .user.ini.
	 * These require an extra explicit "unlock" flag to edit.
	 *
	 * @param string $path Absolute or relative file path.
	 * @return bool True if file is protected, false otherwise.
	 */
	public static function is_protected_file( string $path ): bool {
		$basename       = strtolower( basename( $path ) );
		$protected_list = self::$protected_files;

		if ( function_exists( 'apply_filters' ) ) {
			$protected_list = (array) apply_filters( 'pixgoo_fm_protected_files', $protected_list );
		}

		// Check exact basename match
		if ( in_array( $basename, $protected_list, true ) ) {
			return true;
		}

		// Check dot-files / hidden sensitive files (.env.*, .git folder or items inside .git)
		if ( 0 === strpos( $basename, '.env' ) || '.git' === $basename ) {
			return true;
		}

		// Check if path contains .git directory traversal or segments
		$normalized = str_replace( '\\', '/', $path );
		if ( false !== strpos( $normalized, '/.git/' ) || false !== strpos( $normalized, '/.git' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Checks if a file's extension is in the whitelist for inline viewing and code editing.
	 *
	 * Whitelist: php, js, css, html, htm, txt, json, xml, md, ini, conf, htaccess, sql.
	 *
	 * @param string $path File path or filename.
	 * @return bool True if extension is editable, false otherwise.
	 */
	public static function is_editable_extension( string $path ): bool {
		$whitelist = self::$editable_extensions;

		if ( function_exists( 'apply_filters' ) ) {
			$whitelist = (array) apply_filters( 'pixgoo_fm_editable_extensions', $whitelist );
		}

		$basename = strtolower( basename( $path ) );

		// Special case for .htaccess or htaccess files without extensions
		if ( '.htaccess' === $basename || 'htaccess' === $basename ) {
			return in_array( 'htaccess', $whitelist, true );
		}

		// Special case for .user.ini or .ini
		if ( '.user.ini' === $basename ) {
			return in_array( 'ini', $whitelist, true );
		}

		// Special case for .env or .env.* files
		if ( '.env' === $basename || 0 === strpos( $basename, '.env.' ) ) {
			return in_array( 'env', $whitelist, true );
		}

		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( empty( $extension ) ) {
			return false;
		}

		return in_array( $extension, $whitelist, true );
	}

	/**
	 * Verify a nonce token against a specified action.
	 *
	 * @param string $nonce Nonce token string.
	 * @param string $action Nonce action string. Default 'pixgoo_fm_nonce'.
	 * @return bool True if valid, false otherwise.
	 */
	public static function verify_nonce( string $nonce, string $action = self::NONCE_ACTION ): bool {
		if ( empty( $nonce ) ) {
			return false;
		}
		return (bool) wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Verifies AJAX / REST request nonces and user access capabilities.
	 *
	 * Dies immediately with a JSON error response if the nonce is invalid or user lacks capabilities.
	 *
	 * @param string $nonce_action Nonce action name to verify. Default 'pixgoo_fm_nonce'.
	 * @return void
	 */
	public static function verify_request( string $nonce_action = self::NONCE_ACTION ): void {
		// 1. Extract nonce from request payload or headers
		$nonce = '';
		if ( isset( $_REQUEST['_ajax_nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST['_ajax_nonce'] ) );
		} elseif ( isset( $_REQUEST['nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST['nonce'] ) );
		} elseif ( isset( $_REQUEST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) );
		} elseif ( isset( $_REQUEST['security'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST['security'] ) );
		} elseif ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_WP_NONCE'] ) );
		}

		// 2. Validate nonce
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			while ( ob_get_level() > 0 ) {
				@ob_end_clean();
			}
			if ( function_exists( 'wp_send_json_error' ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Security check failed: Invalid or expired security token (nonce).', 'wpcodely-image-optimizer' ),
						'code'    => 'invalid_nonce',
					),
					403
				);
			} else {
				header( 'Content-Type: application/json; charset=UTF-8' );
				http_response_code( 403 );
				echo wp_json_encode(
					array(
						'success' => false,
						'data'    => array(
							'message' => 'Security check failed: Invalid or expired nonce.',
							'code'    => 'invalid_nonce',
						),
					)
				);
			}
			exit;
		}

		// 3. Validate user capability
		if ( ! self::can_user_manage() ) {
			while ( ob_get_level() > 0 ) {
				@ob_end_clean();
			}
			if ( function_exists( 'wp_send_json_error' ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Access denied: You do not have sufficient administrative permissions to access the File Manager.', 'wpcodely-image-optimizer' ),
						'code'    => 'insufficient_permissions',
					),
					403
				);
			} else {
				header( 'Content-Type: application/json; charset=UTF-8' );
				http_response_code( 403 );
				echo wp_json_encode(
					array(
						'success' => false,
						'data'    => array(
							'message' => 'Access denied: Insufficient permissions.',
							'code'    => 'insufficient_permissions',
						),
					)
				);
			}
			exit;
		}
	}

	/**
	 * Acquire or check an exclusive file lock transient.
	 *
	 * @param string $file_path Absolute or relative file path.
	 * @param int    $duration  Lock validity duration in seconds. Default 30.
	 * @return bool True if lock acquired successfully, false if locked by another user.
	 */
	public static function acquire_file_lock( string $file_path, int $duration = 30 ): bool {
		$transient_key   = self::TRANSIENT_PREFIX . 'lock_' . md5( $file_path );
		$current_user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 1;
		
		$existing_lock = get_transient( $transient_key );
		if ( false !== $existing_lock && (int) $existing_lock !== $current_user_id ) {
			return false;
		}

		set_transient( $transient_key, $current_user_id, $duration );
		return true;
	}

	/**
	 * Release a previously acquired file lock transient.
	 *
	 * @param string $file_path Absolute or relative file path.
	 * @return void
	 */
	public static function release_file_lock( string $file_path ): void {
		$transient_key = self::TRANSIENT_PREFIX . 'lock_' . md5( $file_path );
		delete_transient( $transient_key );
	}

	/**
	 * Comprehensive file upload validation gatekeeper.
	 * Enforces multi-layered defense-in-depth security checks:
	 * 1. Protected configuration file check (wp-config.php, .htaccess, web.config, etc.)
	 * 2. Double extension & executable segment block (rejects shell.php.jpg, image.jpg.php, etc.)
	 * 3. Strict extension whitelist check (jpg, png, pdf, zip, etc.)
	 * 4. Content & MIME inspection for image and document payloads
	 * 5. PHP execution code scanning inside non-PHP payloads
	 *
	 * @param string      $filename  Sanitized or raw filename.
	 * @param string|null $file_path Optional actual file path on disk for content inspection.
	 * @return bool|\WP_Error True if file passes all security layers, WP_Error otherwise.
	 */
	public static function validate_file_upload_security( string $filename, ?string $file_path = null ) {
		$clean_name = strtolower( trim( $filename ) );

		// Layer 1: Protected files check
		if ( self::is_protected_file( $clean_name ) ) {
			return new \WP_Error(
				'pixgoo_protected_file',
				__( 'Uploading or targeting protected system configuration files (e.g. wp-config.php, .htaccess, web.config) is strictly prohibited.', 'wpcodely-image-optimizer' )
			);
		}

		// Layer 2: Double extension & executable segment block check
		$segments = explode( '.', $clean_name );
		if ( count( $segments ) > 1 ) {
			$executable_list = self::$executable_extensions;
			if ( function_exists( 'apply_filters' ) ) {
				$executable_list = (array) apply_filters( 'pixgoo_fm_executable_extensions', $executable_list );
			}

			foreach ( $segments as $segment ) {
				$segment = trim( $segment );
				if ( '' === $segment ) {
					continue;
				}
				if ( in_array( $segment, $executable_list, true ) ) {
					return new \WP_Error(
						'pixgoo_dangerous_extension',
						sprintf(
							/* translators: %s: dangerous segment */
							__( 'Security violation: Dangerous or executable segment (".%s") detected in filename.', 'wpcodely-image-optimizer' ),
							esc_html( $segment )
						)
					);
				}
			}
		}

		// Layer 3: Strict Extension Whitelist check
		$allowed_list = self::$allowed_upload_extensions;
		if ( function_exists( 'apply_filters' ) ) {
			$allowed_list = (array) apply_filters( 'pixgoo_fm_allowed_upload_extensions', $allowed_list );
		}

		$ext = strtolower( pathinfo( $clean_name, PATHINFO_EXTENSION ) );
		if ( empty( $ext ) || ! in_array( $ext, $allowed_list, true ) ) {
			return new \WP_Error(
				'pixgoo_disallowed_extension',
				sprintf(
					/* translators: %s: extension */
					__( 'File extension ".%s" is not allowed. Only whitelisted safe files (e.g. images, pdf, zip, docx) can be uploaded.', 'wpcodely-image-optimizer' ),
					esc_html( $ext ?: 'none' )
				)
			);
		}

		// Layer 4 & 5: Content and MIME validation if file path is provided and exists on disk
		if ( ! empty( $file_path ) && is_file( $file_path ) && file_exists( $file_path ) ) {
			$file_size = (int) ( @filesize( $file_path ) ?: 0 );
			if ( $file_size > self::get_max_upload_bytes() ) {
				return new \WP_Error(
					'pixgoo_file_exceeds_size_limit',
					sprintf(
						/* translators: %s: maximum size */
						__( 'File size exceeds maximum allowed upload limit of %s.', 'wpcodely-image-optimizer' ),
						size_format( self::get_max_upload_bytes() )
					)
				);
			}

			// Image validation
			$image_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico' );
			if ( in_array( $ext, $image_exts, true ) ) {
				if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp' ), true ) && $file_size > 0 ) {
					$img_info = @getimagesize( $file_path );
					if ( false === $img_info ) {
						return new \WP_Error(
							'pixgoo_invalid_image_content',
							__( 'Security violation: Uploaded file claims to be an image but contains invalid or corrupted image data.', 'wpcodely-image-optimizer' )
						);
					}
				}

				if ( function_exists( 'wp_check_filetype_and_ext' ) ) {
					$check = wp_check_filetype_and_ext( $file_path, $filename );
					if ( ! empty( $check['proper_filename'] ) ) {
						return new \WP_Error(
							'pixgoo_mime_extension_mismatch',
							__( 'Security violation: File content MIME type does not match its claimed file extension.', 'wpcodely-image-optimizer' )
						);
					}
				}
			}

			// Non-image MIME type validation
			if ( function_exists( 'finfo_open' ) && defined( 'FILEINFO_MIME_TYPE' ) ) {
				$finfo     = @finfo_open( FILEINFO_MIME_TYPE );
				$mime_type = $finfo ? @finfo_file( $finfo, $file_path ) : false;
				if ( $finfo ) {
					@finfo_close( $finfo );
				}

				if ( $mime_type ) {
					$mime_lower       = strtolower( (string) $mime_type );
					$executable_mimes = array(
						'text/x-php',
						'application/x-php',
						'text/x-httpd-php',
						'application/x-executable',
						'application/x-dosexec',
						'application/x-sh',
						'text/x-shellscript',
						'text/x-python',
						'text/x-perl',
						'text/x-ruby',
					);

					if ( in_array( $mime_lower, $executable_mimes, true ) ) {
						return new \WP_Error(
							'pixgoo_executable_mime',
							__( 'Security violation: File payload detected as executable script or executable program code.', 'wpcodely-image-optimizer' )
						);
					}
				}
			}

			// Scan file header/content for embedded PHP opening tags in whitelisted non-PHP uploads
			$handle = @fopen( $file_path, 'rb' );
			if ( $handle ) {
				$sample = fread( $handle, min( 512000, max( 1024, $file_size ) ) );
				fclose( $handle );
				if ( false !== $sample && preg_match( '/<\?php|<\?=|<script\s+language\s*=\s*["\']?php/i', $sample ) ) {
					return new \WP_Error(
						'pixgoo_embedded_php_code',
						__( 'Security violation: Embedded PHP script code detected inside file payload.', 'wpcodely-image-optimizer' )
					);
				}
			}

			// SVG Sanitization for .svg files (strips <script>, on* attributes, <foreignObject>, javascript: URIs)
			if ( 'svg' === $ext ) {
				$raw_svg = @file_get_contents( $file_path );
				if ( false !== $raw_svg ) {
					$sanitized_svg = self::sanitize_svg_content( $raw_svg );
					if ( is_wp_error( $sanitized_svg ) ) {
						return $sanitized_svg;
					}
					@file_put_contents( $file_path, $sanitized_svg );
				}
			}
		}

		return true;
	}

	/**
	 * Sanitizes SVG XML content using DOMDocument to eliminate Stored XSS vectors.
	 *
	 * Strips:
	 * - <script>, <foreignObject>, <applet>, <embed>, <object>, <iframe> tags
	 * - All on* event attributes (onload, onclick, onerror, etc.)
	 * - javascript:, vbscript:, data:text/html in href / xlink:href
	 * - Dangerous CSS expressions / @import in <style> elements and inline style attributes
	 *
	 * Rejects malformed / unparseable XML SVGs.
	 *
	 * @param string $svg_content Raw SVG content.
	 * @return string|\WP_Error Sanitized SVG XML string, or WP_Error if malformed XML.
	 */
	public static function sanitize_svg_content( string $svg_content ) {
		if ( empty( trim( $svg_content ) ) ) {
			return new \WP_Error( 'pixgoo_empty_svg', __( 'SVG content is empty.', 'wpcodely-image-optimizer' ) );
		}

		if ( ! class_exists( 'DOMDocument' ) ) {
			// Fallback string/regex cleaning if DOMDocument is missing
			$clean = preg_replace( '/<script\b[^>]*>(.*?)<\/script>/is', '', $svg_content );
			$clean = preg_replace( '/<foreignObject\b[^>]*>(.*?)<\/foreignObject>/is', '', $clean );
			$clean = preg_replace( '/\s*on[a-z]+\s*=\s*(["\']).*?\1/is', '', $clean );
			$clean = preg_replace( '/\s*on[a-z]+\s*=\s*[^"\'>\s]+/is', '', $clean );
			$clean = preg_replace( '/href\s*=\s*(["\'])\s*(javascript|vbscript):.*?\1/is', '', $clean );
			return $clean;
		}

		$libxml_state            = libxml_use_internal_errors( true );
		$doc                     = new \DOMDocument();
		$doc->formatOutput       = false;
		$doc->preserveWhiteSpace = false;

		// Disable entity processing to prevent XXE
		if ( function_exists( 'libxml_disable_entity_loader' ) && PHP_VERSION_ID < 80000 ) {
			@libxml_disable_entity_loader( true );
		}

		$loaded = $doc->loadXML( $svg_content, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $libxml_state );

		if ( ! $loaded || ! $doc->documentElement || strtolower( $doc->documentElement->tagName ) !== 'svg' ) {
			return new \WP_Error(
				'pixgoo_malformed_svg',
				__( 'Security violation: Uploaded SVG file is malformed or invalid XML content.', 'wpcodely-image-optimizer' )
			);
		}

		$disallowed_tags = array(
			'script',
			'foreignobject',
			'applet',
			'embed',
			'object',
			'iframe',
			'frame',
			'frameset',
			'base',
			'link',
			'meta',
		);

		// Remove disallowed elements recursively
		$xpath = new \DOMXPath( $doc );
		foreach ( $disallowed_tags as $tag ) {
			$nodes = $xpath->query( '//*[local-name()="' . $tag . '"]' );
			if ( $nodes ) {
				for ( $i = $nodes->length - 1; $i >= 0; $i-- ) {
					$node = $nodes->item( $i );
					if ( $node && $node->parentNode ) {
						$node->parentNode->removeChild( $node );
					}
				}
			}
		}

		// Inspect all remaining elements for dangerous attributes and inline styles
		$all_elements = $doc->getElementsByTagName( '*' );
		for ( $i = $all_elements->length - 1; $i >= 0; $i-- ) {
			$element = $all_elements->item( $i );
			if ( ! $element->hasAttributes() ) {
				continue;
			}

			$attributes_to_remove = array();
			foreach ( $element->attributes as $attr ) {
				$attr_name  = strtolower( $attr->name );
				$attr_value = strtolower( trim( $attr->value ) );

				// Remove any on* event handler attribute (onload, onclick, onerror, etc.)
				if ( 0 === strpos( $attr_name, 'on' ) ) {
					$attributes_to_remove[] = $attr->name;
					continue;
				}

				// Check href / xlink:href for javascript: / vbscript: / data:
				if ( 'href' === $attr_name || 'xlink:href' === $attr_name || false !== strpos( $attr_name, 'href' ) ) {
					if ( preg_match( '/^\s*(javascript|vbscript|data:text\/html):/i', $attr_value ) ) {
						$attributes_to_remove[] = $attr->name;
						continue;
					}
				}

				// Check style attribute for expression() / behavior / @import / javascript:
				if ( 'style' === $attr_name ) {
					if ( preg_match( '/expression|behavior|@import|javascript:/i', $attr_value ) ) {
						$attributes_to_remove[] = $attr->name;
						continue;
					}
				}
			}

			foreach ( $attributes_to_remove as $rem_attr ) {
				$element->removeAttribute( $rem_attr );
			}
		}

		// Inspect <style> elements for dangerous CSS expressions
		$style_elements = $xpath->query( '//*[local-name()="style"]' );
		if ( $style_elements ) {
			for ( $i = $style_elements->length - 1; $i >= 0; $i-- ) {
				$style_node = $style_elements->item( $i );
				$style_text = $style_node->textContent;
				if ( preg_match( '/expression|behavior|@import|javascript:/i', $style_text ) ) {
					if ( $style_node->parentNode ) {
						$style_node->parentNode->removeChild( $style_node );
					}
				}
			}
		}

		$sanitized_xml = $doc->saveXML();
		if ( empty( $sanitized_xml ) ) {
			return new \WP_Error( 'pixgoo_svg_sanitization_failed', __( 'SVG sanitization produced empty XML output.', 'wpcodely-image-optimizer' ) );
		}

		return $sanitized_xml;
	}

	/**
	 * Hardens an upload or user-accessible directory against direct script execution.
	 *
	 * Writes execution-blocking .htaccess rules and an empty index.html file.
	 *
	 * @param string $dir_path Absolute directory path.
	 * @return bool True on success or if directory is already hardened.
	 */
	public static function harden_upload_directory( string $dir_path ): bool {
		if ( ! is_dir( $dir_path ) || ! is_writable( $dir_path ) ) {
			return false;
		}

		$htaccess_path = trailingslashit( $dir_path ) . '.htaccess';
		if ( ! file_exists( $htaccess_path ) ) {
			$htaccess_rules = "# WPCodely File Manager - Disable Script Execution\n" .
				"<IfModule mod_php7.c>\n" .
				"    php_flag engine off\n" .
				"</IfModule>\n" .
				"<IfModule mod_php.c>\n" .
				"    php_flag engine off\n" .
				"</IfModule>\n" .
				"<IfModule mod_mime.c>\n" .
				"    RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .phar .cgi .pl .py .sh .asp .aspx .jsp\n" .
				"    RemoveType .php .phtml .php3 .php4 .php5 .php7 .phar .cgi .pl .py .sh .asp .aspx .jsp\n" .
				"</IfModule>\n" .
				"<FilesMatch \"\\.(php|phtml|php\\d|phar|cgi|pl|py|sh|asp|aspx|jsp|htaccess|config)$\">\n" .
				"    <IfModule mod_authz_core.c>\n" .
				"        Require all denied\n" .
				"    </IfModule>\n" .
				"    <IfModule !mod_authz_core.c>\n" .
				"        Order allow,deny\n" .
				"        Deny from all\n" .
				"    </IfModule>\n" .
				"</FilesMatch>\n";
			@file_put_contents( $htaccess_path, $htaccess_rules );
		}

		$index_path = trailingslashit( $dir_path ) . 'index.html';
		if ( ! file_exists( $index_path ) ) {
			@file_put_contents( $index_path, "<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body><h1>403 Forbidden</h1></body></html>\n" );
		}

		return true;
	}

	/**
	 * In-request cache for user effective ACL rules, keyed by user ID.
	 *
	 * @var array<int, array>
	 */
	protected static array $user_rules_cache = array();

	/**
	 * Map permission level string to integer ordinal scale (view=1, edit=2, full=3).
	 *
	 * @param string $level Permission level ('view', 'edit', 'full').
	 * @return int Ordinal value (1, 2, 3) or 0 if invalid.
	 */
	private static function permission_level_ordinal( string $level ): int {
		switch ( strtolower( trim( $level ) ) ) {
			case 'view':
				return 1;
			case 'edit':
				return 2;
			case 'full':
				return 3;
			default:
				return 0;
		}
	}

	/**
	 * Evaluates folder permission for a given path, required level, and user.
	 *
	 * Implements longest-prefix matching on folder_path with user > role subject precedence,
	 * fail-closed access default, and manage_options admin bypass.
	 *
	 * @param string   $path           Absolute or FM-root-relative directory path.
	 * @param string   $required_level Required permission level ('view', 'edit', 'full').
	 * @param int|null $user_id        Optional WordPress user ID. Defaults to get_current_user_id().
	 * @return bool True if authorized, false otherwise.
	 */
	public static function check_folder_permission( string $path, string $required_level, ?int $user_id = null ): bool {
		// 1. Run path through existing path sanitization / normalization logic
		// Canonicalizes to an FM-root-relative path and strictly rejects directory traversal
		$normalized_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$normalized_path = trim( $normalized_path );

		// Strictly reject directory traversal sequences anywhere in the path
		if ( false !== strpos( $normalized_path, '..' ) ) {
			return false;
		}

		$root      = self::get_root();
		$norm_root = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $root ) : str_replace( '\\', '/', $root );
		$norm_root = rtrim( $norm_root, '/' );

		// Determine relative candidate from File Manager root
		if ( 0 === strpos( $normalized_path, $norm_root . '/' ) ) {
			$rel_candidate = substr( $normalized_path, strlen( $norm_root ) + 1 );
		} elseif ( $normalized_path === $norm_root ) {
			$rel_candidate = '';
		} else {
			// If path is absolute and does not begin with root, reject it
			if ( ( 0 === strpos( $normalized_path, '/' ) || 1 === strpos( $normalized_path, ':' ) ) && 0 !== strpos( $normalized_path, $norm_root ) ) {
				return false;
			}
			$rel_candidate = $normalized_path;
		}

		$rel_candidate = trim( $rel_candidate, '/' );

		// Reuse existing resolve_path for canonicalization and symlink verification when path exists on disk
		$resolved = self::resolve_path( $rel_candidate );
		if ( false !== $resolved ) {
			$canonical_path = trim( substr( $resolved, strlen( $norm_root ) ), '/' );
		} else {
			// Path does not physically exist on disk yet; clean segments and ensure no traversal
			if ( false !== strpos( $rel_candidate, '..' ) ) {
				return false;
			}
			$segments       = array_filter( explode( '/', $rel_candidate ), function( $seg ) {
				return '' !== $seg && '.' !== $seg;
			} );
			$canonical_path = implode( '/', $segments );
		}

		// 2. Resolve $user_id: if null, use get_current_user_id()
		if ( null === $user_id ) {
			$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		}

		// 3. Admin bypass — if the resolved user has the manage_options capability, return true immediately
		if ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		// 4. Load the effective rule set for this user, using a static in-request cache keyed by user ID
		if ( isset( self::$user_rules_cache[ $user_id ] ) ) {
			$effective_rules = self::$user_rules_cache[ $user_id ];
		} else {
			$user_roles = array();
			$user_login = '';
			if ( $user_id > 0 && function_exists( 'get_userdata' ) ) {
				$userdata = get_userdata( $user_id );
				if ( $userdata ) {
					if ( ! empty( $userdata->roles ) && is_array( $userdata->roles ) ) {
						$user_roles = array_values( array_map( 'strval', $userdata->roles ) );
					}
					if ( ! empty( $userdata->user_login ) ) {
						$user_login = (string) $userdata->user_login;
					}
				}
			}

			$all_rules       = class_exists( 'PixGoo_FM_ACL' ) ? PixGoo_FM_ACL::get_all_rules() : array();
			$effective_rules = array();

			foreach ( $all_rules as $rule ) {
				$stype = (string) ( $rule['subject_type'] ?? '' );
				$sid   = (string) ( $rule['subject_id'] ?? '' );

				// Fetch rules where subject_type = 'role' AND subject_id is one of the user's roles
				if ( 'role' === $stype && in_array( $sid, $user_roles, true ) ) {
					$effective_rules[] = $rule;
					continue;
				}

				// numeric subject ids match user IDs only (login collision hardening)
				if ( 'user' === $stype && self::user_subject_matches( $sid, $user_id, $user_login ) ) {
					$effective_rules[] = $rule;
					continue;
				}
			}

			self::$user_rules_cache[ $user_id ] = $effective_rules;
		}

		// 5. Find the most specific matching rule for $path using LONGEST-PREFIX MATCH on folder_path
		$matching_rules = array();

		foreach ( $effective_rules as $rule ) {
			$raw_rule_folder  = isset( $rule['folder_path'] ) ? (string) $rule['folder_path'] : '';
			$norm_rule_folder = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $raw_rule_folder ) : str_replace( '\\', '/', $raw_rule_folder );
			$rule_folder      = self::normalize_rule_folder( $raw_rule_folder );
			$include_subs     = ! empty( $rule['include_subfolders'] );

			$is_match = false;
			if ( $canonical_path === $rule_folder ) {
				// Exact folder match
				$is_match = true;
			} elseif ( $include_subs ) {
				if ( '' === $rule_folder ) {
					// Root-level rule with include_subfolders applies to all subdirectories
					$is_match = true;
				} elseif ( 0 === strpos( $canonical_path, $rule_folder . '/' ) ) {
					// Nested inside folder_path
					$is_match = true;
				}
			}

			if ( $is_match ) {
				$matching_rules[] = array(
					'rule'     => $rule,
					'path_len' => strlen( $rule_folder ),
					'is_user'  => ( 'user' === ( $rule['subject_type'] ?? '' ) ) ? 1 : 0,
					'perm_ord' => self::permission_level_ordinal( (string) ( $rule['permission_level'] ?? '' ) ),
				);
			}
		}

		// 6. If NO rule matches at all, return false (fail-closed)
		if ( empty( $matching_rules ) ) {
			return false;
		}

		// Sort matching rules:
		// 1. Longest-prefix match on folder_path (path_len descending)
		// 2. At same specificity, 'user' subject_type takes precedence over 'role'
		// 3. Lowest permission level ordinal as tie-breaker (most-restrictive-wins)
		usort( $matching_rules, function( array $a, array $b ): int {
			if ( $a['path_len'] !== $b['path_len'] ) {
				return $b['path_len'] <=> $a['path_len'];
			}
			if ( $a['is_user'] !== $b['is_user'] ) {
				return $b['is_user'] <=> $a['is_user'];
			}
			return $a['perm_ord'] <=> $b['perm_ord'];
		} );

		$matched_rule = $matching_rules[0]['rule'];

		// 7. Compare permission levels using ordinal scale: view=1, edit=2, full=3
		$rule_ordinal     = self::permission_level_ordinal( (string) ( $matched_rule['permission_level'] ?? '' ) );
		$required_ordinal = self::permission_level_ordinal( $required_level );

		if ( $required_ordinal <= 0 ) {
			return false;
		}

		return $rule_ordinal >= $required_ordinal;
	}

	/**
	 * Match a rule's subject_id against a user.
	 *
	 * Numeric subject_ids match user IDs only (preventing numeric-login collisions).
	 * Non-numeric subject_ids match user_login (for backward compatibility).
	 *
	 * @param string $subject_id Stored subject identifier.
	 * @param int    $user_id    Target user ID.
	 * @param string $user_login Target user login name.
	 * @return bool True if rule subject matches the user.
	 */
	public static function user_subject_matches( string $subject_id, int $user_id, string $user_login ): bool {
		if ( '' !== $subject_id && ctype_digit( $subject_id ) ) {
			return $subject_id === (string) $user_id;
		}

		return $subject_id === (string) $user_id || ( '' !== $user_login && $subject_id === $user_login );
	}

	/**
	 * Clear the in-request ACL rules cache (useful for testing or after rule changes).
	 *
	 * @param int|null $user_id Specific user ID to clear, or null to clear all.
	 * @return void
	 */
	public static function clear_permission_cache( ?int $user_id = null ): void {
		if ( null !== $user_id ) {
			unset( self::$user_rules_cache[ $user_id ] );
		} else {
			self::$user_rules_cache = array();
		}
	}

	/* ==========================================================================
	   OPERATION RESTRICTIONS SUBSYSTEM RESOLVER & HELPERS
	   ========================================================================== */

	/**
	 * Map of AJAX handler names to operation keys.
	 * Handlers NOT listed here are intentionally unmapped (list_dir, read_file,
	 * stream_file, thumbnails, gallery image list, logs, jobs, settings/ACL/restrictions
	 * endpoints, and admin-only permanent-delete / empty-trash / clear-thumb-cache handlers).
	 *
	 * NOTE: 'paste' is a UI-only key: it has no server-side handler, it only hides
	 * buttons in the frontend, and must never be enforced on the server.
	 */
	public const HANDLER_OPERATION_MAP = array(
		'handle_create_folder' => 'mkdir',
		'handle_create_file'   => 'mkfile',
		'handle_rename'        => 'rename',
		'handle_duplicate'     => 'duplicate',
		'handle_write_file'    => 'edit',
		'handle_resize_rotate' => 'resize',
		'handle_copy'          => 'copy',
		'handle_move'          => 'cut',
		'handle_delete'        => 'delete',
		'handle_trash'         => 'delete',
		'handle_list_trash'    => 'trash',
		'handle_restore'       => 'trash',
		'handle_restore_trash' => 'trash',
		'handle_zip'           => 'archive',
		'handle_unzip'         => 'extract',
		'handle_upload'        => 'upload',
		'handle_download'      => 'download',
		'handle_search'        => 'search',
		'handle_get_file_hash' => 'info',
		'handle_folder_size'   => 'info',
	);

	/**
	 * Get mapped operation key for a handler method name.
	 *
	 * @param string $handler_name Handler method name (e.g. 'handle_create_folder').
	 * @return string|null Mapped operation key or null if unmapped.
	 */
	public static function get_operation_for_handler( string $handler_name ): ?string {
		return self::HANDLER_OPERATION_MAP[ $handler_name ] ?? null;
	}

	/**
	 * In-request cache for user effective operation restrictions, keyed by user ID.
	 *
	 * @var array<int, array>
	 */
	protected static array $operation_restrictions_cache = array();

	/**
	 * Clear the in-request operation restrictions cache.
	 *
	 * @param int|null $user_id Specific user ID to clear, or null to clear all.
	 * @return void
	 */
	public static function clear_operation_cache( ?int $user_id = null ): void {
		if ( null !== $user_id ) {
			unset( self::$operation_restrictions_cache[ $user_id ] );
		} else {
			self::$operation_restrictions_cache = array();
		}
	}

	/**
	 * Single internal resolver for effective operation restrictions for a user.
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user ID.
	 * @return array Array with keys 'forbidden' (array), 'toolbar_disabled' (bool), 'context_menu_disabled' (bool).
	 */
	public static function get_effective_operation_restrictions( ?int $user_id = null ): array {
		if ( null === $user_id && function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();
		}
		$user_id = (int) ( $user_id ?: 0 );

		if ( $user_id <= 0 ) {
			$all_valid = class_exists( 'PixGoo_FM_Operation_Restrictions' ) ? PixGoo_FM_Operation_Restrictions::ALLOWED_OPERATIONS : array();
			return array(
				'forbidden'             => $all_valid,
				'toolbar_disabled'      => true,
				'context_menu_disabled' => true,
			);
		}

		// Admin bypass — if the resolved user has manage_options capability, return empty restrictions immediately
		if ( $user_id > 0 && function_exists( 'user_can' ) && user_can( $user_id, 'manage_options' ) ) {
			return array(
				'forbidden'             => array(),
				'toolbar_disabled'      => false,
				'context_menu_disabled' => false,
			);
		}

		if ( isset( self::$operation_restrictions_cache[ $user_id ] ) ) {
			return self::$operation_restrictions_cache[ $user_id ];
		}

		if ( ! class_exists( 'PixGoo_FM_Operation_Restrictions' ) ) {
			return array(
				'forbidden'             => array(),
				'toolbar_disabled'      => false,
				'context_menu_disabled' => false,
			);
		}

		$user_roles = array();
		$user_login = '';
		if ( function_exists( 'get_userdata' ) ) {
			$userdata = get_userdata( $user_id );
			if ( $userdata ) {
				if ( ! empty( $userdata->roles ) && is_array( $userdata->roles ) ) {
					$user_roles = array_values( array_map( 'strval', $userdata->roles ) );
				}
				if ( ! empty( $userdata->user_login ) ) {
					$user_login = (string) $userdata->user_login;
				}
			}
		}

		$all_rules  = PixGoo_FM_Operation_Restrictions::get_all_rules();
		$user_rules = array();
		$role_rules = array();

		foreach ( $all_rules as $rule ) {
			$stype = (string) ( $rule['subject_type'] ?? '' );
			$sid   = (string) ( $rule['subject_id'] ?? '' );

			// numeric subject ids match user IDs only (login collision hardening)
			if ( 'user' === $stype && self::user_subject_matches( $sid, $user_id, $user_login ) ) {
				$user_rules[] = $rule;
			} elseif ( 'role' === $stype && in_array( $sid, $user_roles, true ) ) {
				$role_rules[] = $rule;
			}
		}

		$matching_rules = ! empty( $user_rules ) ? $user_rules : $role_rules;

		$raw_forbidden         = array();
		$toolbar_disabled      = false;
		$context_menu_disabled = false;

		foreach ( $matching_rules as $rule ) {
			$ops = isset( $rule['forbidden_operations'] ) && is_array( $rule['forbidden_operations'] )
				? $rule['forbidden_operations']
				: ( isset( $rule['disabledOperations'] ) && is_array( $rule['disabledOperations'] ) ? $rule['disabledOperations'] : array() );

			foreach ( $ops as $op ) {
				$raw_forbidden[] = (string) $op;
			}

			if ( ! empty( $rule['disable_toolbar'] ) || ! empty( $rule['disableToolbar'] ) ) {
				$toolbar_disabled = true;
			}
			if ( ! empty( $rule['disable_context_menu'] ) || ! empty( $rule['disableContextMenu'] ) ) {
				$context_menu_disabled = true;
			}
		}

		$allowed         = PixGoo_FM_Operation_Restrictions::ALLOWED_OPERATIONS;
		$clean_forbidden = array();
		foreach ( $raw_forbidden as $op ) {
			$norm = strtolower( trim( $op ) );
			if ( in_array( $norm, $allowed, true ) && ! in_array( $norm, $clean_forbidden, true ) ) {
				$clean_forbidden[] = $norm;
			}
		}

		$res = array(
			'forbidden'             => $clean_forbidden,
			'toolbar_disabled'      => $toolbar_disabled,
			'context_menu_disabled' => $context_menu_disabled,
		);

		self::$operation_restrictions_cache[ $user_id ] = $res;
		return $res;
	}

	/**
	 * Check if a specific operation key is forbidden for a user.
	 *
	 * Admins always return false (not forbidden).
	 * Absence of restriction rules means not forbidden.
	 * Meant to be AND-ed with check_folder_permission(), never to replace it.
	 *
	 * @param string   $operation_key Operation key to check (e.g. 'mkdir').
	 * @param int|null $user_id Optional user ID. Defaults to current user.
	 * @return bool True if the operation is forbidden, false otherwise.
	 */
	public static function is_operation_forbidden( string $operation_key, ?int $user_id = null ): bool {
		$norm_key = strtolower( trim( $operation_key ) );

		// Resolve admin bypass first
		$target_id = null === $user_id ? ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ) : (int) $user_id;
		if ( $target_id > 0 && function_exists( 'user_can' ) && user_can( $target_id, 'manage_options' ) ) {
			return false;
		}

		// Developer error check for unknown key
		$allowed = class_exists( 'PixGoo_FM_Operation_Restrictions' ) ? PixGoo_FM_Operation_Restrictions::ALLOWED_OPERATIONS : array();
		if ( ! in_array( $norm_key, $allowed, true ) ) {
			if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( sprintf( 'WPCodely FM Error: Unknown operation key "%s" passed to is_operation_forbidden.', $operation_key ) ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
			return true;
		}

		$effective = self::get_effective_operation_restrictions( $user_id );
		return in_array( $norm_key, $effective['forbidden'], true );
	}

	/**
	 * Check if toolbar is disabled for a user.
	 *
	 * Admins always return false.
	 * Meant to be AND-ed with check_folder_permission(), never to replace it.
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user.
	 * @return bool
	 */
	public static function is_toolbar_disabled( ?int $user_id = null ): bool {
		$effective = self::get_effective_operation_restrictions( $user_id );
		return (bool) $effective['toolbar_disabled'];
	}

	/**
	 * Check if context menu is disabled for a user.
	 *
	 * Admins always return false.
	 * Meant to be AND-ed with check_folder_permission(), never to replace it.
	 *
	 * @param int|null $user_id Optional user ID. Defaults to current user.
	 * @return bool
	 */
	public static function is_context_menu_disabled( ?int $user_id = null ): bool {
		$effective = self::get_effective_operation_restrictions( $user_id );
		return (bool) $effective['context_menu_disabled'];
	}
}

