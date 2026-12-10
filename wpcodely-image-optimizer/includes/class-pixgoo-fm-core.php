<?php
/**
 * WPCodely High-Performance Filesystem Abstraction Wrapper
 *
 * Core engine wrapping WP_Filesystem with strict security checks,
 * lazy folder size calculation, paginated shallow listing, safe trash recovery,
 * and guarded read/write operations for the WPCodely File Manager module.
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

/**
 * Class PixGoo_FM_Core
 *
 * Provides high-speed, secure filesystem operations backed by WP_Filesystem.
 */
class PixGoo_FM_Core {

	/**
	 * Maximum file size (in bytes) allowed for viewing/editing in the browser code editor (2 MB).
	 */
	public const MAX_EDITABLE_SIZE_BYTES = 2097152; // 2 * 1024 * 1024 (2MB)

	/**
	 * Detects which archive formats are supported on the current PHP server environment.
	 *
	 * @return array Map of format identifier => boolean support state.
	 */
	public static function get_supported_archive_formats(): array {
		$has_phardata = class_exists( 'PharData' );
		return array(
			'zip'     => class_exists( 'ZipArchive' ),
			'tar'     => $has_phardata,
			'tar.gz'  => $has_phardata && extension_loaded( 'zlib' ),
			'tar.bz2' => $has_phardata && extension_loaded( 'bz2' ),
			'tar.xz'  => false, // PHP PharData lacks native XZ compression support
			'gz'      => extension_loaded( 'zlib' ),
			'bz2'     => extension_loaded( 'bz2' ),
		);
	}

	/**
	 * Checks if a file path or filename has an extension that is already compressed.
	 *
	 * For already compressed files, re-compressing them with DEFLATE yields virtually
	 * zero space savings while burning significant CPU time. Using STORE (no compression)
	 * makes archive creation virtually instantaneous for media libraries and archives.
	 *
	 * @param string $path File path or filename.
	 * @return bool True if already compressed, false otherwise.
	 */
	public static function is_already_compressed( string $path ): bool {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( empty( $ext ) ) {
			return false;
		}

		$compressed_extensions = array(
			'jpg',
			'jpeg',
			'png',
			'gif',
			'webp',
			'avif',
			'ico',
			'mp4',
			'm4v',
			'mov',
			'webm',
			'mkv',
			'avi',
			'mp3',
			'm4a',
			'aac',
			'ogg',
			'flac',
			'opus',
			'zip',
			'gz',
			'bz2',
			'xz',
			'7z',
			'rar',
			'tar',
			'tgz',
			'phar',
			'pdf',
			'woff',
			'woff2',
			'docx',
			'xlsx',
			'pptx',
		);

		return in_array( $ext, $compressed_extensions, true );
	}

	/**
	 * Trash folder name placed safely inside WPCodely consolidated storage.
	 */
	public const TRASH_FOLDER_NAME = 'wpcodely-image-optimizer/trash/files';

	/**
	 * Instance of WP_Filesystem_Base initialized for operations.
	 *
	 * @var \WP_Filesystem_Base|null
	 */
	protected static $filesystem = null;

	/**
	 * Initializes WP_Filesystem using direct method if available or credentials prompt fallback.
	 *
	 * @return \WP_Filesystem_Base|\WP_Error Filesystem instance or WP_Error on initialization failure.
	 */
	public static function init_filesystem() {
		global $wp_filesystem;

		if ( ! empty( self::$filesystem ) && is_object( self::$filesystem ) ) {
			return self::$filesystem;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// Attempt direct access initialization first to avoid FTP credential prompts when possible
		$credentials = request_filesystem_credentials( '', '', false, false, null );

		if ( false === $credentials || ! WP_Filesystem( $credentials ) ) {
			// Fallback: Attempt initializing directly if filesystem is local and writable
			if ( ! WP_Filesystem() ) {
				return new \WP_Error(
					'pixgoo_fs_init_failed',
					__( 'Unable to initialize WP_Filesystem credentials.', 'wpcodely-image-optimizer' )
				);
			}
		}

		self::$filesystem = $wp_filesystem;
		return self::$filesystem;
	}

	/**
	 * Lists immediate contents of a directory with pagination.
	 *
	 * Performance optimization:
	 * 1. Does NOT recursively scan subdirectories.
	 * 2. Does NOT calculate directory sizes (returns '-' for directory sizes).
	 * 3. Supports pagination for directories containing thousands of files.
	 *
	 * @param string $relative_path Relative path from the file manager root. Default empty (root).
	 * @param int    $page          Current page number (1-based). Default 1.
	 * @param int    $per_page      Items per page. Default 200.
	 * @return array|\WP_Error Paginated array containing items and pagination metadata, or WP_Error.
	 */
	public static function list_directory( string $relative_path = '', int $page = 1, int $per_page = 200 ) {
		// Admins see everything; the cloak list only applies to non-admin users (same rule as the other File Manager handlers).
		$is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );

		// Safety Check 1: Resolve canonical path within root and prevent directory traversal (../)
		$resolved_path = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved_path || ! is_dir( $resolved_path ) ) {
			return new \WP_Error(
				'pixgoo_invalid_directory',
				__( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404, 'path' => $relative_path )
			);
		}

		// Initialize WP_Filesystem
		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$raw_folders = array();
		$raw_files   = array();

		try {
			$iterator = new \DirectoryIterator( $resolved_path );
			foreach ( $iterator as $fileinfo ) {
				if ( $fileinfo->isDot() ) {
					continue;
				}
				$name = $fileinfo->getFilename();
				if ( $fileinfo->isDir() ) {
					$raw_folders[] = $name;
				} else {
					$raw_files[] = $name;
				}
			}
		} catch ( \Throwable $e ) {
			$raw_entries = @scandir( $resolved_path );
			if ( false === $raw_entries ) {
				return new \WP_Error(
					'pixgoo_dir_unreadable',
					__( 'Unable to read contents of the requested directory.', 'wpcodely-image-optimizer' ),
					array( 'status' => 403 )
				);
			}
			foreach ( $raw_entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				if ( is_dir( $resolved_path . DIRECTORY_SEPARATOR . $entry ) ) {
					$raw_folders[] = $entry;
				} else {
					$raw_files[] = $entry;
				}
			}
		}

		// Sort raw entries alphabetically (folders first, then files) - requires 0 stat/thumbnail operations
		usort( $raw_folders, 'strcasecmp' );
		usort( $raw_files, 'strcasecmp' );

		$all_raw_entries = array_merge(
			array_map( fn( $f ) => array( 'name' => $f, 'is_dir' => true ), $raw_folders ),
			array_map( fn( $f ) => array( 'name' => $f, 'is_dir' => false ), $raw_files )
		);

		$total_items = count( $all_raw_entries );
		$per_page    = max( 1, min( 1000, $per_page ) );
		$page        = max( 1, $page );
		$offset      = ( $page - 1 ) * $per_page;

		// Slice FIRST before performing any expensive stat/thumbnail/permissions calls
		$paged_raw_entries = array_slice( $all_raw_entries, $offset, $per_page );

		$root  = PixGoo_FM_Security::get_root();
		$items = array();

		foreach ( $paged_raw_entries as $raw_entry ) {
			$entry          = $raw_entry['name'];
			$is_dir         = $raw_entry['is_dir'];
			$full_item_path = $resolved_path . DIRECTORY_SEPARATOR . $entry;

			// Relative path relative to PIXGOO_FM_ROOT for portable frontend API handling
			$normalized_item_path = str_replace( '\\', '/', $full_item_path );
			$normalized_root      = str_replace( '\\', '/', $root );
			$item_rel_path        = ltrim( substr( $normalized_item_path, strlen( $normalized_root ) ), '/' );
				// Cloak check
				if ( ! $is_admin && PixGoo_FM_Security::is_path_cloaked( $item_rel_path ) ) {
					continue;
				}


			// Permissions octal representation (e.g. 0755, 0644)
			$perms_raw = @fileperms( $full_item_path );
			$perms     = false !== $perms_raw ? substr( sprintf( '%o', $perms_raw ), -4 ) : '0644';
			$mtime     = @filemtime( $full_item_path ) ?: time();

			if ( $is_dir ) {
				$folder_size     = 0;
				$folder_size_fmt = '-';
				$cache_key       = self::get_folder_size_cache_key( $item_rel_path );
				$cached_size     = get_transient( $cache_key );
				if ( is_array( $cached_size ) && ! empty( $cached_size['is_complete'] ) && isset( $cached_size['size'] ) ) {
					$folder_size     = (int) $cached_size['size'];
					$folder_size_fmt = $cached_size['size_formatted'] ?? size_format( $folder_size );
				}

				$items[] = array(
					'name'           => $entry,
					'path'           => $item_rel_path,
					'type'           => 'folder',
					'size'           => $folder_size,
					'size_formatted' => $folder_size_fmt, // Populated from transient cache if available, else '-'
					'modified'       => $mtime,
					'permissions'    => $perms,
					'extension'      => '',
					'is_protected'   => PixGoo_FM_Security::is_protected_file( $full_item_path ),
					'is_editable'    => false,
				);
			} else {
				$file_size  = (int) ( @filesize( $full_item_path ) ?: 0 );
				$extension  = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
				$media_meta = self::get_file_media_meta( $full_item_path, $extension );

				$items[] = array(
					'name'           => $entry,
					'path'           => $item_rel_path,
					'type'           => 'file',
					'size'           => $file_size,
					'size_formatted' => size_format( $file_size ),
					'modified'       => $mtime,
					'permissions'    => $perms,
					'extension'      => $extension,
					'url'            => $media_meta['url'],
					'thumbnail_url'  => $media_meta['thumbnail_url'],
					'is_image'       => $media_meta['is_image'],
					'dimensions'     => $media_meta['dimensions'] ?? '',
					'is_pdf'         => $media_meta['is_pdf'],
					'is_protected'   => PixGoo_FM_Security::is_protected_file( $full_item_path ),
					'is_editable'    => PixGoo_FM_Security::is_editable_extension( $entry ),
				);
			}
		}

		$dir_perms_raw = @fileperms( $resolved_path );
		$dir_perms     = false !== $dir_perms_raw ? substr( sprintf( '%o', $dir_perms_raw ), -4 ) : '0755';
		$dir_mtime     = @filemtime( $resolved_path ) ?: time();

		return array(
			'items'       => $items,
			'total'       => $total_items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total_items / $per_page ),
			'path'        => $relative_path,
			'mtime'       => $dir_mtime,
			'permissions' => $dir_perms,
		);
	}

	/**
	 * Lightweight method returning a fast list of image files in a folder (no stat/thumbnail overhead).
	 *
	 * @param string $relative_path Relative folder path from root.
	 * @return array|\WP_Error Array of image items or WP_Error.
	 */
	public static function get_all_images_in_folder( string $relative_path = '' ) {
		// Admins see everything; the cloak list only applies to non-admin users (same rule as the other File Manager handlers).
		$is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );

		$resolved_path = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved_path || ! is_dir( $resolved_path ) ) {
			return new \WP_Error(
				'pixgoo_invalid_directory',
				__( 'Directory path is invalid, traversal detected, or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404, 'path' => $relative_path )
			);
		}

		$raw_entries = @scandir( $resolved_path );
		if ( false === $raw_entries ) {
			return new \WP_Error(
				'pixgoo_dir_unreadable',
				__( 'Unable to read contents of the requested directory.', 'wpcodely-image-optimizer' ),
				array( 'status' => 403 )
			);
		}

		$image_exts      = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp' );
		$images          = array();
		$root            = PixGoo_FM_Security::get_root();
		$normalized_root = str_replace( '\\', '/', $root );

		foreach ( $raw_entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || '.' === substr( $entry, 0, 1 ) ) {
				continue;
			}

			$full_item_path = $resolved_path . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $full_item_path ) ) {
				continue;
			}

			$extension = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
			if ( ! in_array( $extension, $image_exts, true ) ) {
				continue;
			}

			$normalized_item_path = str_replace( '\\', '/', $full_item_path );
			$item_rel_path        = ltrim( substr( $normalized_item_path, strlen( $normalized_root ) ), '/' );
				// Cloak check
				if ( ! $is_admin && PixGoo_FM_Security::is_path_cloaked( $item_rel_path ) ) {
					continue;
				}


			$url = self::path_to_url( $full_item_path );

			$images[] = array(
				'name'      => $entry,
				'path'      => $item_rel_path,
				'extension' => $extension,
				'url'       => $url,
				'is_image'  => true,
				'type'      => 'file',
			);
		}

		usort( $images, fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );

		return array(
			'items' => $images,
			'total' => count( $images ),
			'path'  => $relative_path,
		);
	}

	/**
	 * Gets transient key for a folder path.
	 *
	 * @param string $relative_path Relative folder path.
	 * @return string Transient key.
	 */
	public static function get_folder_size_cache_key( string $relative_path ): string {
		$normalized = trim( str_replace( '\\', '/', $relative_path ), '/' );
		return 'pixgoo_fm_size_' . md5( $normalized );
	}

	/**
	 * Invalidates cached folder size transients for a path and all its ancestor directories up to the root.
	 *
	 * @param string $relative_path Relative or full path to a file or folder.
	 */
	public static function invalidate_folder_size_cache( string $relative_path ) {
		$normalized = trim( str_replace( '\\', '/', $relative_path ), '/' );

		$root = PixGoo_FM_Security::get_root();
		if ( $root ) {
			$norm_root = trim( str_replace( '\\', '/', $root ), '/' );
			if ( 0 === strpos( $normalized, $norm_root ) ) {
				$normalized = trim( substr( $normalized, strlen( $norm_root ) ), '/' );
			}
		}

		$current = $normalized;
		$visited = array();

		while ( true ) {
			if ( isset( $visited[ $current ] ) ) {
				break;
			}
			$visited[ $current ] = true;

			$cache_key = 'pixgoo_fm_size_' . md5( $current );
			delete_transient( $cache_key );

			if ( '' === $current || '.' === $current ) {
				break;
			}

			$parent = dirname( $current );
			if ( '.' === $parent || '/' === $parent || '\\' === $parent || $parent === $current ) {
				$current = '';
			} else {
				$current = trim( str_replace( '\\', '/', $parent ), '/' );
			}
		}

		delete_transient( 'pixgoo_fm_size_' . md5( '' ) );
	}

	/**
	 * Calculates folder size lazily via RecursiveDirectoryIterator with safety limits.
	 *
	 * Safeguards against deep recursion and PHP execution timeouts:
	 * - Maximum scan depth: 15 levels.
	 * - Execution time limit: 8 seconds maximum before returning partial calculation.
	 *
	 * @param string $relative_path Relative folder path.
	 * @return array|\WP_Error Array with raw size and formatted size, or WP_Error.
	 */
	public static function get_folder_size( string $relative_path ) {
		// Safety Check: Resolve path within root boundary
		$resolved_path = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved_path || ! is_dir( $resolved_path ) ) {
			return new \WP_Error(
				'pixgoo_invalid_folder',
				__( 'Invalid folder path provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$cache_key = self::get_folder_size_cache_key( $relative_path );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached['is_complete'] ) ) {
			$cached['path'] = $relative_path;
			return $cached;
		}

		$total_size  = 0;
		$file_count  = 0;
		$start_time  = microtime( true );
		$time_limit  = 8.0; // 8 seconds maximum scan timeout safeguard
		$is_complete = true;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $resolved_path, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			$iterator->setMaxDepth( 15 ); // Max depth safeguard

			foreach ( $iterator as $item ) {
				// Execution timeout safeguard
				if ( ( microtime( true ) - $start_time ) > $time_limit ) {
					$is_complete = false;
					break;
				}

				if ( $item->isFile() && ! $item->isLink() ) {
					$total_size += (int) $item->getSize();
					$file_count++;
				}
			}
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'pixgoo_scan_exception',
				$e->getMessage(),
				array( 'status' => 500 )
			);
		}

		$result = array(
			'path'           => $relative_path,
			'size'           => $total_size,
			'size_formatted' => size_format( $total_size ),
			'file_count'     => $file_count,
			'is_complete'    => $is_complete,
			'calculated_at'  => time(),
		);

		// Store in transient cache ONLY if scan was complete (never partial/timed-out results)
		if ( $is_complete ) {
			set_transient( $cache_key, $result, DAY_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * Recursively searches for files and folders from a starting path with safety guards.
	 *
	 * Safeguards:
	 * - Execution timeout: 6.0 seconds maximum
	 * - Results cap: 200 items maximum (with truncation flag)
	 * - Maximum scan depth: 15 levels
	 * - Directory exclusions: .git, .svn, node_modules, and unreadable directories
	 * - Strict security: resolve_path and is_within_root boundary checks
	 *
	 * @param string $query      Search keyword (case-insensitive substring match).
	 * @param string $start_path Starting directory relative path (empty string for root).
	 * @param array  $options    Optional search parameters (type_filter, max_results, timeout, max_depth).
	 * @return array|\WP_Error Array containing matched items and metadata, or WP_Error.
	 */
	public static function search_files( string $query, string $start_path = '', array $options = array() ) {
		$query = trim( $query );
		if ( '' === $query ) {
			return new \WP_Error(
				'pixgoo_empty_search',
				__( 'Please provide a non-empty search query.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		// Safety Check: Resolve start directory canonical path strictly within root
		$resolved_start = PixGoo_FM_Security::resolve_path( $start_path );
		if ( false === $resolved_start || ! is_dir( $resolved_start ) ) {
			return new \WP_Error(
				'pixgoo_invalid_start_folder',
				__( 'The starting folder for search is invalid, outside root boundary, or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404, 'path' => $start_path )
			);
		}

		// Options with strict defaults
		$type_filter = isset( $options['type_filter'] ) ? sanitize_key( (string) $options['type_filter'] ) : 'all';
		$max_results = isset( $options['max_results'] ) ? max( 1, min( 200, (int) $options['max_results'] ) ) : 200;
		$max_depth   = isset( $options['max_depth'] ) ? max( 1, min( 15, (int) $options['max_depth'] ) ) : 15;
		$time_limit  = isset( $options['timeout'] ) ? max( 1.0, min( 10.0, (float) $options['timeout'] ) ) : 6.0;

		$ext_groups = array(
			'images'    => array( 'jpg', 'jpeg', 'png', 'webp', 'gif', 'avif', 'svg', 'ico', 'bmp', 'tiff' ),
			'documents' => array( 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf', 'odt', 'ods', 'odp', 'zip', 'tar', 'gz', '7z' ),
			'code'      => array( 'php', 'js', 'css', 'html', 'htm', 'json', 'xml', 'sql', 'py', 'sh', 'md', 'ts', 'jsx', 'tsx', 'yaml', 'yml', 'env', 'htaccess', 'ini', 'log' ),
		);

		$skip_dirs = array( '.git', '.svn', 'node_modules', '.cache', 'vendor' );

		$root            = PixGoo_FM_Security::get_root();
		$normalized_root = str_replace( '\\', '/', $root );
		$start_time      = microtime( true );
		$is_truncated    = false;
		$truncate_reason = '';
		$results         = array();

		try {
			$is_admin                = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
			$user_allowed_folders    = ( ! $is_admin && method_exists( 'PixGoo_FM_Security', 'get_user_allowed_folders' ) )
				? PixGoo_FM_Security::get_user_allowed_folders()
				: array();
			$folder_permission_cache = array();
			$view_permission_cache   = array();

			$start_norm = str_replace( '\\', '/', $resolved_start );
			$start_rel  = trim( substr( $start_norm, strlen( $normalized_root ) ), '/' );

			if ( ! $is_admin && '' !== $start_rel ) {
				if ( PixGoo_FM_Security::is_path_cloaked( $start_rel ) ) {
					return array(
						'items'           => array(),
						'total'           => 0,
						'query'           => $query,
						'start_path'      => $start_path,
						'type_filter'     => $type_filter,
						'is_truncated'    => false,
						'truncate_reason' => '',
						'duration_ms'     => round( ( microtime( true ) - $start_time ) * 1000, 1 ),
					);
				}

				$can_start = false;
				if ( PixGoo_FM_Security::check_folder_permission( $start_rel, 'view' ) ) {
					$can_start = true;
				} else {
					foreach ( $user_allowed_folders as $allowed_root ) {
						if ( '' !== $allowed_root && 0 === strpos( $allowed_root, $start_rel . '/' ) ) {
							$can_start = true;
							break;
						}
					}
				}

				if ( ! $can_start ) {
					return array(
						'items'           => array(),
						'total'           => 0,
						'query'           => $query,
						'start_path'      => $start_path,
						'type_filter'     => $type_filter,
						'is_truncated'    => false,
						'truncate_reason' => '',
						'duration_ms'     => round( ( microtime( true ) - $start_time ) * 1000, 1 ),
					);
				}

				$folder_permission_cache[ $start_rel ] = $can_start;
			}

			$dir_iterator = new \RecursiveDirectoryIterator(
				$resolved_start,
				\FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS
			);

			$filter_iterator = new \RecursiveCallbackFilterIterator(
				$dir_iterator,
				function ( $current, $key, $iterator ) use (
					$skip_dirs,
					$is_admin,
					$normalized_root,
					$user_allowed_folders,
					&$folder_permission_cache
				) {
					if ( ! $current->isDir() ) {
						return true;
					}

					$filename = $current->getFilename();
					if ( in_array( $filename, $skip_dirs, true ) ) {
						return false;
					}

					if ( ! $is_admin ) {
						$full_path = $current->getPathname();
						$norm_path = str_replace( '\\', '/', $full_path );
						$rel       = trim( substr( $norm_path, strlen( $normalized_root ) ), '/' );

						if ( PixGoo_FM_Security::is_path_cloaked( $rel ) ) {
							return false;
						}

						if ( isset( $folder_permission_cache[ $rel ] ) ) {
							$can_access = $folder_permission_cache[ $rel ];
						} else {
							$can_view = PixGoo_FM_Security::check_folder_permission( $rel, 'view' );
							if ( $can_view ) {
								$can_access = true;
							} else {
								$is_ancestor = false;
								foreach ( $user_allowed_folders as $allowed_root ) {
									if ( '' !== $allowed_root && 0 === strpos( $allowed_root, $rel . '/' ) ) {
										$is_ancestor = true;
										break;
									}
								}
								$can_access = $is_ancestor;
							}
							$folder_permission_cache[ $rel ] = $can_access;
						}

						if ( ! $can_access ) {
							return false;
						}
					}

					return true;
				}
			);

			$iterator = new \RecursiveIteratorIterator(
				$filter_iterator,
				\RecursiveIteratorIterator::SELF_FIRST,
				\RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			$iterator->setMaxDepth( $max_depth );

			foreach ( $iterator as $item ) {
				// Execution timeout safeguard
				if ( ( microtime( true ) - $start_time ) > $time_limit ) {
					$is_truncated    = true;
					$truncate_reason = 'timeout';
					break;
				}

				// Max results cap safeguard
				if ( count( $results ) >= $max_results ) {
					$is_truncated    = true;
					$truncate_reason = 'max_results';
					break;
				}

				$filename = $item->getFilename();

				// Skip dotfiles/internal folders from recursion
				if ( $item->isDir() && in_array( $filename, $skip_dirs, true ) ) {
					continue;
				}

				$full_path = $item->getPathname();

				// Skip if not within root scope
				if ( ! PixGoo_FM_Security::is_within_root( $full_path ) ) {
					continue;
				}

				$is_dir = $item->isDir();

				// Filename substring match (case-insensitive)
				if ( false === mb_stripos( $filename, $query ) ) {
					continue;
				}

				// Relative path relative to PIXGOO_FM_ROOT for frontend API
				$normalized_item_path = str_replace( '\\', '/', $full_path );
				$item_rel_path        = ltrim( substr( $normalized_item_path, strlen( $normalized_root ) ), '/' );
				// Cloak check
				if ( ! $is_admin && PixGoo_FM_Security::is_path_cloaked( $item_rel_path ) ) {
					continue;
				}

				$parent_folder = false !== strpos( $item_rel_path, '/' ) ? substr( $item_rel_path, 0, strrpos( $item_rel_path, '/' ) ) : '';

				// ACL viewable check: ensure non-admin has view permission before counting result
				if ( ! $is_admin ) {
					$folder_to_check = $is_dir ? $item_rel_path : $parent_folder;
					if ( PixGoo_FM_Security::is_path_cloaked( $folder_to_check ) ) {
						continue;
					}
					if ( ! isset( $view_permission_cache[ $folder_to_check ] ) ) {
						$view_permission_cache[ $folder_to_check ] = PixGoo_FM_Security::check_folder_permission( $folder_to_check, 'view' );
					}
					if ( ! $view_permission_cache[ $folder_to_check ] ) {
						continue;
					}
				}

				$perms_raw = @fileperms( $full_path );
				$perms     = false !== $perms_raw ? substr( sprintf( '%o', $perms_raw ), -4 ) : '0644';
				$mtime     = @filemtime( $full_path ) ?: time();

				if ( $is_dir ) {
					// Folders only match if type_filter is 'all'
					if ( 'all' !== $type_filter ) {
						continue;
					}

					$results[] = array(
						'name'           => $filename,
						'path'           => $item_rel_path,
						'parent_path'    => $parent_folder,
						'type'           => 'folder',
						'size'           => 0,
						'size_formatted' => '-',
						'modified'       => $mtime,
						'permissions'    => $perms,
						'extension'      => '',
						'is_protected'   => PixGoo_FM_Security::is_protected_file( $full_path ),
						'is_editable'    => false,
					);
				} else {

					$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

					// Apply type filtering
					if ( 'all' !== $type_filter && isset( $ext_groups[ $type_filter ] ) ) {
						if ( ! in_array( $extension, $ext_groups[ $type_filter ], true ) ) {
							continue;
						}
					}

					$file_size  = (int) ( @filesize( $full_path ) ?: 0 );
					$media_meta = self::get_file_media_meta( $full_path, $extension );

					$results[] = array(
						'name'           => $filename,
						'path'           => $item_rel_path,
						'parent_path'    => $parent_folder,
						'type'           => 'file',
						'size'           => $file_size,
						'size_formatted' => size_format( $file_size ),
						'modified'       => $mtime,
						'permissions'    => $perms,
						'extension'      => $extension,
						'url'            => $media_meta['url'],
						'thumbnail_url'  => $media_meta['thumbnail_url'],
						'is_image'       => $media_meta['is_image'],
						'dimensions'     => $media_meta['dimensions'] ?? '',
						'is_pdf'         => $media_meta['is_pdf'],
						'is_protected'   => PixGoo_FM_Security::is_protected_file( $full_path ),
						'is_editable'    => PixGoo_FM_Security::is_editable_extension( $filename ),
					);
				}
			}
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'pixgoo_search_exception',
				$e->getMessage(),
				array( 'status' => 500 )
			);
		}

		// Sort results: folders first, then files alphabetically
		usort( $results, function ( $a, $b ) {
			if ( $a['type'] !== $b['type'] ) {
				return $a['type'] === 'folder' ? -1 : 1;
			}
			return strcasecmp( $a['name'], $b['name'] );
		} );

		return array(
			'items'           => $results,
			'total'           => count( $results ),
			'query'           => $query,
			'start_path'      => $start_path,
			'type_filter'     => $type_filter,
			'is_truncated'    => $is_truncated,
			'truncate_reason' => $truncate_reason,
			'duration_ms'     => round( ( microtime( true ) - $start_time ) * 1000, 1 ),
		);
	}

	/**
	 * Creates a new directory inside the target parent path.
	 *
	 * @param string $relative_path Target parent directory relative path.
	 * @param string $name          New folder name.
	 * @return array|\WP_Error Details of the created folder, or WP_Error.
	 */
	public static function create_folder( string $relative_path, string $name ) {
		// Clean and sanitize folder name
		$sanitized_name = PixGoo_FM_Security::sanitize_item_name( $name );
		if ( empty( $sanitized_name ) ) {
			return new \WP_Error(
				'pixgoo_invalid_name',
				__( 'Invalid folder name provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		// Safety Check 1: Resolve parent directory
		$parent_resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $parent_resolved || ! is_dir( $parent_resolved ) ) {
			return new \WP_Error(
				'pixgoo_parent_not_found',
				__( 'Parent directory does not exist or traversal was detected.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$target_folder_path = $parent_resolved . DIRECTORY_SEPARATOR . $sanitized_name;

		// Safety Check 2: Check if already exists
		if ( file_exists( $target_folder_path ) ) {
			return new \WP_Error(
				'pixgoo_folder_exists',
				__( 'A file or folder with this name already exists.', 'wpcodely-image-optimizer' ),
				array( 'status' => 409 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$created = $fs->mkdir( $target_folder_path, FS_CHMOD_DIR );
		if ( ! $created ) {
			return new \WP_Error(
				'pixgoo_mkdir_failed',
				__( 'Failed to create directory. Please verify filesystem permissions.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}

		self::invalidate_folder_size_cache( $relative_path );

		return array(
			'name'        => $sanitized_name,
			'path'        => trim( $relative_path, '/' ) . '/' . $sanitized_name,
			'type'        => 'folder',
			'permissions' => '0755',
			'modified'    => time(),
		);
	}

	/**
	 * Creates a new empty file inside the target parent path.
	 *
	 * @param string $relative_path Target parent directory relative path.
	 * @param string $name          New file name (e.g. script.php, styles.css).
	 * @return array|\WP_Error Details of the created file, or WP_Error.
	 */
	public static function create_file( string $relative_path, string $name, string $content = '' ) {
		$sanitized_name = PixGoo_FM_Security::sanitize_item_name( $name );
		if ( empty( $sanitized_name ) ) {
			return new \WP_Error(
				'pixgoo_invalid_name',
				__( 'Invalid file name provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		$sec_check = PixGoo_FM_Security::validate_file_upload_security( $sanitized_name );
		if ( is_wp_error( $sec_check ) ) {
			return $sec_check;
		}

		$ext = strtolower( pathinfo( $sanitized_name, PATHINFO_EXTENSION ) );
		if ( 'svg' === $ext && ! empty( $content ) ) {
			$sanitized_svg = PixGoo_FM_Security::sanitize_svg_content( $content );
			if ( is_wp_error( $sanitized_svg ) ) {
				return $sanitized_svg;
			}
			$content = $sanitized_svg;
		}

		// Safety Check 1: Resolve parent directory
		$parent_resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $parent_resolved || ! is_dir( $parent_resolved ) ) {
			return new \WP_Error(
				'pixgoo_parent_not_found',
				__( 'Parent directory does not exist or is invalid.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$target_file_path = $parent_resolved . DIRECTORY_SEPARATOR . $sanitized_name;

		// Safety Check 2: Check if already exists
		if ( file_exists( $target_file_path ) ) {
			return new \WP_Error(
				'pixgoo_file_exists',
				__( 'A file with this name already exists in this directory.', 'wpcodely-image-optimizer' ),
				array( 'status' => 409 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$written = $fs->put_contents( $target_file_path, $content, FS_CHMOD_FILE );
		if ( ! $written ) {
			return new \WP_Error(
				'pixgoo_file_create_failed',
				__( 'Failed to create new file on disk.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}

		self::invalidate_folder_size_cache( $relative_path );

		$ext = strtolower( pathinfo( $sanitized_name, PATHINFO_EXTENSION ) );

		return array(
			'name'         => $sanitized_name,
			'path'         => trim( $relative_path, '/' ) . '/' . $sanitized_name,
			'type'         => 'file',
			'size'         => 0,
			'extension'    => $ext,
			'permissions'  => '0644',
			'is_protected' => PixGoo_FM_Security::is_protected_file( $target_file_path ),
			'is_editable'  => PixGoo_FM_Security::is_editable_extension( $sanitized_name ),
			'modified'     => time(),
		);
	}

	/**
	 * Scans given relative paths (files or directories recursively) for files currently marked as used
	 * in the plugin's PixGoo_Usage_Indexer or post content / meta references.
	 *
	 * Hardened with:
	 * 1. Time Budget Guard (prevents PHP timeouts on large directories)
	 * 2. Prefix-Safe Relative Path Derivation (uses strpos/substr instead of global str_replace)
	 * 3. Symlink Loop Protection (skips symlinks to prevent infinite recursion)
	 *
	 * @param string[] $relative_paths Array of relative item paths.
	 * @param float    $start_time     Optional shared microtime start time from caller.
	 * @param float    $time_budget    Optional shared max execution time budget from caller.
	 * @return array Array containing 'used_files' list and 'scan_incomplete' boolean flag.
	 */
	public static function check_used_files_in_paths( array $relative_paths, float $start_time = 0.0, float $time_budget = 0.0 ): array {
		$used_files      = array();
		$scan_incomplete = false;

		if ( $start_time <= 0.0 ) {
			$start_time = microtime( true );
		}
		if ( $time_budget <= 0.0 ) {
			$raw_limit    = (int) ini_get( 'max_execution_time' );
			$is_unlimited = ( 0 === $raw_limit );
			// Apply a 75% max_execution_time budget or 60s for VPS/unlimited
			$time_budget = $is_unlimited ? 60.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );
		}

		$root_path = PixGoo_FM_Security::get_root();
		$norm_root = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $root_path ) : str_replace( '\\', '/', $root_path );
		$norm_root = trailingslashit( $norm_root );

		foreach ( $relative_paths as $rel_path ) {
			if ( ( microtime( true ) - $start_time ) > $time_budget ) {
				$scan_incomplete = true;
				break;
			}

			$resolved = PixGoo_FM_Security::resolve_path( (string) $rel_path );
			if ( false === $resolved || ! file_exists( $resolved ) ) {
				continue;
			}

			// Symlink safety: do not follow symlinks at the root level
			if ( is_link( $resolved ) ) {
				continue;
			}

			// If it's a directory, scan all files inside recursively
			if ( is_dir( $resolved ) ) {
				try {
					// Instantiate with RecursiveCallbackFilterIterator to prevent descending into symlinked directories
					$dir_iterator    = new \RecursiveDirectoryIterator(
						$resolved,
						\FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS
					);
					$filter_iterator = new \RecursiveCallbackFilterIterator(
						$dir_iterator,
						function ( \SplFileInfo $current ) {
							if ( $current->isLink() || is_link( $current->getPathname() ) ) {
								return false;
							}
							return true;
						}
					);
					$iterator        = new \RecursiveIteratorIterator(
						$filter_iterator,
						\RecursiveIteratorIterator::LEAVES_ONLY
					);

					foreach ( $iterator as $file ) {
						// Time budget check inside the recursive file loop
						if ( ( microtime( true ) - $start_time ) > $time_budget ) {
							$scan_incomplete = true;
							break 2; // Exit iterator and outer loop
						}

						// Symlink Safety Check: skip symlinks to avoid infinite loops or escaping root
						if ( $file->isLink() || is_link( $file->getPathname() ) ) {
							continue;
						}

						if ( ! $file->isFile() ) {
							continue;
						}

						$file_abs_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $file->getPathname() ) : str_replace( '\\', '/', $file->getPathname() );

						// Exclude security stub / protected files from usage check
						if ( PixGoo_FM_Security::is_protected_file( $file_abs_path ) ) {
							continue;
						}

						// Safe Relative Path Derivation (prefix check only)
						if ( 0 === strpos( $file_abs_path, $norm_root ) ) {
							$file_rel_path = substr( $file_abs_path, strlen( $norm_root ) );
						} else {
							$file_rel_path = ltrim( str_replace( $norm_root, '', $file_abs_path ), '/\\' );
						}

						$usage_info = self::check_single_file_usage( $file_abs_path, $file_rel_path );
						if ( ! empty( $usage_info['is_used'] ) ) {
							$used_files[] = $usage_info;
						}
					}
				} catch ( \Exception $e ) {
					if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[WPCodely FM Core] Folder usage scan error: ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
				}
			} else {
				// Single file check
				if ( PixGoo_FM_Security::is_protected_file( $resolved ) ) {
					continue;
				}

				// Safe Relative Path Derivation
				$norm_resolved = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $resolved ) : str_replace( '\\', '/', $resolved );
				if ( 0 === strpos( $norm_resolved, $norm_root ) ) {
					$safe_rel_path = substr( $norm_resolved, strlen( $norm_root ) );
				} else {
					$safe_rel_path = (string) $rel_path;
				}

				$usage_info = self::check_single_file_usage( $resolved, $safe_rel_path );
				if ( ! empty( $usage_info['is_used'] ) ) {
					$used_files[] = $usage_info;
				}
			}
		}

		return array(
			'used_files'      => $used_files,
			'scan_incomplete' => $scan_incomplete,
		);
	}

	/**
	 * Helper to check if a single file is used on the site.
	 *
	 * @param string $abs_path Absolute path.
	 * @param string $rel_path Relative path.
	 * @return array
	 */
	public static function check_single_file_usage( string $abs_path, string $rel_path ): array {
		$attachment_id = 0;
		if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
			$attachment_id = PixGoo_FM_Media_Sync::get_attachment_id_by_path( $rel_path );
		}
		if ( ! $attachment_id && function_exists( 'attachment_url_to_postid' ) ) {
			$upload_dir    = wp_upload_dir();
			$file_url      = str_replace( wp_normalize_path( $upload_dir['basedir'] ), $upload_dir['baseurl'], wp_normalize_path( $abs_path ) );
			$attachment_id = attachment_url_to_postid( $file_url );
		}

		$locations = array();
		$is_used   = false;
		$usage_cnt = 0;

		if ( $attachment_id > 0 && class_exists( 'PixGoo_Usage_Indexer' ) ) {
			$check             = PixGoo_Usage_Indexer::check_attachments_usage( array( $attachment_id ) );
			$item_last_scanned = null;
			if ( ! empty( $check['items'][0] ) ) {
				$item              = $check['items'][0];
				$is_used           = ! empty( $item['is_used'] );
				$item_last_scanned = isset( $item['last_scanned_at'] ) ? $item['last_scanned_at'] : null;
				if ( ! empty( $item['locations'] ) && is_array( $item['locations'] ) ) {
					foreach ( $item['locations'] as $loc ) {
						$locations[] = ! empty( $loc['display'] ) ? $loc['display'] : ( ! empty( $loc['title'] ) ? $loc['title'] : 'Content' );
					}
				}
				$usage_cnt = count( $locations );
			}

			$is_stale = true;
			$ttl_days = (int) apply_filters( 'pixgoo_usage_cache_ttl_days', 30 );
			if ( ! empty( $item_last_scanned ) ) {
				$scanned_time = strtotime( $item_last_scanned ); // it's already an ISO UTC string
				if ( $scanned_time && time() - $scanned_time < $ttl_days * DAY_IN_SECONDS ) {
					$is_stale = false;
				}
			}

			// If the cached check says unused OR is stale, double-verify with live scan to close false-negative gap
			if ( ! $is_used || $is_stale ) {
				$live_check = PixGoo_Usage_Indexer::pixgoo_is_attachment_used( $attachment_id );
				if ( ! empty( $live_check['is_used'] ) ) {
					$is_used   = true;
					$locations = array();
					if ( ! empty( $live_check['sources'] ) && is_array( $live_check['sources'] ) ) {
						foreach ( $live_check['sources'] as $src ) {
							if ( ! is_array( $src ) ) {
								continue;
							}
							$loc_title  = ! empty( $src['post_title'] ) ? $src['post_title'] : ( ! empty( $src['field_label'] ) ? $src['field_label'] : 'Content' );
							$post_type  = ! empty( $src['post_type'] ) ? $src['post_type'] : '';
							$field_type = ! empty( $src['field_type'] ) ? $src['field_type'] : '';

							$type_display = 'Page';
							if ( 'min_age_rule' === $field_type ) {
								$type_display = 'Recently Uploaded';
							} elseif ( 'exclusion_rule' === $field_type ) {
								$type_display = 'Excluded by Settings';
							} elseif ( 'elementor' === $field_type || false !== strpos( strtolower( $post_type ), 'elementor' ) ) {
								$type_display = 'Elementor Section';
							} elseif ( 'woocommerce_gallery' === $field_type || 'product' === strtolower( $post_type ) ) {
								$type_display = 'WooCommerce Product';
							} elseif ( 'theme_customizer' === $field_type || 'site_option' === $field_type ) {
								$type_display = 'Theme Setting';
							} elseif ( 'featured_image' === $field_type ) {
								$type_display = ! empty( $post_type ) ? ucfirst( $post_type ) . ' (Featured Image)' : 'Featured Image';
							} elseif ( ! empty( $post_type ) ) {
								$type_display = ucfirst( $post_type );
							}

							$locations[] = sprintf( '%s (%s)', $loc_title, $type_display );
						}
					}
					$usage_cnt = count( $locations );
				} else {
					$is_used   = false;
					$locations = array();
					$usage_cnt = 0;
				}

				// Self-heal the stale cache table wp_pixgoo_attachment_usage for this attachment
				PixGoo_Usage_Indexer::update_attachment_usage_record( $attachment_id, $live_check );
			}
		} else {
			// Fallback: search post_content for filename reference
			global $wpdb;
			$upload_dir     = wp_upload_dir();
			$basedir        = wp_normalize_path( $upload_dir['basedir'] );
			$normalized_abs = wp_normalize_path( $abs_path );

			$relative_upload_path = '';
			if ( ! empty( $basedir ) && strpos( $normalized_abs, $basedir ) === 0 ) {
				$relative_upload_path = ltrim( substr( $normalized_abs, strlen( $basedir ) ), '/' );
			}

			$rows = array();

			if ( ! empty( $relative_upload_path ) ) {
				$relative_escaped = str_replace( '/', '\/', $relative_upload_path );
				$rows             = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT ID, post_title, post_type FROM {$wpdb->posts}
						 WHERE post_status IN ('publish', 'draft', 'pending', 'future', 'private')
						   AND post_type NOT IN ('attachment', 'revision')
						   AND ( post_content LIKE %s OR post_content LIKE %s )
						 LIMIT 5",
						'%' . $wpdb->esc_like( $relative_upload_path ) . '%',
						'%' . $wpdb->esc_like( $relative_escaped ) . '%'
					)
				);
			} else {
				$basename = basename( $abs_path );
				if ( ! empty( $basename ) && strlen( $basename ) > 3 ) {
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT ID, post_title, post_type FROM {$wpdb->posts}
							 WHERE post_status IN ('publish', 'draft', 'pending', 'future', 'private')
							   AND post_type NOT IN ('attachment', 'revision')
							   AND post_content LIKE %s
							 LIMIT 5",
							'%' . $wpdb->esc_like( $basename ) . '%'
						)
					);
				}
			}

			if ( ! empty( $rows ) ) {
				$is_used = true;
				foreach ( $rows as $r ) {
					$locations[] = sprintf( '%s (%s)', $r->post_title ? $r->post_title : "Post #{$r->ID}", ucfirst( $r->post_type ) );
				}
				$usage_cnt = count( $locations );
			}
		}

		return array(
			'path'          => $rel_path,
			'attachment_id' => $attachment_id > 0 ? $attachment_id : null,
			'is_used'       => $is_used,
			'usage_count'   => $usage_cnt,
			'locations'     => $locations,
		);
	}

	/**
	 * Deletes one or multiple files/folders by moving them safely to pixgoo/trash/files.
	 *
	 * @param string[] $relative_paths Array of relative item paths to delete.
	 * @param array    $options Optional behavior flags ('skip_used', 'override_used').
	 * @return array|\WP_Error Result summary with deleted items list, or WP_Error.
	 */
	public static function delete( array $relative_paths, array $options = array() ) {
		if ( empty( $relative_paths ) ) {
			return new \WP_Error(
				'pixgoo_empty_delete_payload',
				__( 'No items specified for deletion.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$skip_used     = ! empty( $options['skip_used'] );
		$override_used = ! empty( $options['override_used'] );

		// Ensure trash folder exists inside WPCodely consolidated storage
		$trash_dir = PixGoo_Storage_Paths::get_trash_files_dir();
		if ( ! is_dir( $trash_dir ) ) {
			$fs->mkdir( $trash_dir, FS_CHMOD_DIR );
			// Add index.php and .htaccess for security inside trash
			$fs->put_contents( $trash_dir . '/index.php', '<?php // Silence is golden.', FS_CHMOD_FILE );
			$fs->put_contents( $trash_dir . '/.htaccess', 'Deny from all', FS_CHMOD_FILE );
		}

		$deleted_items      = array();
		$failed_items       = array();
		$skipped_used_items = array();
		$remaining_items    = array();
		$time_limit_hit     = false;

		$start_time   = microtime( true );
		$raw_limit    = (int) ini_get( 'max_execution_time' );
		$is_unlimited = ( 0 === $raw_limit );
		// When unlimited (0 in CLI/VPS), apply a generous 90s safety window against HTTP reverse-proxy/gateway timeouts
		$time_budget = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );

		$total_requested = count( $relative_paths );

		for ( $i = 0; $i < $total_requested; $i++ ) {
			$rel_path = $relative_paths[ $i ];

			// Runtime Safety Check: Prevent PHP fatal timeout if running on a slow/busy host
			if ( ( microtime( true ) - $start_time ) > $time_budget ) {
				$time_limit_hit = true;
				for ( $j = $i; $j < $total_requested; $j++ ) {
					$remaining_items[] = $relative_paths[ $j ];
					$failed_items[]    = array(
						'path'   => $relative_paths[ $j ],
						'reason' => __( 'Execution time limit approached; stopped to prevent server timeout.', 'wpcodely-image-optimizer' ),
					);
				}
				break; // Exit loop on budget hit
			}

			// Safety Check 1: Resolve canonical path
			$resolved = PixGoo_FM_Security::resolve_path( (string) $rel_path );
			if ( false === $resolved || ! file_exists( $resolved ) ) {
				$failed_items[] = array(
					'path'   => $rel_path,
					'reason' => __( 'Path could not be resolved or does not exist.', 'wpcodely-image-optimizer' ),
				);
				continue;
			}

			// Safety Check 2: Protect system critical files (.htaccess, index.php, etc.) from deletion
			if ( PixGoo_FM_Security::is_protected_file( $resolved ) ) {
				$failed_items[] = array(
					'path'   => $rel_path,
					'reason' => __( 'Protected system file cannot be deleted and remains in place.', 'wpcodely-image-optimizer' ),
				);
				continue;
			}

			// Do not allow deleting the root directory or wp-content itself
			if ( $resolved === PixGoo_FM_Security::get_root() || $resolved === WP_CONTENT_DIR ) {
				$failed_items[] = array(
					'path'   => $rel_path,
					'reason' => __( 'Root directories cannot be deleted.', 'wpcodely-image-optimizer' ),
				);
				continue;
			}

			// Pre-check: Usage check if skip_used is enabled
			if ( $skip_used && ! $override_used ) {
				$scan_res = self::check_used_files_in_paths( array( $rel_path ), $start_time, $time_budget );
				if ( ! empty( $scan_res['scan_incomplete'] ) ) {
					$time_limit_hit = true;
					for ( $j = $i; $j < $total_requested; $j++ ) {
						$remaining_items[] = $relative_paths[ $j ];
						$failed_items[]    = array(
							'path'   => $relative_paths[ $j ],
							'reason' => __( 'Execution time limit approached during usage scan; stopped to prevent server timeout.', 'wpcodely-image-optimizer' ),
						);
					}
					break;
				}

				$found_used = ! empty( $scan_res['used_files'] ) ? $scan_res['used_files'] : ( ( is_array( $scan_res ) && isset( $scan_res[0] ) ) ? $scan_res : array() );
				if ( ! empty( $found_used ) ) {
					$skipped_used_items[] = $rel_path;
					continue;
				}
			}

			// Pre-check: Determine if the item is a WordPress Media Library attachment
			$attachment_id = 0;
			if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
				$attachment_id = PixGoo_FM_Media_Sync::get_attachment_id_by_path( (string) $rel_path );
			}

			if ( $attachment_id > 0 ) {
				// Media attachment: route directly to pixgoo/trash/media/{attachment_id}/
				if ( class_exists( 'PixGoo_Ajax_Trash' ) ) {
					$trash_res = PixGoo_Ajax_Trash::pixgoo_soft_delete_attachment( $attachment_id );
					if ( ! empty( $trash_res['success'] ) ) {
						$deleted_items[] = $rel_path;
						self::delete_cached_thumbnail_for_path( $resolved );
						self::invalidate_folder_size_cache( (string) $rel_path );
						if ( class_exists( 'PixGoo_FM_Logger' ) ) {
							PixGoo_FM_Logger::log( 'media_sync_trash', "Attachment #{$attachment_id} ({$rel_path}) moved directly to Media Trash." );
						}
					} else {
						$failed_items[] = array(
							'path'   => $rel_path,
							'reason' => ! empty( $trash_res['message'] ) ? $trash_res['message'] : __( 'Failed to move media attachment to trash.', 'wpcodely-image-optimizer' ),
						);
					}
				} else {
					// Standalone fallback: move file and thumbnails to trash/media/{attachment_id}/ and set postmeta
					$media_trash_dir = class_exists( 'PixGoo_Storage_Paths' )
						? PixGoo_Storage_Paths::get_trash_media_dir( $attachment_id )
						: trailingslashit( wp_upload_dir()['basedir'] ) . 'wpcodely-image-optimizer/trash/media/' . $attachment_id . '/';

					if ( ! file_exists( $media_trash_dir ) ) {
						wp_mkdir_p( $media_trash_dir );
					}

					$dest_main = trailingslashit( $media_trash_dir ) . basename( $resolved );
					if ( $fs->move( $resolved, $dest_main, true ) ) {
						// Also move thumbnails
						$metadata = wp_get_attachment_metadata( $attachment_id );
						$base_dir = dirname( $resolved ) . '/';
						if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
							foreach ( $metadata['sizes'] as $size_info ) {
								if ( ! empty( $size_info['file'] ) ) {
									$thumb_src = $base_dir . $size_info['file'];
									if ( file_exists( $thumb_src ) ) {
										$fs->move( $thumb_src, trailingslashit( $media_trash_dir ) . $size_info['file'], true );
									}
								}
							}
						}

						update_post_meta( $attachment_id, '_pixgoo_trashed', '1' );
						update_post_meta( $attachment_id, '_pixgoo_trashed_date', current_time( 'mysql' ) );
						update_post_meta( $attachment_id, '_pixgoo_original_path', $resolved );
						wp_update_post( array(
							'ID'          => $attachment_id,
							'post_status' => 'trash',
						) );

						$deleted_items[] = $rel_path;
						self::delete_cached_thumbnail_for_path( $resolved );
						self::invalidate_folder_size_cache( (string) $rel_path );
					} else {
						$failed_items[] = array(
							'path'   => $rel_path,
							'reason' => __( 'Filesystem move to media trash operation failed.', 'wpcodely-image-optimizer' ),
						);
					}
				}
				continue;
			}

			// Raw non-media file or folder: move to isolated unique_id folder inside trash/files/ and record in the trash list (database)
			$is_folder     = is_dir( $resolved );
			$item_basename = basename( $resolved );
			$unique_id     = function_exists( 'wp_generate_uuid4' )
				? wp_generate_uuid4()
				: sprintf( '%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0x0fff ) | 0x4000, mt_rand( 0, 0x3fff ) | 0x8000, mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ) );

			$item_trash_dir = $trash_dir . DIRECTORY_SEPARATOR . $unique_id;
			if ( ! is_dir( $item_trash_dir ) ) {
				wp_mkdir_p( $item_trash_dir );
			}

			$trash_dest = $item_trash_dir . DIRECTORY_SEPARATOR . $item_basename;
			$item_size  = self::get_item_size_raw( $resolved );

			$moved = $fs->move( $resolved, $trash_dest, true );
			if ( $moved ) {
				$current_user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
				$deleted_by   = ( $current_user && $current_user->exists() ) ? $current_user->user_login : 'admin';

				// Relative trash path
				$trash_path = self::TRASH_FOLDER_NAME . '/' . $unique_id . '/' . $item_basename;

				$manifest_entry = array(
					'id'            => $unique_id,
					'original_path' => (string) $rel_path,
					'trash_path'    => $trash_path,
					'deleted_at'    => current_time( 'mysql' ),
					'deleted_by'    => $deleted_by,
					'size'          => $item_size,
					'is_folder'     => $is_folder,
				);

				$manifest_saved = self::append_to_trash_manifest( $manifest_entry );

				if ( ! $manifest_saved ) {
					// Rollback: move item back from trash to original location
					$fs->move( $trash_dest, $resolved, true );
					if ( is_dir( $item_trash_dir ) ) {
						@rmdir( $item_trash_dir );
					}
					$failed_items[] = array(
						'path'   => $rel_path,
						'reason' => __( 'Failed to record item in trash manifest. Moved back to original path.', 'wpcodely-image-optimizer' ),
					);
				} else {
					$deleted_items[] = $rel_path;
					if ( $is_folder ) {
						self::delete_cached_thumbnails_under_directory( $resolved );
					} else {
						self::delete_cached_thumbnail_for_path( $resolved );
					}
					self::invalidate_folder_size_cache( (string) $rel_path );

					if ( class_exists( 'PixGoo_FM_Logger' ) ) {
						PixGoo_FM_Logger::log( 'delete', "Moved '{$rel_path}' to File Trash [ID: {$unique_id}]" );
					}
				}
			} else {
				$failed_items[] = array(
					'path'   => $rel_path,
					'reason' => __( 'Filesystem move to trash operation failed.', 'wpcodely-image-optimizer' ),
				);
			}
		}

		if ( ! empty( $deleted_items ) && class_exists( 'PixGoo_FM_Media_Sync' ) ) {
			try {
				PixGoo_FM_Media_Sync::sync_delete_batch( $deleted_items );
			} catch ( \Throwable $e ) {
				if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[File Manager Media Sync Delete Error] ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
			}
		}

		$moved_count     = count( $deleted_items );
		$remaining_count = count( $remaining_items );
		$is_partial      = $time_limit_hit || ( $remaining_count > 0 && $moved_count > 0 );
		$status          = $is_partial ? 'partial' : 'complete';

		$message = $is_partial
			? sprintf( __( 'Moved %d of %d items to Trash before stopping — folder isn\'t fully empty yet. Run Empty Folder again to continue.', 'wpcodely-image-optimizer' ), $moved_count, $total_requested )
			: sprintf( __( 'Successfully moved %d item(s) to Trash.', 'wpcodely-image-optimizer' ), $moved_count );

		return array(
			'success'         => true,
			'status'          => $status,
			'is_partial'      => $is_partial,
			'moved_count'     => $moved_count,
			'remaining_count' => $remaining_count,
			'total_count'     => $total_requested,
			'deleted'         => $deleted_items,
			'failed'          => $failed_items,
			'skipped_used'    => $skipped_used_items,
			'message'         => $message,
		);
	}

	/**
	 * Option names holding the File System trash list. The list lives in the database
	 * (never in a web-reachable folder), so original paths are not exposed on servers
	 * that ignore .htaccess (nginx, IIS).
	 */
	const TRASH_MANIFEST_OPTION = 'pixgoo_fm_trash_manifest';
	const TRASH_MANIFEST_LOCK   = 'pixgoo_fm_trash_manifest_lock';

	/**
	 * Whether a trash item ID has a safe shape (letters, digits, dash, underscore and
	 * sub-path slashes used by media trash IDs). Dots are rejected, so "../" never passes.
	 *
	 * @param mixed $id Trash item ID.
	 * @return bool
	 */
	private static function is_valid_trash_id( $id ): bool {
		return is_string( $id ) && '' !== $id && strlen( $id ) <= 128 && 1 === preg_match( '#^[A-Za-z0-9_/-]+$#', $id );
	}

	/**
	 * Resolves a path and returns it only when it sits strictly inside one of the plugin's
	 * own trash roots (uploads/wpcodely-image-optimizer/trash/files or /media). Returns an
	 * empty string for anything else (outside the trash, missing, or a symlink escaping it).
	 *
	 * @param string $path Candidate file or folder path.
	 * @return string Normalized real path, or '' when not safely inside the trash.
	 */
	private static function contain_trash_path( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		$real = realpath( $path );
		if ( false === $real ) {
			return '';
		}
		$real  = trailingslashit( wp_normalize_path( $real ) );
		$roots = array(
			PixGoo_Storage_Paths::get_trash_files_dir(),
			PixGoo_Storage_Paths::get_trash_media_dir(),
		);
		foreach ( $roots as $root ) {
			$root_real = realpath( $root );
			if ( false === $root_real ) {
				continue;
			}
			$root_real = trailingslashit( wp_normalize_path( $root_real ) );
			if ( $real !== $root_real && 0 === strpos( $real, $root_real ) ) {
				return untrailingslashit( $real );
			}
		}
		return '';
	}

	/**
	 * Takes a short database lock around a manifest change so two requests cannot overwrite each other.
	 *
	 * @param callable $change Receives the current manifest array and returns the new one.
	 * @return bool True when the change was saved.
	 */
	private static function mutate_trash_manifest( callable $change ): bool {
		global $wpdb;

		$locked = false;
		for ( $i = 0; $i < 50; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic INSERT IGNORE is the only race-free way to take a short lock; options API add_option() is not atomic.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::TRASH_MANIFEST_LOCK, (string) time() ) );
			if ( 1 === (int) $inserted ) {
				$locked = true;
				break;
			}
			// Release a stale lock left by a crashed request (older than 30 seconds).
			wp_cache_delete( self::TRASH_MANIFEST_LOCK, 'options' );
			$held = (int) get_option( self::TRASH_MANIFEST_LOCK, 0 );
			if ( $held > 0 && ( time() - $held ) > 30 ) {
				delete_option( self::TRASH_MANIFEST_LOCK );
			}
			usleep( 100000 );
		}

		if ( ! $locked ) {
			return false;
		}

		wp_cache_delete( self::TRASH_MANIFEST_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$current = self::read_trash_manifest();
		$updated = $change( $current );
		$saved   = is_array( $updated ) ? self::save_trash_manifest( $updated ) : false;

		delete_option( self::TRASH_MANIFEST_LOCK );
		return $saved;
	}

	/**
	 * Reads the File System trash list from the database.
	 *
	 * @return array List of manifest entries.
	 */
	public static function read_trash_manifest(): array {
		$data = get_option( self::TRASH_MANIFEST_OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Saves the File System trash list to the database (not autoloaded).
	 *
	 * @param array $manifest Manifest entries.
	 * @return bool True on success.
	 */
	public static function save_trash_manifest( array $manifest ): bool {
		$value = array_values( $manifest );
		if ( update_option( self::TRASH_MANIFEST_OPTION, $value, false ) ) {
			return true;
		}
		// update_option() returns false when nothing changed; confirm the stored value matches.
		wp_cache_delete( self::TRASH_MANIFEST_OPTION, 'options' );
		return get_option( self::TRASH_MANIFEST_OPTION, array() ) === $value;
	}

	/**
	 * Appends a new entry to the trash list.
	 *
	 * @param array $entry Manifest entry.
	 * @return bool True on success.
	 */
	public static function append_to_trash_manifest( array $entry ): bool {
		return self::mutate_trash_manifest(
			function ( array $manifest ) use ( $entry ): array {
				$manifest[] = $entry;
				return $manifest;
			}
		);
	}

	/**
	 * Removes an entry from the trash list by its unique ID.
	 *
	 * @param string $unique_id Unique ID of the trashed item.
	 * @return bool True on success.
	 */
	public static function remove_from_trash_manifest( string $unique_id ): bool {
		return self::mutate_trash_manifest(
			function ( array $manifest ) use ( $unique_id ): array {
				return array_values(
					array_filter(
						$manifest,
						function ( $entry ) use ( $unique_id ) {
							return ( $entry['id'] ?? '' ) !== $unique_id;
						}
					)
				);
			}
		);
	}

	/**
	 * Gets a single trash manifest entry by unique ID.
	 *
	 * @param string $unique_id Unique ID.
	 * @return array|null Manifest entry or null if not found.
	 */
	public static function get_trash_manifest_entry( string $unique_id ): ?array {
		$manifest = self::read_trash_manifest();
		foreach ( $manifest as $item ) {
			if ( isset( $item['id'] ) && $item['id'] === $unique_id ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Calculates raw item size (file size or recursive folder size).
	 *
	 * @param string $path Absolute file or folder path.
	 * @return int Size in bytes.
	 */
	public static function get_item_size_raw( string $path ): int {
		if ( ! file_exists( $path ) ) {
			return 0;
		}
		if ( is_file( $path ) ) {
			return (int) ( @filesize( $path ) ?: 0 );
		}
		$total = 0;
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					$total += (int) $item->getSize();
				}
			}
		} catch ( \Throwable $e ) {
			// Fallback silent
		}
		return $total;
	}

	/**
	 * Retrieves formatted list of file system trash items from the trash list.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Items per page.
	 * @return array Paginated items array.
	 */
	public static function get_file_trash_items( int $page = 1, int $per_page = 50 ): array {
		$manifest  = self::read_trash_manifest();
		$trash_dir = PixGoo_Storage_Paths::get_trash_files_dir();

		// Sort latest deleted first
		usort( $manifest, function( $a, $b ) {
			$t_a = isset( $a['deleted_at'] ) ? strtotime( $a['deleted_at'] ) : 0;
			$t_b = isset( $b['deleted_at'] ) ? strtotime( $b['deleted_at'] ) : 0;
			return $t_b <=> $t_a;
		} );

		$total_items = count( $manifest );
		$page        = max( 1, $page );
		$per_page    = max( 1, min( 200, $per_page ) );
		$offset      = ( $page - 1 ) * $per_page;
		$paged       = array_slice( $manifest, $offset, $per_page );

		$items = array();
		foreach ( $paged as $entry ) {
			$id          = $entry['id'] ?? '';
			$orig_path   = $entry['original_path'] ?? '';
			$orig_name   = basename( $orig_path );
			$deleted_at  = $entry['deleted_at'] ?? '';
			$deleted_by  = $entry['deleted_by'] ?? 'admin';
			$size        = (int) ( $entry['size'] ?? 0 );
			$is_folder   = ! empty( $entry['is_folder'] );
			$ext         = $is_folder ? '' : strtolower( pathinfo( $orig_name, PATHINFO_EXTENSION ) );
			$item_folder = $trash_dir . DIRECTORY_SEPARATOR . $id;
			$exists      = is_dir( $item_folder );

			$days_in_trash = 0;
			if ( $deleted_at ) {
				$diff          = time() - strtotime( $deleted_at );
				$days_in_trash = max( 0, (int) floor( $diff / DAY_IN_SECONDS ) );
			}

			$image_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif' );
			$is_image   = ! $is_folder && in_array( $ext, $image_exts, true );

			$items[] = array(
				'id'             => $id,
				'name'           => $orig_name,
				'original_path'  => $orig_path,
				'original_dir'   => dirname( $orig_path ),
				'trash_path'     => $entry['trash_path'] ?? ( 'wpcodely-image-optimizer/trash/files/' . $id . '/' . $orig_name ),
				'deleted_at'     => $deleted_at,
				'deleted_by'     => $deleted_by,
				'size'           => $size,
				'size_formatted' => size_format( $size ),
				'is_folder'      => $is_folder,
				'extension'      => $ext,
				'is_image'       => $is_image,
				'days_in_trash'  => $days_in_trash,
				'exists_on_disk' => $exists,
			);
		}

		return array(
			'items'       => $items,
			'total'       => $total_items,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total_items / $per_page ),
		);
	}

	/**
	 * Restores a File System trash item back to its original location using the trash list.
	 *
	 * @param string $unique_id Unique ID of the trashed item.
	 * @return array|\WP_Error Result summary or WP_Error.
	 */
	public static function restore_file_trash_item( string $unique_id, string $mode = 'cancel' ) {
		$unique_id = sanitize_text_field( $unique_id );
		$mode      = sanitize_text_field( $mode );
		if ( ! self::is_valid_trash_id( $unique_id ) ) {
			return new \WP_Error(
				'pixgoo_invalid_trash_id',
				__( 'Invalid trash item ID provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		$entry = self::get_trash_manifest_entry( $unique_id );
		if ( ! $entry ) {
			return new \WP_Error(
				'pixgoo_trash_not_found',
				__( 'Item not found in trash manifest.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$trash_dir   = PixGoo_Storage_Paths::get_trash_files_dir();
		$item_folder = $trash_dir . DIRECTORY_SEPARATOR . $unique_id;

		// a) Media Attachment / Custom Trash Path Fallback Check
		if ( ! is_dir( $item_folder ) ) {
			$media_folder = class_exists( 'PixGoo_Storage_Paths' )
				? PixGoo_Storage_Paths::get_trash_media_dir( $unique_id, $entry['deleted_at'] ?? '' )
				: '';
			if ( ! empty( $media_folder ) && is_dir( $media_folder ) ) {
				$item_folder = rtrim( $media_folder, '/\\' );
			}
		}

		// Only ever touch folders that really sit inside the plugin's own trash.
		$item_folder = self::contain_trash_path( $item_folder );

		if ( '' === $item_folder || ! is_dir( $item_folder ) ) {
			self::remove_from_trash_manifest( $unique_id );
			return new \WP_Error(
				'pixgoo_trash_folder_missing',
				__( 'Trashed item folder is missing on disk.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$folder_contents = array_diff( scandir( $item_folder ), array( '.', '..' ) );
		if ( empty( $folder_contents ) ) {
			@rmdir( $item_folder );
			self::remove_from_trash_manifest( $unique_id );
			return new \WP_Error(
				'pixgoo_trash_empty',
				__( 'Trashed item payload is empty.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$item_name = reset( $folder_contents );
		$src_path  = $item_folder . DIRECTORY_SEPARATOR . $item_name;

		// b) Target Path & Boundary Check with Non-Existent File Support & Debug Logging
		$orig_rel_path = $entry['original_path'];

		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'restore_debug', "Evaluating restore destination for ID [{$unique_id}]: original_path = '{$orig_rel_path}'" );
		}

		$clean_rel_path = $orig_rel_path;
		if ( 0 === strpos( $clean_rel_path, ABSPATH ) ) {
			$clean_rel_path = substr( $clean_rel_path, strlen( ABSPATH ) );
		}
		$clean_rel_path = ltrim( str_replace( array( '\\', '//' ), '/', $clean_rel_path ), '/' );

		$target_resolved = PixGoo_FM_Security::resolve_path( $clean_rel_path );
		if ( false === $target_resolved ) {
			$parent_rel      = dirname( $clean_rel_path );
			$parent_resolved = PixGoo_FM_Security::resolve_path( '.' === $parent_rel ? '' : $parent_rel );
			if ( false !== $parent_resolved ) {
				$candidate_resolved = rtrim( $parent_resolved, '/\\' ) . DIRECTORY_SEPARATOR . basename( $clean_rel_path );
				$root_norm          = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( PixGoo_FM_Security::get_root() ) : PixGoo_FM_Security::get_root();
				$cand_norm          = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $candidate_resolved ) : $candidate_resolved;
				if ( 0 === strpos( $cand_norm, $root_norm . '/' ) || $cand_norm === $root_norm ) {
					$target_resolved = $cand_norm;
				}
			}
		}

		if ( false === $target_resolved ) {
			if ( class_exists( 'PixGoo_FM_Logger' ) ) {
				PixGoo_FM_Logger::log( 'restore_error', "Boundary check failed for ID [{$unique_id}]: original_path='{$orig_rel_path}', clean_rel_path='{$clean_rel_path}'" );
			}
			return new \WP_Error(
				'pixgoo_restore_invalid_destination',
				__( 'Target restoration path violates root directory boundaries.', 'wpcodely-image-optimizer' ),
				array( 'status' => 403, 'original_path' => $orig_rel_path )
			);
		}

		$target_dir = dirname( $target_resolved );
		if ( ! is_dir( $target_dir ) ) {
			wp_mkdir_p( $target_dir );
		}

		// c) Collision Check with Metadata in WP_Error & Choice Support
		if ( file_exists( $target_resolved ) ) {
			if ( 'overwrite' === $mode ) {
				wp_delete_file( $target_resolved );
			} elseif ( 'rename' === $mode ) {
				$info     = pathinfo( $target_resolved );
				$ext      = ! empty( $info['extension'] ) ? '.' . $info['extension'] : '';
				$filename = $info['filename'];
				$dir      = $info['dirname'];
				$i        = 1;
				do {
					$candidate = $dir . DIRECTORY_SEPARATOR . $filename . ' (' . $i . ')' . $ext;
					$i++;
				} while ( file_exists( $candidate ) );
				$target_resolved = $candidate;
			} else {
				$stat = @stat( $target_resolved );
				return new \WP_Error(
					'pixgoo_restore_collision',
					sprintf( __( 'An item already exists at "%s". Please choose how to handle the collision.', 'wpcodely-image-optimizer' ), $orig_rel_path ),
					array(
						'status'             => 409,
						'collision'          => true,
						'target_path'        => $orig_rel_path,
						'resolved_target'    => $target_resolved,
						'existing_file_size' => $stat ? (int) $stat['size'] : 0,
						'existing_file_date' => $stat ? gmdate( 'Y-m-d H:i:s', $stat['mtime'] ) : '',
					)
				);
			}
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$moved = $fs->move( $src_path, $target_resolved, true );
		if ( ! $moved ) {
			return new \WP_Error(
				'pixgoo_restore_failed',
				__( 'Failed to move item back to original destination.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}

		self::invalidate_folder_size_cache( $orig_rel_path );

		@rmdir( $item_folder );
		self::remove_from_trash_manifest( $unique_id );

		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'restore', "Restored '{$orig_rel_path}' from File Trash [ID: {$unique_id}]" );
		}

		return array(
			'success'       => true,
			'message'       => sprintf( __( '"%s" has been restored to its original location.', 'wpcodely-image-optimizer' ), basename( $orig_rel_path ) ),
			'id'            => $unique_id,
			'original_path' => $orig_rel_path,
		);
	}

	/**
	 * Permanently deletes a File System trash item and removes its manifest entry.
	 *
	 * @param string $unique_id Unique ID of the trashed item.
	 * @return array|\WP_Error Result summary or WP_Error.
	 */
	public static function delete_file_trash_item_permanently( string $unique_id ) {
		$unique_id = sanitize_text_field( $unique_id );
		if ( ! self::is_valid_trash_id( $unique_id ) ) {
			return new \WP_Error(
				'pixgoo_invalid_trash_id',
				__( 'Invalid trash item ID provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		$trash_dir   = PixGoo_Storage_Paths::get_trash_files_dir();
		$item_folder = $trash_dir . DIRECTORY_SEPARATOR . $unique_id;

		$entry = self::get_trash_manifest_entry( $unique_id );
		if ( ! is_dir( $item_folder ) ) {
			$media_folder = class_exists( 'PixGoo_Storage_Paths' )
				? PixGoo_Storage_Paths::get_trash_media_dir( $unique_id, $entry['deleted_at'] ?? '' )
				: '';
			if ( ! empty( $media_folder ) && is_dir( $media_folder ) ) {
				$item_folder = rtrim( $media_folder, '/\\' );
			}
		}

		// Only ever delete folders that really sit inside the plugin's own trash.
		$item_folder = self::contain_trash_path( $item_folder );

		if ( '' !== $item_folder && is_dir( $item_folder ) ) {
			if ( class_exists( 'PixGoo_Cron' ) && method_exists( 'PixGoo_Cron', 'delete_directory_recursively' ) ) {
				PixGoo_Cron::delete_directory_recursively( $item_folder );
			} else {
				$fs = self::init_filesystem();
				if ( ! is_wp_error( $fs ) ) {
					$fs->delete( $item_folder, true );
				}
			}
		}

		$items = self::read_trash_manifest();
		foreach ( $items as $item ) {
			if ( ( $item['id'] ?? '' ) === $unique_id ) {
				if ( ! empty( $item['original_path'] ) ) {
					$resolved = PixGoo_FM_Security::resolve_path( $item['original_path'] );
					if ( $resolved ) {
						if ( ! empty( $item['is_folder'] ) ) {
							self::delete_cached_thumbnails_under_directory( $resolved );
						} else {
							self::delete_cached_thumbnail_for_path( $resolved );
						}
					}
				}
				break;
			}
		}

		self::remove_from_trash_manifest( $unique_id );

		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'permanent_delete', "Permanently deleted File Trash item [ID: {$unique_id}]" );
		}

		return array(
			'success' => true,
			'message' => __( 'Item permanently deleted from trash.', 'wpcodely-image-optimizer' ),
			'id'      => $unique_id,
		);
	}

	/**
	 * Empties all File System trash items permanently and resets the trash list.
	 *
	 * @return array Result summary.
	 */
	public static function empty_file_trash(): array {
		$trash_dir = PixGoo_Storage_Paths::get_trash_files_dir();

		$start_time   = microtime( true );
		$raw_limit    = (int) ini_get( 'max_execution_time' );
		$is_unlimited = ( 0 === $raw_limit );
		$time_budget  = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );

		$purged          = 0;
		$partial         = false;
		$manifest        = self::read_trash_manifest();
		$remaining_count = 0;

		if ( is_dir( $trash_dir ) ) {
			$items       = array_diff( scandir( $trash_dir ), array( '.', '..', '.htaccess', 'index.php' ) );
			$total_items = count( $items );
			$item_index  = 0;

			foreach ( $items as $item ) {
				if ( ( microtime( true ) - $start_time ) > $time_budget ) {
					$partial         = true;
					$remaining_count = $total_items - $item_index;
					break;
				}

				$item_path = $trash_dir . DIRECTORY_SEPARATOR . $item;
				$deleted   = false;
				if ( is_dir( $item_path ) ) {
					if ( class_exists( 'PixGoo_Cron' ) && method_exists( 'PixGoo_Cron', 'delete_directory_recursively' ) ) {
						PixGoo_Cron::delete_directory_recursively( $item_path );
					} else {
						@rmdir( $item_path );
					}
					$deleted = true;
					$purged++;
				} else {
					wp_delete_file( $item_path );
					if ( ! file_exists( $item_path ) ) {
						$deleted = true;
						$purged++;
					}
				}

				if ( $deleted ) {
					$manifest = array_values( array_filter( $manifest, function( $entry ) use ( $item ) {
						return ( $entry['id'] ?? '' ) !== $item;
					} ) );
					self::save_trash_manifest( $manifest );
				}

				$item_index++;
			}
		}

		if ( ! $partial ) {
			self::save_trash_manifest( array() );
		}

		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'empty_trash', "Emptied File Trash ({$purged} items purged" . ( $partial ? ', partial' : '' ) . ').' );
		}

		$response = array(
			'success' => true,
			'message' => $partial
				? sprintf( __( 'Emptied File Trash partially (%d items removed, %d remaining). Run Empty Trash again to continue.', 'wpcodely-image-optimizer' ), $purged, $remaining_count )
				: sprintf( __( 'Emptied File Trash (%d items removed).', 'wpcodely-image-optimizer' ), $purged ),
			'purged'  => $purged,
		);

		if ( $partial ) {
			$response['partial']   = true;
			$response['remaining'] = $remaining_count;
		}

		return $response;
	}

	/**
	 * Purges expired items from File Manager trash folder (pixgoo/trash/files) older than retention days.
	 *
	 * @param int $days Retention days limit (default 7).
	 * @return int Number of purged filesystem items.
	 */
	public static function purge_expired_trash( int $days = 7 ): int {
		$trash_dir = PixGoo_Storage_Paths::get_trash_files_dir();
		if ( ! is_dir( $trash_dir ) ) {
			return 0;
		}

		if ( $days <= 0 ) {
			return 0;
		}

		$cutoff = time() - ( $days * DAY_IN_SECONDS );
		$purged = 0;

		// 1. Purge indexed entries via the trash list
		$manifest         = self::read_trash_manifest();
		$updated_manifest = array();

		foreach ( $manifest as $entry ) {
			$deleted_time = isset( $entry['deleted_at'] ) ? strtotime( $entry['deleted_at'] ) : 0;
			$unique_id    = $entry['id'] ?? '';
			$item_folder  = $trash_dir . DIRECTORY_SEPARATOR . $unique_id;

			if ( $deleted_time > 0 && $deleted_time <= $cutoff ) {
				// Never build a delete path from an unchecked ID: validate it and confirm it stays inside the trash.
				$safe_folder = self::is_valid_trash_id( $unique_id ) ? self::contain_trash_path( $item_folder ) : '';
				if ( '' !== $safe_folder && is_dir( $safe_folder ) ) {
					if ( class_exists( 'PixGoo_Cron' ) && method_exists( 'PixGoo_Cron', 'delete_directory_recursively' ) ) {
						PixGoo_Cron::delete_directory_recursively( $safe_folder );
					} else {
						@rmdir( $safe_folder );
					}
				}
				$purged++;

				if ( class_exists( 'PixGoo_Logger' ) ) {
					PixGoo_Logger::info(
						sprintf( 'Auto-purged File Manager trash item "%s" [ID: %s] exceeding %d days retention.', $entry['original_path'] ?? $unique_id, $unique_id, $days ),
						array(
							'type'   => 'Delete',
							'source' => 'File Manager Trash',
						)
					);
				}
			} else {
				$updated_manifest[] = $entry;
			}
		}

		self::save_trash_manifest( $updated_manifest );

		// 2. Cleanup for orphaned items that are no longer in the trash list
		$indexed_ids = array_column( $updated_manifest, 'id' );
		$items       = array_diff( scandir( $trash_dir ), array( '.', '..', '.htaccess', 'index.php' ) );

		foreach ( $items as $item ) {
			// Items still listed (and not yet expired) are never touched here.
			if ( in_array( $item, $indexed_ids, true ) ) {
				continue;
			}
			$item_path = self::contain_trash_path( $trash_dir . DIRECTORY_SEPARATOR . $item );
			if ( '' === $item_path ) {
				continue;
			}
			$item_time = null;

			if ( preg_match( '/^(\d{9,11})_/', $item, $matches ) ) {
				$extracted_time = (int) $matches[1];
				if ( $extracted_time > 0 && $extracted_time <= ( time() + 86400 ) ) {
					$item_time = $extracted_time;
				}
			}

			if ( null === $item_time ) {
				$mtime = @filemtime( $item_path );
				if ( false !== $mtime && $mtime > 0 && $mtime <= ( time() + 86400 ) ) {
					$item_time = $mtime;
				}
			}

			if ( null === $item_time || $item_time <= 0 ) {
				continue;
			}

			if ( $item_time <= $cutoff ) {
				if ( is_dir( $item_path ) ) {
					if ( class_exists( 'PixGoo_Cron' ) && method_exists( 'PixGoo_Cron', 'delete_directory_recursively' ) ) {
						PixGoo_Cron::delete_directory_recursively( $item_path );
					}
				} else {
					wp_delete_file( $item_path );
				}
				$purged++;
			}
		}

		// 3. Media trash orphan sweep: purge orphaned quarantine folders whose attachment post no longer exists
		$media_trash_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_trash_media_dir()
			: trailingslashit( wp_upload_dir()['basedir'] ) . 'wpcodely-image-optimizer/trash/media/';

		if ( is_dir( $media_trash_dir ) ) {
			try {
				$candidate_orphans = array();
				$media_base_path   = wp_normalize_path( trailingslashit( $media_trash_dir ) );
				$top_items         = @scandir( $media_base_path );

				if ( is_array( $top_items ) ) {
					$top_items = array_diff( $top_items, array( '.', '..' ) );

					foreach ( $top_items as $top_item ) {
						if ( count( $candidate_orphans ) >= 200 ) {
							break;
						}

						$top_path = $media_base_path . $top_item;
						if ( ! is_dir( $top_path ) ) {
							continue;
						}

						// Check if 4-digit year folder (Standard Layout)
						if ( preg_match( '/^\d{4}$/', $top_item ) ) {
							$month_items = @scandir( $top_path );
							if ( is_array( $month_items ) ) {
								$month_items = array_diff( $month_items, array( '.', '..' ) );
								foreach ( $month_items as $month_item ) {
									if ( count( $candidate_orphans ) >= 200 ) {
										break 2;
									}

									$month_path = $top_path . '/' . $month_item;
									if ( ! is_dir( $month_path ) ) {
										continue;
									}

									// Standard Layout: 2-digit month folder 01-12
									if ( preg_match( '/^(0[1-9]|1[0-2])$/', $month_item ) ) {
										$att_items = @scandir( $month_path );
										if ( is_array( $att_items ) ) {
											$att_items = array_diff( $att_items, array( '.', '..' ) );
											foreach ( $att_items as $att_item ) {
												if ( count( $candidate_orphans ) >= 200 ) {
													break 3;
												}

												$att_path = $month_path . '/' . $att_item;
												if ( is_dir( $att_path ) && preg_match( '/^\d+$/', $att_item ) ) {
													$att_id = (int) $att_item;
													if ( ! get_post( $att_id ) ) {
														$mtime = @filemtime( $att_path );
														if ( $mtime && ( time() - $mtime ) > DAY_IN_SECONDS ) {
															$candidate_orphans[] = array(
																'path'       => $att_path,
																'id'         => $att_id,
																'month_path' => $month_path,
																'year_path'  => $top_path,
															);
														}
													}
												}
											}
										}
									}
								}
							}
						} elseif ( preg_match( '/^\d+$/', $top_item ) ) {
							// Legacy Layout: direct child of pixgoo/trash/media/ with a numeric name
							// Must contain ZERO sub-directories AND at least ONE file.
							$sub_contents = @scandir( $top_path );
							if ( is_array( $sub_contents ) ) {
								$sub_contents   = array_diff( $sub_contents, array( '.', '..' ) );
								$sub_dirs_count = 0;
								$files_count    = 0;

								foreach ( $sub_contents as $sub_item ) {
									if ( is_dir( $top_path . '/' . $sub_item ) ) {
										$sub_dirs_count++;
									} else {
										$files_count++;
									}
								}

								if ( 0 === $sub_dirs_count && $files_count > 0 ) {
									$att_id = (int) $top_item;
									if ( ! get_post( $att_id ) ) {
										$mtime = @filemtime( $top_path );
										if ( $mtime && ( time() - $mtime ) > DAY_IN_SECONDS ) {
											$candidate_orphans[] = array(
												'path' => $top_path,
												'id'   => $att_id,
												'month_path' => null,
												'year_path' => null,
											);
										}
									}
								}
							}
						}
					}
				}

				// Phase 2: Safety Verification & Deletion
				$base_realpath          = realpath( $media_trash_dir );
				$parent_months_to_clean = array();
				$parent_years_to_clean  = array();

				if ( $base_realpath ) {
					$base_realpath = wp_normalize_path( $base_realpath );

					foreach ( $candidate_orphans as $candidate ) {
						$target_path     = $candidate['path'];
						$target_realpath = realpath( $target_path );

						if ( ! $target_realpath ) {
							continue;
						}

						$target_realpath = wp_normalize_path( $target_realpath );

						// Safety 1: Must be inside base_realpath
						if ( 0 !== strpos( $target_realpath, trailingslashit( $base_realpath ) ) ) {
							if ( class_exists( 'PixGoo_Logger' ) ) {
								PixGoo_Logger::error(
									sprintf( 'Orphan sweep safety check failed: Path "%s" is outside media trash base directory.', $target_path ),
									array( 'type' => 'Delete', 'source' => 'Media Trash Purge' )
								);
							}
							continue;
						}

						// Safety 2: Must not be base directory itself
						if ( $target_realpath === $base_realpath ) {
							continue;
						}

						// Safety 3: Must not be a year or month directory
						$rel = ltrim( substr( $target_realpath, strlen( $base_realpath ) ), '/\\' );
						if ( preg_match( '/^\d{4}$/', $rel ) || preg_match( '/^\d{4}[\/\\](0[1-9]|1[0-2])$/', $rel ) ) {
							if ( class_exists( 'PixGoo_Logger' ) ) {
								PixGoo_Logger::error(
									sprintf( 'Orphan sweep safety check failed: Attempted to purge year/month bucket folder "%s".', $target_path ),
									array( 'type' => 'Delete', 'source' => 'Media Trash Purge' )
								);
							}
							continue;
						}

						// Execute deletion on confirmed target
						if ( class_exists( 'PixGoo_Cron' ) && method_exists( 'PixGoo_Cron', 'delete_directory_recursively' ) ) {
							PixGoo_Cron::delete_directory_recursively( $target_path );
						} else {
							@rmdir( $target_path );
						}

						// Verify deletion
						if ( ! is_dir( $target_path ) ) {
							$purged++;

							if ( class_exists( 'PixGoo_Logger' ) ) {
								PixGoo_Logger::info(
									sprintf( 'Purged orphaned media trash folder for non-existent attachment #%d.', $candidate['id'] ),
									array(
										'type'   => 'Delete',
										'source' => 'Media Trash Purge',
									)
								);
							}

							if ( ! empty( $candidate['month_path'] ) ) {
								$parent_months_to_clean[] = $candidate['month_path'];
							}
							if ( ! empty( $candidate['year_path'] ) ) {
								$parent_years_to_clean[] = $candidate['year_path'];
							}
						}
					}

					// Cleanup empty parent month and year folders safely with rmdir
					if ( ! empty( $parent_months_to_clean ) ) {
						foreach ( array_unique( $parent_months_to_clean ) as $p_month ) {
							if ( is_dir( $p_month ) ) {
								@rmdir( $p_month );
							}
						}
					}
					if ( ! empty( $parent_years_to_clean ) ) {
						foreach ( array_unique( $parent_years_to_clean ) as $p_year ) {
							if ( is_dir( $p_year ) ) {
								@rmdir( $p_year );
							}
						}
					}
				}
			} catch ( \Throwable $e ) {
				if ( class_exists( 'PixGoo_Logger' ) ) {
					PixGoo_Logger::error(
						'Error during media trash orphan sweep: ' . $e->getMessage(),
						array(
							'type'   => 'Delete',
							'source' => 'Media Trash Purge',
						)
					);
				}
			}
		}

		return $purged;
	}

	/**
	 * Renames a file or directory.
	 *
	 * @param string $relative_path Original relative path.
	 * @param string $new_name      New filename or folder name.
	 * @return array|\WP_Error Renamed item details, or WP_Error.
	 */
	public static function rename( string $relative_path, string $new_name ) {
		$sanitized_new_name = PixGoo_FM_Security::sanitize_item_name( $new_name );
		if ( empty( $sanitized_new_name ) ) {
			return new \WP_Error(
				'pixgoo_invalid_rename_name',
				__( 'Invalid new name provided.', 'wpcodely-image-optimizer' ),
				array( 'status' => 400 )
			);
		}

		// Safety Check 1: Resolve original path
		$resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved || ! file_exists( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_file_not_found',
				__( 'Target file/folder does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		// Safety Check 2: Protect system files from arbitrary rename
		if ( PixGoo_FM_Security::is_protected_file( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_protected_rename_blocked',
				__( 'Protected system configuration files cannot be renamed.', 'wpcodely-image-optimizer' ),
				array( 'status' => 403 )
			);
		}

		// Safety Check 2b: If target is a file, validate new extension security against whitelist and double-extension rules
		if ( ! is_dir( $resolved ) ) {
			$sec_check = PixGoo_FM_Security::validate_file_upload_security( $sanitized_new_name, $resolved );
			if ( is_wp_error( $sec_check ) ) {
				return $sec_check;
			}
		}

		$parent_dir       = dirname( $resolved );
		$target_dest_path = $parent_dir . DIRECTORY_SEPARATOR . $sanitized_new_name;

		// Safety Check 3: Collision check
		if ( file_exists( $target_dest_path ) ) {
			return new \WP_Error(
				'pixgoo_rename_target_exists',
				__( 'An item with that name already exists in this directory.', 'wpcodely-image-optimizer' ),
				array( 'status' => 409 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$renamed = $fs->move( $resolved, $target_dest_path );
		if ( ! $renamed ) {
			return new \WP_Error(
				'pixgoo_rename_failed',
				__( 'Filesystem rename operation failed.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}

		$root    = PixGoo_FM_Security::get_root();
		$new_rel = ltrim( substr( str_replace( '\\', '/', $target_dest_path ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );

		// Invalidate cached thumbnails for the previous path
		if ( is_dir( $target_dest_path ) ) {
			self::delete_cached_thumbnails_under_directory( $resolved );
		} else {
			self::delete_cached_thumbnail_for_path( $resolved );
		}

		self::invalidate_folder_size_cache( $relative_path );
		self::invalidate_folder_size_cache( $new_rel );

		if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
			try {
				PixGoo_FM_Media_Sync::sync_rename_or_move( $relative_path, $new_rel );
			} catch ( \Throwable $e ) {
				if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[File Manager Media Sync Rename Error] ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
			}
		}

		return array(
			'old_path' => $relative_path,
			'new_path' => $new_rel,
			'name'     => $sanitized_new_name,
		);
	}

	/**
	 * Generates a unique filename/path in a target directory using standard parenthetical numbering:
	 * `{filename} (1).{ext}`, `{filename} (2).{ext}`, `{filename} (3).{ext}`, etc.
	 * Never includes the word "copy".
	 *
	 * @param string $source_path       Full path to the source file or directory.
	 * @param string $dest_dir_resolved Full path to the destination directory.
	 * @return array Array containing 'path' (full target path) and 'name' (filename with extension).
	 */
	public static function get_unique_destination_path( string $source_path, string $dest_dir_resolved ): array {
		$ext  = pathinfo( $source_path, PATHINFO_EXTENSION );
		$name = pathinfo( $source_path, PATHINFO_FILENAME );

		// Strip any trailing " (N)" if present on the base name to calculate from root name cleanly if needed,
		// or increment sequentially from 1 upwards until a non-existent path is found.
		$base_name = $name;
		if ( preg_match( '/^(.*?)\s*\(\d+\)$/', $name, $matches ) ) {
			$base_name = $matches[1];
		}

		$i = 1;
		do {
			$new_name    = $base_name . ' (' . $i . ')' . ( $ext !== '' ? '.' . $ext : '' );
			$target_path = $dest_dir_resolved . DIRECTORY_SEPARATOR . $new_name;
			$i++;
		} while ( file_exists( $target_path ) );

		return array(
			'path' => $target_path,
			'name' => $new_name,
		);
	}

	/**
	 * Moves one or multiple items to a destination directory.
	 *
	 * @param string[] $source_paths    Array of relative source paths.
	 * @param string   $destination_dir Destination directory relative path.
	 * @param array    $resolutions     Optional map of source path => resolution ('rename'|'replace'|'skip').
	 * @return array|\WP_Error Results summary, or WP_Error.
	 */
	public static function move( array $source_paths, string $destination_dir, array $resolutions = array() ) {
		// Safety Check 1: Resolve destination path
		$dest_resolved = PixGoo_FM_Security::resolve_path( $destination_dir );
		if ( false === $dest_resolved || ! is_dir( $dest_resolved ) ) {
			return new \WP_Error(
				'pixgoo_dest_invalid',
				__( 'Destination directory is invalid or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$moved_items  = array();
		$failed_items = array();
		$start_time   = microtime( true );
		$raw_limit    = (int) ini_get( 'max_execution_time' );
		$is_unlimited = ( 0 === $raw_limit );
		// When unlimited (0 in CLI/VPS), apply a generous 90s safety window against HTTP reverse-proxy/gateway timeouts
		$time_budget = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );

		foreach ( $source_paths as $src ) {
			// Runtime Safety Check: Prevent PHP fatal timeout if running on a slow/busy host
			if ( ( microtime( true ) - $start_time ) > $time_budget ) {
				$failed_items[] = array(
					'path'   => $src,
					'reason' => __( 'Execution time limit approached; stopped to prevent server timeout.', 'wpcodely-image-optimizer' ),
				);
				continue;
			}

			$src_resolved = PixGoo_FM_Security::resolve_path( (string) $src );
			if ( false === $src_resolved || ! file_exists( $src_resolved ) ) {
				$failed_items[] = array( 'path' => $src, 'reason' => 'Source not found.' );
				continue;
			}

			// Safety Check 2: Protect system files from displacement
			if ( PixGoo_FM_Security::is_protected_file( $src_resolved ) ) {
				$failed_items[] = array( 'path' => $src, 'reason' => 'Protected files cannot be moved.' );
				continue;
			}

			$resolution = $resolutions[ $src ] ?? '';
			if ( 'skip' === $resolution ) {
				continue;
			}

			$target_item_path = $dest_resolved . DIRECTORY_SEPARATOR . basename( $src_resolved );

			if ( file_exists( $target_item_path ) ) {
				if ( 'rename' === $resolution ) {
					$unique_target    = self::get_unique_destination_path( $src_resolved, $dest_resolved );
					$target_item_path = $unique_target['path'];
				} elseif ( 'replace' === $resolution ) {
					if ( is_dir( $target_item_path ) ) {
						$fs->delete( $target_item_path, true );
					} else {
						$fs->delete( $target_item_path );
					}
				} else {
					$failed_items[] = array( 'path' => $src, 'reason' => 'Target already exists in destination.' );
					continue;
				}
			}

			$moved = $fs->move( $src_resolved, $target_item_path );
			if ( $moved ) {
				$moved_items[] = $src;
				self::invalidate_folder_size_cache( (string) $src );
				self::invalidate_folder_size_cache( $destination_dir );
			} else {
				$failed_items[] = array( 'path' => $src, 'reason' => 'Filesystem move error.' );
			}
		}

		if ( ! empty( $moved_items ) && class_exists( 'PixGoo_FM_Media_Sync' ) ) {
			try {
				$root = PixGoo_FM_Security::get_root();
				foreach ( $moved_items as $src_item ) {
					$src_resolved = PixGoo_FM_Security::resolve_path( (string) $src_item );
					if ( $src_resolved ) {
						$target_item_path = $dest_resolved . DIRECTORY_SEPARATOR . basename( $src_resolved );
						$new_rel          = ltrim( substr( str_replace( '\\', '/', $target_item_path ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
						PixGoo_FM_Media_Sync::sync_rename_or_move( (string) $src_item, $new_rel );
					}
				}
			} catch ( \Throwable $e ) {
				if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[File Manager Media Sync Move Error] ' . $e->getMessage() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
			}
		}

		return array(
			'moved'  => $moved_items,
			'failed' => $failed_items,
		);
	}

	/**
	 * Copies one or multiple items to a destination directory.
	 *
	 * @param string[] $source_paths    Array of relative source paths.
	 * @param string   $destination_dir Destination directory relative path.
	 * @param array    $resolutions     Optional map of source path => resolution ('rename'|'replace'|'skip').
	 * @return array|\WP_Error Results summary, or WP_Error.
	 */
	public static function copy( array $source_paths, string $destination_dir, array $resolutions = array() ) {
		// Safety Check 1: Resolve destination path
		$dest_resolved = PixGoo_FM_Security::resolve_path( $destination_dir );
		if ( false === $dest_resolved || ! is_dir( $dest_resolved ) ) {
			return new \WP_Error(
				'pixgoo_dest_invalid',
				__( 'Destination directory is invalid or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$copied_items = array();
		$failed_items = array();
		$start_time   = microtime( true );
		$raw_limit    = (int) ini_get( 'max_execution_time' );
		$is_unlimited = ( 0 === $raw_limit );
		// When unlimited (0 in CLI/VPS), apply a generous 90s safety window against HTTP reverse-proxy/gateway timeouts
		$time_budget = $is_unlimited ? 90.0 : ( ( $raw_limit > 0 ? $raw_limit : 30 ) * 0.75 );

		foreach ( $source_paths as $src ) {
			// Runtime Safety Check: Prevent PHP fatal timeout if running on a slow/busy host
			if ( ( microtime( true ) - $start_time ) > $time_budget ) {
				$failed_items[] = array(
					'path'   => $src,
					'reason' => __( 'Execution time limit approached; stopped to prevent server timeout.', 'wpcodely-image-optimizer' ),
				);
				continue;
			}

			$src_resolved = PixGoo_FM_Security::resolve_path( (string) $src );
			if ( false === $src_resolved || ! file_exists( $src_resolved ) ) {
				$failed_items[] = array( 'path' => $src, 'reason' => 'Source not found.' );
				continue;
			}

			$resolution = $resolutions[ $src ] ?? '';
			if ( 'skip' === $resolution ) {
				continue;
			}

			$target_item_path = $dest_resolved . DIRECTORY_SEPARATOR . basename( $src_resolved );
			if ( file_exists( $target_item_path ) ) {
				if ( 'replace' === $resolution ) {
					if ( is_dir( $target_item_path ) ) {
						$fs->delete( $target_item_path, true );
					} else {
						$fs->delete( $target_item_path );
					}
				} else {
					// Default or 'rename': Create numbered duplicate ({filename} (1).{ext}) if already exists
					$unique_target    = self::get_unique_destination_path( $src_resolved, $dest_resolved );
					$target_item_path = $unique_target['path'];
				}
			}

			$copied = false;
			if ( is_dir( $src_resolved ) ) {
				$copied = copy_dir( $src_resolved, $target_item_path );
			} else {
				if ( @copy( $src_resolved, $target_item_path ) ) {
					$copied = true;
					$perms  = @fileperms( $src_resolved );
					if ( false !== $perms ) {
						@chmod( $target_item_path, $perms & 0777 );
					}
				}
			}

			if ( $copied ) {
				$copied_items[] = $src;
				self::invalidate_folder_size_cache( $destination_dir );
			} else {
				$failed_items[] = array( 'path' => $src, 'reason' => 'Filesystem copy error.' );
			}
		}

		return array(
			'copied' => $copied_items,
			'failed' => $failed_items,
		);
	}

	/**
	 * Duplicates a single item in the same directory using {filename} (1).{ext} numbering.
	 *
	 * @param string $relative_path Relative path to the item to duplicate.
	 * @return array|\WP_Error Duplicated item info, or WP_Error.
	 */
	public static function duplicate( string $relative_path ) {
		$src_resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $src_resolved || ! file_exists( $src_resolved ) ) {
			return new \WP_Error(
				'pixgoo_src_invalid',
				__( 'Source item does not exist or path is invalid.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		$parent_dir    = dirname( $src_resolved );
		$unique_target = self::get_unique_destination_path( $src_resolved, $parent_dir );
		$target_path   = $unique_target['path'];
		$new_name      = $unique_target['name'];

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$copied = false;
		if ( is_dir( $src_resolved ) ) {
			$copied = copy_dir( $src_resolved, $target_path );
		} else {
			if ( @copy( $src_resolved, $target_path ) ) {
				$copied = true;
				$perms  = @fileperms( $src_resolved );
				if ( false !== $perms ) {
					@chmod( $target_path, $perms & 0777 );
				}
			}
		}

		if ( ! $copied ) {
			return new \WP_Error(
				'pixgoo_duplicate_failed',
				__( 'Failed to duplicate item on disk.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}

		self::invalidate_folder_size_cache( $relative_path );

		return array(
			'original_path' => $relative_path,
			'new_name'      => $new_name,
		);
	}

	/**
	 * Reads file contents for code editor viewing with security whitelist and size limits.
	 *
	 * Safeguards:
	 * 1. Checks `PixGoo_FM_Security::is_editable_extension()`.
	 * 2. Enforces maximum file size limit (2MB) to prevent browser slowdowns/crashes.
	 *
	 * @param string $relative_path Relative file path.
	 * @return array|\WP_Error File contents and metadata, or WP_Error.
	 */
	public static function read_file_contents( string $relative_path ) {
		// Safety Check 1: Resolve canonical path
		$resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved || ! is_file( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_file_not_found',
				__( 'Requested file does not exist or traversal detected.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		// Safety Check 2: Verify file extension whitelist
		if ( ! PixGoo_FM_Security::is_editable_extension( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_extension_not_allowed',
				__( 'This file type is not permitted for in-browser editing.', 'wpcodely-image-optimizer' ),
				array( 'status' => 403 )
			);
		}

		// Safety Check 3: File size handling (2MB limit for full edit, truncated read-only for >2MB)
		$file_size    = (int) ( @filesize( $resolved ) ?: 0 );
		$is_truncated = false;
		$read_only    = false;
		$contents     = '';

		if ( $file_size > self::MAX_EDITABLE_SIZE_BYTES ) {
			$is_truncated = true;
			$read_only    = true;
			// Read first 500 KB chunk for read-only preview
			$chunk_size = 524288; // 512 KB
			$fp         = @fopen( $resolved, 'rb' );
			if ( $fp ) {
				$contents = @fread( $fp, $chunk_size );
				@fclose( $fp );
			}
			if ( false === $contents || null === $contents ) {
				$contents = '';
			}
		} else {
			$fs = self::init_filesystem();
			if ( is_wp_error( $fs ) ) {
				return $fs;
			}

			$contents = $fs->get_contents( $resolved );
			if ( false === $contents ) {
				return new \WP_Error(
					'pixgoo_read_failed',
					__( 'Could not read file contents from disk.', 'wpcodely-image-optimizer' ),
					array( 'status' => 500 )
				);
			}
		}

		return array(
			'path'           => $relative_path,
			'name'           => basename( $resolved ),
			'contents'       => $contents,
			'size'           => $file_size,
			'size_formatted' => size_format( $file_size ),
			'is_protected'   => PixGoo_FM_Security::is_protected_file( $resolved ),
			'is_truncated'   => $is_truncated,
			'read_only'      => $read_only,
			'full_size'      => $file_size,
			'extension'      => strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) ),
			'modified'       => @filemtime( $resolved ) ?: time(),
		);
	}

	/**
	 * Writes file contents back to disk.
	 *
	 * Safeguards:
	 * 1. Resolves path within root boundary.
	 * 2. Extension whitelist check.
	 * 3. Max editable file size check.
	 *
	 * @param string $relative_path Relative file path.
	 * @param string $content       New file contents.
	 * @return array|\WP_Error File update confirmation metadata, or WP_Error.
	 */
	public static function write_file_contents( string $relative_path, string $content, int $expected_modified = 0, bool $force = false ) {
		// Safety Check 1: Resolve canonical path
		$resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved || ! is_file( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_file_not_found',
				__( 'File path is invalid or does not exist.', 'wpcodely-image-optimizer' ),
				array( 'status' => 404 )
			);
		}

		// Safety Check 2: Extension whitelist check
		if ( ! PixGoo_FM_Security::is_editable_extension( $resolved ) ) {
			return new \WP_Error(
				'pixgoo_extension_not_editable',
				__( 'Cannot write to files with unapproved extensions.', 'wpcodely-image-optimizer' ),
				array( 'status' => 403 )
			);
		}

		$ext = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
		if ( 'svg' === $ext ) {
			$sanitized_svg = PixGoo_FM_Security::sanitize_svg_content( $content );
			if ( is_wp_error( $sanitized_svg ) ) {
				return $sanitized_svg;
			}
			$content = $sanitized_svg;
		}

		// Safety Check 2b: Size limit check (saving disabled for truncated files)
		$file_size = (int) ( @filesize( $resolved ) ?: 0 );
		if ( $file_size > self::MAX_EDITABLE_SIZE_BYTES ) {
			return new \WP_Error(
				'pixgoo_file_too_large_to_save',
				sprintf(
					/* translators: %s: formatted file size limit */
					__( 'File size (%s) exceeds the 2 MB limit for in-browser editing. Saving is disabled for truncated files.', 'wpcodely-image-optimizer' ),
					size_format( $file_size )
				),
				array( 'status' => 400 )
			);
		}

		// Safety Check 3: Refuse to save a PHP file that has a syntax error (it would crash the whole site).
		// The code is only parsed, never run.
		if ( 'php' === $ext && function_exists( 'token_get_all' ) && defined( 'TOKEN_PARSE' ) ) {
			try {
				token_get_all( $content, TOKEN_PARSE );
			} catch ( \ParseError $parse_error ) {
				return new \WP_Error(
					'pixgoo_php_syntax_error',
					sprintf(
						/* translators: 1: line number, 2: PHP error message */
						__( 'PHP syntax error on line %1$d: %2$s. The file was NOT saved.', 'wpcodely-image-optimizer' ),
						(int) $parse_error->getLine(),
						$parse_error->getMessage()
					),
					array( 'status' => 400 )
				);
			} catch ( \Throwable $other_error ) {
				// Any other problem with the check itself must not block saving.
				unset( $other_error );
			}
		}

		// Safety Check 4: Do not silently overwrite a newer version saved by someone else.
		$current_modified = (int) ( @filemtime( $resolved ) ?: 0 );
		if ( ! $force && $expected_modified > 0 && $current_modified > $expected_modified ) {
			return new \WP_Error(
				'pixgoo_edit_conflict',
				__( 'This file was changed on the server after you opened it. Save again to replace the newer version.', 'wpcodely-image-optimizer' ),
				array(
					'status'           => 409,
					'current_modified' => $current_modified,
				)
			);
		}

		$is_protected = PixGoo_FM_Security::is_protected_file( $resolved );

		$fs = self::init_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		// Keep a copy of the current version before it is replaced (the 5 newest copies per file are kept).
		self::backup_before_write( $resolved, $relative_path );

		// Write to a temporary file first and swap it in, so a failed write can never leave a half-written file.
		$written  = false;
		$tmp_path = $resolved . '.pixgoo-tmp-' . wp_generate_password( 8, false, false );
		if ( false !== @file_put_contents( $tmp_path, $content ) ) {
			$old_perms = @fileperms( $resolved );
			if ( false !== $old_perms ) {
				@chmod( $tmp_path, $old_perms & 0777 );
			}
			if ( @rename( $tmp_path, $resolved ) ) {
				$written = true;
			}
		}
		if ( ! $written ) {
			if ( file_exists( $tmp_path ) ) {
				wp_delete_file( $tmp_path );
			}
			$written = $fs->put_contents( $resolved, $content, FS_CHMOD_FILE );
		}
		if ( ! $written ) {
			return new \WP_Error(
				'pixgoo_write_failed',
				__( 'Failed to write updated contents to disk. Please check write permissions.', 'wpcodely-image-optimizer' ),
				array( 'status' => 500 )
			);
		}
		clearstatcache( true, $resolved );

		self::invalidate_folder_size_cache( $relative_path );

		$new_size = (int) ( @filesize( $resolved ) ?: strlen( $content ) );

		return array(
			'path'           => $relative_path,
			'name'           => basename( $resolved ),
			'size'           => $new_size,
			'size_formatted' => size_format( $new_size ),
			'modified'       => (int) ( @filemtime( $resolved ) ?: time() ),
			'is_protected'   => $is_protected,
		);
	}

	/**
	 * Copy the current version of an edited file into the File Manager edit backups.
	 * Only the 5 newest copies of each file are kept. Failures here never stop the save.
	 *
	 * @param string $resolved      Absolute path of the file about to be replaced.
	 * @param string $relative_path File Manager relative path (used to group the copies of one file).
	 * @return void
	 */
	private static function backup_before_write( string $resolved, string $relative_path ): void {
		if ( ! class_exists( 'PixGoo_Storage_Paths' ) || ! is_file( $resolved ) ) {
			return;
		}

		try {
			$dir = PixGoo_Storage_Paths::get_base_dir() . 'fm-edit-backups/';
			if ( ! wp_mkdir_p( $dir ) ) {
				return;
			}

			$key  = substr( sha1( wp_normalize_path( $relative_path ) ), 0, 10 );
			$name = $key . '-' . gmdate( 'Ymd-His' ) . '-' . sanitize_file_name( basename( $resolved ) ) . '.bak';
			if ( ! @copy( $resolved, trailingslashit( $dir ) . $name ) ) {
				return;
			}

			$copies = glob( trailingslashit( $dir ) . $key . '-*.bak' );
			if ( is_array( $copies ) && count( $copies ) > 5 ) {
				sort( $copies );
				foreach ( array_slice( $copies, 0, count( $copies ) - 5 ) as $old_copy ) {
					wp_delete_file( $old_copy );
				}
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Get web URL, thumbnail URL, and media flags for a given file.
	 *
	 * @param string $full_path Absolute path to the file on disk.
	 * @param string $extension File extension (lowercase).
	 * @return array Array with 'url', 'thumbnail_url', 'is_image', and 'is_pdf'.
	 */
	public static function get_file_media_meta( string $full_path, string $extension ): array {
		$image_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif' );
		$is_image   = in_array( $extension, $image_exts, true );
		$is_pdf     = ( 'pdf' === $extension );

		// Resolve public web-accessible URL for the file
		$url = self::path_to_url( $full_path );

		$dimensions = '';
		if ( $is_image && file_exists( $full_path ) ) {
			$img_info = @getimagesize( $full_path );
			if ( ! empty( $img_info[0] ) && ! empty( $img_info[1] ) ) {
				$dimensions = sprintf( '%d × %d px', $img_info[0], $img_info[1] );
			}
		}

		if ( ! $is_image ) {
			return array(
				'url'           => $url,
				'thumbnail_url' => '',
				'is_image'      => false,
				'dimensions'    => '',
				'is_pdf'        => $is_pdf,
				'has_thumb'     => false,
			);
		}

		// Vector images (SVG) don't need scaling thumbnails
		if ( 'svg' === $extension ) {
			return array(
				'url'           => $url,
				'thumbnail_url' => $url,
				'is_image'      => true,
				'dimensions'    => $dimensions,
				'is_pdf'        => false,
				'has_thumb'     => true,
			);
		}

		// 1. Check if WP attachment metadata already has a thumbnail URL (0 file_exists calls for WP attachments)
		$wp_thumb_url = self::find_wp_thumbnail( $full_path, $extension );
		if ( ! empty( $wp_thumb_url ) ) {
			return array(
				'url'           => $url,
				'thumbnail_url' => $wp_thumb_url,
				'is_image'      => true,
				'dimensions'    => $dimensions,
				'is_pdf'        => false,
				'has_thumb'     => true,
			);
		}

		// 2. Check if cached 150x150 thumbnail ALREADY exists on disk (NO GD/Imagick generation here!)
		$cached_thumb_url = self::get_or_create_cached_thumbnail( $full_path, $extension, false );
		if ( ! empty( $cached_thumb_url ) ) {
			return array(
				'url'           => $url,
				'thumbnail_url' => $cached_thumb_url,
				'is_image'      => true,
				'dimensions'    => $dimensions,
				'is_pdf'        => false,
				'has_thumb'     => true,
			);
		}

		// Fast response: Do NOT block on image editor! Return thumbnail_url as empty string
		return array(
			'url'           => $url,
			'thumbnail_url' => '',
			'is_image'      => true,
			'dimensions'    => $dimensions,
			'is_pdf'        => false,
			'has_thumb'     => false,
		);
	}

	/**
	 * Convert an absolute server path into a public site URL.
	 *
	 * @param string $path Absolute file path.
	 * @return string Public web URL or empty string if unresolvable.
	 */
	public static function path_to_url( string $path ): string {
		$normalized_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
		$content_dir     = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( WP_CONTENT_DIR ) : str_replace( '\\', '/', WP_CONTENT_DIR );
		$abs_path        = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( ABSPATH ) : str_replace( '\\', '/', ABSPATH );
		
		$upload_dir_info = wp_upload_dir();
		$base_dir        = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $upload_dir_info['basedir'] ) : str_replace( '\\', '/', $upload_dir_info['basedir'] );

		if ( strpos( $normalized_path, $base_dir ) === 0 ) {
			return str_replace( $base_dir, $upload_dir_info['baseurl'], $normalized_path );
		}

		if ( strpos( $normalized_path, $content_dir ) === 0 ) {
			return str_replace( $content_dir, content_url(), $normalized_path );
		}

		if ( strpos( $normalized_path, $abs_path ) === 0 ) {
			return str_replace( $abs_path, site_url( '/' ), $normalized_path );
		}

		return '';
	}

	/**
	 * Search for an existing WP-generated thumbnail in the database or directory.
	 *
	 * @param string $full_path Absolute file path.
	 * @param string $extension File extension.
	 * @return string Thumbnail URL if found, empty string otherwise.
	 */
	private static function find_wp_thumbnail( string $full_path, string $extension ): string {
		$post_id = 0;
		if ( class_exists( 'PixGoo_FM_Media_Sync' ) ) {
			$post_id = (int) PixGoo_FM_Media_Sync::get_attachment_id_by_path( $full_path );
		}

		if ( $post_id > 0 ) {
			$thumb_src = wp_get_attachment_image_src( $post_id, 'thumbnail' );
			if ( $thumb_src && ! empty( $thumb_src[0] ) ) {
				return $thumb_src[0];
			}
		}

		// Fallback for non-attachment files: check single standard WP thumb filename (-150x150)
		$dir           = dirname( $full_path );
		$filename      = pathinfo( $full_path, PATHINFO_FILENAME );
		$std_candidate = $dir . '/' . $filename . '-150x150.' . $extension;
		if ( file_exists( $std_candidate ) ) {
			return self::path_to_url( $std_candidate );
		}

		return '';
	}

	/**
	 * In-memory cache of thumbnail tracking index to avoid multiple filesystem reads per request.
	 *
	 * @var array|null
	 */
	private static $thumb_index = null;

	/**
	 * Bootstrap hooks for PixGoo_FM_Core.
	 */
	public static function init(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ), 10, 1 );
		}
	}

	/**
	 * Read thumbnail index from disk.
	 *
	 * @return array<string, array{thumb: string, mtime: int, path: string, updated: int}>
	 */
	public static function get_thumb_index(): array {
		if ( null !== self::$thumb_index ) {
			return self::$thumb_index;
		}

		$cache_dir  = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';
		$index_file = trailingslashit( $cache_dir ) . '.thumb_index.json';

		if ( ! file_exists( $index_file ) ) {
			self::$thumb_index = array();
			return self::$thumb_index;
		}

		$content = @file_get_contents( $index_file );
		if ( empty( $content ) ) {
			self::$thumb_index = array();
			return self::$thumb_index;
		}

		$decoded           = json_decode( $content, true );
		self::$thumb_index = is_array( $decoded ) ? $decoded : array();
		return self::$thumb_index;
	}

	/**
	 * Save thumbnail index to disk atomically.
	 *
	 * @param array $index Thumbnail index data.
	 * @return bool True if written successfully.
	 */
	public static function save_thumb_index( array $index ): bool {
		self::$thumb_index = $index;

		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';

		if ( ! file_exists( $cache_dir ) ) {
			wp_mkdir_p( $cache_dir );
		}

		$index_file = trailingslashit( $cache_dir ) . '.thumb_index.json';
		$json       = wp_json_encode( $index );

		if ( false === $json ) {
			return false;
		}

		return false !== @file_put_contents( $index_file, $json, LOCK_EX );
	}

	/**
	 * Record or update a thumbnail mapping in both index and persistent transient.
	 *
	 * @param string $full_path  Absolute path to source file.
	 * @param string $thumb_name Filename of generated thumbnail (e.g. thumb_hash.jpg).
	 * @param int    $mtime      Modification time of source file.
	 * @return void
	 */
	public static function record_cached_thumbnail( string $full_path, string $thumb_name, int $mtime ): void {
		$path_hash = md5( $full_path );
		$index     = self::get_thumb_index();

		$index[ $path_hash ] = array(
			'thumb'   => $thumb_name,
			'mtime'   => $mtime,
			'path'    => $full_path,
			'updated' => time(),
		);

		self::save_thumb_index( $index );

		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'pixgoo_th_' . $path_hash, $thumb_name, 60 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Clean up any previous/stale thumbnail(s) for a source file when its mtime changes.
	 *
	 * @param string $full_path          Absolute path to source file.
	 * @param string $current_thumb_name Current thumbnail filename that should NOT be deleted.
	 * @return int Number of orphaned thumbnail files deleted.
	 */
	public static function cleanup_stale_thumbnail_for_path( string $full_path, string $current_thumb_name = '' ): int {
		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';
		$path_hash = md5( $full_path );
		$index     = self::get_thumb_index();
		$deleted   = 0;
		$to_delete = array();

		// Check index entry
		if ( isset( $index[ $path_hash ] ) && ! empty( $index[ $path_hash ]['thumb'] ) ) {
			$old_thumb = $index[ $path_hash ]['thumb'];
			if ( $old_thumb !== $current_thumb_name ) {
				$to_delete[] = $old_thumb;
			}
		}

		// Check transient entry
		if ( function_exists( 'get_transient' ) ) {
			$transient_thumb = get_transient( 'pixgoo_th_' . $path_hash );
			if ( ! empty( $transient_thumb ) && $transient_thumb !== $current_thumb_name ) {
				$to_delete[] = $transient_thumb;
			}
		}

		$to_delete = array_unique( array_filter( $to_delete ) );
		foreach ( $to_delete as $old_file_name ) {
			$old_file_path = trailingslashit( $cache_dir ) . $old_file_name;
			if ( file_exists( $old_file_path ) && ! is_dir( $old_file_path ) ) {
				wp_delete_file( $old_file_path );
				if ( ! file_exists( $old_file_path ) ) {
					$deleted++;
					if ( class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'log' ) ) {
						PixGoo_FM_Logger::log( 'thumb_orphan_cleanup', "Deleted orphaned thumbnail {$old_file_name} for {$full_path}" );
					}
				}
			}
		}

		return $deleted;
	}

	/**
	 * Delete all cached thumbnail files and tracking data associated with a source file path.
	 *
	 * @param string $full_path Absolute path to source file.
	 * @return bool True if any thumbnail file was deleted.
	 */
	public static function delete_cached_thumbnail_for_path( string $full_path ): bool {
		if ( empty( $full_path ) ) {
			return false;
		}

		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';

		$path_hash  = md5( $full_path );
		$deleted    = false;
		$candidates = array();

		// 1. Check index
		$index = self::get_thumb_index();
		if ( isset( $index[ $path_hash ] ) ) {
			if ( ! empty( $index[ $path_hash ]['thumb'] ) ) {
				$candidates[] = $index[ $path_hash ]['thumb'];
			}
			unset( $index[ $path_hash ] );
			self::save_thumb_index( $index );
		}

		// 2. Check transient
		if ( function_exists( 'get_transient' ) ) {
			$transient_thumb = get_transient( 'pixgoo_th_' . $path_hash );
			if ( ! empty( $transient_thumb ) ) {
				$candidates[] = $transient_thumb;
			}
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( 'pixgoo_th_' . $path_hash );
			}
		}

		// 3. Current hash check if file still exists on disk
		if ( file_exists( $full_path ) ) {
			$mtime = @filemtime( $full_path );
			if ( false !== $mtime ) {
				$candidates[] = 'thumb_' . md5( $full_path . '_' . $mtime ) . '.jpg';
			}
		}

		$candidates = array_unique( array_filter( $candidates ) );
		foreach ( $candidates as $cand_name ) {
			$cand_path = trailingslashit( $cache_dir ) . $cand_name;
			if ( file_exists( $cand_path ) && ! is_dir( $cand_path ) ) {
				wp_delete_file( $cand_path );
				if ( ! file_exists( $cand_path ) ) {
					$deleted = true;
					if ( class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'log' ) ) {
						PixGoo_FM_Logger::log( 'thumb_deleted_with_source', "Deleted thumbnail {$cand_name} on source deletion: {$full_path}" );
					}
				}
			}
		}

		return $deleted;
	}

	/**
	 * Delete all cached thumbnail files for any paths nested within a given directory.
	 *
	 * @param string $dir_path Absolute directory path.
	 * @return int Number of deleted thumbnail files.
	 */
	public static function delete_cached_thumbnails_under_directory( string $dir_path ): int {
		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';
		$norm_dir  = trailingslashit( wp_normalize_path( $dir_path ) );
		$index     = self::get_thumb_index();
		$deleted   = 0;
		$changed   = false;

		foreach ( $index as $hash => $entry ) {
			if ( ! empty( $entry['path'] ) && 0 === strpos( wp_normalize_path( $entry['path'] ), $norm_dir ) ) {
				if ( ! empty( $entry['thumb'] ) ) {
					$thumb_file = trailingslashit( $cache_dir ) . $entry['thumb'];
					if ( file_exists( $thumb_file ) && ! is_dir( $thumb_file ) ) {
						wp_delete_file( $thumb_file );
						$deleted++;
					}
				}
				unset( $index[ $hash ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			self::save_thumb_index( $index );
		}

		return $deleted;
	}

	/**
	 * Completely purge the thumbnail cache directory.
	 *
	 * @return array{deleted: int, freed_bytes: int} Statistics on deleted files and space reclaimed.
	 */
	public static function clear_thumbnail_cache(): array {
		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';

		$deleted     = 0;
		$freed_bytes = 0;

		if ( is_dir( $cache_dir ) ) {
			$items = @scandir( $cache_dir );
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( '.' === $item || '..' === $item || '.htaccess' === $item || 'index.php' === $item ) {
						continue;
					}
					$file_path = trailingslashit( $cache_dir ) . $item;
					if ( is_file( $file_path ) ) {
						$size = (int) @filesize( $file_path );
						wp_delete_file( $file_path );
						if ( ! file_exists( $file_path ) ) {
							$deleted++;
							$freed_bytes += $size;
						}
					}
				}
			}
		}

		// Reset in-memory index
		self::$thumb_index = array();

		return array(
			'deleted'     => $deleted,
			'freed_bytes' => $freed_bytes,
		);
	}

	/**
	 * WordPress delete_attachment hook callback: deletes cached thumbnail when an attachment is deleted.
	 *
	 * @param int $post_id Attachment ID.
	 * @return void
	 */
	public static function on_delete_attachment( $post_id ): void {
		$post_id = intval( $post_id );
		if ( $post_id <= 0 ) {
			return;
		}

		$file_path = function_exists( 'get_attached_file' ) ? get_attached_file( $post_id ) : '';
		if ( ! empty( $file_path ) ) {
			self::delete_cached_thumbnail_for_path( $file_path );

			if ( function_exists( 'wp_get_attachment_metadata' ) ) {
				$metadata = wp_get_attachment_metadata( $post_id );
				if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
					$base_dir = dirname( $file_path ) . '/';
					foreach ( $metadata['sizes'] as $size_info ) {
						if ( ! empty( $size_info['file'] ) ) {
							self::delete_cached_thumbnail_for_path( $base_dir . $size_info['file'] );
						}
					}
				}
			}
		}
	}

	/**
	 * Fetch or lazily generate a cached 150x150 thumbnail using WP_Image_Editor.
	 *
	 * @param string $full_path Absolute file path.
	 * @param string $extension File extension.
	 * @param bool   $generate_if_missing Whether to generate the thumbnail if missing.
	 * @return string Cached thumbnail URL or empty string.
	 */
	public static function get_or_create_cached_thumbnail( string $full_path, string $extension, bool $generate_if_missing = false ): string {
		$cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: wp_upload_dir()['basedir'] . '/wpcodely-image-optimizer/cache/thumbs';
		$cache_url = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_url( 'thumbs' )
			: wp_upload_dir()['baseurl'] . '/wpcodely-image-optimizer/cache/thumbs';

		$mtime      = @filemtime( $full_path ) ?: 0;
		$hash       = md5( $full_path . '_' . $mtime );
		$thumb_name = 'thumb_' . $hash . '.jpg';
		$thumb_path = trailingslashit( $cache_dir ) . $thumb_name;

		if ( file_exists( $thumb_path ) ) {
			// Record / refresh index entry to mark active cached thumbnail
			self::record_cached_thumbnail( $full_path, $thumb_name, $mtime );
			return trailingslashit( $cache_url ) . $thumb_name;
		}

		if ( ! $generate_if_missing ) {
			return '';
		}

		if ( ! file_exists( $cache_dir ) ) {
			wp_mkdir_p( $cache_dir );
		}

		// Use WP Image Editor API
		if ( function_exists( 'wp_get_image_editor' ) ) {
			$editor = wp_get_image_editor( $full_path );
			if ( ! is_wp_error( $editor ) ) {
				$editor->resize( 150, 150, true ); // crop to exact 150x150 square
				$saved = $editor->save( $thumb_path, 'image/jpeg' );
				if ( ! is_wp_error( $saved ) && isset( $saved['path'] ) ) {
					// Clean up old thumbnail(s) for this source file with different/stale mtime hash
					self::cleanup_stale_thumbnail_for_path( $full_path, $thumb_name );
					self::record_cached_thumbnail( $full_path, $thumb_name, $mtime );
					return trailingslashit( $cache_url ) . $thumb_name;
				}
			}
		}

		return '';
	}

	/**
	 * Canonical alias for list_directory.
	 */
	public static function list_dir( string $relative_path = '', int $page = 1, int $per_page = 200 ) {
		return self::list_directory( $relative_path, $page, $per_page );
	}

	/**
	 * Canonical alias for get_folder_size.
	 */
	public static function folder_size( string $relative_path ) {
		return self::get_folder_size( $relative_path );
	}

	/**
	 * Canonical alias for search_files.
	 */
	public static function search( string $start_path, string $query, array $options = array() ) {
		return self::search_files( $query, $start_path, $options );
	}

	/**
	 * Canonical alias for read_file_contents.
	 */
	public static function read_file( string $relative_path ) {
		return self::read_file_contents( $relative_path );
	}

	/**
	 * Canonical alias for write_file_contents.
	 */
	public static function write_file( string $relative_path, string $content ) {
		return self::write_file_contents( $relative_path, $content );
	}

	/**
	 * Handle chunked file uploads and assemble final file.
	 */
	public static function upload_chunk( string $target_dir, array $file_data, int $chunk_index, int $total_chunks, string $upload_id, string $file_name ) {
		$target_resolved = PixGoo_FM_Security::resolve_path( $target_dir );
		if ( false === $target_resolved || ! is_dir( $target_resolved ) ) {
			return new \WP_Error( 'pixgoo_invalid_target_dir', __( 'Invalid target directory.', 'wpcodely-image-optimizer' ) );
		}

		$sanitized_filename = PixGoo_FM_Security::sanitize_item_name( $file_name );
		if ( empty( $sanitized_filename ) ) {
			return new \WP_Error( 'pixgoo_invalid_filename', __( 'Invalid target filename.', 'wpcodely-image-optimizer' ) );
		}

		// Security Check: Protected files block
		if ( PixGoo_FM_Security::is_protected_file( $sanitized_filename ) ) {
			return new \WP_Error( 'pixgoo_protected_file', __( 'Uploading protected system files is strictly prohibited.', 'wpcodely-image-optimizer' ) );
		}

		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'chunks' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/chunks';
		wp_mkdir_p( $temp_dir );

		// The user id is part of the temp file name, so one user can never append to another user's unfinished upload.
		$safe_upload_id = sanitize_file_name( get_current_user_id() . '-' . $upload_id );
		$temp_part_file = trailingslashit( $temp_dir ) . $safe_upload_id . '.part';

		// Open part file: 'wb' on initial chunk (or if file not yet created), 'ab' to append subsequent chunks
		$mode       = ( 0 === $chunk_index || ! file_exists( $temp_part_file ) ) ? 'wb' : 'ab';
		$out_handle = @fopen( $temp_part_file, $mode );
		if ( ! $out_handle ) {
			return new \WP_Error( 'pixgoo_chunk_save_failed', __( 'Failed to open temporary file for chunk streaming.', 'wpcodely-image-optimizer' ) );
		}

		$in_handle = @fopen( $file_data['tmp_name'], 'rb' );
		if ( ! $in_handle ) {
			fclose( $out_handle );
			return new \WP_Error( 'pixgoo_chunk_read_failed', __( 'Failed to read uploaded chunk payload.', 'wpcodely-image-optimizer' ) );
		}

		// Kernel stream copy (efficient native buffer)
		stream_copy_to_stream( $in_handle, $out_handle );
		fclose( $in_handle );
		fclose( $out_handle );

		if ( $chunk_index + 1 < $total_chunks ) {
			return array( 'completed' => false, 'chunk' => $chunk_index );
		}

		// Final chunk received: file is already fully assembled. Move/rename to destination
		$final_file = $target_resolved . '/' . $sanitized_filename;
		if ( file_exists( $final_file ) ) {
			wp_delete_file( $final_file );
		}

		$renamed = @rename( $temp_part_file, $final_file );
		if ( ! $renamed ) {
			$copied = @copy( $temp_part_file, $final_file );
			wp_delete_file( $temp_part_file );
			if ( ! $copied ) {
				return new \WP_Error( 'pixgoo_write_failed', __( 'Failed to move completed file to final destination.', 'wpcodely-image-optimizer' ) );
			}
		}

		self::invalidate_folder_size_cache( $target_dir );

		return array( 'completed' => true, 'filename' => $sanitized_filename, 'size' => filesize( $final_file ) );
	}

	/**
	 * Direct file download stream.
	 */
	public static function download( string $relative_path ) {
		$resolved = PixGoo_FM_Security::resolve_path( $relative_path );
		if ( false === $resolved || ! is_file( $resolved ) ) {
			return new \WP_Error( 'pixgoo_file_not_found', __( 'File not found or unreadable.', 'wpcodely-image-optimizer' ) );
		}

		$filename = basename( $resolved );
		$filesize = filesize( $resolved );

		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $filename ) . '"' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate' );
		header( 'Pragma: public' );
		header( 'Content-Length: ' . $filesize );

		if ( ob_get_level() ) {
			ob_end_clean();
		}

		readfile( $resolved );
		exit;
	}

	/**
	 * Synchronous Zip compression.
	 */
	public static function zip( array $relative_paths, string $zip_name = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'pixgoo_zip_missing', __( 'ZipArchive PHP extension is not installed.', 'wpcodely-image-optimizer' ) );
		}

		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';
		wp_mkdir_p( $temp_dir );

		$safe_name = ! empty( $zip_name ) ? sanitize_file_name( $zip_name ) : ( 'archive_' . time() . '.zip' );
		if ( '.zip' !== strtolower( substr( $safe_name, -4 ) ) ) {
			$safe_name .= '.zip';
		}

		$zip_file = trailingslashit( $temp_dir ) . $safe_name;
		$zip      = new \ZipArchive();

		if ( true !== $zip->open( $zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return new \WP_Error( 'pixgoo_zip_create_failed', __( 'Could not create Zip archive file.', 'wpcodely-image-optimizer' ) );
		}

		$added = 0;
		foreach ( $relative_paths as $rel_p ) {
			$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
			if ( false === $resolved || ! file_exists( $resolved ) ) {
				continue;
			}

			if ( is_file( $resolved ) ) {
				$zip->addFile( $resolved, basename( $resolved ) );
				$added++;
			} elseif ( is_dir( $resolved ) ) {
				$base_folder_name = basename( $resolved );
				$zip->addEmptyDir( $base_folder_name );
				try {
					$dir_iterator = new \RecursiveDirectoryIterator( $resolved, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );
					$iterator     = new \RecursiveIteratorIterator( $dir_iterator, \RecursiveIteratorIterator::SELF_FIRST );

					foreach ( $iterator as $item ) {
						// Never archive symbolic links: a link could point at a file outside the File Manager root.
						if ( $item->isLink() ) {
							continue;
						}

						$item_path  = $item->getPathname();
						$sub_path   = substr( $item_path, strlen( $resolved ) + 1 );
						$sub_path   = str_replace( '\\', '/', $sub_path );
						$local_path = $base_folder_name . '/' . $sub_path;

						if ( $item->isDir() ) {
							$zip->addEmptyDir( $local_path );
						} elseif ( $item->isFile() ) {
							$zip->addFile( $item_path, $local_path );
						}
					}
					$added++;
				} catch ( \Exception $e ) {
					// Directory skipped on error
				}
			}
		}

		$zip->close();

		if ( $added === 0 ) {
			wp_delete_file( $zip_file );
			return new \WP_Error( 'pixgoo_zip_empty', __( 'No valid files added to archive.', 'wpcodely-image-optimizer' ) );
		}

		$download_url = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_url( 'downloads' ) . $safe_name
			: $upload_dir['baseurl'] . '/wpcodely-image-optimizer/temp/downloads/' . $safe_name;

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 3600, 'pixgoo_fm_delete_temp_file', array( $zip_file ) );
		}

		return array(
			'download_url' => $download_url,
			'zip_name'     => $safe_name,
			'size'         => filesize( $zip_file ),
		);
	}

	/**
	 * Unzip archive to target directory.
	 */
	public static function unzip( string $zip_path, string $target_dir ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'pixgoo_zip_missing', __( 'ZipArchive PHP extension is not installed.', 'wpcodely-image-optimizer' ) );
		}

		$zip_resolved = PixGoo_FM_Security::resolve_path( $zip_path );
		if ( false === $zip_resolved || ! is_file( $zip_resolved ) ) {
			return new \WP_Error( 'pixgoo_invalid_zip', __( 'Zip archive file not found.', 'wpcodely-image-optimizer' ) );
		}

		$target_resolved = PixGoo_FM_Security::resolve_path( $target_dir );
		if ( false === $target_resolved || ! is_dir( $target_resolved ) ) {
			return new \WP_Error( 'pixgoo_invalid_target', __( 'Target directory not found or unreadable.', 'wpcodely-image-optimizer' ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_resolved ) ) {
			return new \WP_Error( 'pixgoo_zip_open_failed', __( 'Failed to open zip archive.', 'wpcodely-image-optimizer' ) );
		}

		// Security Check: Verify zip entries do not contain unapproved or dangerous executable files
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat || empty( $stat['name'] ) ) {
				continue;
			}
			$entry_name = $stat['name'];
			if ( '/' === substr( $entry_name, -1 ) || '\\' === substr( $entry_name, -1 ) ) {
				continue;
			}
			$entry_basename = basename( $entry_name );
			$sec_check      = PixGoo_FM_Security::validate_file_upload_security( $entry_basename );
			if ( is_wp_error( $sec_check ) ) {
				$zip->close();
				return new \WP_Error(
					'pixgoo_zip_unsafe_contents',
					sprintf(
						/* translators: %s: file name inside zip */
						__( 'Extraction blocked: Zip archive contains unapproved or dangerous file "%s".', 'wpcodely-image-optimizer' ),
						esc_html( $entry_basename )
					)
				);
			}
		}

		$zip->extractTo( $target_resolved );
		$zip->close();

		self::invalidate_folder_size_cache( $target_dir );

		return true;
	}
}

PixGoo_FM_Core::init();
