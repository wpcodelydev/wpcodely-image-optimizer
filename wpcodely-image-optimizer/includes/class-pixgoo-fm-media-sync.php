<?php
/**
 * WPCodely File Manager Media Library Sync Class
 *
 * Keeps WordPress Media Library attachment posts and postmeta synchronized
 * when File Manager soft-deletes, renames, or moves files.
 *
 * @package    WPCodely
 * @subpackage FileManager
 * @since      1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_FM_Media_Sync {

	/**
	 * Option key for standalone sync toggle.
	 */
	public const OPTION_KEY = 'pixgoo_fm_media_sync_enabled';

	/**
	 * Check if Media Library Sync feature is enabled in settings/options.
	 * Default: OFF (false).
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$standalone = get_option( self::OPTION_KEY, null );
		if ( null !== $standalone ) {
			return (bool) $standalone;
		}

		if ( class_exists( 'PixGoo_Settings' ) ) {
			$settings = PixGoo_Settings::instance()->get_settings();
			if ( isset( $settings['enableMediaSync'] ) ) {
				return (bool) $settings['enableMediaSync'];
			}
		}

		return false;
	}

	/**
	 * Check if Usage Indexer or Media Scanner scan lock is currently active.
	 *
	 * @return bool
	 */
	public static function is_locked(): bool {
		$lock_in_progress = 'yes' === get_option( 'pixgoo_scan_in_progress', 'no' );
		$lock_scan        = 'yes' === get_option( 'pixgoo_scan_lock', 'no' );
		$lock_time        = (int) get_option( 'pixgoo_scan_lock_time', 0 );

		if ( $lock_in_progress || $lock_scan ) {
			// Safety Timeout: If scan lock is held within 180 seconds, consider active.
			if ( $lock_time > 0 && ( time() - $lock_time ) < 180 ) {
				return true;
			}
			// Stale lock detected (scan terminated or held > 180s) - auto-clear so file operations are unblocked.
			update_option( 'pixgoo_scan_lock', 'no' );
			update_option( 'pixgoo_scan_in_progress', 'no' );
			delete_option( 'pixgoo_scan_lock_time' );
		}

		return false;
	}

	/**
	 * Normalize a relative file path to a relative upload path stored in _wp_attached_file.
	 * E.g., 'wp-content/uploads/2026/09/photo.jpg' -> '2026/09/photo.jpg'
	 *
	 * @param string $relative_path
	 * @return string
	 */
	public static function normalize_upload_path( string $relative_path ): string {
		$path = str_replace( '\\', '/', $relative_path );
		$path = ltrim( $path, '/' );

		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload_dir = wp_upload_dir();
			if ( ! empty( $upload_dir['basedir'] ) ) {
				$basedir = str_replace( '\\', '/', $upload_dir['basedir'] );
				$pos     = strpos( $path, $basedir );
				if ( false !== $pos ) {
					return ltrim( substr( $path, $pos + strlen( $basedir ) ), '/' );
				}
			}
		}

		$pos = strpos( $path, 'wp-content/uploads/' );
		if ( false !== $pos ) {
			return ltrim( substr( $path, $pos + 19 ), '/' );
		}

		$pos = strpos( $path, 'uploads/' );
		if ( false !== $pos ) {
			return ltrim( substr( $path, $pos + 8 ), '/' );
		}

		return ltrim( $path, '/' );
	}

	/**
	 * Find WordPress Attachment ID by relative or upload filesystem path.
	 * Fails closed: Returns false if no match is found.
	 *
	 * @param string $relative_path
	 * @return int|false
	 */
	public static function get_attachment_id_by_path( string $relative_path ) {
		global $wpdb;

		$upload_path = self::normalize_upload_path( $relative_path );
		if ( empty( $upload_path ) ) {
			return false;
		}

		// 1. Exact match on _wp_attached_file
		$attachment_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key = '_wp_attached_file'
				  AND pm.meta_value = %s
				  AND p.post_type = 'attachment'
				LIMIT 1",
				$upload_path
			)
		);

		if ( ! empty( $attachment_id ) ) {
			return (int) $attachment_id;
		}

		// 2. Fallback: Search _wp_attachment_metadata for sub-size thumbnails
		$basename = basename( $upload_path );
		if ( empty( $basename ) ) {
			return false;
		}

		$candidates = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key = '_wp_attachment_metadata'
				  AND pm.meta_value LIKE %s
				  AND p.post_type = 'attachment'
				LIMIT 10",
				'%' . $wpdb->esc_like( $basename ) . '%'
			)
		);

		if ( ! empty( $candidates ) ) {
			foreach ( $candidates as $candidate ) {
				$meta = maybe_unserialize( $candidate->meta_value );
				if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $size_info ) {
						if ( ! empty( $size_info['file'] ) && $size_info['file'] === $basename ) {
							return (int) $candidate->post_id;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * Sync soft deletion of batch files with WP Media Library.
	 *
	 * Since PixGoo_FM_Core::delete_items() now pre-checks and routes individual media attachments
	 * directly to trash/media/{attachment_id}/, this sync method confirms post status and catches any
	 * attachments inside deleted folders without redundant file-searching or double-processing.
	 *
	 * @param array $relative_paths List of soft-deleted relative paths.
	 * @return void
	 */
	public static function sync_delete_batch( array $relative_paths ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$raw_log = 'sync_delete_batch raw input: ' . wp_json_encode( $relative_paths );
		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'media_sync_debug', $raw_log );
		} else {
			if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[PixGoo_FM_Media_Sync] ' . $raw_log ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
		}

		if ( self::is_locked() ) {
			if ( class_exists( 'PixGoo_FM_Logger' ) ) {
				PixGoo_FM_Logger::log( 'media_sync_skipped', 'Scan lock active during soft-delete sync.' );
			}
			return;
		}

		if ( empty( $relative_paths ) ) {
			return;
		}

		global $wpdb;

		$upload_paths = array();
		foreach ( $relative_paths as $rel_path ) {
			$norm = self::normalize_upload_path( (string) $rel_path );
			if ( ! empty( $norm ) ) {
				$upload_paths[] = $norm;
			}
		}

		if ( empty( $upload_paths ) ) {
			return;
		}

		// Query any attachments that have not yet been marked as trashed
		$placeholders = implode( ',', array_fill( 0, count( $upload_paths ), '%s' ) );
		$sql          = "SELECT pm.post_id FROM {$wpdb->postmeta} pm
		                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
		                 WHERE pm.meta_key = '_wp_attached_file'
		                   AND pm.meta_value IN ({$placeholders})
		                   AND p.post_type = 'attachment'
		                   AND p.post_status != 'trash'";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query text is fixed SQL plus the plugin's own table name and %s/%d placeholders; values are bound through $wpdb->prepare() or are fixed text.
		$results = $wpdb->get_results( $wpdb->prepare( $sql, $upload_paths ) );

		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$attachment_id = (int) $row->post_id;
				if ( get_post_meta( $attachment_id, '_pixgoo_trashed', true ) !== '1' ) {
					update_post_meta( $attachment_id, '_pixgoo_trashed', '1' );
					update_post_meta( $attachment_id, '_pixgoo_trashed_date', current_time( 'mysql' ) );
					wp_trash_post( $attachment_id );
					if ( class_exists( 'PixGoo_FM_Logger' ) ) {
						PixGoo_FM_Logger::log( 'media_sync_trash', "Attachment #{$attachment_id} post status set to trash via batch sync." );
					}
				}
			}
		}
	}

	/**
	 * Sync rename or move of a file or folder with WP Media Library.
	 *
	 * @param string $old_relative_path
	 * @param string $new_relative_path
	 * @return void
	 */
	public static function sync_rename_or_move( string $old_relative_path, string $new_relative_path ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$raw_log = 'sync_rename_or_move raw input: ' . wp_json_encode( array( 'old' => $old_relative_path, 'new' => $new_relative_path ) );
		if ( class_exists( 'PixGoo_FM_Logger' ) ) {
			PixGoo_FM_Logger::log( 'media_sync_debug', $raw_log );
		} else {
			if ( defined( "WP_DEBUG" ) && WP_DEBUG ) { error_log( '[PixGoo_FM_Media_Sync] ' . $raw_log ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
		}

		if ( self::is_locked() ) {
			if ( class_exists( 'PixGoo_FM_Logger' ) ) {
				PixGoo_FM_Logger::log( 'media_sync_skipped', 'Scan lock active during rename/move sync.' );
			}
			return;
		}

		global $wpdb;

		$old_upload = self::normalize_upload_path( $old_relative_path );
		$new_upload = self::normalize_upload_path( $new_relative_path );

		if ( empty( $old_upload ) || empty( $new_upload ) ) {
			return;
		}

		$upload_dir = wp_upload_dir();
		$basedir    = trailingslashit( $upload_dir['basedir'] );

		// 1. Check single file attachment (is_folder = false)
		$single_id = self::get_attachment_id_by_path( $old_relative_path );
		if ( $single_id ) {
			self::update_attachment_paths( $single_id, $new_upload, $basedir . $new_upload, false );
			return;
		}

		// 2. Check directory rename/move affecting multiple attachments (is_folder = true)
		$prefix     = trailingslashit( $old_upload );
		$new_prefix = trailingslashit( $new_upload );

		$sql     = "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
		            INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
		            WHERE pm.meta_key = '_wp_attached_file'
		              AND pm.meta_value LIKE %s
		              AND p.post_type = 'attachment'";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query text is fixed SQL plus the plugin's own table name and %s/%d placeholders; values are bound through $wpdb->prepare() or are fixed text.
		$results = $wpdb->get_results( $wpdb->prepare( $sql, $wpdb->esc_like( $prefix ) . '%' ) );

		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$att_id   = (int) $row->post_id;
				$old_file = $row->meta_value;
				$new_file = $new_prefix . substr( $old_file, strlen( $prefix ) );
				$new_abs  = $basedir . $new_file;

				self::update_attachment_paths( $att_id, $new_file, $new_abs, true );
			}
		}
	}

	/**
	 * Helper: Update attachment database postmeta and regenerate metadata if needed.
	 *
	 * @param int    $attachment_id
	 * @param string $new_upload_path
	 * @param string $new_abs_path
	 * @param bool   $is_folder       Whether the rename/move was for an entire folder containing thumbnail files.
	 * @return void
	 */
	private static function update_attachment_paths( int $attachment_id, string $new_upload_path, string $new_abs_path, bool $is_folder = false ): void {
		try {
			$existing_meta = wp_get_attachment_metadata( $attachment_id );

			update_attached_file( $attachment_id, $new_upload_path );

			$updated = false;

			// For directory moves/renames ($is_folder = true), all thumbnail files were physically moved on disk alongside the main file.
			// Updating top-level 'file' in metadata is fast and safe without regenerating.
			if ( $is_folder && is_array( $existing_meta ) && ! empty( $existing_meta ) ) {
				$existing_meta['file'] = $new_upload_path;
				wp_update_attachment_metadata( $attachment_id, $existing_meta );
				$updated = true;
			}

			// For single-file moves/renames ($is_folder = false), or if folder metadata was missing/malformed,
			// generate new sub-size thumbnail files at the new location/filename and update metadata.
			if ( ! $updated && function_exists( 'wp_generate_attachment_metadata' ) && function_exists( 'wp_update_attachment_metadata' ) ) {
				$metadata = wp_generate_attachment_metadata( $attachment_id, $new_abs_path );
				if ( ! empty( $metadata ) ) {
					wp_update_attachment_metadata( $attachment_id, $metadata );
				}
			}

			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $attachment_id );
			}

			if ( class_exists( 'PixGoo_FM_Logger' ) ) {
				PixGoo_FM_Logger::log( 'media_sync_rename', "Attachment #{$attachment_id} path updated to {$new_upload_path}." );
			}
		} catch ( \Throwable $e ) {
			if ( class_exists( 'PixGoo_FM_Logger' ) ) {
				PixGoo_FM_Logger::log( 'media_sync_error', "Error updating attachment #{$attachment_id}: " . $e->getMessage() );
			}
		}
	}
}
