<?php
/**
 * WPCodely File Manager AJAX Handlers
 *
 * Registers secure WordPress AJAX endpoints for all File Manager operations.
 * Enforces nonce validation, capability checks, input sanitization, audit logging,
 * chunked file uploads, streaming downloads, and Zip compression.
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

require_once __DIR__ . '/class-pixgoo-fm-security.php';
require_once __DIR__ . '/class-pixgoo-fm-core.php';
require_once __DIR__ . '/class-pixgoo-fm-logger.php';

/**
 * Class PixGoo_FM_Ajax
 *
 * Controller for WPCodely File Manager AJAX endpoints.
 */
class PixGoo_FM_Ajax {

	/**
	 * Registers all admin-only wp_ajax_ hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		$actions = array(
			'list_dir',
			'folder_size',
			'create_folder',
			'create_file',
			'delete',
			'rename',
			'move',
			'copy',
			'read_file',
			'write_file',
			'upload',
			'download',
			'download_temp',
			'stream_file',
			'zip',
			'unzip',
			'duplicate',
			'save_settings',
			'save_code_editor_settings',
			'get_logs',
			'search',
			'get_job_status',
			'get_active_jobs',
			'get_all_images_in_folder',
			'get_file_hash',
			'get_thumbnails_batch',
			'trash',
			'restore',
			'list_trash',
			'restore_trash',
			'delete_trash_permanent',
			'empty_trash',
			'clear_thumb_cache',
			'resize_rotate',
			'acl_get_rules',
			'acl_save_rule',
			'acl_delete_rule',
			'restrictions_get_rules',
			'restrictions_save_rule',
			'restrictions_delete_rule',
			'get_my_permission',
			'get_my_restrictions',
			'get_roles',
			'get_users',
		);

		foreach ( $actions as $action ) {
			// Priority 1: stop every File Manager request before anything else runs when the File Manager is off.
			add_action( 'wp_ajax_pixgoo_fm_' . $action, array( __CLASS__, 'gate_file_manager_enabled' ), 1 );
			add_action( 'wp_ajax_pixgoo_fm_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}

		add_action( 'pixgoo_fm_delete_temp_file', array( __CLASS__, 'cleanup_temp_zip' ), 10, 1 );

		// Grouped email notifications for uploads, downloads and edits.
		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			add_action( PixGoo_FM_Logger::NOTIFY_HOOK, array( 'PixGoo_FM_Logger', 'send_activity_digest' ) );
		}
	}

	/**
	 * Block File Manager AJAX requests while the File Manager is not active (Professional plan + switched ON).
	 *
	 * @return void
	 */
	public static function gate_file_manager_enabled(): void {
		if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::file_manager_active__premium_only() ) {
			self::send_json_error(
				array(
					'message' => __( 'The File Manager is turned off. An Administrator can turn it on in Settings > General (Professional plan).', 'wpcodely-image-optimizer' ),
					'code'    => 'file_manager_disabled',
				),
				403
			);
		}
	}

	/**
	 * Callback for scheduled cron event to delete temporary zip files.
	 *
	 * @param string $file_path Absolute path to temp zip file.
	 * @return void
	 */
	public static function cleanup_temp_zip( string $file_path = '' ): void {
		if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
			$upload_dir = wp_upload_dir();
			$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
				? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
				: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';
			$real_file  = realpath( $file_path ) ?: $file_path;
			$real_temp  = realpath( $temp_dir ) ?: $temp_dir;
			if ( 0 === strpos( str_replace( '\\', '/', $real_file ), str_replace( '\\', '/', $real_temp ) ) ) {
				wp_delete_file( $file_path );
			}
		}
	}

	/**
	 * Safely logs an audit entry if PixGoo_FM_Logger class is available.
	 *
	 * @param string $action Action name executed.
	 * @param string $path   Relative or absolute path target.
	 * @param array  $extra  Optional extra context stored with the log entry (for example item_count).
	 * @return void
	 */
	protected static function log( string $action, string $path, array $extra = array() ): void {
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 1;
		if ( class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'log' ) ) {
			PixGoo_FM_Logger::log( $action, $path, $user_id, $extra );
		}
	}

	/**
	 * Centralized audit logger for denied File Manager ACL attempts.
	 *
	 * @param string $action Attempted action (e.g. 'delete', 'upload', 'read_file').
	 * @param string $path   Attempted path.
	 * @param string $reason Denial reason ('cloaked', 'insufficient_permission', 'extension_locked').
	 * @return void
	 */
	protected static function log_denied( string $action, string $path, string $reason ): void {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'log' ) ) {
			PixGoo_FM_Logger::log(
				$action . '_denied',
				$path,
				$user_id,
				array(
					'check_failed' => $reason,
					'status'       => 'denied',
				)
			);
		}
	}

	/**
	 * Enforce operation restriction checks.
	 *
	 * Admins bypass operation restriction checks.
	 * If the operation is forbidden, logs denial and halts execution with a generic 404 response.
	 *
	 * @param string $operation_key Operation key (e.g. 'mkdir', 'mkfile', 'rename', 'duplicate').
	 * @param string $log_action    Action name used for audit logging.
	 * @param string $log_path      Path associated with the attempt.
	 * @param string $deny_message  Translated denial error message to output.
	 * @return void
	 */
	protected static function enforce_operation_allowed( string $operation_key, string $log_action, string $log_path, string $deny_message ): void {
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( class_exists( 'PixGoo_FM_Security' ) && method_exists( 'PixGoo_FM_Security', 'is_operation_forbidden' ) ) {
			if ( PixGoo_FM_Security::is_operation_forbidden( $operation_key ) ) {
				self::log_denied( $log_action, $log_path, 'operation_forbidden:' . $operation_key );
				self::send_json_error( array( 'message' => $deny_message ), 404 );
			}
		}
	}

	/**
	 * Helper method to perform standard security check (nonce + capability) and transient rate limiting for write operations.
	 *
	 * @param bool     $is_write    Whether the current request is a file modification/write operation.
	 * @param int|null $chunk_index If provided for upload operations, intermediate chunk index (chunk > 0 exempt).
	 * @param bool     $is_upload   Whether the action is specifically a file upload.
	 * @return void
	 */
	protected static function verify_security( bool $is_write = false, ?int $chunk_index = null, bool $is_upload = false ): void {
		PixGoo_FM_Security::verify_request( PixGoo_FM_Security::NONCE_ACTION );

		if ( $is_write ) {
			if ( $is_upload ) {
				$c_idx = ( null !== $chunk_index ) ? $chunk_index : 0;
				if ( ! PixGoo_FM_Security::check_upload_rate_limit( null, $c_idx ) ) {
					self::send_json_error(
						array(
							'message' => __( 'Upload rate limit exceeded: Maximum 300 file uploads per minute allowed per user.', 'wpcodely-image-optimizer' ),
							'code'    => 'rate_limit_exceeded',
						),
						429
					);
				}
			} else {
				if ( ! PixGoo_FM_Security::check_rate_limit() ) {
					self::send_json_error(
						array(
							'message' => __( 'Rate limit exceeded: Maximum 60 file modifications per minute allowed per user.', 'wpcodely-image-optimizer' ),
							'code'    => 'rate_limit_exceeded',
						),
						429
					);
				}
			}
		}
	}

	/**
	 * Clean all active output buffers and send JSON success response.
	 *
	 * @param mixed    $data        Data to encode.
	 * @param int|null $status_code HTTP status code.
	 * @return void
	 */
	public static function send_json_success( $data = null, ?int $status_code = null ): void {
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		wp_send_json_success( $data, $status_code );
	}

	/**
	 * Clean all active output buffers and send JSON error response.
	 *
	 * @param mixed    $data        Error data to encode.
	 * @param int|null $status_code HTTP status code.
	 * @return void
	 */
	public static function send_json_error( $data = null, ?int $status_code = null ): void {
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		wp_send_json_error( $data, $status_code );
	}

	/**
	 * Clean a file or folder path received from the browser WITHOUT changing the real name.
	 *
	 * sanitize_text_field() is not safe for file names: it removes "%20"-style groups, cuts out text between
	 * "<" and ">", and turns two spaces into one, so the request could point at a DIFFERENT file than the one the
	 * person picked. Here only NUL and other control characters are removed (they can hide a different name) and
	 * the ends are trimmed. Everything else is checked later by the path resolver (realpath inside the root),
	 * the cloaking rules and the permission checks.
	 *
	 * @param mixed $value Raw value from the request (still slashed).
	 * @return string
	 */
	protected static function clean_path_input( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_unslash( (string) $value );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		return trim( $value );
	}

	/**
	 * Helper method to extract array of paths from $_POST input.
	 *
	 * A JSON array or a normal array is read as a list. Any other text is ONE path: it is never cut at commas,
	 * because a file name may contain commas and the pieces could be other files.
	 *
	 * @param string $key Request array or string parameter key.
	 * @return string[] Array of cleaned path strings.
	 */
	protected static function get_request_paths( string $key = 'paths' ): array {
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return array();
		}

		$raw = $_REQUEST[ $key ];
		if ( is_string( $raw ) ) {
			$decoded = json_decode( wp_unslash( $raw ), true );
			$raw     = is_array( $decoded ) ? $decoded : array( $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( array( __CLASS__, 'clean_path_input' ), $raw ),
				'strlen'
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_list_dir
	 */
	public static function handle_list_dir(): void {
		self::verify_security();

		$path     = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';
		$page     = isset( $_REQUEST['page'] ) ? max( 1, (int) $_REQUEST['page'] ) : 1;
		$per_page = isset( $_REQUEST['per_page'] ) ? max( 1, min( 1000, (int) $_REQUEST['per_page'] ) ) : 200;

		$norm_path  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_path = trim( $norm_path, '/' );

		// ACL enforcement for non-admin users
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			if ( '' !== $clean_path && PixGoo_FM_Security::is_path_cloaked( $clean_path ) ) {
				self::log_denied( 'list_dir', $clean_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			$has_view = PixGoo_FM_Security::check_folder_permission( $clean_path, 'view' );

			if ( ! $has_view ) {
				// Flattened virtual root tree (Option B):
				// If listing root or an ancestor of allowed folders, synthesize virtual listing of top-level allowed folders
				$allowed_roots = PixGoo_FM_Security::get_user_allowed_folders();
				$is_ancestor   = false;

				if ( '' === $clean_path ) {
					$is_ancestor = ! empty( $allowed_roots );
				} else {
					foreach ( $allowed_roots as $allowed_root ) {
						if ( '' !== $allowed_root && 0 === strpos( $allowed_root, $clean_path . '/' ) ) {
							$is_ancestor = true;
							break;
						}
					}
				}

				if ( $is_ancestor ) {
					$virtual_items = array();

					foreach ( $allowed_roots as $allowed_folder ) {
						if ( '' === $allowed_folder ) {
							continue;
						}
						// If listing a specific ancestor, only show immediate or descendant allowed folders
						if ( '' !== $clean_path && 0 !== strpos( $allowed_folder, $clean_path . '/' ) ) {
							continue;
						}

						$resolved = PixGoo_FM_Security::resolve_path( $allowed_folder );
						if ( false === $resolved || ! is_dir( $resolved ) ) {
							continue; // Silently skip folders that no longer physically exist on disk
						}
						$mtime = @filemtime( $resolved ) ?: time();
						$perms = substr( sprintf( '%o', @fileperms( $resolved ) ), -4 ) ?: '0755';

						$virtual_items[] = array(
							'name'           => basename( $allowed_folder ),
							'path'           => $allowed_folder,
							'type'           => 'folder',
							'size'           => 0,
							'size_formatted' => '-',
							'modified'       => $mtime,
							'permissions'    => $perms,
							'extension'      => '',
							'is_protected'   => false,
							'is_editable'    => false,
						);
					}

					self::send_json_success( array(
						'items'       => $virtual_items,
						'total'       => count( $virtual_items ),
						'page'        => 1,
						'per_page'    => $per_page,
						'total_pages' => 1,
						'path'        => $path,
						'mtime'       => time(),
						'permissions' => '0755',
					) );
					return;
				}

				// If not allowed and not an ancestor, return same not-found error to avoid confirming hidden folder existence
				self::log_denied( 'list_dir', $clean_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$result = PixGoo_FM_Core::list_directory( $path, $page, $per_page );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		// ACL enforcement: Filter list_dir RESULTS so any cloaked items are removed for non-admins
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) && is_array( $result ) && ! empty( $result['items'] ) ) {
			$before_count   = count( $result['items'] );
			$filtered_items = array();
			foreach ( $result['items'] as $item ) {
				$item_path  = $item['path'] ?? '';
				$norm_item  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $item_path ) : str_replace( '\\', '/', $item_path );
				$clean_item = trim( $norm_item, '/' );

				if ( PixGoo_FM_Security::is_path_cloaked( $clean_item ) ) {
					continue;
				}
				$filtered_items[] = $item;
			}
			$result['items'] = array_values( $filtered_items );
			$after_count     = count( $result['items'] );
			$removed         = $before_count - $after_count;
			$result['total'] = max( 0, (int) ( $result['total'] ?? $before_count ) - $removed );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_get_all_images_in_folder
	 *
	 * Fast, lightweight endpoint returning minimal image file list for lightbox navigation in large folders.
	 */
	public static function handle_get_all_images_in_folder(): void {
		self::verify_security();

		$path      = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';
		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( $norm_path, '/' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'get_all_images_in_folder', $clean_dir, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'get_all_images_in_folder', $clean_dir, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$result = PixGoo_FM_Core::get_all_images_in_folder( $path );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_folder_size
	 */
	public static function handle_folder_size(): void {
		self::verify_security();

		$path = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';

		self::enforce_operation_allowed( 'info', 'folder_size', $path, __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) );

		if ( empty( $path ) ) {
			self::send_json_error( array( 'message' => __( 'Folder path is required.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( $norm_path, '/' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'folder_size', $clean_dir, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'folder_size', $clean_dir, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$result = PixGoo_FM_Core::get_folder_size( $path );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_create_folder
	 */
	public static function handle_create_folder(): void {
		self::verify_security( true );

		$path = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';

		self::enforce_operation_allowed( 'mkdir', 'create_folder', $path, __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $name ) ) {
			self::send_json_error( array( 'message' => __( 'Folder name cannot be empty.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path    = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_parent = trim( $norm_path, '/' );
		$target_path  = trim( $clean_parent . '/' . $name, '/' );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_parent ) || PixGoo_FM_Security::is_path_cloaked( $target_path ) ) {
				self::log_denied( 'create_folder', $target_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level for parent folder where new folder will be created
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_parent, 'edit' ) ) {
				self::log_denied( 'create_folder', $target_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			if ( PixGoo_FM_Security::is_extension_locked( $name ) ) {
				self::log_denied( 'create_folder', $name, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Folder name matches a locked extension.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		$result = PixGoo_FM_Core::create_folder( $path, $name );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'create_folder', trim( $path, '/' ) . '/' . $name );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_create_file
	 */
	public static function handle_create_file(): void {
		self::verify_security( true );

		$path    = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$content = isset( $_POST['content'] ) ? wp_unslash( (string) $_POST['content'] ) : '';

		self::enforce_operation_allowed( 'mkfile', 'create_file', $path, __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $name ) ) {
			self::send_json_error( array( 'message' => __( 'File name cannot be empty.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path    = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_parent = trim( $norm_path, '/' );
		$target_path  = trim( $clean_parent . '/' . $name, '/' );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_parent ) || PixGoo_FM_Security::is_path_cloaked( $target_path ) ) {
				self::log_denied( 'create_file', $target_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level for parent folder where new file will be created
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_parent, 'edit' ) ) {
				self::log_denied( 'create_file', $target_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Parent directory does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			if ( PixGoo_FM_Security::is_extension_locked( $name ) ) {
				self::log_denied( 'create_file', $name, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		$result = PixGoo_FM_Core::create_file( $path, $name, $content );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ), 400 );
		}

		self::log( 'create_file', trim( $path, '/' ) . '/' . $name );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_delete
	 */
	public static function handle_delete(): void {
		self::verify_security( true );

		$paths = self::get_request_paths( 'paths' );
		if ( empty( $paths ) && isset( $_POST['path'] ) ) {
			$paths = array( self::clean_path_input( $_POST['path'] ) );
		}

		self::enforce_operation_allowed( 'delete', 'delete', '', __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $paths ) ) {
			self::send_json_error( array( 'message' => __( 'No items selected for deletion.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		// Non-admin security enforcement: Cloaked pathways and folder permission ('full' level on containing folder)
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			foreach ( $paths as $del_path ) {
				$norm_del = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $del_path ) : str_replace( '\\', '/', $del_path );
				$del_dir  = trim( dirname( $norm_del ), '/.' );

				// 1. Cloaking check on item and containing folder
				if ( PixGoo_FM_Security::is_path_cloaked( $del_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_del ) ) {
					self::log_denied( 'delete', $del_path, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				// 2. Folder Permission check: require 'full' (Full Control) level on containing folder
				if ( ! PixGoo_FM_Security::check_folder_permission( $del_dir, 'full' ) ) {
					self::log_denied( 'delete', $del_path, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
			}
		}

		// Exclusion & Protection Guardrail Check
		if ( class_exists( 'PixGoo_Usage_Indexer' ) && class_exists( 'PixGoo_FM_Security' ) ) {
			foreach ( $paths as $path ) {
				$resolved = PixGoo_FM_Security::resolve_path( $path );
				if ( $resolved && PixGoo_Usage_Indexer::is_path_excluded_by_pattern( $resolved ) ) {
					self::send_json_error( array( 'message' => __( 'This file/folder is in your Exclusions list and is protected from modification. Remove it from Exclusions in Settings first if you want to manage it here.', 'wpcodely-image-optimizer' ) ), 403 );
					return;
				}
			}
		}

		$skip_used     = ! empty( $_POST['skip_used'] ) && ( 'true' === $_POST['skip_used'] || '1' === $_POST['skip_used'] || true === $_POST['skip_used'] );
		$override_used = ! empty( $_POST['override_used'] ) && ( 'true' === $_POST['override_used'] || '1' === $_POST['override_used'] || true === $_POST['override_used'] );

		// 1. Database Usage Pre-Check (unless admin explicitly selected skip_used or override_used)
		if ( ! $skip_used && ! $override_used ) {
			$scan_res        = PixGoo_FM_Core::check_used_files_in_paths( $paths );
			$used_files      = ! empty( $scan_res['used_files'] ) ? $scan_res['used_files'] : ( ( is_array( $scan_res ) && isset( $scan_res[0] ) ) ? $scan_res : array() );
			$scan_incomplete = ! empty( $scan_res['scan_incomplete'] );

			if ( ! empty( $used_files ) || $scan_incomplete ) {
				self::send_json_success(
					array(
						'has_used_files'  => ! empty( $used_files ),
						'used_count'      => count( $used_files ),
						'used_files'      => $used_files,
						'scan_incomplete' => $scan_incomplete,
						'message'         => $scan_incomplete
							? sprintf( __( 'Scan reached time limit — %d used file(s) identified so far, but not all nested files could be checked.', 'wpcodely-image-optimizer' ), count( $used_files ) )
							: sprintf( __( '%d of these files are currently used on your live site. Emptying anyway may cause broken images.', 'wpcodely-image-optimizer' ), count( $used_files ) ),
					)
				);
				return;
			}
		}

		if ( class_exists( 'PixGoo_FM_Background_Jobs' ) && PixGoo_FM_Background_Jobs::should_background( 'delete', $paths ) ) {
			$job_id = PixGoo_FM_Background_Jobs::create_job( 'delete', $paths );
			if ( $job_id <= 0 ) {
				self::send_json_error( array( 'message' => __( 'Failed to queue background deletion job. Please try again.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			self::log( 'delete_bg_queued', implode( ', ', $paths ) . " (Job #{$job_id})" );
			self::send_json_success(
				array(
					'background'  => true,
					'job_id'      => $job_id,
					'status'      => 'queued',
					'total_items' => count( $paths ),
					'message'     => __( 'Bulk deletion queued in background.', 'wpcodely-image-optimizer' ),
				)
			);
			return;
		}

		$options = array(
			'skip_used'     => $skip_used,
			'override_used' => $override_used,
		);

		$result = PixGoo_FM_Core::delete( $paths, $options );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'delete', implode( ', ', $paths ), array( 'item_count' => count( $paths ) ) );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_rename
	 */
	public static function handle_rename(): void {
		self::verify_security( true );

		$path     = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$new_name = isset( $_POST['new_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_name'] ) ) : '';

		self::enforce_operation_allowed( 'rename', 'rename', $path, __( 'Requested item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $path ) || empty( $new_name ) ) {
			self::send_json_error( array( 'message' => __( 'Original path and new name are required.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path   = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir   = trim( dirname( $norm_path ), '/.' );
		$target_path = trim( ( '' !== $clean_dir ? $clean_dir . '/' : '' ) . $new_name, '/' );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check on containing folder and the new target path
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $target_path ) ) {
				self::log_denied( 'rename', $target_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Requested item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level on containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'edit' ) ) {
				self::log_denied( 'rename', $target_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Requested item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check on the NEW filename only
			if ( PixGoo_FM_Security::is_extension_locked( $new_name ) ) {
				self::log_denied( 'rename', $new_name, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		// Exclusion & Protection Guardrail Check
		if ( class_exists( 'PixGoo_Usage_Indexer' ) && class_exists( 'PixGoo_FM_Security' ) ) {
			$resolved = PixGoo_FM_Security::resolve_path( $path );
			if ( $resolved && PixGoo_Usage_Indexer::is_path_excluded_by_pattern( $resolved ) ) {
				self::send_json_error( array( 'message' => __( 'This file/folder is in your Exclusions list and is protected from modification. Remove it from Exclusions in Settings first if you want to manage it here.', 'wpcodely-image-optimizer' ) ), 403 );
				return;
			}
		}

		$result = PixGoo_FM_Core::rename( $path, $new_name );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'rename', $path . ' -> ' . $new_name );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_move
	 */
	public static function handle_move(): void {
		self::verify_security( true );

		$paths       = self::get_request_paths( 'paths' );
		$destination = isset( $_POST['destination'] ) ? self::clean_path_input( $_POST['destination'] ) : '';
		$resolutions = array();
		if ( isset( $_POST['resolutions'] ) ) {
			$raw_resolutions = json_decode( wp_unslash( (string) $_POST['resolutions'] ), true );
			if ( is_array( $raw_resolutions ) ) {
				$resolutions = $raw_resolutions;
			}
		}

		self::enforce_operation_allowed( 'cut', 'move', '', __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		if ( empty( $paths ) ) {
			self::send_json_error( array( 'message' => __( 'No items selected to move.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$clean_dest = trim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $destination ) : str_replace( '\\', '/', $destination ), '/' );

		// Non-admin security enforcement: Cloaked pathways, folder permissions ('edit' on source and destination), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Destination cloaking check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dest ) ) {
				self::log_denied( 'move', $clean_dest, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Destination folder requires 'edit' level
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dest, 'edit' ) ) {
				self::log_denied( 'move', $clean_dest, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Check each source item: source folder 'edit' level, cloaking, and destination extension lock
			foreach ( $paths as $src_path ) {
				$norm_src  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $src_path ) : str_replace( '\\', '/', $src_path );
				$src_dir   = trim( dirname( $norm_src ), '/.' );
				$item_name = basename( $norm_src );
				$dest_item = trim( ( '' !== $clean_dest ? $clean_dest . '/' : '' ) . $item_name, '/' );

				if ( PixGoo_FM_Security::is_path_cloaked( $src_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_src ) || PixGoo_FM_Security::is_path_cloaked( $dest_item ) ) {
					self::log_denied( 'move', $src_path, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				if ( ! PixGoo_FM_Security::check_folder_permission( $src_dir, 'edit' ) ) {
					self::log_denied( 'move', $src_path, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				if ( PixGoo_FM_Security::is_extension_locked( $item_name ) ) {
					self::log_denied( 'move', $item_name, 'extension_locked' );
					self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
					return;
				}
			}
		}

		// Exclusion & Protection Guardrail Check
		if ( class_exists( 'PixGoo_Usage_Indexer' ) && class_exists( 'PixGoo_FM_Security' ) ) {
			foreach ( $paths as $path ) {
				$resolved = PixGoo_FM_Security::resolve_path( $path );
				if ( $resolved && PixGoo_Usage_Indexer::is_path_excluded_by_pattern( $resolved ) ) {
					self::send_json_error( array( 'message' => __( 'This file/folder is in your Exclusions list and is protected from modification. Remove it from Exclusions in Settings first if you want to manage it here.', 'wpcodely-image-optimizer' ) ), 403 );
					return;
				}
			}
		}

		if ( class_exists( 'PixGoo_FM_Background_Jobs' ) && PixGoo_FM_Background_Jobs::should_background( 'move', $paths ) ) {
			$job_id = PixGoo_FM_Background_Jobs::create_job( 'move', $paths, array( 'destination' => $destination, 'resolutions' => $resolutions ) );
			if ( $job_id <= 0 ) {
				self::send_json_error( array( 'message' => __( 'Failed to queue background move job. Please try again.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			self::log( 'move_bg_queued', implode( ', ', $paths ) . " -> {$destination} (Job #{$job_id})" );
			self::send_json_success(
				array(
					'background'  => true,
					'job_id'      => $job_id,
					'status'      => 'queued',
					'total_items' => count( $paths ),
					'message'     => __( 'Bulk move queued in background.', 'wpcodely-image-optimizer' ),
				)
			);
		}

		$result = PixGoo_FM_Core::move( $paths, $destination, $resolutions );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'move', implode( ', ', $paths ) . ' -> ' . $destination );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_copy
	 */
	public static function handle_copy(): void {
		self::verify_security( true );

		$paths       = self::get_request_paths( 'paths' );
		$destination = isset( $_POST['destination'] ) ? self::clean_path_input( $_POST['destination'] ) : '';
		$resolutions = array();
		if ( isset( $_POST['resolutions'] ) ) {
			$raw_resolutions = json_decode( wp_unslash( (string) $_POST['resolutions'] ), true );
			if ( is_array( $raw_resolutions ) ) {
				$resolutions = $raw_resolutions;
			}
		}

		self::enforce_operation_allowed( 'copy', 'copy', '', __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		if ( empty( $paths ) ) {
			self::send_json_error( array( 'message' => __( 'No items selected to copy.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$clean_dest = trim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $destination ) : str_replace( '\\', '/', $destination ), '/' );

		// Non-admin security enforcement: Cloaked pathways, folder permissions ('view' on source, 'edit' on destination), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Destination cloaking check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dest ) ) {
				self::log_denied( 'copy', $clean_dest, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Destination folder requires 'edit' level
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dest, 'edit' ) ) {
				self::log_denied( 'copy', $clean_dest, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Check each source item: source folder 'view' level, cloaking, and destination extension lock
			foreach ( $paths as $src_path ) {
				$norm_src  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $src_path ) : str_replace( '\\', '/', $src_path );
				$src_dir   = trim( dirname( $norm_src ), '/.' );
				$item_name = basename( $norm_src );
				$dest_item = trim( ( '' !== $clean_dest ? $clean_dest . '/' : '' ) . $item_name, '/' );

				if ( PixGoo_FM_Security::is_path_cloaked( $src_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_src ) || PixGoo_FM_Security::is_path_cloaked( $dest_item ) ) {
					self::log_denied( 'copy', $src_path, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				if ( ! PixGoo_FM_Security::check_folder_permission( $src_dir, 'view' ) ) {
					self::log_denied( 'copy', $src_path, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Source item or destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				if ( PixGoo_FM_Security::is_extension_locked( $item_name ) ) {
					self::log_denied( 'copy', $item_name, 'extension_locked' );
					self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
					return;
				}
			}
		}

		if ( class_exists( 'PixGoo_FM_Background_Jobs' ) && PixGoo_FM_Background_Jobs::should_background( 'copy', $paths ) ) {
			$job_id = PixGoo_FM_Background_Jobs::create_job( 'copy', $paths, array( 'destination' => $destination, 'resolutions' => $resolutions ) );
			if ( $job_id <= 0 ) {
				self::send_json_error( array( 'message' => __( 'Failed to queue background copy job. Please try again.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			self::log( 'copy_bg_queued', implode( ', ', $paths ) . " -> {$destination} (Job #{$job_id})" );
			self::send_json_success(
				array(
					'background'  => true,
					'job_id'      => $job_id,
					'status'      => 'queued',
					'total_items' => count( $paths ),
					'message'     => __( 'Bulk copy queued in background.', 'wpcodely-image-optimizer' ),
				)
			);
		}

		$result = PixGoo_FM_Core::copy( $paths, $destination, $resolutions );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'copy', implode( ', ', $paths ) . ' -> ' . $destination );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_read_file
	 */
	public static function handle_read_file(): void {
		self::verify_security();

		$path = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';
		if ( empty( $path ) ) {
			self::send_json_error( array( 'message' => __( 'File path parameter is missing.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'read_file', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for file's containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'read_file', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$result = PixGoo_FM_Core::read_file_contents( $path );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_write_file
	 */
	public static function handle_write_file(): void {
		self::verify_security( true );

		$path    = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$content = isset( $_POST['content'] ) ? wp_unslash( (string) $_POST['content'] ) : '';

		self::enforce_operation_allowed( 'edit', 'write_file', $path, __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $path ) ) {
			self::send_json_error( array( 'message' => __( 'File path parameter is missing.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'write_file', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level for folder containing the file being written to
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'edit' ) ) {
				self::log_denied( 'write_file', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			if ( PixGoo_FM_Security::is_extension_locked( $path ) ) {
				self::log_denied( 'write_file', $path, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		// Exclusion & Protection Guardrail Check
		if ( class_exists( 'PixGoo_Usage_Indexer' ) && class_exists( 'PixGoo_FM_Security' ) ) {
			$resolved = PixGoo_FM_Security::resolve_path( $path );
			if ( $resolved && PixGoo_Usage_Indexer::is_path_excluded_by_pattern( $resolved ) ) {
				self::send_json_error( array( 'message' => __( 'This file/folder is in your Exclusions list and is protected from modification. Remove it from Exclusions in Settings first if you want to manage it here.', 'wpcodely-image-optimizer' ) ), 403 );
				return;
			}
		}

		$expected_modified = isset( $_POST['expected_modified'] ) ? (int) $_POST['expected_modified'] : 0;
		$force_overwrite   = isset( $_POST['force'] ) && filter_var( wp_unslash( $_POST['force'] ), FILTER_VALIDATE_BOOLEAN );

		$result = PixGoo_FM_Core::write_file_contents( $path, $content, $expected_modified, $force_overwrite );

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			$error_data = is_array( $error_data ) ? $error_data : array();
			self::send_json_error(
				array(
					'message'          => $result->get_error_message(),
					'code'             => $result->get_error_code(),
					'is_protected'     => $error_data['is_protected'] ?? false,
					'current_modified' => $error_data['current_modified'] ?? 0,
				),
				( isset( $error_data['status'] ) && 409 === (int) $error_data['status'] ) ? 409 : 400
			);
		}

		self::log( 'write_file', $path );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_upload (Support for single and chunked resumable.js style uploads)
	 */
	public static function handle_upload(): void {
		// Detect Chunked Upload parameters (resumable.js style or chunk_index/total_chunks/upload_id style)
		$chunk_index   = isset( $_POST['chunk_index'] ) ? (int) $_POST['chunk_index'] : ( isset( $_POST['resumableChunkNumber'] ) ? max( 0, (int) $_POST['resumableChunkNumber'] - 1 ) : 0 );
		$total_chunks  = isset( $_POST['total_chunks'] ) ? (int) $_POST['total_chunks'] : ( isset( $_POST['resumableTotalChunks'] ) ? (int) $_POST['resumableTotalChunks'] : 0 );
		$chunk_size    = isset( $_POST['chunk_size'] ) ? (int) $_POST['chunk_size'] : ( isset( $_POST['resumableChunkSize'] ) ? (int) $_POST['resumableChunkSize'] : 2097152 );
		$identifier    = isset( $_POST['upload_id'] ) ? sanitize_file_name( wp_unslash( (string) $_POST['upload_id'] ) ) : ( isset( $_POST['resumableIdentifier'] ) ? sanitize_file_name( wp_unslash( (string) $_POST['resumableIdentifier'] ) ) : '' );
		$orig_filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( (string) $_POST['filename'] ) ) : ( isset( $_POST['resumableFilename'] ) ? sanitize_file_name( wp_unslash( (string) $_POST['resumableFilename'] ) ) : '' );

		self::verify_security( true, $chunk_index, true );

		$destination_dir = isset( $_POST['destination'] ) ? self::clean_path_input( $_POST['destination'] ) : ( isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '' );
		$clean_dest      = trim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $destination_dir ) : str_replace( '\\', '/', $destination_dir ), '/' );

		self::enforce_operation_allowed( 'upload', 'upload', $destination_dir, __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dest ) ) {
				self::log_denied( 'upload', $clean_dest, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level for destination folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dest, 'edit' ) ) {
				self::log_denied( 'upload', $clean_dest, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			$upload_name = ! empty( $orig_filename ) ? $orig_filename : ( ! empty( $_FILES['file']['name'] ) ? sanitize_file_name( $_FILES['file']['name'] ) : ( ! empty( $_FILES['file_chunk']['name'] ) ? sanitize_file_name( $_FILES['file_chunk']['name'] ) : '' ) );
			if ( '' !== $upload_name && PixGoo_FM_Security::is_extension_locked( $upload_name ) ) {
				self::log_denied( 'upload', $upload_name, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		$dest_resolved = PixGoo_FM_Security::resolve_path( $destination_dir );

		if ( false === $dest_resolved || ! is_dir( $dest_resolved ) ) {
			self::send_json_error( array( 'message' => __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		if ( $chunk_size <= 0 ) {
			$chunk_size = 2097152;
		}

		$file_input = $_FILES['file'] ?? $_FILES['file_chunk'] ?? null;
		if ( empty( $file_input ) || empty( $file_input['tmp_name'] ) ) {
			self::send_json_error( array( 'message' => __( 'No uploaded file payload received.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$filename = ! empty( $orig_filename ) ? $orig_filename : sanitize_file_name( $file_input['name'] );

		// Security Check 1: Enforce the maximum upload size from Settings > File Manager (default 50 MB).
		$max_upload_bytes = PixGoo_FM_Security::get_max_upload_bytes();
		$uploaded_size    = (int) ( $file_input['size'] ?? ( $_POST['file_size'] ?? ( $_POST['resumableTotalSize'] ?? 0 ) ) );
		if ( $uploaded_size > $max_upload_bytes ) {
			self::send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: maximum upload size limit */
						__( 'File size exceeds maximum allowed upload limit of %s.', 'wpcodely-image-optimizer' ),
						size_format( $max_upload_bytes )
					),
				),
				400
			);
		}

		// Security Check 2: Filename gatekeeper validation (whitelist, double-extension, protected files)
		$pre_sec_check = PixGoo_FM_Security::validate_file_upload_security( $filename );
		if ( is_wp_error( $pre_sec_check ) ) {
			self::send_json_error( array( 'message' => $pre_sec_check->get_error_message() ), 403 );
		}

		// Process subfolder relative_path for folder upload preservation
		if ( ! empty( $_POST['relative_path'] ) ) {
			$raw_rel_path = sanitize_text_field( wp_unslash( (string) $_POST['relative_path'] ) );
			$raw_rel_path = str_replace( '\\', '/', $raw_rel_path );
			$path_parts   = explode( '/', $raw_rel_path );

			// Strip filename if included at the end of relative_path
			$last_part = end( $path_parts );
			if ( $last_part === $filename || ( ! empty( $orig_filename ) && $last_part === $orig_filename ) ) {
				array_pop( $path_parts );
			}

			$clean_parts = array();
			foreach ( $path_parts as $part ) {
				$part = trim( $part );
				if ( '' === $part || '.' === $part || '..' === $part ) {
					continue;
				}
				$clean_part = PixGoo_FM_Security::sanitize_item_name( $part );
				if ( '' !== $clean_part && '.' !== $clean_part && '..' !== $clean_part ) {
					$clean_parts[] = $clean_part;
				}
			}

			if ( ! empty( $clean_parts ) ) {
				$sub_dir_path  = implode( DIRECTORY_SEPARATOR, $clean_parts );
				$final_rel_sub = trim( ( '' !== $clean_dest ? $clean_dest . '/' : '' ) . implode( '/', $clean_parts ), '/' );

				// Non-admin security enforcement on relative_path sub-directory
				if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
					if ( PixGoo_FM_Security::is_path_cloaked( $final_rel_sub ) ) {
						self::log_denied( 'upload', $final_rel_sub, 'cloaked' );
						self::send_json_error( array( 'message' => __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
						return;
					}

					if ( ! PixGoo_FM_Security::check_folder_permission( $final_rel_sub, 'edit' ) ) {
						self::log_denied( 'upload', $final_rel_sub, 'insufficient_permission' );
						self::send_json_error( array( 'message' => __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
						return;
					}
				}

				$dest_resolved = $dest_resolved . DIRECTORY_SEPARATOR . $sub_dir_path;
				if ( ! PixGoo_FM_Security::is_within_root( $dest_resolved ) ) {
					self::send_json_error( array( 'message' => __( 'Subdirectory destination is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
				}
				if ( ! is_dir( $dest_resolved ) ) {
					self::enforce_operation_allowed( 'mkdir', 'upload_mkdir', $final_rel_sub, __( 'Upload destination directory does not exist or is invalid.', 'wpcodely-image-optimizer' ) );
					wp_mkdir_p( $dest_resolved );
				}
				if ( ! PixGoo_FM_Security::is_within_root( $dest_resolved ) ) {
					self::send_json_error( array( 'message' => __( 'Subdirectory destination is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
				}
			}
		}

		// Security Check 3: Harden target directory against script execution (.htaccess / index.html)
		PixGoo_FM_Security::harden_upload_directory( $dest_resolved );

		$target_file_path = $dest_resolved . DIRECTORY_SEPARATOR . $filename;

		// Security Check 4: Verify target path stays strictly inside root
		if ( ! PixGoo_FM_Security::is_within_root( $target_file_path ) ) {
			self::send_json_error( array( 'message' => __( 'Upload target path is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		// Single non-chunked file upload
		if ( $total_chunks <= 1 ) {
			if ( empty( $file_input['tmp_name'] ) || ! is_uploaded_file( $file_input['tmp_name'] ) ) {
				self::log_denied( 'upload', ! empty( $final_rel_sub ) ? $final_rel_sub : $clean_dest, 'not_uploaded_file' );
				self::send_json_error( array( 'message' => __( 'Invalid upload.', 'wpcodely-image-optimizer' ) ), 400 );
				return;
			}
			$moved = move_uploaded_file( $file_input['tmp_name'], $target_file_path );
			if ( ! $moved ) {
				self::send_json_error( array( 'message' => __( 'Failed to save uploaded file to destination.', 'wpcodely-image-optimizer' ) ), 500 );
			}

			// Content & MIME validation on disk
			$content_check = PixGoo_FM_Security::validate_file_upload_security( $filename, $target_file_path );
			if ( is_wp_error( $content_check ) ) {
				wp_delete_file( $target_file_path );
				self::send_json_error( array( 'message' => $content_check->get_error_message() ), 403 );
			}

			self::log( 'upload', trim( $destination_dir, '/' ) . '/' . $filename );
			self::send_json_success( self::get_upload_file_meta( $target_file_path, $filename ) );
		}

		// Chunked upload handling (random-access chunk streaming with flock and byte offsets)
		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'chunks' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/chunks';
		if ( ! is_dir( $temp_dir ) ) {
			wp_mkdir_p( $temp_dir );
		}

		// The user id is part of the temp file name, so one user can never append to another user's unfinished upload.
		$safe_upload_id = sanitize_file_name( get_current_user_id() . '-' . ( $identifier ?: md5( $filename ) ) );
		$temp_part_file = trailingslashit( $temp_dir ) . $safe_upload_id . '.part';
		$temp_meta_file = trailingslashit( $temp_dir ) . $safe_upload_id . '.meta.json';

		// Open part file: 'c+b' (create if missing, read/write, no truncate)
		$out_handle = @fopen( $temp_part_file, 'c+b' );
		if ( false === $out_handle ) {
			self::send_json_error( array( 'message' => __( 'Could not open temporary file for chunk streaming.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		if ( ! flock( $out_handle, LOCK_EX ) ) {
			fclose( $out_handle );
			self::send_json_error( array( 'message' => __( 'Could not acquire lock on temporary upload file.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		// Calculate exact byte offset and seek before writing chunk
		$offset = (int) ( $chunk_index * $chunk_size );
		fseek( $out_handle, $offset, SEEK_SET );

		$in_handle = @fopen( $file_input['tmp_name'], 'rb' );
		if ( $in_handle ) {
			stream_copy_to_stream( $in_handle, $out_handle );
			fclose( $in_handle );
		}

		fflush( $out_handle );
		flock( $out_handle, LOCK_UN );
		fclose( $out_handle );

		// Track completed chunks in .meta.json file (keyed by chunk index)
		$received_count = 0;
		$meta_handle    = @fopen( $temp_meta_file, 'c+b' );
		if ( $meta_handle ) {
			if ( flock( $meta_handle, LOCK_EX ) ) {
				$meta_content = stream_get_contents( $meta_handle );
				$meta_data    = array();
				if ( ! empty( $meta_content ) ) {
					$decoded = json_decode( $meta_content, true );
					if ( is_array( $decoded ) ) {
						$meta_data = $decoded;
					}
				}

				if ( ! isset( $meta_data['chunks'] ) || ! is_array( $meta_data['chunks'] ) ) {
					$meta_data['chunks'] = array();
				}

				$meta_data['chunks'][ (string) $chunk_index ] = time();
				$meta_data['total_chunks']                    = $total_chunks;
				$meta_data['chunk_size']                      = $chunk_size;
				$meta_data['filename']                        = $filename;
				$received_count                               = count( $meta_data['chunks'] );

				ftruncate( $meta_handle, 0 );
				rewind( $meta_handle );
				fwrite( $meta_handle, wp_json_encode( $meta_data ) );
				fflush( $meta_handle );
				flock( $meta_handle, LOCK_UN );
			}
			fclose( $meta_handle );
		} else {
			// Fallback if meta file could not be locked
			$received_count = $chunk_index + 1;
		}

		// If not all chunks received, return chunk progress
		if ( $received_count < $total_chunks ) {
			self::send_json_success(
				array(
					'chunk'           => $chunk_index,
					'received_chunks' => $received_count,
					'total_chunks'    => $total_chunks,
					'complete'        => false,
				)
			);
		}

		// Finalization: All chunks received. Move/rename part file to final destination
		if ( file_exists( $target_file_path ) ) {
			wp_delete_file( $target_file_path );
		}

		$renamed = @rename( $temp_part_file, $target_file_path );
		if ( ! $renamed ) {
			$copied = @copy( $temp_part_file, $target_file_path );
			wp_delete_file( $temp_part_file );
			if ( ! $copied ) {
				self::send_json_error( array( 'message' => __( 'Failed to save completed file to destination.', 'wpcodely-image-optimizer' ) ), 500 );
			}
		}

		// Clean up temporary meta file
		if ( file_exists( $temp_meta_file ) ) {
			wp_delete_file( $temp_meta_file );
		}

		// Content & MIME validation on final assembled file
		$content_check = PixGoo_FM_Security::validate_file_upload_security( $filename, $target_file_path );
		if ( is_wp_error( $content_check ) ) {
			wp_delete_file( $target_file_path );
			self::send_json_error( array( 'message' => $content_check->get_error_message() ), 403 );
		}

		self::log( 'upload_chunked', trim( $destination_dir, '/' ) . '/' . $filename );
		self::send_json_success( self::get_upload_file_meta( $target_file_path, $filename ) );
	}

	/**
	 * Build standardized response metadata array for an uploaded file.
	 *
	 * @param string $target_file_path Absolute path to the uploaded file on disk.
	 * @param string $filename         Sanitized filename.
	 * @return array Metadata response array.
	 */
	private static function get_upload_file_meta( string $target_file_path, string $filename ): array {
		$file_size = (int) ( @filesize( $target_file_path ) ?: 0 );
		$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$perms_raw = @fileperms( $target_file_path );
		$perms     = false !== $perms_raw ? substr( sprintf( '%o', $perms_raw ), -4 ) : '0644';
		$mtime     = @filemtime( $target_file_path ) ?: time();

		$root                 = PixGoo_FM_Security::get_root();
		$normalized_item_path = str_replace( '\\', '/', $target_file_path );
		$normalized_root      = str_replace( '\\', '/', $root );
		$rel_path             = ltrim( substr( $normalized_item_path, strlen( $normalized_root ) ), '/' );

		$media_meta = class_exists( 'PixGoo_FM_Core' ) ? PixGoo_FM_Core::get_file_media_meta( $target_file_path, $extension ) : array(
			'url'           => '',
			'thumbnail_url' => '',
			'is_image'      => false,
			'is_pdf'        => false,
		);

		return array(
			'name'           => $filename,
			'path'           => $rel_path,
			'type'           => 'file',
			'size'           => $file_size,
			'size_formatted' => function_exists( 'size_format' ) ? size_format( $file_size ) : $file_size . ' B',
			'modified'       => $mtime,
			'permissions'    => $perms,
			'extension'      => $extension,
			'url'            => $media_meta['url'] ?? '',
			'thumbnail_url'  => $media_meta['thumbnail_url'] ?? '',
			'is_image'       => ! empty( $media_meta['is_image'] ),
			'is_pdf'         => ! empty( $media_meta['is_pdf'] ),
			'is_protected'   => PixGoo_FM_Security::is_protected_file( $target_file_path ),
			'is_editable'    => PixGoo_FM_Security::is_editable_extension( $filename ),
			'complete'       => true,
		);
	}

	/**
	 * Handler: pixgoo_fm_download (Chunked streaming download)
	 */
	public static function handle_download(): void {
		self::verify_security();

		$path = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';

		self::enforce_operation_allowed( 'download', 'download', $path, __( 'File to download does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'download', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'File to download does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for file's containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'download', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'File to download does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$resolved = PixGoo_FM_Security::resolve_path( $path );

		if ( false === $resolved || ! is_file( $resolved ) ) {
			self::send_json_error( array( 'message' => __( 'File to download does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		$filename  = basename( $resolved );
		$file_size = filesize( $resolved );

		self::log( 'download', $path );

		// Clean output buffers to prevent corrupted binary downloads
		if ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'none'" );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate' );
		header( 'Pragma: public' );
		header( 'Content-Length: ' . $file_size );

		// Stream file in 64KB chunks for memory safety
		$handle = fopen( $resolved, 'rb' );
		if ( false !== $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 65536 );
				flush();
			}
			fclose( $handle );
		}
		exit;
	}

	/**
	 * Handler: pixgoo_fm_stream_file (Inline preview streaming for .htaccess-protected files e.g. trash/backups)
	 */
		/**
	 * Handler: pixgoo_fm_download_temp
	 */
	public static function handle_download_temp(): void {
		self::verify_security();
		self::enforce_operation_allowed( 'download', 'download_temp', '', __( 'File to download does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		$token = isset( $_REQUEST['token'] ) ? (string) $_REQUEST['token'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			self::log_denied( 'download_temp', '', 'invalid_token' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		$transient_key = 'pixgoo_fm_dl_' . $token;
		$data          = get_transient( $transient_key );
		if ( ! is_array( $data ) || empty( $data['user_id'] ) || empty( $data['file'] ) ) {
			delete_transient( $transient_key );
			self::log_denied( 'download_temp', '', 'invalid_token' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		if ( (int) $data['user_id'] !== (int) get_current_user_id() ) {
			delete_transient( $transient_key );
			self::log_denied( 'download_temp', '', 'wrong_user' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		delete_transient( $transient_key );

		$file_path  = (string) $data['file'];
		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';

		$real_temp = realpath( $temp_dir ) ?: $temp_dir;
		$real_file = realpath( $file_path );

		if ( false === $real_file || ! is_file( $real_file ) || ! is_readable( $real_file ) ) {
			self::log_denied( 'download_temp', $file_path, 'missing_file' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		$real_temp_norm = trailingslashit( str_replace( '\\', '/', $real_temp ) );
		$real_file_norm = str_replace( '\\', '/', $real_file );
		if ( 0 !== strpos( $real_file_norm, $real_temp_norm ) ) {
			self::log_denied( 'download_temp', $file_path, 'outside_temp' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		if ( basename( $real_file ) !== basename( $file_path ) ) {
			self::log_denied( 'download_temp', $file_path, 'missing_file' );
			self::send_json_error( array( 'message' => __( 'File not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		$filename  = basename( $real_file );
		$file_size = filesize( $real_file );
		self::log( 'download_temp', $filename );

		if ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'none'" );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate' );
		header( 'Pragma: public' );
		header( 'Content-Length: ' . $file_size );

		$handle = fopen( $real_file, 'rb' );
		if ( false !== $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 65536 );
				flush();
			}
			fclose( $handle );
		}
		wp_delete_file( $real_file );
		exit;
	}

	public static function handle_stream_file(): void {
		self::verify_security();

		$path      = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';
		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'stream_file', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'File not found or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for file's containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'stream_file', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'File not found or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$resolved = PixGoo_FM_Security::resolve_path( $path );

		if ( false === $resolved || ! is_file( $resolved ) ) {
			self::send_json_error( array( 'message' => __( 'File not found or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		$filename  = basename( $resolved );
		$file_size = filesize( $resolved );
		$file_info = wp_check_filetype( $resolved );
		$mime_type = ! empty( $file_info['type'] ) ? $file_info['type'] : 'application/octet-stream';

		// Clean output buffers to prevent corrupted binary streams
		if ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: ' . $mime_type );
		header( 'Content-Disposition: inline; filename="' . rawurlencode( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'svg' === $ext || 'image/svg+xml' === strtolower( (string) $mime_type ) ) {
			header( "Content-Security-Policy: default-src 'none'; script-src 'none'" );
		}

		header( 'Content-Length: ' . $file_size );
		header( 'Cache-Control: private, max-age=3600' );

		$handle = fopen( $resolved, 'rb' );
		if ( false !== $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 65536 );
				flush();
			}
			fclose( $handle );
		}
		exit;
	}

	/**
	 * Handler: pixgoo_fm_zip (Compress selected items into .zip, .tar, .tar.gz, or .tar.bz2 archives)
	 */
	public static function handle_zip(): void {
		self::verify_security( true );

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- File Manager operations (zip, bulk copy, image edit) can run longer than the default limit; the call is skipped where it is disabled.
			set_time_limit( 120 );
		}

		$paths       = self::get_request_paths( 'paths' );
		$destination = isset( $_POST['destination'] ) ? self::clean_path_input( $_POST['destination'] ) : '';
		$format      = isset( $_POST['format'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['format'] ) ) : 'zip';

		if ( ! in_array( $format, array( 'zip', 'tar', 'tar.gz', 'tar.bz2', 'gz', 'bz2' ), true ) ) {
			$format = 'zip';
		}

		$ext_map    = array(
			'zip'     => '.zip',
			'tar'     => '.tar',
			'tar.gz'  => '.tar.gz',
			'tar.bz2' => '.tar.bz2',
			'gz'      => '.gz',
			'bz2'     => '.bz2',
		);
		$chosen_ext = $ext_map[ $format ];

		$default_name = 'archive_' . time() . $chosen_ext;
		$zip_name     = isset( $_POST['zip_name'] ) ? sanitize_file_name( wp_unslash( (string) $_POST['zip_name'] ) ) : $default_name;

		if ( false === strripos( $zip_name, $chosen_ext ) ) {
			$zip_name .= $chosen_ext;
		}

		self::enforce_operation_allowed( 'archive', 'zip', '', __( 'One or more items do not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $paths ) ) {
			self::send_json_error( array( 'message' => __( 'No files or folders selected for archiving.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		// Non-admin security enforcement: 'view' permission on EVERY selected item, cloaking check, and 'edit' on destination (if saved to workspace)
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Check destination if supplied (since archive will be saved/copied to workspace folder)
			if ( ! empty( $destination ) ) {
				$clean_dest = trim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $destination ) : str_replace( '\\', '/', $destination ), '/' );
				if ( PixGoo_FM_Security::is_path_cloaked( $clean_dest ) ) {
					self::log_denied( 'zip', $clean_dest, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
				if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dest, 'edit' ) ) {
					self::log_denied( 'zip', $clean_dest, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
			}

			// 2. Validate EVERY path in $paths requires 'view' permission on containing folder and not cloaked
			foreach ( $paths as $src_path ) {
				$norm_src = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $src_path ) : str_replace( '\\', '/', $src_path );
				$src_dir  = trim( dirname( $norm_src ), '/.' );

				if ( PixGoo_FM_Security::is_path_cloaked( $src_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_src ) ) {
					self::log_denied( 'zip', $src_path, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'One or more items do not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				if ( ! PixGoo_FM_Security::check_folder_permission( $src_dir, 'view' ) ) {
					self::log_denied( 'zip', $src_path, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'One or more items do not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
			}
		}

		if ( 'gz' === $format || 'bz2' === $format ) {
			if ( 1 !== count( $paths ) ) {
				self::send_json_error( array( 'message' => __( 'Standalone .gz/.bz2 compression works on a single file only.', 'wpcodely-image-optimizer' ) ), 400 );
			}
			$single_rel      = $paths[0];
			$resolved_source = PixGoo_FM_Security::resolve_path( $single_rel );
			if ( false === $resolved_source || ! is_file( $resolved_source ) ) {
				self::send_json_error( array( 'message' => __( 'Standalone .gz/.bz2 compression works on a single file only.', 'wpcodely-image-optimizer' ) ), 400 );
			}

			$upload_dir    = wp_upload_dir();
			$temp_dir      = class_exists( 'PixGoo_Storage_Paths' )
				? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
				: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';
			$dest_resolved = PixGoo_FM_Security::resolve_path( $destination );
			$dest_dir      = ( false !== $dest_resolved && is_dir( $dest_resolved ) ) ? $dest_resolved : $temp_dir;

			self::handle_compress_single( $resolved_source, $dest_dir, $format, $zip_name, $destination );
			return;
		}

		// FIX 1: Generate unguessable 16-hex random token
		try {
			$rand_token = bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			$rand_token = wp_generate_password( 16, false, false );
		}

		$ext_len = strlen( $chosen_ext );
		if ( $ext_len > 0 && strtolower( substr( $zip_name, -$ext_len ) ) === strtolower( $chosen_ext ) ) {
			$name_without_ext = substr( $zip_name, 0, -$ext_len );
		} else {
			$name_without_ext = $zip_name;
		}
		$final_zip_name = $name_without_ext . '_' . $rand_token . $chosen_ext;

		// FIX 4: Maximum size/count limits and free disk space pre-check
		$max_bytes   = apply_filters( 'pixgoo_fm_zip_max_bytes', 1 * 1024 * 1024 * 1024 ); // 1 GB - background zip rewrites the growing archive on every tick, so very large archives can exceed hosting time limits.
		$max_files   = apply_filters( 'pixgoo_fm_zip_max_files', 50000 );
		$total_files = 0;
		$total_size  = class_exists( 'PixGoo_FM_Background_Jobs' )
			? PixGoo_FM_Background_Jobs::calculate_total_size( $paths, $total_files, $max_bytes, $max_files, true )
			: 0;

		if ( $total_size >= $max_bytes ) {
			self::send_json_error(
				array(
					/* translators: %s: maximum size formatted */
					'message' => sprintf( __( 'Selected items are more than the maximum archive size limit of %s.', 'wpcodely-image-optimizer' ), size_format( $max_bytes ) ),
				),
				400
			);
		}

		if ( $total_files >= $max_files ) {
			self::send_json_error(
				array(
					/* translators: %d: maximum file count */
					'message' => sprintf( __( 'Selected items contain more than the maximum file count limit of %d files.', 'wpcodely-image-optimizer' ), $max_files ),
				),
				400
			);
		}

		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';
		if ( ! file_exists( $temp_dir ) ) {
			wp_mkdir_p( $temp_dir );
		}

		$will_background = class_exists( 'PixGoo_FM_Background_Jobs' ) && PixGoo_FM_Background_Jobs::should_background( 'zip', $paths );

		$free_space = @disk_free_space( $temp_dir );
		if ( false !== $free_space && $free_space > 0 ) {
			$multiplier = $will_background ? 2.2 : 1.1;
			if ( ! $will_background && ! empty( $destination ) ) {
				$multiplier += 1.0;
			}
			$required_space = (int) ( $total_size * $multiplier );
			if ( $free_space < $required_space ) {
				self::send_json_error(
					array(
						/* translators: 1: required space, 2: available space */
						'message' => sprintf( __( 'Insufficient disk space on server. Required: %1$s, Available: %2$s.', 'wpcodely-image-optimizer' ), size_format( $required_space ), size_format( $free_space ) ),
					),
					400
				);
			}
		}

		if ( $will_background ) {
			$bg_zip_name = $final_zip_name;
			$bg_format   = $format;
			$bg_message  = __( 'Archive creation queued in background.', 'wpcodely-image-optimizer' );

			if ( 'zip' !== $format ) {
				$bg_zip_name = $name_without_ext . '_' . $rand_token . '.zip';
				$bg_format   = 'zip';
				$bg_message  = __( 'Large archive: TAR is not supported for large jobs, so a ZIP archive is being created in the background.', 'wpcodely-image-optimizer' );
			}

			$job_id = PixGoo_FM_Background_Jobs::create_job(
				'zip',
				$paths,
				array(
					'zip_name'    => $bg_zip_name,
					'format'      => $bg_format,
					'destination' => $destination,
				)
			);
			if ( $job_id <= 0 ) {
				self::send_json_error( array( 'message' => __( 'Failed to queue background archive job. Please try again.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			self::log( 'zip_bg_queued', implode( ', ', $paths ) . " -> {$bg_zip_name} (Job #{$job_id})" );
			self::send_json_success(
				array(
					'background'  => true,
					'job_id'      => $job_id,
					'status'      => 'queued',
					'total_items' => count( $paths ),
					'message'     => $bg_message,
				)
			);
		}

		$temp_zip_path = trailingslashit( $temp_dir ) . $final_zip_name;
		$download_url  = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_url( 'downloads' ) . $final_zip_name
			: $upload_dir['baseurl'] . '/wpcodely-image-optimizer/temp/downloads/' . $final_zip_name;
		$added_count   = 0;

		// FIX 5: Schedule 1-hour cleanup BEFORE archive building starts
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 3600, 'pixgoo_fm_delete_temp_file', array( $temp_zip_path ) );
		}

		// FIX 2: Compute storage base path for directory traversal exclusions
		$pixgoo_base       = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_base_dir()
			: wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/' );
		$pixgoo_base_norm  = wp_normalize_path( trailingslashit( $pixgoo_base ) );
		$temp_zip_realpath = realpath( $temp_zip_path ) ? wp_normalize_path( realpath( $temp_zip_path ) ) : wp_normalize_path( $temp_zip_path );

		// FIX 7: List of media / archive extensions to store without re-compression
		$no_compress_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'zip', 'gz', 'bz2', '7z', 'rar', 'mp4', 'mov', 'webm', 'mp3' );

		if ( 'zip' === $format ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'PHP ZipArchive extension is not installed or enabled on this server.', 'wpcodely-image-optimizer' ) ), 500 );
			}

			$zip = new \ZipArchive();
			if ( true !== $zip->open( $temp_zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'Failed to create ZipArchive file on disk.', 'wpcodely-image-optimizer' ) ), 500 );
			}

			foreach ( $paths as $rel_p ) {
				$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
				if ( false === $resolved || ! file_exists( $resolved ) ) {
					continue;
				}

				$resolved_norm              = wp_normalize_path( $resolved );
				$is_explicit_inside_storage = ( 0 === strpos( trailingslashit( $resolved_norm ), $pixgoo_base_norm ) );

				if ( is_file( $resolved ) ) {
					$local_name = basename( $resolved );
					$zip->addFile( $resolved, $local_name );

					$ext                   = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
					$is_already_compressed = in_array( $ext, $no_compress_exts, true ) || ( class_exists( 'PixGoo_FM_Core' ) && PixGoo_FM_Core::is_already_compressed( $resolved ) );

					if ( $is_already_compressed && defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
						$zip->setCompressionName( $local_name, \ZipArchive::CM_STORE );
					}
					$added_count++;
				} elseif ( is_dir( $resolved ) ) {
					$base_folder_name = basename( $resolved );
					$zip->addEmptyDir( $base_folder_name );

					try {
						$dir_iterator = new \RecursiveDirectoryIterator( $resolved, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );

						$filter_iterator = new \RecursiveCallbackFilterIterator(
							$dir_iterator,
							function ( $current, $key, $iterator ) use ( $pixgoo_base_norm, $is_explicit_inside_storage, $temp_zip_realpath ) {
								// Never archive symbolic links: a link could point at a file outside the File Manager root.
								if ( $current->isLink() ) {
									return false;
								}

								$path_norm = wp_normalize_path( $current->getPathname() );

								// Skip output zip file itself if encountered
								if ( ! empty( $temp_zip_realpath ) && $path_norm === $temp_zip_realpath ) {
									return false;
								}

								// Skip plugin storage directory unless explicitly selected inside storage
								if ( ! $is_explicit_inside_storage && ! empty( $pixgoo_base_norm ) ) {
									$check_path = $current->isDir() ? trailingslashit( $path_norm ) : $path_norm;
									if ( 0 === strpos( $check_path, $pixgoo_base_norm ) ) {
										return false;
									}
								}

								return true;
							}
						);

						$iterator = new \RecursiveIteratorIterator( $filter_iterator, \RecursiveIteratorIterator::SELF_FIRST );

						foreach ( $iterator as $item ) {
							$item_path_norm = wp_normalize_path( $item->getPathname() );
							$sub_path       = substr( $item_path_norm, strlen( $resolved_norm ) + 1 );
							$local_path     = $base_folder_name . '/' . $sub_path;

							if ( $item->isDir() ) {
								$zip->addEmptyDir( $local_path );
							} elseif ( $item->isFile() ) {
								$zip->addFile( $item->getPathname(), $local_path );

								$ext                   = strtolower( pathinfo( $item->getPathname(), PATHINFO_EXTENSION ) );
								$is_already_compressed = in_array( $ext, $no_compress_exts, true ) || ( class_exists( 'PixGoo_FM_Core' ) && PixGoo_FM_Core::is_already_compressed( $item->getPathname() ) );

								if ( $is_already_compressed && defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
									$zip->setCompressionName( $local_path, \ZipArchive::CM_STORE );
								}
								$added_count++;
							}
						}
					} catch ( \Exception $e ) {
						// Fallback if directory iterator throws
					}
				}
			}

			if ( false === @$zip->close() ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'Failed to write ZipArchive file to disk.', 'wpcodely-image-optimizer' ) ), 500 );
			}
		} else {
			if ( ! class_exists( 'PharData' ) ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'PHP PharData extension is not enabled on this server.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			if ( 'tar.gz' === $format && ! extension_loaded( 'zlib' ) ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'PHP zlib extension is required for Gzip archives.', 'wpcodely-image-optimizer' ) ), 500 );
			}
			if ( 'tar.bz2' === $format && ! extension_loaded( 'bz2' ) ) {
				wp_delete_file( $temp_zip_path );
				self::send_json_error( array( 'message' => __( 'PHP bz2 extension is required for Bzip2 archives.', 'wpcodely-image-optimizer' ) ), 500 );
			}

			$base_tar_name = preg_replace( '/\.(tar\.gz|tar\.bz2|tar)$/i', '', $final_zip_name ) . '.tar';
			$temp_tar_file = $temp_dir . '/' . $base_tar_name;

			if ( file_exists( $temp_tar_file ) ) {
				wp_delete_file( $temp_tar_file );
			}

			try {
				$phar = new \PharData( $temp_tar_file );

				foreach ( $paths as $rel_p ) {
					$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
					if ( false === $resolved || ! file_exists( $resolved ) ) {
						continue;
					}

					$resolved_norm              = wp_normalize_path( $resolved );
					$is_explicit_inside_storage = ( 0 === strpos( trailingslashit( $resolved_norm ), $pixgoo_base_norm ) );

					if ( is_file( $resolved ) ) {
						$phar->addFile( $resolved, basename( $resolved ) );
						$added_count++;
					} elseif ( is_dir( $resolved ) ) {
						$base_folder_name = basename( $resolved );
						$phar->addEmptyDir( $base_folder_name );

						try {
							$dir_iterator = new \RecursiveDirectoryIterator( $resolved, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );

							$filter_iterator = new \RecursiveCallbackFilterIterator(
								$dir_iterator,
								function ( $current, $key, $iterator ) use ( $pixgoo_base_norm, $is_explicit_inside_storage, $temp_zip_realpath ) {
									// Never archive symbolic links: a link could point at a file outside the File Manager root.
									if ( $current->isLink() ) {
										return false;
									}

									$path_norm = wp_normalize_path( $current->getPathname() );

									// Skip output zip file itself
									if ( ! empty( $temp_zip_realpath ) && $path_norm === $temp_zip_realpath ) {
										return false;
									}

									// Skip plugin storage directory unless explicitly selected inside storage
									if ( ! $is_explicit_inside_storage && ! empty( $pixgoo_base_norm ) ) {
										$check_path = $current->isDir() ? trailingslashit( $path_norm ) : $path_norm;
										if ( 0 === strpos( $check_path, $pixgoo_base_norm ) ) {
											return false;
										}
									}

									return true;
								}
							);

							$iterator = new \RecursiveIteratorIterator( $filter_iterator, \RecursiveIteratorIterator::SELF_FIRST );

							foreach ( $iterator as $item ) {
								$item_path_norm = wp_normalize_path( $item->getPathname() );
								$sub_path       = substr( $item_path_norm, strlen( $resolved_norm ) + 1 );
								$local_path     = $base_folder_name . '/' . $sub_path;

								if ( $item->isDir() ) {
									$phar->addEmptyDir( $local_path );
								} elseif ( $item->isFile() ) {
									$phar->addFile( $item->getPathname(), $local_path );
									$added_count++;
								}
							}
						} catch ( \Exception $e ) {
							// Fallback if directory iterator throws
						}
					}
				}

				if ( 'tar.gz' === $format ) {
					$phar->compress( \Phar::GZ );
					wp_delete_file( $temp_tar_file );
					$temp_zip_path = $temp_tar_file . '.gz';
				} elseif ( 'tar.bz2' === $format ) {
					$phar->compress( \Phar::BZ2 );
					wp_delete_file( $temp_tar_file );
					$temp_zip_path = $temp_tar_file . '.bz2';
				} else {
					$temp_zip_path = $temp_tar_file;
				}
			} catch ( \Exception $e ) {
				wp_delete_file( $temp_zip_path );
				wp_delete_file( $temp_tar_file );
				self::send_json_error( array( 'message' => __( 'Error creating Tar archive: ', 'wpcodely-image-optimizer' ) . $e->getMessage() ), 500 );
			}
		}

		if ( 0 === $added_count || ! file_exists( $temp_zip_path ) ) {
			wp_delete_file( $temp_zip_path );
			self::send_json_error( array( 'message' => __( 'No valid items could be added to the archive.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$real_filename = basename( $temp_zip_path );
		$download_url  = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_url( 'downloads' ) . $real_filename
			: $upload_dir['baseurl'] . '/wpcodely-image-optimizer/temp/downloads/' . $real_filename;

		$download_only = ! empty( $_POST['download_only'] ) && ( 'true' === $_POST['download_only'] || '1' === $_POST['download_only'] || true === $_POST['download_only'] );
		if ( $download_only ) {
			self::enforce_operation_allowed( 'download', 'zip', $paths[0] ?? '', __( 'Archive creation or download failed.', 'wpcodely-image-optimizer' ) );

			try {
				$token = bin2hex( random_bytes( 16 ) );
			} catch ( \Throwable $e ) {
				$token = wp_generate_password( 32, false, false );
			}
			if ( strlen( $token ) !== 32 || ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
				$token = substr( preg_replace( '/[^A-Za-z0-9]/', '', md5( uniqid( '', true ) ) . md5( time() ) ), 0, 32 );
			}

			set_transient(
				'pixgoo_fm_dl_' . $token,
				array(
					'user_id' => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 1,
					'file'    => $temp_zip_path,
				),
				15 * MINUTE_IN_SECONDS
			);

			self::log( 'zip_download_token', $real_filename );

			self::send_json_success(
				array(
					'zip_name'       => $real_filename,
					'download_token' => $token,
					'size'           => filesize( $temp_zip_path ),
					'count'          => $added_count,
				)
			);
			return;
		}

		// If destination directory was supplied inside root, copy archive to workspace as well
		$dest_resolved = PixGoo_FM_Security::resolve_path( $destination );
		$zip_rel_path  = '';
		$copy_warning  = '';

		if ( false !== $dest_resolved && is_dir( $dest_resolved ) ) {
			$dest_zip_file = $dest_resolved . DIRECTORY_SEPARATOR . $real_filename;
			if ( @copy( $temp_zip_path, $dest_zip_file ) ) {
				$root         = PixGoo_FM_Security::get_root();
				$zip_rel_path = ltrim( substr( str_replace( '\\', '/', $dest_zip_file ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
			} else {
				$last_err     = error_get_last();
				$err_reason   = ! empty( $last_err['message'] ) ? $last_err['message'] : __( 'Permission denied or insufficient storage.', 'wpcodely-image-optimizer' );
				$copy_warning = sprintf(
					/* translators: 1: destination path, 2: error details */
					__( 'Archive created in temp directory, but could not be saved to destination "%1$s": %2$s. You can still download it via the link below.', 'wpcodely-image-optimizer' ),
					$destination,
					$err_reason
				);
				self::log( 'zip_copy_failed', "Failed to copy {$temp_zip_path} to {$dest_zip_file}: {$err_reason}" );

				$root         = PixGoo_FM_Security::get_root();
				$zip_rel_path = ltrim( substr( str_replace( '\\', '/', $temp_zip_path ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
			}
		} else {
			if ( ! empty( $destination ) ) {
				$copy_warning = sprintf(
					/* translators: %s: destination path */
					__( 'Archive created in temp directory, but destination directory "%s" does not exist or is invalid.', 'wpcodely-image-optimizer' ),
					$destination
				);
			}
			$root         = PixGoo_FM_Security::get_root();
			$zip_rel_path = ltrim( substr( str_replace( '\\', '/', $temp_zip_path ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
		}

		self::log( 'zip', $zip_rel_path );

		$response_data = array(
			'zip_name'     => $real_filename,
			'download_url' => $download_url,
			'path'         => $zip_rel_path,
			'size'         => filesize( $temp_zip_path ),
			'count'        => $added_count,
		);
		if ( ! empty( $copy_warning ) ) {
			$response_data['warning'] = $copy_warning;
		}

		self::send_json_success( $response_data );
	}

	/**
	 * Helper: handle_compress_single (Compress a single file into .gz or .bz2)
	 */
	private static function handle_compress_single( string $resolved_source, string $resolved_dest_dir, string $format, string $original_zip_path, string $original_destination ): void {
		$supported = PixGoo_FM_Core::get_supported_archive_formats();
		if ( empty( $supported[ $format ] ) ) {
			self::send_json_error( array( 'message' => sprintf( __( 'The archive format %s is not supported on this server.', 'wpcodely-image-optimizer' ), $format ) ), 400 );
		}

		if ( ! is_file( $resolved_source ) ) {
			self::send_json_error( array( 'message' => __( 'Standalone .gz/.bz2 compression works on a single file only.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		if ( ! PixGoo_FM_Security::is_within_root( $resolved_dest_dir ) ) {
			self::send_json_error( array( 'message' => __( 'Destination directory is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
		}
		if ( ! file_exists( $resolved_dest_dir ) ) {
			wp_mkdir_p( $resolved_dest_dir );
		}
		if ( ! PixGoo_FM_Security::is_within_root( $resolved_dest_dir ) ) {
			self::send_json_error( array( 'message' => __( 'Destination directory is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$source_size = @filesize( $resolved_source ) ?: 0;
		$free_space  = @disk_free_space( $resolved_dest_dir );
		if ( false !== $free_space && $free_space > 0 ) {
			$required_space = (int) ( $source_size * 1.1 );
			if ( $free_space < $required_space ) {
				self::send_json_error(
					array(
						/* translators: 1: required space, 2: available space */
						'message' => sprintf( __( 'Insufficient disk space on server. Required: %1$s, Available: %2$s.', 'wpcodely-image-optimizer' ), size_format( $required_space ), size_format( $free_space ) ),
					),
					400
				);
			}
		}

		$target_ext = '.' . $format;
		$raw_name   = ! empty( $original_zip_path ) ? basename( $original_zip_path ) : ( basename( $resolved_source ) . $target_ext );
		if ( false === strripos( $raw_name, $target_ext ) ) {
			$raw_name .= $target_ext;
		}

		$target_path = $resolved_dest_dir . DIRECTORY_SEPARATOR . $raw_name;
		$final_name  = $raw_name;

		if ( file_exists( $target_path ) ) {
			$unique      = PixGoo_FM_Core::get_unique_destination_path( $target_path, $resolved_dest_dir );
			$target_path = $unique['path'];
			$final_name  = $unique['name'];
		}

		$out_fp = null;
		$in_fp  = null;

		try {
			if ( 'gz' === $format ) {
				if ( ! function_exists( 'gzopen' ) ) {
					throw new \Exception( __( 'PHP gzopen function is not available on this server.', 'wpcodely-image-optimizer' ) );
				}
				$out_fp = @gzopen( $target_path, 'wb9' );
			} elseif ( 'bz2' === $format ) {
				if ( ! function_exists( 'bzopen' ) ) {
					throw new \Exception( __( 'PHP bzopen function is not available on this server.', 'wpcodely-image-optimizer' ) );
				}
				$out_fp = @bzopen( $target_path, 'w' );
			} else {
				throw new \Exception( __( 'Unsupported compression format.', 'wpcodely-image-optimizer' ) );
			}

			if ( ! $out_fp ) {
				throw new \Exception( __( 'Failed to open output archive for writing.', 'wpcodely-image-optimizer' ) );
			}

			$in_fp = @fopen( $resolved_source, 'rb' );
			if ( ! $in_fp ) {
				throw new \Exception( __( 'Failed to open source file for reading.', 'wpcodely-image-optimizer' ) );
			}

			$chunk_size = 1048576; // 1 MB
			while ( ! feof( $in_fp ) ) {
				$buffer = fread( $in_fp, $chunk_size );
				if ( false === $buffer ) {
					throw new \Exception( __( 'Error reading from source file.', 'wpcodely-image-optimizer' ) );
				}
				if ( '' !== $buffer ) {
					if ( 'gz' === $format ) {
						$written = gzwrite( $out_fp, $buffer );
					} else {
						$written = bzwrite( $out_fp, $buffer );
					}
					if ( false === $written || 0 === $written ) {
						throw new \Exception( __( 'Error writing compressed data to archive.', 'wpcodely-image-optimizer' ) );
					}
				}
			}

			fclose( $in_fp );
			$in_fp = null;

			if ( 'gz' === $format ) {
				gzclose( $out_fp );
			} else {
				bzclose( $out_fp );
			}
			$out_fp = null;

		} catch ( \Throwable $e ) {
			if ( is_resource( $in_fp ) || ( is_object( $in_fp ) && 'stream' === get_resource_type( $in_fp ) ) ) {
				@fclose( $in_fp );
			}
			if ( $out_fp ) {
				if ( 'gz' === $format && function_exists( 'gzclose' ) ) {
					@gzclose( $out_fp );
				} elseif ( 'bz2' === $format && function_exists( 'bzclose' ) ) {
					@bzclose( $out_fp );
				}
			}
			if ( file_exists( $target_path ) ) {
				wp_delete_file( $target_path );
			}
			self::send_json_error( array( 'message' => sprintf( __( 'Compression failed: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
		}

		$root         = PixGoo_FM_Security::get_root();
		$zip_rel_path = ltrim( substr( str_replace( '\\', '/', $target_path ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );

		self::log( 'zip', $zip_rel_path );

		$upload_dir   = wp_upload_dir();
		$download_url = '';
		$target_norm  = wp_normalize_path( $target_path );
		$basedir_norm = wp_normalize_path( $upload_dir['basedir'] );

		if ( 0 === strpos( $target_norm, $basedir_norm ) ) {
			$rel_to_uploads = ltrim( substr( $target_norm, strlen( $basedir_norm ) ), '/' );
			$download_url   = $upload_dir['baseurl'] . '/' . $rel_to_uploads;
		}

		self::send_json_success(
			array(
				'zip_name'     => $final_name,
				'download_url' => $download_url,
				'path'         => $zip_rel_path,
				'size'         => filesize( $target_path ),
				'count'        => 1,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_unzip (Extract a .zip archive into a target directory with Zip Slip protection)
	 */
	public static function handle_unzip(): void {
		self::verify_security( true );

		$is_tar_family = false;
		$temp_zip_path = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';

		self::enforce_operation_allowed( 'extract', 'unzip', $temp_zip_path, __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		$lower_temp_zip_path = strtolower( $temp_zip_path );
		foreach ( array( '.tar', '.tar.gz', '.tgz', '.tar.bz2' ) as $ext ) {
			if ( substr( $lower_temp_zip_path, -strlen( $ext ) ) === $ext ) {
				$is_tar_family = true;
				break;
			}
		}

		$is_single_compressed = false;
		if ( ! $is_tar_family ) {
			foreach ( array( '.gz', '.bz2' ) as $ext ) {
				if ( substr( $lower_temp_zip_path, -strlen( $ext ) ) === $ext ) {
					$is_single_compressed = true;
					break;
				}
			}
		}

		if ( ! $is_tar_family && ! $is_single_compressed && ! class_exists( 'ZipArchive' ) ) {
			self::send_json_error( array( 'message' => __( 'PHP ZipArchive extension is not installed or enabled on this server.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- File Manager operations (zip, bulk copy, image edit) can run longer than the default limit; the call is skipped where it is disabled.
			set_time_limit( 120 );
		}

		$zip_path    = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$destination = isset( $_POST['destination'] ) ? self::clean_path_input( $_POST['destination'] ) : '';

		$is_preview = isset( $_POST['preview'] ) && '1' === (string) $_POST['preview'];

		$raw_default_action = isset( $_POST['default_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['default_action'] ) ) : 'skip';
		$default_action     = in_array( $raw_default_action, array( 'replace', 'rename', 'skip' ), true ) ? $raw_default_action : 'skip';

		$raw_overrides     = isset( $_POST['overrides'] ) ? wp_unslash( (string) $_POST['overrides'] ) : '';
		$decoded_overrides = ! empty( $raw_overrides ) ? json_decode( $raw_overrides, true ) : array();
		$overrides         = array();
		if ( is_array( $decoded_overrides ) ) {
			$valid_actions  = array( 'replace', 'rename', 'skip' );
			$override_count = 0;
			foreach ( $decoded_overrides as $k => $v ) {
				if ( $override_count >= 5000 ) {
					break;
				}
				if ( is_string( $k ) && is_string( $v ) && in_array( $v, $valid_actions, true ) ) {
					$overrides[ $k ] = $v;
					$override_count++;
				}
			}
		}

		$resolved_zip = PixGoo_FM_Security::resolve_path( $zip_path );
		$is_valid_ext = false;
		if ( $is_tar_family ) {
			$lower_resolved = strtolower( $resolved_zip );
			foreach ( array( '.tar', '.tar.gz', '.tgz', '.tar.bz2' ) as $ext ) {
				if ( substr( $lower_resolved, -strlen( $ext ) ) === $ext ) {
					$is_valid_ext = true;
					break;
				}
			}
		} elseif ( $is_single_compressed ) {
			$lower_resolved = strtolower( $resolved_zip );
			foreach ( array( '.gz', '.bz2' ) as $ext ) {
				if ( substr( $lower_resolved, -strlen( $ext ) ) === $ext ) {
					$is_valid_ext = true;
					break;
				}
			}
		} else {
			$is_valid_ext = ( 'zip' === strtolower( pathinfo( $resolved_zip, PATHINFO_EXTENSION ) ) );
		}

		if ( false === $resolved_zip || ! is_file( $resolved_zip ) || ! $is_valid_ext ) {
			self::send_json_error( array( 'message' => __( 'Invalid archive file path provided.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$resolved_dest = PixGoo_FM_Security::resolve_path( $destination );
		if ( false === $resolved_dest || ! is_dir( $resolved_dest ) ) {
			$resolved_dest = dirname( $resolved_zip );
		}

		if ( ! PixGoo_FM_Security::is_within_root( $resolved_dest ) ) {
			self::send_json_error( array( 'message' => __( 'Extraction destination is outside allowed root directory.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$root_dir   = PixGoo_FM_Security::get_root();
		$clean_dest = trim( substr( str_replace( '\\', '/', $resolved_dest ), strlen( str_replace( '\\', '/', $root_dir ) ) ), '/' );

		// Non-admin security enforcement: Cloaked pathways and folder permissions (source 'view' + destination 'full')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Source Archive check: cloaked check & 'view' permission on containing folder
			$norm_zip = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $zip_path ) : str_replace( '\\', '/', $zip_path );
			$src_dir  = trim( dirname( $norm_zip ), '/.' );

			if ( PixGoo_FM_Security::is_path_cloaked( $norm_zip ) || PixGoo_FM_Security::is_path_cloaked( $src_dir ) ) {
				self::log_denied( 'unzip', $norm_zip, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Invalid archive file path provided.', 'wpcodely-image-optimizer' ) ), 400 );
				return;
			}

			if ( ! PixGoo_FM_Security::check_folder_permission( $src_dir, 'view' ) ) {
				self::log_denied( 'unzip', $norm_zip, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Invalid archive file path provided.', 'wpcodely-image-optimizer' ) ), 400 );
				return;
			}

			// 2. Destination folder checks: cloaked & 'full' permission
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dest ) ) {
				self::log_denied( 'unzip', $clean_dest, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dest, 'full' ) ) {
				self::log_denied( 'unzip', $clean_dest, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		if ( $is_tar_family ) {
			self::handle_untar( $resolved_zip, $resolved_dest, $is_preview, $default_action, $overrides, $zip_path, $destination );
			return;
		}

		if ( $is_single_compressed ) {
			self::handle_decompress_single( $resolved_zip, $resolved_dest, $zip_path, $destination, $is_preview, $default_action, $overrides );
			return;
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $resolved_zip ) ) {
			self::send_json_error( array( 'message' => __( 'Failed to open zip archive.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		$num_files = $zip->numFiles;
		$dest_real = realpath( $resolved_dest ) ?: $resolved_dest;
		$dest_norm = str_replace( '\\', '/', $dest_real );

		// FIX 5: Closure to build a safe display name for archive entry reporting
		$format_safe_name = function ( string $name ): string {
			$clean = strip_tags( $name );
			$clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $clean );
			if ( function_exists( 'mb_substr' ) ) {
				$clean = mb_substr( $clean, 0, 80 );
			} else {
				$clean = substr( $clean, 0, 80 );
			}
			return esc_html( $clean );
		};

		// FIX 1: Zip-bomb & disk limits defined before the first-pass loop
		$max_bytes          = apply_filters( 'pixgoo_fm_unzip_max_bytes', 1 * 1024 * 1024 * 1024 );
		$max_files          = apply_filters( 'pixgoo_fm_unzip_max_files', 50000 );
		$total_uncompressed = 0;
		$entry_count        = 0;

		if ( $num_files > $max_files ) {
			$zip->close();
			self::send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: maximum file count limit */
						__( 'Archive contains more than the maximum file count limit of %d entries.', 'wpcodely-image-optimizer' ),
						$max_files
					),
				),
				400
			);
		}

		// 1st Pass: Validate all zip entries against Zip Slip / path traversal, limits, and free disk space
		for ( $i = 0; $i < $num_files; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat || empty( $stat['name'] ) ) {
				continue;
			}

			$entry_name = $stat['name'];

			// FIX 1: Count entries and running uncompressed size
			$entry_count++;
			if ( $entry_count > $max_files ) {
				$zip->close();
				self::send_json_error(
					array(
						'message' => sprintf(
							/* translators: %d: maximum file count limit */
							__( 'Archive contains more than the maximum file count limit of %d entries.', 'wpcodely-image-optimizer' ),
							$max_files
						),
					),
					400
				);
			}

			if ( '/' !== substr( $entry_name, -1 ) ) {
				// Extension lock check for files inside archive
				if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
					if ( PixGoo_FM_Security::is_extension_locked( basename( $entry_name ) ) ) {
						$zip->close();
						self::log_denied( 'unzip', basename( $entry_name ), 'extension_locked' );
						self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
						return;
					}
				}

				$total_uncompressed += isset( $stat['size'] ) ? (int) $stat['size'] : 0;
				if ( $total_uncompressed >= $max_bytes ) {
					$zip->close();
					self::send_json_error(
						array(
							'message' => sprintf(
								/* translators: %s: maximum extraction size limit */
								__( 'Archive is more than the maximum extraction size limit of %s.', 'wpcodely-image-optimizer' ),
								size_format( $max_bytes )
							),
						),
						400
					);
				}
			}

			// FIX 4: Stronger path-traversal validation
			$check_name  = str_replace( '\\', '/', $entry_name );
			$segments    = explode( '/', $check_name );
			$has_dot_dot = in_array( '..', $segments, true );

			// Check for path traversal patterns (../, ..\, leading slash, NUL byte, Windows drive, or .. segment)
			if ( false !== strpos( $entry_name, '../' ) || false !== strpos( $entry_name, '..\\' ) || 0 === strpos( $entry_name, '/' ) || 0 === strpos( $entry_name, '\\' ) || false !== strpos( $entry_name, "\0" ) || preg_match( '/^[A-Za-z]:/', $entry_name ) || $has_dot_dot ) {
				$zip->close();
				self::send_json_error(
					array(
						'message' => sprintf(
							/* translators: %s: entry name */
							__( 'Security risk detected: Zip archive contains path traversal entry (%s).', 'wpcodely-image-optimizer' ),
							$format_safe_name( $entry_name )
						),
					),
					400
				);
			}

			// Validate entry path stays within target destination directory
			$entry_target_path = $resolved_dest . '/' . $entry_name;
			$entry_target_norm = str_replace( '\\', '/', $entry_target_path );

			if ( 0 !== strpos( $entry_target_norm, trailingslashit( $dest_norm ) ) ) {
				$zip->close();
				self::send_json_error( array( 'message' => __( 'Security risk detected: Zip entry attempts to extract outside destination directory.', 'wpcodely-image-optimizer' ) ), 400 );
			}
		}

		// FIX 1: Post-scan free disk space check
		$free_space = @disk_free_space( $resolved_dest );
		if ( false !== $free_space && $free_space > 0 ) {
			$required_space = (int) ( $total_uncompressed * 1.1 );
			if ( $free_space < $required_space ) {
				$zip->close();
				self::send_json_error(
					array(
						'message' => sprintf(
							/* translators: 1: required space, 2: available space */
							__( 'Insufficient disk space on server. Required: %1$s, Available: %2$s.', 'wpcodely-image-optimizer' ),
							size_format( $required_space ),
							size_format( $free_space )
						),
					),
					400
				);
			}
		}

		// Protected file classification closure
		$classify_path = function ( string $target_path ) use ( $resolved_dest ): string {
			$norm_target = str_replace( '\\', '/', $target_path );
			$segments    = explode( '/', $norm_target );
			if ( in_array( '.git', $segments, true ) ) {
				return 'always_skip';
			}

			$basename      = strtolower( basename( $target_path ) );
			$default_names = array( 'wp-config.php', '.htaccess', 'web.config', '.user.ini' );
			$prot_filtered = apply_filters( 'pixgoo_fm_unzip_protected_names', $default_names );
			$prot_list     = is_array( $prot_filtered ) ? array_map( 'strtolower', $prot_filtered ) : $default_names;

			if ( in_array( $basename, $prot_list, true ) || 0 === strpos( $basename, '.env' ) ) {
				return 'protect_if_exists';
			}

			if ( in_array( $basename, array( 'index.php', 'index.html', 'index.htm' ), true ) ) {
				$parent_dir       = dirname( $target_path );
				$norm_parent      = function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $parent_dir ) ) : trailingslashit( str_replace( '\\', '/', $parent_dir ) );
				$parent_real      = realpath( $parent_dir );
				$norm_parent_real = false !== $parent_real
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) $parent_real ) ) : trailingslashit( str_replace( '\\', '/', (string) $parent_real ) ) )
					: $norm_parent;

				$norm_abspath = defined( 'ABSPATH' )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( ABSPATH ) ) : trailingslashit( str_replace( '\\', '/', ABSPATH ) ) )
					: '';
				$abspath_real = ( defined( 'ABSPATH' ) && false !== realpath( ABSPATH ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( ABSPATH ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( ABSPATH ) ) ) )
					: $norm_abspath;

				$fm_root      = method_exists( 'PixGoo_FM_Security', 'get_root' ) ? PixGoo_FM_Security::get_root() : '';
				$norm_fm_root = ! empty( $fm_root )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $fm_root ) ) : trailingslashit( str_replace( '\\', '/', $fm_root ) ) )
					: '';
				$fm_root_real = ( ! empty( $fm_root ) && false !== realpath( $fm_root ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( $fm_root ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( $fm_root ) ) ) )
					: $norm_fm_root;

				if (
					( ! empty( $norm_abspath ) && ( $norm_parent === $norm_abspath || $norm_parent_real === $norm_abspath || $norm_parent_real === $abspath_real ) ) ||
					( ! empty( $norm_fm_root ) && ( $norm_parent === $norm_fm_root || $norm_parent_real === $norm_fm_root || $norm_parent_real === $fm_root_real ) )
				) {
					return 'protect_if_exists';
				}
			}

			return 'normal';
		};

		// PREVIEW mode
		if ( $is_preview ) {
			$new_count                = 0;
			$conflict_count           = 0;
			$conflicts                = array();
			$conflict_details         = array();
			$protected_existing_count = 0;
			$blocked_count            = 0;

			for ( $i = 0; $i < $num_files; $i++ ) {
				$entry_name = $zip->getNameIndex( $i );
				if ( false === $entry_name ) {
					continue;
				}

				$dest_file    = $resolved_dest . '/' . $entry_name;
				$is_dir_entry = ( '/' === substr( $entry_name, -1 ) || '\\' === substr( $entry_name, -1 ) );

				if ( is_link( $dest_file ) ) {
					$blocked_count++;
					continue;
				}

				$classification = $classify_path( $dest_file );
				if ( 'always_skip' === $classification ) {
					continue;
				}

				if ( 'protect_if_exists' === $classification && file_exists( $dest_file ) ) {
					$protected_existing_count++;
					continue;
				}

				if ( $is_dir_entry ) {
					if ( is_file( $dest_file ) ) {
						$blocked_count++;
					} elseif ( ! file_exists( $dest_file ) ) {
						$new_count++;
					}
					continue;
				}

				if ( is_dir( $dest_file ) ) {
					$blocked_count++;
					continue;
				}

				if ( is_file( $dest_file ) ) {
					$conflict_count++;
					if ( count( $conflicts ) < 5001 ) {
						$conflicts[]                     = $entry_name;
						$stat                            = $zip->statIndex( $i );
						$conflict_details[ $entry_name ] = array(
							'exist_size'  => (int) ( @filesize( $dest_file ) ?: 0 ),
							'exist_mtime' => (int) ( @filemtime( $dest_file ) ?: time() ),
							'new_size'    => isset( $stat['size'] ) ? (int) $stat['size'] : 0,
							'new_mtime'   => isset( $stat['mtime'] ) ? (int) $stat['mtime'] : time(),
						);
					}
				} else {
					$new_count++;
				}
			}

			$zip->close();

			$preview_data = array(
				'preview'                  => true,
				'zip_path'                 => $zip_path,
				'destination'              => $destination,
				'total_entries'            => $num_files,
				'new_count'                => $new_count,
				'conflict_count'           => $conflict_count,
				'conflicts'                => ( $conflict_count > 5000 ) ? array() : $conflicts,
				'conflict_details'         => ( $conflict_count > 5000 ) ? array() : $conflict_details,
				'protected_existing_count' => $protected_existing_count,
				'blocked_count'            => $blocked_count,
			);
			if ( $conflict_count > 5000 ) {
				$preview_data['too_many_conflicts'] = true;
			}

			self::send_json_success( $preview_data );
		}

		// 2nd Pass: Safely extract entries
		$raw_limit          = (int) ini_get( 'max_execution_time' );
		$is_unlimited       = ( 0 === $raw_limit );
		$time_budget        = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );
		$start_time         = microtime( true );
		$extracted_count    = 0;
		$skipped_count      = 0;
		$user_skipped_count = 0;
		$replaced_count     = 0;
		$renamed_count      = 0;
		$failed_count       = 0;
		$written_total      = 0;
		$protected_names    = array();

		for ( $i = 0; $i < $num_files; $i++ ) {
			// FIX 3: Time budget check before processing entry
			if ( ( microtime( true ) - $start_time ) > $time_budget ) {
				$zip->close();
				self::log( 'unzip_partial', $zip_path . ' -> ' . $destination );
				$partial_data = array(
					'zip_path'      => $zip_path,
					'destination'   => $destination,
					'file_count'    => $extracted_count,
					'total_entries' => $num_files,
					'partial'       => true,
					'remaining'     => $num_files - $i,
					'message'       => sprintf(
						/* translators: 1: processed entries count, 2: total entries count */
						__( 'Extraction stopped because of the server time limit: %1$d of %2$d entries were processed. The remaining entries were not extracted.', 'wpcodely-image-optimizer' ),
						$i,
						$num_files
					),
				);
				if ( $skipped_count > 0 ) {
					$partial_data['skipped_count'] = $skipped_count;
				}
				if ( $failed_count > 0 ) {
					$partial_data['failed_count'] = $failed_count;
				}
				if ( $replaced_count > 0 ) {
					$partial_data['replaced_count'] = $replaced_count;
				}
				if ( $renamed_count > 0 ) {
					$partial_data['renamed_count'] = $renamed_count;
				}
				if ( $user_skipped_count > 0 ) {
					$partial_data['user_skipped_count'] = $user_skipped_count;
				}
				self::send_json_success( $partial_data );
			}

			$entry_name = $zip->getNameIndex( $i );
			if ( false === $entry_name ) {
				continue;
			}

			$dest_file = $resolved_dest . '/' . $entry_name;

			// Step 2: Symlink check
			if ( is_link( $dest_file ) ) {
				$failed_count++;
				continue;
			}

			// Step 3: Protected classification
			$classification = $classify_path( $dest_file );
			if ( 'always_skip' === $classification ) {
				$skipped_count++;
				continue;
			}

			if ( 'protect_if_exists' === $classification && file_exists( $dest_file ) ) {
				$skipped_count++;
				if ( count( $protected_names ) < 2 ) {
					$protected_names[] = $entry_name;
				}
				continue;
			}

			// Step 4: Directory entry
			if ( '/' === substr( $entry_name, -1 ) || '\\' === substr( $entry_name, -1 ) ) {
				if ( is_file( $dest_file ) ) {
					$failed_count++;
					continue;
				}
				if ( ! file_exists( $dest_file ) ) {
					wp_mkdir_p( $dest_file );
				}
				continue;
			}

			// Step 5: File entry
			if ( is_dir( $dest_file ) ) {
				$failed_count++;
				continue;
			}

			$parent_dir = dirname( $dest_file );
			if ( ! file_exists( $parent_dir ) ) {
				wp_mkdir_p( $parent_dir );
			}

			$target_exists = file_exists( $dest_file );
			$action        = 'create';
			$write_target  = $dest_file;
			$is_replace    = false;

			if ( $target_exists ) {
				$action = isset( $overrides[ $entry_name ] ) ? $overrides[ $entry_name ] : $default_action;
				if ( 'skip' === $action ) {
					$user_skipped_count++;
					continue;
				} elseif ( 'rename' === $action ) {
					$base_name = pathinfo( $dest_file, PATHINFO_FILENAME );
					$ext       = pathinfo( $dest_file, PATHINFO_EXTENSION );
					$found     = false;
					for ( $try = 1; $try <= 1000; $try++ ) {
						$candidate_name = ( '' !== $ext ) ? "{$base_name} ({$try}).{$ext}" : "{$base_name} ({$try})";
						$candidate_path = $parent_dir . '/' . $candidate_name;
						if ( ! file_exists( $candidate_path ) ) {
							$write_target = $candidate_path;
							$found        = true;
							break;
						}
					}
					if ( ! $found ) {
						$failed_count++;
						continue;
					}
				} elseif ( 'replace' === $action ) {
					$token        = function_exists( 'wp_generate_password' ) ? wp_generate_password( 8, false ) : bin2hex( random_bytes( 4 ) );
					$write_target = $dest_file . '.pixgoo-tmp-' . $token;
					$is_replace   = true;
				} else {
					$user_skipped_count++;
					continue;
				}
			}

			$fp_in = $zip->getStream( $entry_name );
			if ( $fp_in ) {
				$fp_out = @fopen( $write_target, 'wb' );
				if ( $fp_out ) {
					$write_error   = false;
					$size_exceeded = false;

					// FIX 2: Running byte counter during extraction
					while ( ! feof( $fp_in ) ) {
						$chunk = fread( $fp_in, 1048576 );
						if ( false === $chunk ) {
							$write_error = true;
							break;
						}
						$chunk_len = strlen( $chunk );
						if ( 0 === $chunk_len ) {
							break;
						}

						$written_total += $chunk_len;
						if ( $written_total > $max_bytes ) {
							$size_exceeded = true;
							break;
						}

						$bytes_written = fwrite( $fp_out, $chunk );
						if ( false === $bytes_written || $bytes_written < $chunk_len ) {
							$write_error = true;
							break;
						}
					}

					fclose( $fp_out );
					fclose( $fp_in );

					if ( $size_exceeded ) {
						wp_delete_file( $write_target );
						$zip->close();
						self::send_json_error(
							array(
								'message' => sprintf(
									/* translators: 1: maximum size limit, 2: extracted count */
									__( 'Extraction stopped: the archive expands to more than the size limit of %1$s. %2$d file(s) were already extracted.', 'wpcodely-image-optimizer' ),
									size_format( $max_bytes ),
									$extracted_count
								),
							),
							400
						);
					}

					if ( $write_error ) {
						wp_delete_file( $write_target );
						$zip->close();
						self::send_json_error(
							array(
								'message' => sprintf(
									/* translators: %d: extracted count */
									__( 'Write error while extracting (disk full or permission problem). %d file(s) were already extracted.', 'wpcodely-image-optimizer' ),
									$extracted_count
								),
							),
							500
						);
					}

					if ( $is_replace ) {
						$renamed = @rename( $write_target, $dest_file );
						if ( ! $renamed ) {
							wp_delete_file( $write_target );
							$failed_count++;
						} else {
							$replaced_count++;
							$extracted_count++;
						}
					} elseif ( 'rename' === $action ) {
						$renamed_count++;
						$extracted_count++;
					} else {
						$extracted_count++;
					}
				} else {
					fclose( $fp_in );
					// FIX 7: Failure accounting for output file open failure
					$failed_count++;
				}
			} else {
				// FIX 7: Failure accounting for zip stream open failure
				$failed_count++;
			}
		}

		$zip->close();

		self::log( 'unzip', $zip_path . ' -> ' . $destination );
		if ( $replaced_count > 0 || $renamed_count > 0 ) {
			self::log( 'unzip_replace', sprintf( '%s -> %s (%d replaced, %d renamed)', $zip_path, $destination, $replaced_count, $renamed_count ) );
		}

		// FIX 7: Extended message and accounting for skipped/failed/replaced/renamed
		$extra_parts = array();
		if ( $replaced_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: replaced files count */
				__( '%d replaced', 'wpcodely-image-optimizer' ),
				$replaced_count
			);
		}
		if ( $renamed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: renamed files count */
				__( '%d renamed', 'wpcodely-image-optimizer' ),
				$renamed_count
			);
		}
		if ( $user_skipped_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: user skipped files count */
				__( '%d skipped', 'wpcodely-image-optimizer' ),
				$user_skipped_count
			);
		}
		if ( $skipped_count > 0 ) {
			if ( ! empty( $protected_names ) ) {
				$safe_prot_names = implode( ', ', array_map( $format_safe_name, $protected_names ) );
				$extra_parts[]   = sprintf(
					/* translators: 1: total protected files count, 2: protected file names */
					__( '%1$d protected file(s) were not replaced (%2$s)', 'wpcodely-image-optimizer' ),
					$skipped_count,
					$safe_prot_names
				);
			} else {
				$extra_parts[] = sprintf(
					/* translators: %d: total protected files count */
					__( '%d protected file(s) were not replaced', 'wpcodely-image-optimizer' ),
					$skipped_count
				);
			}
		}
		if ( $failed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: failed files count */
				__( '%d failed', 'wpcodely-image-optimizer' ),
				$failed_count
			);
		}

		if ( empty( $extra_parts ) ) {
			$success_message = sprintf( __( 'Extracted %d file(s) successfully.', 'wpcodely-image-optimizer' ), $extracted_count );
		} else {
			$success_message = sprintf( __( 'Extracted %d file(s).', 'wpcodely-image-optimizer' ), $extracted_count ) . ' ' . implode( ', ', $extra_parts ) . '.';
		}

		$response_data = array(
			'zip_path'      => $zip_path,
			'destination'   => $destination,
			'file_count'    => $extracted_count,
			'total_entries' => $num_files,
			'message'       => $success_message,
		);

		if ( $skipped_count > 0 ) {
			$response_data['skipped_count'] = $skipped_count;
		}
		if ( $failed_count > 0 ) {
			$response_data['failed_count'] = $failed_count;
		}
		if ( $replaced_count > 0 ) {
			$response_data['replaced_count'] = $replaced_count;
		}
		if ( $renamed_count > 0 ) {
			$response_data['renamed_count'] = $renamed_count;
		}
		if ( $user_skipped_count > 0 ) {
			$response_data['user_skipped_count'] = $user_skipped_count;
		}

		self::send_json_success( $response_data );
	}

	/**
	 * Helper: handle_untar (Safely extract a tar-family archive into a target directory)
	 */
	private static function handle_untar( string $resolved_zip, string $resolved_dest, bool $is_preview, string $default_action, array $overrides, string $zip_path, string $destination ): void {
		$format_safe_name = function ( string $name ): string {
			$clean = strip_tags( $name );
			$clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $clean );
			if ( function_exists( 'mb_substr' ) ) {
				$clean = mb_substr( $clean, 0, 80 );
			} else {
				$clean = substr( $clean, 0, 80 );
			}
			return esc_html( $clean );
		};

		$ext_lower = strtolower( $zip_path );
		$format    = 'tar';
		if ( substr( $ext_lower, -7 ) === '.tar.gz' || substr( $ext_lower, -4 ) === '.tgz' ) {
			$format = 'tar.gz';
		} elseif ( substr( $ext_lower, -8 ) === '.tar.bz2' ) {
			$format = 'tar.bz2';
		}

		$supported = PixGoo_FM_Core::get_supported_archive_formats();
		if ( empty( $supported[ $format ] ) ) {
			self::send_json_error( array( 'message' => sprintf( __( 'The archive format %s is not supported or the required PHP extension (PharData/zlib/bz2) is missing.', 'wpcodely-image-optimizer' ), $format ) ), 400 );
		}

		try {
			$phar     = new \PharData( $resolved_zip );
			$iterator = new \RecursiveIteratorIterator( $phar, \RecursiveIteratorIterator::SELF_FIRST );
		} catch ( \Throwable $e ) {
			if ( isset( $phar ) ) {
				unset( $phar );
			}
			self::send_json_error( array( 'message' => sprintf( __( 'Failed to open tar archive: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
		}

		$max_bytes          = apply_filters( 'pixgoo_fm_unzip_max_bytes', 1 * 1024 * 1024 * 1024 );
		$max_files          = apply_filters( 'pixgoo_fm_unzip_max_files', 50000 );
		$total_uncompressed = 0;
		$entry_count        = 0;
		$dest_real          = realpath( $resolved_dest ) ?: $resolved_dest;
		$dest_norm          = str_replace( '\\', '/', $dest_real );

		// 1st Pass: Validate all tar entries against Zip Slip / path traversal, limits, and free disk space
		try {
			foreach ( $iterator as $file ) {
				$pathname            = $file->getPathname();
				$normalized_pathname = str_replace( '\\', '/', $pathname );
				$prefix              = 'phar://' . str_replace( '\\', '/', $resolved_zip ) . '/';
				if ( 0 === strpos( $normalized_pathname, $prefix ) ) {
					$entry_name = substr( $pathname, strlen( $prefix ) );
				} else {
					$entry_name = substr( $pathname, 7 + strlen( $resolved_zip ) + 1 );
				}

				if ( $file->isDir() && '/' !== substr( $entry_name, -1 ) && '\\' !== substr( $entry_name, -1 ) ) {
					$entry_name .= '/';
				}

				$entry_count++;
				if ( $entry_count > $max_files ) {
					unset( $phar );
					self::send_json_error(
						array(
							/* translators: %d: maximum file count limit */
							'message' => sprintf( __( 'Archive contains more than the maximum file count limit of %d entries.', 'wpcodely-image-optimizer' ), $max_files ),
						),
						400
					);
				}

				if ( ! $file->isDir() ) {
					$total_uncompressed += (int) $file->getSize();
					if ( $total_uncompressed >= $max_bytes ) {
						unset( $phar );
						self::send_json_error(
							array(
								/* translators: %s: maximum extraction size limit */
								'message' => sprintf( __( 'Archive is more than the maximum extraction size limit of %s.', 'wpcodely-image-optimizer' ), size_format( $max_bytes ) ),
							),
							400
						);
					}
				}

				$check_name  = str_replace( '\\', '/', $entry_name );
				$segments    = explode( '/', $check_name );
				$has_dot_dot = in_array( '..', $segments, true );

				if ( false !== strpos( $entry_name, '../' ) || false !== strpos( $entry_name, '..\\' ) || 0 === strpos( $entry_name, '/' ) || 0 === strpos( $entry_name, '\\' ) || false !== strpos( $entry_name, "\0" ) || preg_match( '/^[A-Za-z]:/', $entry_name ) || $has_dot_dot ) {
					unset( $phar );
					self::send_json_error(
						array(
							/* translators: %s: entry name */
							'message' => sprintf( __( 'Security risk detected: Zip archive contains path traversal entry (%s).', 'wpcodely-image-optimizer' ), $format_safe_name( $entry_name ) ),
						),
						400
					);
				}

				$entry_target_path = $resolved_dest . '/' . $entry_name;
				$entry_target_norm = str_replace( '\\', '/', $entry_target_path );

				if ( 0 !== strpos( $entry_target_norm, trailingslashit( $dest_norm ) ) ) {
					unset( $phar );
					self::send_json_error( array( 'message' => __( 'Security risk detected: Zip entry attempts to extract outside destination directory.', 'wpcodely-image-optimizer' ) ), 400 );
				}

				// Extension lock for files inside the archive (non-administrators), same rule as ZIP extraction.
				if ( ! $file->isDir() && function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
					if ( PixGoo_FM_Security::is_extension_locked( basename( $check_name ) ) ) {
						unset( $phar );
						self::log_denied( 'unzip', basename( $check_name ), 'extension_locked' );
						self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $phar );
			self::send_json_error( array( 'message' => sprintf( __( 'Failed to parse tar archive: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
		}

		$free_space = @disk_free_space( $resolved_dest );
		if ( false !== $free_space && $free_space > 0 ) {
			$required_space = (int) ( $total_uncompressed * 1.1 );
			if ( $free_space < $required_space ) {
				unset( $phar );
				self::send_json_error(
					array(
						/* translators: 1: required space, 2: available space */
						'message' => sprintf( __( 'Insufficient disk space on server. Required: %1$s, Available: %2$s.', 'wpcodely-image-optimizer' ), size_format( $required_space ), size_format( $free_space ) ),
					),
					400
				);
			}
		}

		$classify_path = function ( string $target_path ) use ( $resolved_dest ): string {
			$norm_target = str_replace( '\\', '/', $target_path );
			$segments    = explode( '/', $norm_target );
			if ( in_array( '.git', $segments, true ) ) {
				return 'always_skip';
			}

			$basename      = strtolower( basename( $target_path ) );
			$default_names = array( 'wp-config.php', '.htaccess', 'web.config', '.user.ini' );
			$prot_filtered = apply_filters( 'pixgoo_fm_unzip_protected_names', $default_names );
			$prot_list     = is_array( $prot_filtered ) ? array_map( 'strtolower', $prot_filtered ) : $default_names;

			if ( in_array( $basename, $prot_list, true ) || 0 === strpos( $basename, '.env' ) ) {
				return 'protect_if_exists';
			}

			if ( in_array( $basename, array( 'index.php', 'index.html', 'index.htm' ), true ) ) {
				$parent_dir       = dirname( $target_path );
				$norm_parent      = function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $parent_dir ) ) : trailingslashit( str_replace( '\\', '/', $parent_dir ) );
				$parent_real      = realpath( $parent_dir );
				$norm_parent_real = false !== $parent_real
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) $parent_real ) ) : trailingslashit( str_replace( '\\', '/', (string) $parent_real ) ) )
					: $norm_parent;

				$norm_abspath = defined( 'ABSPATH' )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( ABSPATH ) ) : trailingslashit( str_replace( '\\', '/', ABSPATH ) ) )
					: '';
				$abspath_real = ( defined( 'ABSPATH' ) && false !== realpath( ABSPATH ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( ABSPATH ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( ABSPATH ) ) ) )
					: $norm_abspath;

				$fm_root      = method_exists( 'PixGoo_FM_Security', 'get_root' ) ? PixGoo_FM_Security::get_root() : '';
				$norm_fm_root = ! empty( $fm_root )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $fm_root ) ) : trailingslashit( str_replace( '\\', '/', $fm_root ) ) )
					: '';
				$fm_root_real = ( ! empty( $fm_root ) && false !== realpath( $fm_root ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( $fm_root ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( $fm_root ) ) ) )
					: $norm_fm_root;

				if (
					( ! empty( $norm_abspath ) && ( $norm_parent === $norm_abspath || $norm_parent_real === $norm_abspath || $norm_parent_real === $abspath_real ) ) ||
					( ! empty( $norm_fm_root ) && ( $norm_parent === $norm_fm_root || $norm_parent_real === $norm_fm_root || $norm_parent_real === $fm_root_real ) )
				) {
					return 'protect_if_exists';
				}
			}

			return 'normal';
		};

		// PREVIEW mode
		if ( $is_preview ) {
			$new_count                = 0;
			$conflict_count           = 0;
			$conflicts                = array();
			$conflict_details         = array();
			$protected_existing_count = 0;
			$blocked_count            = 0;

			try {
				foreach ( $iterator as $file ) {
					$pathname            = $file->getPathname();
					$normalized_pathname = str_replace( '\\', '/', $pathname );
					$prefix              = 'phar://' . str_replace( '\\', '/', $resolved_zip ) . '/';
					if ( 0 === strpos( $normalized_pathname, $prefix ) ) {
						$entry_name = substr( $pathname, strlen( $prefix ) );
					} else {
						$entry_name = substr( $pathname, 7 + strlen( $resolved_zip ) + 1 );
					}

					if ( $file->isDir() && '/' !== substr( $entry_name, -1 ) && '\\' !== substr( $entry_name, -1 ) ) {
						$entry_name .= '/';
					}

					if ( $file->isLink() || ( ! $file->isFile() && ! $file->isDir() ) ) {
						$blocked_count++;
						continue;
					}

					$dest_file    = $resolved_dest . '/' . $entry_name;
					$is_dir_entry = ( '/' === substr( $entry_name, -1 ) || '\\' === substr( $entry_name, -1 ) );

					if ( is_link( $dest_file ) ) {
						$blocked_count++;
						continue;
					}

					$classification = $classify_path( $dest_file );
					if ( 'always_skip' === $classification ) {
						continue;
					}

					if ( 'protect_if_exists' === $classification && file_exists( $dest_file ) ) {
						$protected_existing_count++;
						continue;
					}

					if ( $is_dir_entry ) {
						if ( is_file( $dest_file ) ) {
							$blocked_count++;
						} elseif ( ! file_exists( $dest_file ) ) {
							$new_count++;
						}
						continue;
					}

					if ( is_dir( $dest_file ) ) {
						$blocked_count++;
						continue;
					}

					if ( is_file( $dest_file ) ) {
						$conflict_count++;
						if ( count( $conflicts ) < 5001 ) {
							$conflicts[]                     = $entry_name;
							$conflict_details[ $entry_name ] = array(
								'exist_size'  => (int) ( @filesize( $dest_file ) ?: 0 ),
								'exist_mtime' => (int) ( @filemtime( $dest_file ) ?: time() ),
								'new_size'    => (int) $file->getSize(),
								'new_mtime'   => (int) $file->getMTime(),
							);
						}
					} else {
						$new_count++;
					}
				}
			} catch ( \Throwable $e ) {
				unset( $phar );
				self::send_json_error( array( 'message' => sprintf( __( 'Failed to read tar archive: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
			}

			unset( $phar );

			$preview_data = array(
				'preview'                  => true,
				'zip_path'                 => $zip_path,
				'destination'              => $destination,
				'total_entries'            => $entry_count,
				'new_count'                => $new_count,
				'conflict_count'           => $conflict_count,
				'conflicts'                => ( $conflict_count > 5000 ) ? array() : $conflicts,
				'conflict_details'         => ( $conflict_count > 5000 ) ? array() : $conflict_details,
				'protected_existing_count' => $protected_existing_count,
				'blocked_count'            => $blocked_count,
			);
			if ( $conflict_count > 5000 ) {
				$preview_data['too_many_conflicts'] = true;
			}

			self::send_json_success( $preview_data );
		}

		// 2nd Pass: Safely extract entries
		$raw_limit          = (int) ini_get( 'max_execution_time' );
		$is_unlimited       = ( 0 === $raw_limit );
		$time_budget        = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );
		$start_time         = microtime( true );
		$extracted_count    = 0;
		$skipped_count      = 0;
		$user_skipped_count = 0;
		$replaced_count     = 0;
		$renamed_count      = 0;
		$failed_count       = 0;
		$written_total      = 0;
		$protected_names    = array();

		$current_idx = 0;
		try {
			foreach ( $iterator as $file ) {
				if ( ( microtime( true ) - $start_time ) > $time_budget ) {
					unset( $phar );
					self::log( 'unzip_partial', $zip_path . ' -> ' . $destination );
					$partial_data = array(
						'zip_path'      => $zip_path,
						'destination'   => $destination,
						'file_count'    => $extracted_count,
						'total_entries' => $entry_count,
						'partial'       => true,
						'remaining'     => $entry_count - $current_idx,
						'message'       => sprintf(
							/* translators: 1: processed entries count, 2: total entries count */
							__( 'Extraction stopped because of the server time limit: %1$d of %2$d entries were processed. The remaining entries were not extracted.', 'wpcodely-image-optimizer' ),
							$current_idx,
							$entry_count
						),
					);
					if ( $skipped_count > 0 ) {
						$partial_data['skipped_count'] = $skipped_count;
					}
					if ( $failed_count > 0 ) {
						$partial_data['failed_count'] = $failed_count;
					}
					if ( $replaced_count > 0 ) {
						$partial_data['replaced_count'] = $replaced_count;
					}
					if ( $renamed_count > 0 ) {
						$partial_data['renamed_count'] = $renamed_count;
					}
					if ( $user_skipped_count > 0 ) {
						$partial_data['user_skipped_count'] = $user_skipped_count;
					}
					self::send_json_success( $partial_data );
				}

				$pathname            = $file->getPathname();
				$normalized_pathname = str_replace( '\\', '/', $pathname );
				$prefix              = 'phar://' . str_replace( '\\', '/', $resolved_zip ) . '/';
				if ( 0 === strpos( $normalized_pathname, $prefix ) ) {
					$entry_name = substr( $pathname, strlen( $prefix ) );
				} else {
					$entry_name = substr( $pathname, 7 + strlen( $resolved_zip ) + 1 );
				}

				if ( $file->isDir() && '/' !== substr( $entry_name, -1 ) && '\\' !== substr( $entry_name, -1 ) ) {
					$entry_name .= '/';
				}

				if ( $file->isLink() || ( ! $file->isFile() && ! $file->isDir() ) ) {
					$failed_count++;
					$current_idx++;
					continue;
				}

				$dest_file = $resolved_dest . '/' . $entry_name;

				if ( is_link( $dest_file ) ) {
					$failed_count++;
					$current_idx++;
					continue;
				}

				$classification = $classify_path( $dest_file );
				if ( 'always_skip' === $classification ) {
					$skipped_count++;
					$current_idx++;
					continue;
				}

				if ( 'protect_if_exists' === $classification && file_exists( $dest_file ) ) {
					$skipped_count++;
					if ( count( $protected_names ) < 2 ) {
						$protected_names[] = $entry_name;
					}
					$current_idx++;
					continue;
				}

				if ( '/' === substr( $entry_name, -1 ) || '\\' === substr( $entry_name, -1 ) ) {
					if ( is_file( $dest_file ) ) {
						$failed_count++;
						$current_idx++;
						continue;
					}
					if ( ! file_exists( $dest_file ) ) {
						wp_mkdir_p( $dest_file );
					}
					$current_idx++;
					continue;
				}

				if ( is_dir( $dest_file ) ) {
					$failed_count++;
					$current_idx++;
					continue;
				}

				$parent_dir = dirname( $dest_file );
				if ( ! file_exists( $parent_dir ) ) {
					wp_mkdir_p( $parent_dir );
				}

				$target_exists = file_exists( $dest_file );
				$action        = 'create';
				$write_target  = $dest_file;
				$is_replace    = false;

				if ( $target_exists ) {
					$action = isset( $overrides[ $entry_name ] ) ? $overrides[ $entry_name ] : $default_action;
					if ( 'skip' === $action ) {
						$user_skipped_count++;
						$current_idx++;
						continue;
					} elseif ( 'rename' === $action ) {
						$base_name = pathinfo( $dest_file, PATHINFO_FILENAME );
						$ext       = pathinfo( $dest_file, PATHINFO_EXTENSION );
						$found     = false;
						for ( $try = 1; $try <= 1000; $try++ ) {
							$candidate_name = ( '' !== $ext ) ? "{$base_name} ({$try}).{$ext}" : "{$base_name} ({$try})";
							$candidate_path = $parent_dir . '/' . $candidate_name;
							if ( ! file_exists( $candidate_path ) ) {
								$write_target = $candidate_path;
								$found        = true;
								break;
							}
						}
						if ( ! $found ) {
							$failed_count++;
							$current_idx++;
							continue;
						}
					} elseif ( 'replace' === $action ) {
						$token        = function_exists( 'wp_generate_password' ) ? wp_generate_password( 8, false ) : bin2hex( random_bytes( 4 ) );
						$write_target = $dest_file . '.pixgoo-tmp-' . $token;
						$is_replace   = true;
					} else {
						$user_skipped_count++;
						$current_idx++;
						continue;
					}
				}

				$entry_phar_url = 'phar://' . str_replace( '\\', '/', $resolved_zip ) . '/' . $entry_name;
				$fp_in          = @fopen( $entry_phar_url, 'rb' );
				if ( $fp_in ) {
					$fp_out = @fopen( $write_target, 'wb' );
					if ( $fp_out ) {
						$write_error   = false;
						$size_exceeded = false;

						while ( ! feof( $fp_in ) ) {
							$chunk = fread( $fp_in, 1048576 );
							if ( false === $chunk ) {
								$write_error = true;
								break;
							}
							$chunk_len = strlen( $chunk );
							if ( 0 === $chunk_len ) {
								break;
							}

							$written_total += $chunk_len;
							if ( $written_total > $max_bytes ) {
								$size_exceeded = true;
								break;
							}

							$bytes_written = fwrite( $fp_out, $chunk );
							if ( false === $bytes_written || $bytes_written < $chunk_len ) {
								$write_error = true;
								break;
							}
						}

						fclose( $fp_out );
						fclose( $fp_in );

						if ( $size_exceeded ) {
							wp_delete_file( $write_target );
							unset( $phar );
							self::send_json_error(
								array(
									/* translators: 1: maximum size limit, 2: extracted count */
									'message' => sprintf( __( 'Extraction stopped: the archive expands to more than the size limit of %1$s. %2$d file(s) were already extracted.', 'wpcodely-image-optimizer' ), size_format( $max_bytes ), $extracted_count ),
								),
								400
							);
						}

						if ( $write_error ) {
							wp_delete_file( $write_target );
							unset( $phar );
							self::send_json_error(
								array(
									/* translators: %d: extracted count */
									'message' => sprintf( __( 'Write error while extracting (disk full or permission problem). %d file(s) were already extracted.', 'wpcodely-image-optimizer' ), $extracted_count ),
								),
								500
							);
						}

						if ( $is_replace ) {
							$renamed = @rename( $write_target, $dest_file );
							if ( ! $renamed ) {
								wp_delete_file( $write_target );
								$failed_count++;
							} else {
								$replaced_count++;
								$extracted_count++;
							}
						} elseif ( 'rename' === $action ) {
							$renamed_count++;
							$extracted_count++;
						} else {
							$extracted_count++;
						}
					} else {
						fclose( $fp_in );
						$failed_count++;
					}
				} else {
					$failed_count++;
				}

				$current_idx++;
			}
		} catch ( \Throwable $e ) {
			unset( $phar );
			self::send_json_error( array( 'message' => sprintf( __( 'Error during tar extraction: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
		}

		unset( $phar );

		self::log( 'unzip', $zip_path . ' -> ' . $destination );
		if ( $replaced_count > 0 || $renamed_count > 0 ) {
			self::log( 'unzip_replace', sprintf( '%s -> %s (%d replaced, %d renamed)', $zip_path, $destination, $replaced_count, $renamed_count ) );
		}

		$extra_parts = array();
		if ( $replaced_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: replaced files count */
				__( '%d replaced', 'wpcodely-image-optimizer' ),
				$replaced_count
			);
		}
		if ( $renamed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: renamed files count */
				__( '%d renamed', 'wpcodely-image-optimizer' ),
				$renamed_count
			);
		}
		if ( $user_skipped_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: user skipped files count */
				__( '%d skipped', 'wpcodely-image-optimizer' ),
				$user_skipped_count
			);
		}
		if ( $skipped_count > 0 ) {
			if ( ! empty( $protected_names ) ) {
				$safe_prot_names = implode( ', ', array_map( $format_safe_name, $protected_names ) );
				$extra_parts[]   = sprintf(
					/* translators: 1: total protected files count, 2: protected file names */
					__( '%1$d protected file(s) were not replaced (%2$s)', 'wpcodely-image-optimizer' ),
					$skipped_count,
					$safe_prot_names
				);
			} else {
				$extra_parts[] = sprintf(
					/* translators: %d: total protected files count */
					__( '%d protected file(s) were not replaced', 'wpcodely-image-optimizer' ),
					$skipped_count
				);
			}
		}
		if ( $failed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: failed files count */
				__( '%d failed', 'wpcodely-image-optimizer' ),
				$failed_count
			);
		}

		if ( empty( $extra_parts ) ) {
			$success_message = sprintf( __( 'Extracted %d file(s) successfully.', 'wpcodely-image-optimizer' ), $extracted_count );
		} else {
			$success_message = sprintf( __( 'Extracted %d file(s).', 'wpcodely-image-optimizer' ), $extracted_count ) . ' ' . implode( ', ', $extra_parts ) . '.';
		}

		$response_data = array(
			'zip_path'      => $zip_path,
			'destination'   => $destination,
			'file_count'    => $extracted_count,
			'total_entries' => $entry_count,
			'message'       => $success_message,
		);

		if ( $skipped_count > 0 ) {
			$response_data['skipped_count'] = $skipped_count;
		}
		if ( $failed_count > 0 ) {
			$response_data['failed_count'] = $failed_count;
		}
		if ( $replaced_count > 0 ) {
			$response_data['replaced_count'] = $replaced_count;
		}
		if ( $renamed_count > 0 ) {
			$response_data['renamed_count'] = $renamed_count;
		}
		if ( $user_skipped_count > 0 ) {
			$response_data['user_skipped_count'] = $user_skipped_count;
		}

		self::send_json_success( $response_data );
	}

	/**
	 * Helper: handle_decompress_single (Decompress a single .gz or .bz2 file)
	 */
	private static function handle_decompress_single( string $resolved_source, string $resolved_dest, string $zip_path, string $destination, bool $is_preview, string $default_action, array $overrides ): void {
		$format_safe_name = function ( string $name ): string {
			$clean = strip_tags( $name );
			$clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $clean );
			if ( function_exists( 'mb_substr' ) ) {
				$clean = mb_substr( $clean, 0, 80 );
			} else {
				$clean = substr( $clean, 0, 80 );
			}
			return esc_html( $clean );
		};

		$resolved_lower = strtolower( $resolved_source );
		$format         = ( substr( $resolved_lower, -4 ) === '.bz2' ) ? 'bz2' : 'gz';

		$supported = PixGoo_FM_Core::get_supported_archive_formats();
		if ( empty( $supported[ $format ] ) ) {
			self::send_json_error( array( 'message' => sprintf( __( 'The archive format %s is not supported on this server.', 'wpcodely-image-optimizer' ), $format ) ), 400 );
		}

		$source_basename = basename( $resolved_source );
		if ( 'bz2' === $format && substr( strtolower( $source_basename ), -4 ) === '.bz2' ) {
			$output_basename = substr( $source_basename, 0, -4 );
		} elseif ( 'gz' === $format && substr( strtolower( $source_basename ), -3 ) === '.gz' ) {
			$output_basename = substr( $source_basename, 0, -3 );
		} else {
			$output_basename = $source_basename;
		}

		if ( empty( $output_basename ) ) {
			$output_basename = 'uncompressed_file';
		}

		$target_path = $resolved_dest . '/' . $output_basename;

		// Extension lock for the file that will be created (non-administrators), same rule as ZIP extraction.
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) && PixGoo_FM_Security::is_extension_locked( $output_basename ) ) {
			self::log_denied( 'unzip', $output_basename, 'extension_locked' );
			self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
			return;
		}

		$classify_path = function ( string $target_path ) use ( $resolved_dest ): string {
			$norm_target = str_replace( '\\', '/', $target_path );
			$segments    = explode( '/', $norm_target );
			if ( in_array( '.git', $segments, true ) ) {
				return 'always_skip';
			}

			$basename      = strtolower( basename( $target_path ) );
			$default_names = array( 'wp-config.php', '.htaccess', 'web.config', '.user.ini' );
			$prot_filtered = apply_filters( 'pixgoo_fm_unzip_protected_names', $default_names );
			$prot_list     = is_array( $prot_filtered ) ? array_map( 'strtolower', $prot_filtered ) : $default_names;

			if ( in_array( $basename, $prot_list, true ) || 0 === strpos( $basename, '.env' ) ) {
				return 'protect_if_exists';
			}

			if ( in_array( $basename, array( 'index.php', 'index.html', 'index.htm' ), true ) ) {
				$parent_dir       = dirname( $target_path );
				$norm_parent      = function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $parent_dir ) ) : trailingslashit( str_replace( '\\', '/', $parent_dir ) );
				$parent_real      = realpath( $parent_dir );
				$norm_parent_real = false !== $parent_real
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) $parent_real ) ) : trailingslashit( str_replace( '\\', '/', (string) $parent_real ) ) )
					: $norm_parent;

				$norm_abspath = defined( 'ABSPATH' )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( ABSPATH ) ) : trailingslashit( str_replace( '\\', '/', ABSPATH ) ) )
					: '';
				$abspath_real = ( defined( 'ABSPATH' ) && false !== realpath( ABSPATH ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( ABSPATH ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( ABSPATH ) ) ) )
					: $norm_abspath;

				$fm_root      = method_exists( 'PixGoo_FM_Security', 'get_root' ) ? PixGoo_FM_Security::get_root() : '';
				$norm_fm_root = ! empty( $fm_root )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( $fm_root ) ) : trailingslashit( str_replace( '\\', '/', $fm_root ) ) )
					: '';
				$fm_root_real = ( ! empty( $fm_root ) && false !== realpath( $fm_root ) )
					? ( function_exists( 'wp_normalize_path' ) ? trailingslashit( wp_normalize_path( (string) realpath( $fm_root ) ) ) : trailingslashit( str_replace( '\\', '/', (string) realpath( $fm_root ) ) ) )
					: $norm_fm_root;

				if (
					( ! empty( $norm_abspath ) && ( $norm_parent === $norm_abspath || $norm_parent_real === $norm_abspath || $norm_parent_real === $abspath_real ) ) ||
					( ! empty( $norm_fm_root ) && ( $norm_parent === $norm_fm_root || $norm_parent_real === $norm_fm_root || $norm_parent_real === $fm_root_real ) )
				) {
					return 'protect_if_exists';
				}
			}

			return 'normal';
		};

		if ( $is_preview ) {
			$new_count                = 0;
			$conflict_count           = 0;
			$conflicts                = array();
			$conflict_details         = array();
			$protected_existing_count = 0;
			$blocked_count            = 0;

			$classification = $classify_path( $target_path );
			if ( is_link( $target_path ) || 'always_skip' === $classification ) {
				$blocked_count = 1;
			} elseif ( 'protect_if_exists' === $classification && file_exists( $target_path ) ) {
				$protected_existing_count = 1;
			} elseif ( file_exists( $target_path ) ) {
				$conflict_count                       = 1;
				$conflicts[]                          = $output_basename;
				$conflict_details[ $output_basename ] = array(
					'exist_size'  => (int) @filesize( $target_path ),
					'exist_mtime' => (int) @filemtime( $target_path ),
					'new_size'    => 0,
					'new_mtime'   => (int) @filemtime( $resolved_source ),
				);
			} else {
				$new_count = 1;
			}

			self::send_json_success(
				array(
					'preview'                  => true,
					'zip_path'                 => $zip_path,
					'destination'              => $destination,
					'total_entries'            => 1,
					'new_count'                => $new_count,
					'conflict_count'           => $conflict_count,
					'conflicts'                => $conflicts,
					'conflict_details'         => $conflict_details,
					'protected_existing_count' => $protected_existing_count,
					'blocked_count'            => $blocked_count,
				)
			);
		}

		$max_bytes   = apply_filters( 'pixgoo_fm_unzip_max_bytes', 1 * 1024 * 1024 * 1024 );
		$source_size = @filesize( $resolved_source ) ?: 0;
		$free_space  = @disk_free_space( $resolved_dest );
		if ( false !== $free_space && $free_space > 0 ) {
			$required_space = (int) ( $source_size * 1.1 );
			if ( $free_space < $required_space ) {
				self::send_json_error(
					array(
						/* translators: 1: required space, 2: available space */
						'message' => sprintf( __( 'Insufficient disk space on server. Required: %1$s, Available: %2$s.', 'wpcodely-image-optimizer' ), size_format( $required_space ), size_format( $free_space ) ),
					),
					400
				);
			}
		}

		$extracted_count    = 0;
		$skipped_count      = 0;
		$failed_count       = 0;
		$replaced_count     = 0;
		$renamed_count      = 0;
		$user_skipped_count = 0;
		$protected_names    = array();

		$classification = $classify_path( $target_path );
		if ( is_link( $target_path ) || 'always_skip' === $classification ) {
			$skipped_count     = 1;
			$protected_names[] = $output_basename;
		} elseif ( 'protect_if_exists' === $classification && file_exists( $target_path ) ) {
			$skipped_count     = 1;
			$protected_names[] = $output_basename;
		} else {
			$final_write_path = $target_path;
			$action_to_take   = 'write';

			if ( file_exists( $target_path ) ) {
				$user_action = isset( $overrides[ $output_basename ] ) ? $overrides[ $output_basename ] : $default_action;
				if ( 'skip' === $user_action ) {
					$user_skipped_count = 1;
					$action_to_take     = 'skip';
				} elseif ( 'rename' === $user_action ) {
					$unique           = PixGoo_FM_Core::get_unique_destination_path( $target_path, $resolved_dest );
					$final_write_path = $unique['path'];
					$renamed_count    = 1;
					$action_to_take   = 'write';
				} elseif ( 'replace' === $user_action ) {
					$replaced_count = 1;
					$action_to_take = 'write';
				}
			}

			if ( 'write' === $action_to_take ) {
				$tmp_out            = $final_write_path . '.tmp.' . uniqid();
				$in_fp              = null;
				$out_fp             = null;
				$total_decompressed = 0;

				try {
					if ( 'gz' === $format ) {
						if ( ! function_exists( 'gzopen' ) ) {
							throw new \Exception( __( 'PHP gzopen function is not available on this server.', 'wpcodely-image-optimizer' ) );
						}
						$in_fp = @gzopen( $resolved_source, 'rb' );
					} elseif ( 'bz2' === $format ) {
						if ( ! function_exists( 'bzopen' ) ) {
							throw new \Exception( __( 'PHP bzopen function is not available on this server.', 'wpcodely-image-optimizer' ) );
						}
						$in_fp = @bzopen( $resolved_source, 'r' );
					} else {
						throw new \Exception( __( 'Unsupported compression format.', 'wpcodely-image-optimizer' ) );
					}

					if ( ! $in_fp ) {
						throw new \Exception( __( 'Failed to open source archive for reading.', 'wpcodely-image-optimizer' ) );
					}

					$out_fp = @fopen( $tmp_out, 'wb' );
					if ( ! $out_fp ) {
						throw new \Exception( __( 'Failed to open target file for writing.', 'wpcodely-image-optimizer' ) );
					}

					$chunk_size = 1048576; // 1 MB
					while ( true ) {
						if ( 'gz' === $format ) {
							if ( gzeof( $in_fp ) ) {
								break;
							}
							$buffer = gzread( $in_fp, $chunk_size );
						} else {
							$buffer = bzread( $in_fp, $chunk_size );
						}

						if ( false === $buffer ) {
							throw new \Exception( __( 'Error reading compressed data from archive.', 'wpcodely-image-optimizer' ) );
						}

						if ( '' === $buffer || 0 === strlen( $buffer ) ) {
							break;
						}

						$bytes_written = fwrite( $out_fp, $buffer );
						if ( false === $bytes_written ) {
							throw new \Exception( __( 'Error writing decompressed data to target file.', 'wpcodely-image-optimizer' ) );
						}

						$total_decompressed += $bytes_written;
						if ( $total_decompressed > $max_bytes ) {
							throw new \Exception( sprintf( __( 'Archive is more than the maximum extraction size limit of %s.', 'wpcodely-image-optimizer' ), size_format( $max_bytes ) ) );
						}
					}

					fclose( $out_fp );
					$out_fp = null;

					if ( 'gz' === $format ) {
						gzclose( $in_fp );
					} else {
						bzclose( $in_fp );
					}
					$in_fp = null;

					if ( ! @rename( $tmp_out, $final_write_path ) ) {
						if ( ! @copy( $tmp_out, $final_write_path ) ) {
							throw new \Exception( __( 'Failed to save decompressed file to destination.', 'wpcodely-image-optimizer' ) );
						}
						wp_delete_file( $tmp_out );
					}

					$extracted_count = 1;

				} catch ( \Throwable $e ) {
					if ( $out_fp ) {
						@fclose( $out_fp );
					}
					if ( $in_fp ) {
						if ( 'gz' === $format && function_exists( 'gzclose' ) ) {
							@gzclose( $in_fp );
						} elseif ( 'bz2' === $format && function_exists( 'bzclose' ) ) {
							@bzclose( $in_fp );
						}
					}
					if ( file_exists( $tmp_out ) ) {
						wp_delete_file( $tmp_out );
					}
					self::send_json_error( array( 'message' => sprintf( __( 'Decompression failed: %s', 'wpcodely-image-optimizer' ), $e->getMessage() ) ), 500 );
				}
			}
		}

		self::log( 'unzip', $zip_path . ' -> ' . $destination );
		if ( $replaced_count > 0 || $renamed_count > 0 ) {
			self::log( 'unzip_replace', sprintf( '%s -> %s (%d replaced, %d renamed)', $zip_path, $destination, $replaced_count, $renamed_count ) );
		}

		$extra_parts = array();
		if ( $replaced_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: replaced files count */
				__( '%d replaced', 'wpcodely-image-optimizer' ),
				$replaced_count
			);
		}
		if ( $renamed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: renamed files count */
				__( '%d renamed', 'wpcodely-image-optimizer' ),
				$renamed_count
			);
		}
		if ( $user_skipped_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: user skipped files count */
				__( '%d skipped', 'wpcodely-image-optimizer' ),
				$user_skipped_count
			);
		}
		if ( $skipped_count > 0 ) {
			if ( ! empty( $protected_names ) ) {
				$safe_prot_names = implode( ', ', array_map( $format_safe_name, $protected_names ) );
				$extra_parts[]   = sprintf(
					/* translators: 1: total protected files count, 2: protected file names */
					__( '%1$d protected file(s) were not replaced (%2$s)', 'wpcodely-image-optimizer' ),
					$skipped_count,
					$safe_prot_names
				);
			} else {
				$extra_parts[] = sprintf(
					/* translators: %d: total protected files count */
					__( '%d protected file(s) were not replaced', 'wpcodely-image-optimizer' ),
					$skipped_count
				);
			}
		}
		if ( $failed_count > 0 ) {
			$extra_parts[] = sprintf(
				/* translators: %d: failed files count */
				__( '%d failed', 'wpcodely-image-optimizer' ),
				$failed_count
			);
		}

		if ( empty( $extra_parts ) ) {
			$success_message = sprintf( __( 'Extracted %d file(s) successfully.', 'wpcodely-image-optimizer' ), $extracted_count );
		} else {
			$success_message = sprintf( __( 'Extracted %d file(s).', 'wpcodely-image-optimizer' ), $extracted_count ) . ' ' . implode( ', ', $extra_parts ) . '.';
		}

		$response_data = array(
			'zip_path'      => $zip_path,
			'destination'   => $destination,
			'file_count'    => $extracted_count,
			'total_entries' => 1,
			'message'       => $success_message,
		);

		if ( $skipped_count > 0 ) {
			$response_data['skipped_count'] = $skipped_count;
		}
		if ( $failed_count > 0 ) {
			$response_data['failed_count'] = $failed_count;
		}
		if ( $replaced_count > 0 ) {
			$response_data['replaced_count'] = $replaced_count;
		}
		if ( $renamed_count > 0 ) {
			$response_data['renamed_count'] = $renamed_count;
		}
		if ( $user_skipped_count > 0 ) {
			$response_data['user_skipped_count'] = $user_skipped_count;
		}

		self::send_json_success( $response_data );
	}

	/**
	 * Handler: pixgoo_fm_duplicate
	 */
	public static function handle_duplicate(): void {
		self::verify_security( true );

		$path = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';

		self::enforce_operation_allowed( 'duplicate', 'duplicate', $path, __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );
		if ( empty( $path ) ) {
			self::send_json_error( array( 'message' => __( 'Item path is required for duplication.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );
		$item_name = basename( $norm_path );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Containing folder and item cloaking check
			if ( PixGoo_FM_Security::is_path_cloaked( $clean_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_path ) ) {
				self::log_denied( 'duplicate', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level on containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'edit' ) ) {
				self::log_denied( 'duplicate', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Item does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			if ( PixGoo_FM_Security::is_extension_locked( $item_name ) ) {
				self::log_denied( 'duplicate', $item_name, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		$result = PixGoo_FM_Core::duplicate( $path );

		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'duplicate', $path . ' -> ' . $result['new_name'] );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_save_settings (Save root scope setting)
	 */
	public static function handle_save_settings(): void {
		self::verify_security( true );

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'save_settings', '(admin endpoint)', 'not_admin' );
			self::send_json_error( array( 'message' => __( 'You do not have permission to change File Manager settings.', 'wpcodely-image-optimizer' ) ), 403 );
			return;
		}

		$scope        = isset( $_POST['root_scope'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['root_scope'] ) ) : 'wp-content';
		$confirmation = isset( $_POST['confirmation'] ) ? trim( wp_unslash( (string) $_POST['confirmation'] ) ) : '';

		if ( 'full' === $scope || 'public_html' === $scope ) {
			if ( 'I UNDERSTAND THE RISK' !== $confirmation ) {
				self::send_json_error(
					array(
						'message' => __( 'To enable Full public_html access, you must type "I UNDERSTAND THE RISK" to confirm.', 'wpcodely-image-optimizer' ),
						'code'    => 'confirmation_required',
					),
					400
				);
			}
			update_option( 'pixgoo_fm_root_scope', 'public_html' );
		} else {
			update_option( 'pixgoo_fm_root_scope', 'wp-content' );
		}

		self::log( 'save_settings', 'root_scope -> ' . get_option( 'pixgoo_fm_root_scope' ) );
		self::send_json_success(
			array(
				'message'    => __( 'Settings saved successfully.', 'wpcodely-image-optimizer' ),
				'root_scope' => get_option( 'pixgoo_fm_root_scope' ),
				'root_path'  => PixGoo_FM_Security::get_root(),
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_save_code_editor_settings (Save code editor preferences)
	 *
	 * Gated by manage_options only. Validates each incoming value against
	 * allowed enum sets and clamps font_size to 10-24.
	 */
	public static function handle_save_code_editor_settings(): void {

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'save_code_editor_settings', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage settings.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) ) {
			self::log_denied( 'save_code_editor_settings', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		$allowed_themes    = array( 'light', 'dark', 'monokai', 'dracula', 'solarized' );
		$allowed_tab_sizes = array( '2', '4', 'tab' );

		$raw_theme        = isset( $_POST['theme'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['theme'] ) ) : 'dark';
		$raw_fullscreen   = isset( $_POST['fullscreen'] ) ? $_POST['fullscreen'] : false;
		$raw_font_size    = isset( $_POST['font_size'] ) ? (int) $_POST['font_size'] : 14;
		$raw_tab_size     = isset( $_POST['tab_size'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['tab_size'] ) ) : '4';
		$raw_code_folding = isset( $_POST['code_folding'] ) ? $_POST['code_folding'] : true;

		if ( ! in_array( $raw_theme, $allowed_themes, true ) ) {
			self::send_json_error(
				array(
					'message' => sprintf( __( 'Invalid editor theme "%s".', 'wpcodely-image-optimizer' ), $raw_theme ),
					'code'    => 'invalid_theme',
				),
				400
			);
		}

		if ( ! in_array( $raw_tab_size, $allowed_tab_sizes, true ) ) {
			self::send_json_error(
				array(
					'message' => sprintf( __( 'Invalid tab size "%s".', 'wpcodely-image-optimizer' ), $raw_tab_size ),
					'code'    => 'invalid_tab_size',
				),
				400
			);
		}

		// Clamp font size to 10-24
		$font_size = max( 10, min( 24, $raw_font_size ) );

		// Sanitize booleans
		$fullscreen   = filter_var( $raw_fullscreen, FILTER_VALIDATE_BOOLEAN );
		$code_folding = filter_var( $raw_code_folding, FILTER_VALIDATE_BOOLEAN );

		$sanitized_settings = array(
			'theme'        => $raw_theme,
			'fullscreen'   => $fullscreen,
			'font_size'    => $font_size,
			'tab_size'     => $raw_tab_size,
			'code_folding' => $code_folding,
		);

		update_option( 'pixgoo_fm_code_editor_settings', $sanitized_settings );

		self::log( 'save_code_editor_settings', 'theme: ' . $raw_theme );

		self::send_json_success(
			array(
				'message'  => __( 'Code editor settings saved successfully.', 'wpcodely-image-optimizer' ),
				'settings' => $sanitized_settings,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_get_logs (Fetch paginated File Manager activity logs)
	 */
	public static function handle_get_logs(): void {
		self::verify_security( false );

		// Restrict entire audit logs endpoint strictly to administrators with manage_options
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			self::send_json_error(
				array(
					'message' => __( 'Access denied: You do not have sufficient administrative permissions to view audit logs.', 'wpcodely-image-optimizer' ),
					'code'    => 'insufficient_permissions',
				),
				403
			);
			return;
		}

		$page          = isset( $_REQUEST['page'] ) ? max( 1, (int) $_REQUEST['page'] ) : 1;
		$per_page      = isset( $_REQUEST['per_page'] ) ? max( 1, min( 500, (int) $_REQUEST['per_page'] ) ) : 20;
		$filter_action = isset( $_REQUEST['filter_action'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['filter_action'] ) ) : null;
		
		$filters = array();
		if ( isset( $_REQUEST['user'] ) && '' !== trim( (string) $_REQUEST['user'] ) ) {
			$filters['user'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['user'] ) );
		}
		if ( isset( $_REQUEST['date_start'] ) && '' !== trim( (string) $_REQUEST['date_start'] ) ) {
			$filters['date_start'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['date_start'] ) );
		}
		if ( isset( $_REQUEST['date_end'] ) && '' !== trim( (string) $_REQUEST['date_end'] ) ) {
			$filters['date_end'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['date_end'] ) );
		}
		if ( isset( $_REQUEST['search'] ) && '' !== trim( (string) $_REQUEST['search'] ) ) {
			$filters['search'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['search'] ) );
		}

		$result = PixGoo_FM_Logger::get_logs( $page, $per_page, $filter_action, $filters );

		self::send_json_success( $result );
	}

	/**
	 * Handles AJAX request for recursive global file/folder search.
	 *
	 * Verifies capability and nonce, checks search rate limit, sanitizes inputs,
	 * and returns matched items from PixGoo_FM_Core::search_files().
	 *
	 * @return void
	 */
	public static function handle_search(): void {
		self::verify_security( false );

		self::enforce_operation_allowed( 'search', 'search', '', __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) );

		if ( ! PixGoo_FM_Security::check_search_rate_limit() ) {
			self::send_json_error(
				array(
					'message' => __( 'Search rate limit reached. Please wait a moment before searching again.', 'wpcodely-image-optimizer' ),
					'code'    => 'search_rate_limit_exceeded',
				),
				429
			);
		}

		$query = isset( $_REQUEST['query'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['query'] ) ) : '';
		if ( '' === trim( $query ) ) {
			self::send_json_error(
				array(
					'message' => __( 'Search keyword cannot be empty.', 'wpcodely-image-optimizer' ),
					'code'    => 'empty_query',
				),
				400
			);
		}

		$start_path  = isset( $_REQUEST['start_path'] ) ? self::clean_path_input( $_REQUEST['start_path'] ) : '';
		$type_filter = isset( $_REQUEST['type_filter'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['type_filter'] ) ) : 'all';

		$norm_start  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $start_path ) : str_replace( '\\', '/', $start_path );
		$clean_start = trim( $norm_start, '/' );

		// ACL enforcement: If a specific start_path was requested by non-admin, verify view access or ancestor status
		if ( '' !== $clean_start && function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_start, 'view' ) ) {
				$allowed_roots = PixGoo_FM_Security::get_user_allowed_folders();
				$is_ancestor   = false;
				foreach ( $allowed_roots as $allowed_root ) {
					if ( '' !== $allowed_root && 0 === strpos( $allowed_root, $clean_start . '/' ) ) {
						$is_ancestor = true;
						break;
					}
				}
				if ( ! $is_ancestor ) {
					self::log_denied( 'search', $clean_start, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
			}

			if ( PixGoo_FM_Security::is_path_cloaked( $clean_start ) ) {
				self::log_denied( 'search', $clean_start, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$options = array(
			'type_filter' => $type_filter,
			'max_results' => 200,
			'timeout'     => 6.0,
			'max_depth'   => 15,
		);

		$result = PixGoo_FM_Core::search_files( $query, $start_path, $options );

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 500;
			self::send_json_error(
				array(
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				),
				$status
			);
		}

		// ACL enforcement: Filter search RESULTS after querying so any path the user lacks 'view' permission for is removed
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) && is_array( $result ) && ! empty( $result['items'] ) ) {
			$filtered_items = array();
			foreach ( $result['items'] as $item ) {
				$item_path   = $item['path'] ?? '';
				$norm_item   = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $item_path ) : str_replace( '\\', '/', $item_path );
				$clean_item  = trim( $norm_item, '/' );
				$folder_path = ( ( $item['type'] ?? '' ) === 'folder' ) ? $clean_item : trim( dirname( $norm_item ), '/.' );

				// Drop if item itself or containing folder is cloaked
				if ( PixGoo_FM_Security::is_path_cloaked( $clean_item ) || PixGoo_FM_Security::is_path_cloaked( $folder_path ) ) {
					continue;
				}

				if ( PixGoo_FM_Security::check_folder_permission( $folder_path, 'view' ) ) {
					$filtered_items[] = $item;
				}
			}

			$result['items'] = array_values( $filtered_items );
			$result['total'] = count( $result['items'] );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_get_job_status
	 */
	public static function handle_get_job_status(): void {
		self::verify_security();

		$job_id = isset( $_REQUEST['job_id'] ) ? (int) $_REQUEST['job_id'] : 0;
		if ( $job_id <= 0 ) {
			self::send_json_error( array( 'message' => __( 'Invalid job ID.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		if ( ! class_exists( 'PixGoo_FM_Background_Jobs' ) ) {
			self::send_json_error( array( 'message' => __( 'Background jobs handler not available.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		// Only the person who started the job (or an administrator) may see it.
		if ( ! current_user_can( 'manage_options' ) && PixGoo_FM_Background_Jobs::get_job_owner_id( $job_id ) !== (int) get_current_user_id() ) {
			self::log_denied( 'get_job_status', 'job:' . $job_id, 'not_owner' );
			self::send_json_error( array( 'message' => __( 'Job not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		// Step 3: Client-polling fallback driver
		// If real cron/loopback isn't advancing progress (no progress in 4-6 seconds),
		// this poll request triggers a chunk-processing tick directly server-side,
		// turning the active browser tab into a fallback execution engine.
		PixGoo_FM_Background_Jobs::maybe_fallback_driver( $job_id );

		$status = PixGoo_FM_Background_Jobs::get_job_status( $job_id );
		if ( ! $status ) {
			self::send_json_error( array( 'message' => __( 'Job not found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		self::send_json_success( $status );
	}

	/**
	 * Handler: pixgoo_fm_get_active_jobs
	 *
	 * Returns active background jobs ('queued', 'building_manifest', 'processing') for resumption on page load.
	 */
	public static function handle_get_active_jobs(): void {
		self::verify_security( false );

		if ( ! class_exists( 'PixGoo_FM_Background_Jobs' ) ) {
			self::send_json_success( array( 'jobs' => array() ) );
		}

		$jobs = PixGoo_FM_Background_Jobs::get_active_jobs_for_user();
		self::send_json_success( array( 'jobs' => $jobs ) );
	}

	/**
	 * Handler: pixgoo_fm_get_file_hash
	 */
	public static function handle_get_file_hash(): void {
		self::verify_security();

		$path = isset( $_REQUEST['path'] ) ? self::clean_path_input( $_REQUEST['path'] ) : '';

		self::enforce_operation_allowed( 'info', 'get_file_hash', $path, __( 'File does not exist or invalid path.', 'wpcodely-image-optimizer' ) );

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways and folder permission ('view')
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'get_file_hash', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'File does not exist or invalid path.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'view' level for file's containing folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
				self::log_denied( 'get_file_hash', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'File does not exist or invalid path.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$resolved = PixGoo_FM_Security::resolve_path( $path );

		if ( false === $resolved || ! is_file( $resolved ) ) {
			self::send_json_error( array( 'message' => __( 'File does not exist or invalid path.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		if ( ! class_exists( 'PixGoo_Image_Hasher' ) ) {
			$hasher_file = dirname( __DIR__ ) . '/class-pixgoo-image-hasher.php';
			if ( file_exists( $hasher_file ) ) {
				require_once $hasher_file;
			}
		}

		if ( ! class_exists( 'PixGoo_Image_Hasher' ) ) {
			self::send_json_error( array( 'message' => __( 'Hasher class unavailable.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		$md5 = PixGoo_Image_Hasher::get_file_hash( $resolved );

		if ( ! $md5 ) {
			self::send_json_error( array( 'message' => __( 'Unable to compute file MD5 hash.', 'wpcodely-image-optimizer' ) ), 500 );
		}

		self::send_json_success( array( 'md5' => $md5 ) );
	}

	/**
	 * Handler: pixgoo_fm_get_thumbnails_batch
	 *
	 * Lazily generates missing thumbnails asynchronously without blocking main directory listing.
	 *
	 * @return void
	 */
	public static function handle_get_thumbnails_batch(): void {
		self::verify_security();

		$raw_paths = isset( $_POST['paths'] ) ? (array) $_POST['paths'] : array();

		// Non-admin security enforcement: All-or-nothing pre-flight check across all requested paths
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			foreach ( $raw_paths as $p ) {
				$rel_p     = sanitize_text_field( wp_unslash( (string) $p ) );
				$norm_p    = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $rel_p ) : str_replace( '\\', '/', $rel_p );
				$clean_dir = trim( dirname( $norm_p ), '/.' );

				// 1. Global Cloaked Pathways check
				if ( PixGoo_FM_Security::is_path_cloaked( $norm_p ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
					self::log_denied( 'get_thumbnails_batch', $norm_p, 'cloaked' );
					self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}

				// 2. Folder Permission check: require 'view' level for file's containing folder
				if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'view' ) ) {
					self::log_denied( 'get_thumbnails_batch', $norm_p, 'insufficient_permission' );
					self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
					return;
				}
			}
		}

		$results = array();

		foreach ( $raw_paths as $rel_path ) {
			$rel_path      = sanitize_text_field( wp_unslash( (string) $rel_path ) );
			$resolved_path = PixGoo_FM_Security::resolve_path( $rel_path );
			if ( false === $resolved_path || ! file_exists( $resolved_path ) ) {
				continue;
			}

			$extension = strtolower( pathinfo( $resolved_path, PATHINFO_EXTENSION ) );
			$thumb_url = PixGoo_FM_Core::get_or_create_cached_thumbnail( $resolved_path, $extension, true );

			if ( ! empty( $thumb_url ) ) {
				$results[] = array(
					'path'          => $rel_path,
					'thumbnail_url' => $thumb_url,
				);
			}
		}

		self::send_json_success( array( 'thumbnails' => $results ) );
	}

	/**
	 * Handler: pixgoo_fm_list_trash
	 *
	 * Returns paginated items from File System Trash manifest.json.
	 */
	public static function handle_list_trash(): void {
		self::verify_security( false );

		self::enforce_operation_allowed( 'trash', 'list_trash', '', __( 'Trash item does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		$page     = isset( $_POST['page'] ) ? max( 1, intval( $_POST['page'] ) ) : 1;
		$per_page = isset( $_POST['per_page'] ) ? max( 1, min( 200, intval( $_POST['per_page'] ) ) ) : 50;

		$result = PixGoo_FM_Core::get_file_trash_items( $page, $per_page );

		// Non-admin security enforcement: Filter trash items post-query
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) && is_array( $result ) && ! empty( $result['items'] ) ) {
			$filtered_items = array();
			foreach ( $result['items'] as $item ) {
				$orig_path   = $item['original_path'] ?? '';
				$norm_path   = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $orig_path ) : str_replace( '\\', '/', $orig_path );
				$folder_path = ( ! empty( $item['is_folder'] ) ) ? trim( $norm_path, '/' ) : trim( dirname( $norm_path ), '/.' );

				// Exclude if original path or its folder is globally cloaked
				if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $folder_path ) ) {
					continue;
				}

				// Exclude if user does not have 'view' permission for the original location
				if ( ! PixGoo_FM_Security::check_folder_permission( $folder_path, 'view' ) ) {
					continue;
				}

				$filtered_items[] = $item;
			}

			$result['items']       = array_values( $filtered_items );
			$result['total']       = count( $result['items'] );
			$result['total_pages'] = (int) ceil( $result['total'] / $per_page );
		}

		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_trash (Soft-delete to trash)
	 */
	public static function handle_trash(): void {
		self::handle_delete();
	}

	/**
	 * Handler: pixgoo_fm_restore (Alias for restore_trash)
	 */
	public static function handle_restore(): void {
		self::handle_restore_trash();
	}

	/**
	 * Handler: pixgoo_fm_restore_trash
	 *
	 * Restores a File System trash item to its original location using manifest.json.
	 */
	public static function handle_restore_trash(): void {
		self::verify_security( true );

		$id   = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mode'] ) ) : 'cancel';

		self::enforce_operation_allowed( 'trash', 'restore', $id, __( 'Trash item does not exist or is invalid.', 'wpcodely-image-optimizer' ) );

		if ( empty( $id ) ) {
			self::send_json_error( array( 'message' => __( 'No trash item ID specified.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		// Non-admin security enforcement: Cloaked pathways and folder permission ('full') on destination
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			$entry = class_exists( 'PixGoo_FM_Core' ) ? PixGoo_FM_Core::get_trash_manifest_entry( $id ) : null;
			if ( ! $entry || empty( $entry['original_path'] ) ) {
				self::send_json_error( array( 'message' => __( 'Trash item does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			$orig_path = (string) $entry['original_path'];
			if ( 0 === strpos( $orig_path, ABSPATH ) ) {
				$orig_path = substr( $orig_path, strlen( ABSPATH ) );
			}
			$norm_orig = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $orig_path ) : str_replace( '\\', '/', $orig_path );
			$dest_dir  = trim( dirname( $norm_orig ), '/.' );

			// 1. Cloaking check on destination directory and original path
			if ( PixGoo_FM_Security::is_path_cloaked( $dest_dir ) || PixGoo_FM_Security::is_path_cloaked( $norm_orig ) ) {
				self::log_denied( 'restore', $norm_orig, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Restore destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'full' (Full Control) on original/destination folder
			if ( ! PixGoo_FM_Security::check_folder_permission( $dest_dir, 'full' ) ) {
				self::log_denied( 'restore', $norm_orig, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Restore destination folder does not exist or is invalid.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}
		}

		$result = PixGoo_FM_Core::restore_file_trash_item( $id, $mode );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
			self::send_json_error(
				array_merge(
					array( 'message' => $result->get_error_message() ),
					is_array( $data ) ? $data : array()
				),
				$status
			);
		}

		self::log( 'restore', $result['original_path'] ?? $id );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_delete_trash_permanent
	 *
	 * Permanently deletes a File System trash item and its folder from disk.
	 */
	public static function handle_delete_trash_permanent(): void {
		self::verify_security( true );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'delete_trash_permanent', 'trash', 'admin_required' );
			self::send_json_error( array( 'message' => __( 'Only administrators can permanently delete or empty trash contents.', 'wpcodely-image-optimizer' ) ), 403 );
			return;
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
		if ( empty( $id ) ) {
			self::send_json_error( array( 'message' => __( 'No trash item ID specified.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$result = PixGoo_FM_Core::delete_file_trash_item_permanently( $id );
		if ( is_wp_error( $result ) ) {
			self::send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		self::log( 'permanent_delete', $id );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_empty_trash
	 *
	 * Empties all File System trash items permanently.
	 */
	public static function handle_empty_trash(): void {
		self::verify_security( true );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'empty_trash', 'trash', 'admin_required' );
			self::send_json_error( array( 'message' => __( 'Only administrators can permanently delete or empty trash contents.', 'wpcodely-image-optimizer' ) ), 403 );
			return;
		}

		$result = PixGoo_FM_Core::empty_file_trash();
		self::log( 'empty_trash', 'wpcodely-image-optimizer/trash/files' );
		self::send_json_success( $result );
	}

	/**
	 * Handler: pixgoo_fm_clear_thumb_cache
	 *
	 * Clears all cached 150x150 thumbnail previews in wp-content/uploads/wpcodely-image-optimizer/cache/thumbs/.
	 */
	public static function handle_clear_thumb_cache(): void {
		self::verify_security( true );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'clear_thumb_cache', 'cache/thumbs', 'admin_required' );
			self::send_json_error( array( 'message' => __( 'Only administrators can clear thumbnail cache.', 'wpcodely-image-optimizer' ) ), 403 );
			return;
		}

		$result = PixGoo_FM_Core::clear_thumbnail_cache();
		self::log( 'clear_thumb_cache', 'wpcodely-image-optimizer/cache/thumbs' );
		self::send_json_success( array(
			'success'     => true,
			'deleted'     => $result['deleted'],
			'freed_bytes' => $result['freed_bytes'],
			'message'     => sprintf(
				__( 'Thumbnail cache cleared: %d thumbnail previews deleted (%s freed).', 'wpcodely-image-optimizer' ),
				$result['deleted'],
				size_format( $result['freed_bytes'] )
			),
		) );
	}

	/**
	 * Handler: pixgoo_fm_resize_rotate
	 *
	 * Performs crop, resize, rotate, and flip image operations using wp_get_image_editor.
	 */
	public static function handle_resize_rotate(): void {
		self::verify_security( true );

		$path = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';

		self::enforce_operation_allowed( 'resize', 'resize_rotate', $path, __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) );

		if ( empty( $path ) ) {
			self::send_json_error( array( 'message' => __( 'Image path is required.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$norm_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_dir = trim( dirname( $norm_path ), '/.' );

		// Non-admin security enforcement: Cloaked pathways, folder permission ('edit'), and locked extensions
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			// 1. Global Cloaked Pathways check
			if ( PixGoo_FM_Security::is_path_cloaked( $norm_path ) || PixGoo_FM_Security::is_path_cloaked( $clean_dir ) ) {
				self::log_denied( 'resize_rotate', $norm_path, 'cloaked' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 2. Folder Permission check: require 'edit' level for folder containing the file being edited
			if ( ! PixGoo_FM_Security::check_folder_permission( $clean_dir, 'edit' ) ) {
				self::log_denied( 'resize_rotate', $norm_path, 'insufficient_permission' );
				self::send_json_error( array( 'message' => __( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ) ), 404 );
				return;
			}

			// 3. Global Read-Only File Extensions Lock check
			$new_name_input = isset( $_POST['new_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_name'] ) ) : '';
			if ( PixGoo_FM_Security::is_extension_locked( $path ) || ( ! empty( $new_name_input ) && PixGoo_FM_Security::is_extension_locked( $new_name_input ) ) ) {
				self::log_denied( 'resize_rotate', $path, 'extension_locked' );
				self::send_json_error( array( 'message' => __( 'Files with this extension are locked and cannot be created, uploaded, or modified.', 'wpcodely-image-optimizer' ), 'code' => 'extension_locked' ), 403 );
				return;
			}
		}

		$resolved = PixGoo_FM_Security::resolve_path( $path );
		if ( false === $resolved || ! file_exists( $resolved ) || is_dir( $resolved ) ) {
			self::send_json_error( array( 'message' => __( 'The specified image file could not be found.', 'wpcodely-image-optimizer' ) ), 404 );
		}

		// Pre-flight check: in-use detection for the target file
		if ( ! empty( $_POST['check_usage'] ) ) {
			$attachment_id = 0;
			if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
				$attachment_id = (int) PixGoo_FM_Media_Sync::get_attachment_id_by_path( $path );
			}

			$is_used     = false;
			$usage_count = 0;

			if ( $attachment_id > 0 && class_exists( 'PixGoo_Usage_Indexer' ) ) {
				global $wpdb;
				$table_name = $wpdb->prefix . PixGoo_Usage_Indexer::TABLE_NAME;
				$row        = $wpdb->get_row(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
						"SELECT status, usage_count, last_scanned_at FROM {$table_name} WHERE attachment_id = %d",
						$attachment_id
					)
				);

				$is_stale = true;
				$ttl_days = (int) apply_filters( 'pixgoo_usage_cache_ttl_days', 30 );
				if ( $row && ! empty( $row->last_scanned_at ) ) {
					$scanned_time = strtotime( $row->last_scanned_at . ' UTC' );
					if ( time() - $scanned_time < $ttl_days * DAY_IN_SECONDS ) {
						$is_stale = false;
					}
				}

				if ( $row && 'used' === $row->status && (int) $row->usage_count > 0 ) {
					$is_used     = true;
					$usage_count = (int) $row->usage_count;
				} elseif ( $is_stale || ! $row || 'unused' === $row->status ) {
					// Fallback to live check if stale, missing, or unused to prevent false negatives
					$check = PixGoo_Usage_Indexer::pixgoo_is_attachment_used( $attachment_id );
					if ( ! empty( $check['is_used'] ) && (int) $check['count'] > 0 ) {
						$is_used     = true;
						$usage_count = (int) $check['count'];
						// Self-heal the stale cache
						PixGoo_Usage_Indexer::update_attachment_usage_record( $attachment_id, $check );
					}
				}
			}

			self::send_json_success( array(
				'attachment_id' => $attachment_id,
				'in_use'        => $is_used,
				'usage_count'   => $usage_count,
			) );
		}

		$save_mode = isset( $_POST['save_mode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['save_mode'] ) ) : 'overwrite';
		$new_name  = isset( $_POST['new_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_name'] ) ) : '';

		$width    = isset( $_POST['width'] ) ? max( 0, (int) $_POST['width'] ) : 0;
		$height   = isset( $_POST['height'] ) ? max( 0, (int) $_POST['height'] ) : 0;
		$crop_x   = isset( $_POST['crop_x'] ) ? max( 0, (int) $_POST['crop_x'] ) : 0;
		$crop_y   = isset( $_POST['crop_y'] ) ? max( 0, (int) $_POST['crop_y'] ) : 0;
		$crop_w   = isset( $_POST['crop_w'] ) ? max( 0, (int) $_POST['crop_w'] ) : 0;
		$crop_h   = isset( $_POST['crop_h'] ) ? max( 0, (int) $_POST['crop_h'] ) : 0;
		$angle    = isset( $_POST['angle'] ) ? (float) $_POST['angle'] : 0.0;
		$flip_h   = ! empty( $_POST['flip_h'] ) && ( '1' === $_POST['flip_h'] || 'true' === $_POST['flip_h'] || true === $_POST['flip_h'] );
		$flip_v   = ! empty( $_POST['flip_v'] ) && ( '1' === $_POST['flip_v'] || 'true' === $_POST['flip_v'] || true === $_POST['flip_v'] );
		$bg_color = isset( $_POST['bg_color'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['bg_color'] ) ) : '';
		$quality  = isset( $_POST['quality'] ) ? max( 1, min( 100, (int) $_POST['quality'] ) ) : 90;

		$ext         = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
		$raster_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif' );
		if ( ! in_array( $ext, $raster_exts, true ) ) {
			self::send_json_error( array( 'message' => __( 'Image manipulation is only supported for standard raster formats (JPEG, PNG, GIF, WebP, BMP, AVIF).', 'wpcodely-image-optimizer' ) ), 400 );
		}

		// Elevate resources safely for image processing
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- File Manager operations (zip, bulk copy, image edit) can run longer than the default limit; the call is skipped where it is disabled.
			set_time_limit( 120 );
		}

		$editor = wp_get_image_editor( $resolved );
		if ( is_wp_error( $editor ) ) {
			self::send_json_error( array( 'message' => $editor->get_error_message() ), 500 );
		}

		// 1. Quality setting
		if ( $quality > 0 ) {
			$editor->set_quality( $quality );
		}

		// 2. Crop (applied on original unrotated image coordinates)
		if ( $crop_w > 0 && $crop_h > 0 ) {
			$crop_res = $editor->crop( $crop_x, $crop_y, $crop_w, $crop_h, $crop_w, $crop_h );
			if ( is_wp_error( $crop_res ) ) {
				self::send_json_error( array( 'message' => $crop_res->get_error_message() ), 500 );
			}
		}

		// 3. Resize
		if ( $width > 0 && $height > 0 ) {
			$resize_res = $editor->resize( $width, $height, false );
			if ( is_wp_error( $resize_res ) ) {
				self::send_json_error( array( 'message' => $resize_res->get_error_message() ), 500 );
			}
		}

		// 4. Flip (applied BEFORE rotate on unrotated image axes)
		if ( $flip_h || $flip_v ) {
			$flip_res = $editor->flip( (bool) $flip_h, (bool) $flip_v );
			if ( is_wp_error( $flip_res ) ) {
				self::send_json_error( array( 'message' => $flip_res->get_error_message() ), 500 );
			}
		}

		// 5. Rotate
		// Note: WordPress core WP_Image_Editor::rotate($angle) interprets positive angles as COUNTER-clockwise,
		// whereas the frontend HTML5 Canvas preview and UI buttons treat positive angles as CLOCKWISE.
		// We negate $angle here (-$angle) to standardize on "positive angle = clockwise" across preview and save.
		if ( 0.0 !== (float) $angle ) {
			$rotate_angle = - (float) $angle;
			$rotate_res   = $editor->rotate( $rotate_angle );
			if ( is_wp_error( $rotate_res ) ) {
				self::send_json_error( array( 'message' => $rotate_res->get_error_message() ), 500 );
			}

			// Apply Background Fill color for rotated corners if provided
			if ( ! empty( $bg_color ) ) {
				$bg_color_clean = trim( (string) $bg_color );
				if ( preg_match( '/^#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/', $bg_color_clean, $m ) ) {
					$hex = $m[1];
					if ( 3 === strlen( $hex ) ) {
						$r = hexdec( $hex[0] . $hex[0] );
						$g = hexdec( $hex[1] . $hex[1] );
						$b = hexdec( $hex[2] . $hex[2] );
					} else {
						$r = hexdec( substr( $hex, 0, 2 ) );
						$g = hexdec( substr( $hex, 2, 2 ) );
						$b = hexdec( substr( $hex, 4, 2 ) );
					}

					$size = $editor->get_size();
					$w    = (int) ( $size['width'] ?? 0 );
					$h    = (int) ( $size['height'] ?? 0 );

					if ( $w > 0 && $h > 0 ) {
						try {
							$ref  = new \ReflectionClass( $editor );
							$prop = $ref->getProperty( 'image' );
							$prop->setAccessible( true );
							$raw_img = $prop->getValue( $editor );

							if ( is_a( $editor, 'WP_Image_Editor_Imagick' ) && is_a( $raw_img, 'Imagick' ) ) {
								$bg_pixel  = new \ImagickPixel( '#' . $hex );
								$bg_canvas = new \Imagick();
								$bg_canvas->newImage( $w, $h, $bg_pixel, $raw_img->getImageFormat() );
								$bg_canvas->compositeImage( $raw_img, \Imagick::COMPOSITE_OVER, 0, 0 );
								$prop->setValue( $editor, $bg_canvas );
								$raw_img->clear();
								$raw_img->destroy();
							} elseif ( is_a( $editor, 'WP_Image_Editor_GD' ) && ( is_resource( $raw_img ) || ( class_exists( 'GdImage' ) && is_a( $raw_img, 'GdImage' ) ) ) ) {
								$canvas   = imagecreatetruecolor( $w, $h );
								$bg_alloc = imagecolorallocate( $canvas, $r, $g, $b );
								imagefill( $canvas, 0, 0, $bg_alloc );
								imagecopy( $canvas, $raw_img, 0, 0, 0, 0, $w, $h );
								if ( is_resource( $raw_img ) ) {
									imagedestroy( $raw_img );
								}
								$prop->setValue( $editor, $canvas );
							}
						} catch ( \Throwable $e ) {
							// Fallback: preserve editor image if reflection is restricted
						}
					}
				}
			}
		}

		// Determine destination filepath
		$dir        = dirname( $resolved );
		$is_save_as = ( 'save_as' === $save_mode );

		if ( $is_save_as ) {
			$clean_name = ! empty( $new_name ) ? PixGoo_FM_Security::sanitize_item_name( $new_name ) : '';
			if ( empty( $clean_name ) ) {
				$orig_name  = pathinfo( $resolved, PATHINFO_FILENAME );
				$clean_name = $orig_name . '-edited.' . $ext;
			}
			if ( false === strpos( $clean_name, '.' ) ) {
				$clean_name .= '.' . $ext;
			}
			$dest_file = $dir . DIRECTORY_SEPARATOR . $clean_name;

			// Collision Check using shared helper PixGoo_FM_Core::get_unique_destination_path()
			if ( file_exists( $dest_file ) ) {
				$unique_res = PixGoo_FM_Core::get_unique_destination_path( $dest_file, $dir );
				$dest_file  = $unique_res['path'];
				$clean_name = $unique_res['name'];
			}

			$parent_rel      = dirname( $path );
			$target_rel_path = ( empty( $parent_rel ) || '.' === $parent_rel ) ? $clean_name : rtrim( str_replace( '\\', '/', $parent_rel ), '/' ) . '/' . $clean_name;
		} else {
			$dest_file       = $resolved;
			$target_rel_path = $path;
		}

		$save_res = $editor->save( $dest_file );
		if ( is_wp_error( $save_res ) ) {
			self::send_json_error( array( 'message' => $save_res->get_error_message() ), 500 );
		}

		// Invalidate thumbnail and size caches
		PixGoo_FM_Core::delete_cached_thumbnail_for_path( $dest_file );
		PixGoo_FM_Core::invalidate_folder_size_cache( $target_rel_path );

		// Regenerate WordPress attachment metadata & sub-size thumbnails on overwrite only
		$sizes_regenerated_count = 0;
		$attachment_id           = 0;

		if ( ! $is_save_as ) {
			if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
				$attachment_id = (int) PixGoo_FM_Media_Sync::get_attachment_id_by_path( $dest_file );
			}

			if ( $attachment_id > 0 && 'attachment' === get_post_type( $attachment_id ) ) {
				if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
				}
				$new_metadata = wp_generate_attachment_metadata( $attachment_id, $dest_file );
				if ( ! empty( $new_metadata ) && is_array( $new_metadata ) ) {
					wp_update_attachment_metadata( $attachment_id, $new_metadata );
					if ( ! empty( $new_metadata['sizes'] ) && is_array( $new_metadata['sizes'] ) ) {
						$sizes_regenerated_count = count( $new_metadata['sizes'] );
					}
				}
			}
		}

		$final_size = (int) ( @filesize( $dest_file ) ?: 0 );
		$dims       = $editor->get_size();
		$web_url    = PixGoo_FM_Core::path_to_url( $dest_file );
		$busted_url = $web_url ? add_query_arg( 't', time(), $web_url ) : '';

		self::log( 'resize_rotate', $path . ( $is_save_as ? " -> {$target_rel_path}" : '' ) );

		$success_msg = $is_save_as
			? sprintf( __( 'Saved copy as "%s".', 'wpcodely-image-optimizer' ), basename( $dest_file ) )
			: ( $sizes_regenerated_count > 0
				? sprintf( __( 'Successfully updated "%s" (%d thumbnail sizes regenerated).', 'wpcodely-image-optimizer' ), basename( $dest_file ), $sizes_regenerated_count )
				: sprintf( __( 'Successfully updated "%s".', 'wpcodely-image-optimizer' ), basename( $dest_file ) )
			);

		self::send_json_success( array(
			'path'                    => $target_rel_path,
			'name'                    => basename( $dest_file ),
			'url'                     => $busted_url,
			'raw_url'                 => $web_url,
			'width'                   => ! empty( $dims['width'] ) ? (int) $dims['width'] : $width,
			'height'                  => ! empty( $dims['height'] ) ? (int) $dims['height'] : $height,
			'size'                    => $final_size,
			'size_formatted'          => size_format( $final_size ),
			'save_mode'               => $save_mode,
			'saved_as'                => $is_save_as,
			'attachment_id'           => $attachment_id,
			'sizes_regenerated_count' => $sizes_regenerated_count,
			'message'                 => $success_msg,
		) );
	}

	/**
	 * Handler: pixgoo_fm_acl_get_rules (Fetch all Folder Access ACL rules)
	 *
	 * Gated by manage_options capability. Self-heals the table schema if missing.
	 */
		public static function handle_acl_get_rules(): void {

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'acl_get_rules', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage folder access rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( '' === $nonce || ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
			self::log_denied( 'acl_get_rules', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		if ( class_exists( 'PixGoo_FM_ACL' ) ) {
			PixGoo_FM_ACL::ensure_table_exists();
			$rules = PixGoo_FM_ACL::get_all_rules();
		} else {
			$rules = array();
		}

		self::send_json_success(
			array(
				'rules' => $rules,
				'count' => count( $rules ),
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_acl_save_rule (Create or update a Folder Access ACL rule)
	 *
	 * Gated by manage_options capability and nonce verification.
	 */
	public static function handle_acl_save_rule(): void {

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'acl_save_rule', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage folder access rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			self::log_denied( 'acl_save_rule', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		if ( ! class_exists( 'PixGoo_FM_ACL' ) ) {
			self::send_json_error(
				array(
					'message' => __( 'ACL subsystem is not available.', 'wpcodely-image-optimizer' ),
					'code'    => 'acl_unavailable',
				),
				500
			);
		}

		$raw_id       = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
		$subject_type = isset( $_POST['subject_type'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject_type'] ) ) : '';
		$subject_id   = isset( $_POST['subject_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject_id'] ) ) : '';
		$folder_path  = isset( $_POST['folder_path'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['folder_path'] ) ) : '';
		if ( 'role' === $subject_type ) {
			if ( 'administrator' === $subject_id || ! wp_roles()->is_role( $subject_id ) ) {
				self::log_denied( 'acl_save_rule', '(admin endpoint)', 'invalid_role' );
				self::send_json_error( array( 'message' => __( 'Invalid role provided.', 'wpcodely-image-optimizer' ), 'code' => 'invalid_role' ), 400 );
			}
		}

		$permission_level = isset( $_POST['permission_level'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['permission_level'] ) ) : '';
		$include_subs     = isset( $_POST['include_subfolders'] ) ? filter_var( $_POST['include_subfolders'], FILTER_VALIDATE_BOOLEAN ) : true;

		$save_res = PixGoo_FM_ACL::save_rule( array(
			'id'                 => $raw_id,
			'subject_type'       => $subject_type,
			'subject_id'         => $subject_id,
			'folder_path'        => $folder_path,
			'permission_level'   => $permission_level,
			'include_subfolders' => $include_subs,
		) );

		if ( is_wp_error( $save_res ) ) {
			self::send_json_error(
				array(
					'message' => $save_res->get_error_message(),
					'code'    => $save_res->get_error_code(),
				),
				400
			);
		}

		self::log( 'acl_save_rule', sprintf( 'rule_id: %s | path: %s | subject: %s:%s', (string) ( $save_res['id'] ?? '' ), (string) ( $save_res['folder_path'] ?? '' ), (string) ( $save_res['subject_type'] ?? '' ), (string) ( $save_res['subject_id'] ?? '' ) ) );

		self::send_json_success(
			array(
				'message' => __( 'ACL rule saved successfully.', 'wpcodely-image-optimizer' ),
				'rule'    => $save_res,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_acl_delete_rule (Delete a Folder Access ACL rule)
	 *
	 * Gated by manage_options capability and nonce verification.
	 */
	public static function handle_acl_delete_rule(): void {

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'acl_delete_rule', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage folder access rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			self::log_denied( 'acl_delete_rule', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		$rule_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $rule_id <= 0 ) {
			self::send_json_error(
				array(
					'message' => __( 'Invalid or missing rule ID.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_id',
				),
				400
			);
		}

		if ( ! class_exists( 'PixGoo_FM_ACL' ) ) {
			self::send_json_error(
				array(
					'message' => __( 'ACL subsystem is not available.', 'wpcodely-image-optimizer' ),
					'code'    => 'acl_unavailable',
				),
				500
			);
		}

		$deleted = PixGoo_FM_ACL::delete_rule( $rule_id );
		if ( ! $deleted ) {
			self::send_json_error(
				array(
					'message' => __( 'Rule not found or could not be deleted.', 'wpcodely-image-optimizer' ),
					'code'    => 'delete_failed',
				),
				404
			);
		}

		self::log( 'acl_delete_rule', "rule_id: {$rule_id}" );

		self::send_json_success(
			array(
				'message' => __( 'ACL rule deleted successfully.', 'wpcodely-image-optimizer' ),
				'id'      => $rule_id,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_get_my_permission
	 *
	 * Returns the current user's effective permissions for a specified directory.
	 * Gated by verify_security(false) for any logged-in user with File Manager access.
	 *
	 * Security hardening:
	 * 1. Removed is_cloaked from the response to prevent information leakage.
	 * 2. If the user does not already have at least 'view' access on this path,
	 *    returns a generic "no access" response (effective_level: 'none') indistinguishable
	 *    whether the path is cloaked, has no rule, or does not exist.
	 */
	public static function handle_get_my_permission(): void {
		self::verify_security( false );

		$path       = isset( $_POST['path'] ) ? self::clean_path_input( $_POST['path'] ) : '';
		$norm_path  = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$clean_path = trim( $norm_path, '/' );

		$is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );

		$locked_exts = class_exists( 'PixGoo_FM_Security' ) && method_exists( 'PixGoo_FM_Security', 'get_locked_extensions_list' )
			? PixGoo_FM_Security::get_locked_extensions_list()
			: array( 'php', 'htaccess', 'env', 'sh', 'sql' );

		if ( $is_admin ) {
			self::send_json_success(
				array(
					'path'              => $clean_path,
					'is_admin'          => true,
					'effective_level'   => 'full',
					'can_view'          => true,
					'can_edit'          => true,
					'can_full'          => true,
					'locked_extensions' => $locked_exts,
				)
			);
			return;
		}

		// Security Guardrail: First verify the user has at least 'view' access via the same check_folder_permission()
		// and ensure the path is not cloaked.
		$has_view = ! PixGoo_FM_Security::is_path_cloaked( $clean_path )
			&& PixGoo_FM_Security::check_folder_permission( $clean_path, 'view' );

		// Support ancestor / virtual root tree navigation for non-admin users
		$is_ancestor = false;
		if ( ! $has_view && ! PixGoo_FM_Security::is_path_cloaked( $clean_path ) ) {
			$allowed_roots = PixGoo_FM_Security::get_user_allowed_folders();
			if ( '' === $clean_path ) {
				$is_ancestor = ! empty( $allowed_roots );
			} else {
				foreach ( $allowed_roots as $allowed_root ) {
					if ( '' !== $allowed_root && 0 === strpos( $allowed_root, $clean_path . '/' ) ) {
						$is_ancestor = true;
						break;
					}
				}
			}
		}

		// If no view access and not an ancestor, return generic fail-closed response with identical shape
		if ( ! $has_view && ! $is_ancestor ) {
			self::send_json_success(
				array(
					'path'              => $clean_path,
					'is_admin'          => false,
					'effective_level'   => 'none',
					'can_view'          => false,
					'can_edit'          => false,
					'can_full'          => false,
					'locked_extensions' => $locked_exts,
				)
			);
			return;
		}

		// At ancestor/virtual root level, container is browse/view-only
		if ( $is_ancestor ) {
			self::send_json_success(
				array(
					'path'              => $clean_path,
					'is_admin'          => false,
					'effective_level'   => 'view',
					'can_view'          => true,
					'can_edit'          => false,
					'can_full'          => false,
					'locked_extensions' => $locked_exts,
				)
			);
			return;
		}

		// Legitimate allowed path: calculate effective permission level
		$can_full = PixGoo_FM_Security::check_folder_permission( $clean_path, 'full' );
		$can_edit = PixGoo_FM_Security::check_folder_permission( $clean_path, 'edit' );

		$effective = 'view';
		if ( $can_full ) {
			$effective = 'full';
		} elseif ( $can_edit ) {
			$effective = 'edit';
		}

		self::send_json_success(
			array(
				'path'              => $clean_path,
				'is_admin'          => false,
				'effective_level'   => $effective,
				'can_view'          => true,
				'can_edit'          => $can_edit,
				'can_full'          => $can_full,
				'locked_extensions' => $locked_exts,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_get_my_restrictions
	 *
	 * Returns the current user's effective operation restrictions.
	 * Gated by verify_security(false) for any logged-in user with File Manager access.
	 */
	public static function handle_get_my_restrictions(): void {
		self::verify_security( false );

		$is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );

		if ( $is_admin ) {
			self::send_json_success(
				array(
					'is_admin'              => true,
					'forbidden_operations'  => array(),
					'toolbar_disabled'      => false,
					'context_menu_disabled' => false,
				)
			);
			return;
		}

		$restrictions = class_exists( 'PixGoo_FM_Security' ) && method_exists( 'PixGoo_FM_Security', 'get_effective_operation_restrictions' )
			? PixGoo_FM_Security::get_effective_operation_restrictions()
			: array(
				'forbidden'             => array(),
				'toolbar_disabled'      => false,
				'context_menu_disabled' => false,
			);

		self::send_json_success(
			array(
				'is_admin'              => false,
				'forbidden_operations'  => is_array( $restrictions['forbidden'] ?? null ) ? array_values( $restrictions['forbidden'] ) : array(),
				'toolbar_disabled'      => (bool) ( $restrictions['toolbar_disabled'] ?? false ),
				'context_menu_disabled' => (bool) ( $restrictions['context_menu_disabled'] ?? false ),
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_get_users (Fetch non-administrator WordPress users)
	 *
	 * Gated by manage_options capability. Returns list of non-admin users for ACL/restrictions.
	 */
	public static function handle_get_users(): void {

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'get_users', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to retrieve WordPress users.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( '' === $nonce || ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
			self::log_denied( 'get_users', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		$users = array();
		if ( function_exists( 'get_users' ) ) {
			$wp_users = get_users(
				array(
					'role__not_in' => array( 'administrator' ),
					'fields'       => array( 'ID', 'user_login', 'display_name' ),
					'orderby'      => 'display_name',
					'order'        => 'ASC',
					'number'       => 1000,
				)
			);
			foreach ( $wp_users as $u ) {
				$users[] = array(
					'id'           => (int) $u->ID,
					'username'     => (string) $u->user_login,
					'display_name' => (string) ( ! empty( $u->display_name ) ? $u->display_name : $u->user_login ),
				);
			}
		}

		self::send_json_success(
			array(
				'users'     => $users,
				'count'     => count( $users ),
				'truncated' => count( $users ) >= 1000,
			)
		);
	}
	public static function handle_get_roles(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'get_roles', '(admin endpoint)', 'not_admin' );
			self::send_json_error( array( 'message' => __( 'Forbidden.', 'wpcodely-image-optimizer' ), 'code' => 'forbidden' ), 403 );
		}
		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) ) {
			self::log_denied( 'get_roles', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error( array( 'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ), 'code' => 'invalid_nonce' ), 403 );
		}
		$roles    = array();
		$wp_roles = wp_roles()->get_names();
		foreach( $wp_roles as $slug => $label ) {
			if( 'administrator' !== $slug ) {
				$roles[] = array( 'slug' => $slug, 'label' => translate_user_role( $label ) );
			}
		}
		self::send_json_success( array( 'roles' => $roles ) );
	}


	/**
	 * Handler: pixgoo_fm_restrictions_get_rules (Fetch all operation restriction rules)
	 *
	 * Gated by manage_options capability and nonce verification.
	 */
	public static function handle_restrictions_get_rules(): void {

		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_denied( 'restrictions_get_rules', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to retrieve operation restriction rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( '' === $nonce || ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
			self::log_denied( 'restrictions_get_rules', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		if ( class_exists( 'PixGoo_FM_Operation_Restrictions' ) ) {
			PixGoo_FM_Operation_Restrictions::ensure_table_exists();
			$rules = PixGoo_FM_Operation_Restrictions::get_all_rules();
		} else {
			$rules = array();
		}

		self::send_json_success(
			array(
				'rules' => $rules,
				'count' => count( $rules ),
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_restrictions_save_rule (Create or update an operation restriction rule via UPSERT)
	 *
	 * Gated by manage_options capability and nonce verification.
	 */
	public static function handle_restrictions_save_rule(): void {

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'restrictions_save_rule', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage operation restriction rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			self::log_denied( 'restrictions_save_rule', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		if ( ! class_exists( 'PixGoo_FM_Operation_Restrictions' ) ) {
			self::send_json_error(
				array(
					'message' => __( 'Operation Restrictions subsystem is not available.', 'wpcodely-image-optimizer' ),
					'code'    => 'restrictions_unavailable',
				),
				500
			);
		}

		$raw_id       = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['id'] ) ) : '';
		$subject_type = isset( $_POST['subject_type'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject_type'] ) ) : '';
		$subject_id   = isset( $_POST['subject_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject_id'] ) ) : '';
		if ( 'role' === $subject_type ) {
			if ( 'administrator' === $subject_id || ! wp_roles()->is_role( $subject_id ) ) {
				self::log_denied( 'restrictions_save_rule', '(admin endpoint)', 'invalid_role' );
				self::send_json_error( array( 'message' => __( 'Invalid role provided.', 'wpcodely-image-optimizer' ), 'code' => 'invalid_role' ), 400 );
			}
		}

		$forbidden_operations = isset( $_POST['forbidden_operations'] ) ? $_POST['forbidden_operations'] : ( isset( $_POST['disabledOperations'] ) ? $_POST['disabledOperations'] : array() );
		$disable_toolbar      = isset( $_POST['disable_toolbar'] ) ? filter_var( $_POST['disable_toolbar'], FILTER_VALIDATE_BOOLEAN ) : ( isset( $_POST['disableToolbar'] ) ? filter_var( $_POST['disableToolbar'], FILTER_VALIDATE_BOOLEAN ) : false );
		$disable_context_menu = isset( $_POST['disable_context_menu'] ) ? filter_var( $_POST['disable_context_menu'], FILTER_VALIDATE_BOOLEAN ) : ( isset( $_POST['disableContextMenu'] ) ? filter_var( $_POST['disableContextMenu'], FILTER_VALIDATE_BOOLEAN ) : false );

		$save_res = PixGoo_FM_Operation_Restrictions::save_rule( array(
			'id'                   => $raw_id,
			'subject_type'         => $subject_type,
			'subject_id'           => $subject_id,
			'forbidden_operations' => $forbidden_operations,
			'disable_toolbar'      => $disable_toolbar,
			'disable_context_menu' => $disable_context_menu,
		) );

		if ( is_wp_error( $save_res ) ) {
			self::send_json_error(
				array(
					'message' => $save_res->get_error_message(),
					'code'    => $save_res->get_error_code(),
				),
				400
			);
		}

		self::log( 'restrictions_save_rule', sprintf( 'rule_id: %s | subject: %s:%s', (string) ( $save_res['id'] ?? '' ), (string) ( $save_res['subject_type'] ?? '' ), (string) ( $save_res['subject_id'] ?? '' ) ) );

		self::send_json_success(
			array(
				'message' => __( 'Operation restriction rule saved successfully.', 'wpcodely-image-optimizer' ),
				'rule'    => $save_res,
			)
		);
	}

	/**
	 * Handler: pixgoo_fm_restrictions_delete_rule (Delete an operation restriction rule)
	 *
	 * Gated by manage_options capability and nonce verification.
	 */
	public static function handle_restrictions_delete_rule(): void {

		if ( ! current_user_can( 'manage_options' ) ) { self::log_denied( 'restrictions_delete_rule', '(admin endpoint)', 'not_admin' );
			self::send_json_error(
				array(
					'message' => __( 'You do not have permission to manage operation restriction rules.', 'wpcodely-image-optimizer' ),
					'code'    => 'forbidden',
				),
				403
			);
		}

		$nonce = isset( $_REQUEST['_ajax_nonce'] ) ? (string) $_REQUEST['_ajax_nonce'] : ( isset( $_REQUEST['nonce'] ) ? (string) $_REQUEST['nonce'] : '' );
		if ( ! wp_verify_nonce( $nonce, PixGoo_FM_Security::NONCE_ACTION ) && ! wp_verify_nonce( $nonce, 'pixgoo_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			self::log_denied( 'restrictions_delete_rule', '(admin endpoint)', 'invalid_nonce' );
			self::send_json_error(
				array(
					'message' => __( 'Security check failed. Invalid or expired nonce.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_nonce',
				),
				403
			);
		}

		$rule_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $rule_id <= 0 ) {
			self::send_json_error(
				array(
					'message' => __( 'Invalid or missing rule ID.', 'wpcodely-image-optimizer' ),
					'code'    => 'invalid_id',
				),
				400
			);
		}

		if ( ! class_exists( 'PixGoo_FM_Operation_Restrictions' ) ) {
			self::send_json_error(
				array(
					'message' => __( 'Operation Restrictions subsystem is not available.', 'wpcodely-image-optimizer' ),
					'code'    => 'restrictions_unavailable',
				),
				500
			);
		}

		$deleted = PixGoo_FM_Operation_Restrictions::delete_rule( $rule_id );
		if ( ! $deleted ) {
			self::send_json_error(
				array(
					'message' => __( 'Rule not found or could not be deleted.', 'wpcodely-image-optimizer' ),
					'code'    => 'delete_failed',
				),
				404
			);
		}

		self::log( 'restrictions_delete_rule', "rule_id: {$rule_id}" );

		self::send_json_success(
			array(
				'message' => __( 'Operation restriction rule deleted successfully.', 'wpcodely-image-optimizer' ),
				'id'      => $rule_id,
			)
		);
	}
}

// Automatically hook endpoints when loaded
PixGoo_FM_Ajax::init();
