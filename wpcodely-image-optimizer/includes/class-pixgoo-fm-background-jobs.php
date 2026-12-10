<?php
/**
 * WPCodely File Manager Background Jobs Handler
 *
 * Manages background chunk processing via Action Scheduler for bulk operations (delete, move, copy, zip).
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PixGoo_FM_Background_Jobs {

	/**
	 * Table name without prefix.
	 */
	const TABLE_NAME = 'pixgoo_fm_jobs';

	/**
	 * Initialize Action Scheduler hook callbacks and watchdog cron.
	 */
	public static function init(): void {
		add_action( 'pixgoo_fm_process_chunk', array( __CLASS__, 'process_chunk' ), 10, 1 );
		add_action( 'pixgoo_fm_build_manifest', array( __CLASS__, 'build_copy_manifest' ), 10, 1 );
		add_action( 'pixgoo_fm_watchdog_cron', array( __CLASS__, 'recover_stale_jobs' ) );
		add_action( 'pixgoo_fm_cleanup_orphaned_uploads', array( __CLASS__, 'cleanup_orphaned_uploads' ) );

		if ( did_action( 'init' ) ) {
			self::register_cron_events();
		} else {
			add_action( 'init', array( __CLASS__, 'register_cron_events' ), 20 );
		}

		self::maybe_upgrade_table();
	}

	/**
	 * Register recurring watchdog and orphaned cleanup cron events on init.
	 */
	public static function register_cron_events(): void {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'pixgoo_fm_watchdog_cron' ) ) {
			wp_schedule_event( time(), 'hourly', 'pixgoo_fm_watchdog_cron' );
		}

		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'pixgoo_fm_cleanup_orphaned_uploads' ) ) {
			wp_schedule_event( time(), 'daily', 'pixgoo_fm_cleanup_orphaned_uploads' );
		}
	}

	/**
	 * Ensure table schema is up to date (e.g., created_by column exists).
	 */
	public static function maybe_upgrade_table(): void {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_NAME;

		// Check if table exists
		$table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name ) );
		if ( $table_exists === $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
			$column = $wpdb->get_results( "SHOW COLUMNS FROM {$table_name} LIKE 'created_by'" );
			if ( empty( $column ) ) {
				self::create_table();
			}
		}
	}

	/**
	 * Create database table for tracking background jobs via dbDelta.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = $wpdb->prefix . self::TABLE_NAME;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			job_type varchar(50) NOT NULL,
			status varchar(50) NOT NULL DEFAULT 'queued',
			total_items int(11) NOT NULL DEFAULT 0,
			completed_items int(11) NOT NULL DEFAULT 0,
			created_by bigint(20) NOT NULL DEFAULT 0,
			payload longtext NOT NULL,
			result_data longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY created_by (created_by)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Determines whether an operation should be offloaded to a background job.
	 * Dynamically scales thresholds based on server execution time limits and data size.
	 *
	 * @param string $job_type Operation type ('delete', 'move', 'copy', 'zip').
	 * @param array  $paths Array of path strings.
	 * @return bool
	 */
	public static function should_background( string $job_type, array $paths ): bool {
		$item_count = count( $paths );
		if ( 0 === $item_count ) {
			return false;
		}

		// Retrieve server execution time limit:
		// In PHP, ini_get('max_execution_time') returns '0' for UNLIMITED execution time (CLI or VPS/managed).
		$raw_limit    = (int) ini_get( 'max_execution_time' );
		$is_unlimited = ( 0 === $raw_limit );

		// Calculate threshold scale multiplier based on server execution allowance:
		// Generous hosts / VPS / Unlimited (0 or >=60s): 1.5x scale-up
		// Constrained hosts (<=15s): 0.5x scale-down
		// Standard baseline (e.g. 30s): 1.0x
		$scale = 1.0;
		if ( $is_unlimited || $raw_limit >= 60 ) {
			$scale = 1.5;
		} elseif ( $raw_limit <= 15 ) {
			$scale = 0.5;
		}

		if ( 'delete' === $job_type ) {
			// Fast filesystem unlinks/moves to trash (~0.5ms - 1ms per file)
			// Baseline: 500 items. On 15s hosts: 250. On 60s hosts: 750.
			$delete_threshold = (int) ( 500 * $scale );
			return $item_count > $delete_threshold;
		}

		if ( 'move' === $job_type ) {
			// Atomic rename operations on same filesystem (~1ms per file)
			// Baseline: 250 items. On 15s hosts: 125. On 60s hosts: 375.
			$move_threshold = (int) ( 250 * $scale );
			return $item_count > $move_threshold;
		}

		if ( 'copy' === $job_type ) {
			$total_files = 0;
			$total_size  = self::calculate_total_size( $paths, $total_files );

			// Threshold: 500MB / 3,000 files for synchronous fast path.
			// Any copy operation under 500MB AND under 3,000 files executes synchronously.
			$copy_size_limit  = 500 * 1024 * 1024; // 500 MB
			$copy_count_limit = 3000;              // 3,000 files

			return ( $total_size > $copy_size_limit || $total_files > $copy_count_limit );
		}

		if ( 'zip' === $job_type ) {
			$total_files = 0;

			// FIX 6: Threshold lowered to 100MB (filterable) / 3,000 files for synchronous fast path.
			// Any archive under 100MB AND under 3,000 files executes synchronously.
			$zip_size_limit  = apply_filters( 'pixgoo_fm_zip_bg_threshold_bytes', 100 * 1024 * 1024 ); // 100 MB
			$zip_count_limit = 3000;                                                                     // 3,000 files

			$total_size = self::calculate_total_size( $paths, $total_files, $zip_size_limit, $zip_count_limit, true );

			return ( $total_size >= $zip_size_limit || $total_files >= $zip_count_limit );
		}

		return false;
	}

	/**
	 * Calculate total uncompressed size and count of selected files and directories.
	 *
	 * @param array $paths Selected paths.
	 * @param int   $file_count Output count of individual files found.
	 * @param int   $stop_after_bytes Optional threshold to stop scan early if size limit reached.
	 * @param int   $stop_after_files Optional threshold to stop scan early if file count limit reached.
	 * @param bool  $skip_plugin_storage Optional whether to skip scanning plugin storage folder.
	 * @return int Total size in bytes.
	 */
	public static function calculate_total_size(
		array $paths,
		int &$file_count = 0,
		int $stop_after_bytes = 0,
		int $stop_after_files = 0,
		bool $skip_plugin_storage = false
	): int {
		$total_size = 0;
		$file_count = 0;

		$upload_dir       = wp_upload_dir();
		$pixgoo_base      = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_base_dir()
			: wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/' );
		$pixgoo_base_norm = wp_normalize_path( trailingslashit( $pixgoo_base ) );

		foreach ( $paths as $rel_p ) {
			if ( ( $stop_after_bytes > 0 && $total_size >= $stop_after_bytes ) || ( $stop_after_files > 0 && $file_count >= $stop_after_files ) ) {
				break;
			}

			$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
			if ( false === $resolved || ! file_exists( $resolved ) ) {
				continue;
			}

			$resolved_norm              = wp_normalize_path( $resolved );
			$is_explicit_inside_storage = ( 0 === strpos( trailingslashit( $resolved_norm ), $pixgoo_base_norm ) );

			if ( is_file( $resolved ) ) {
				if ( $skip_plugin_storage && ! $is_explicit_inside_storage ) {
					if ( 0 === strpos( $resolved_norm, $pixgoo_base_norm ) ) {
						continue;
					}
				}
				$total_size += (int) filesize( $resolved );
				$file_count++;
			} elseif ( is_dir( $resolved ) ) {
				try {
					$dir_iterator = new \RecursiveDirectoryIterator( $resolved, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );

					$filter_iterator = new \RecursiveCallbackFilterIterator(
						$dir_iterator,
						function ( $current, $key, $iterator ) use ( $pixgoo_base_norm, $is_explicit_inside_storage, $skip_plugin_storage ) {
							if ( $skip_plugin_storage && ! $is_explicit_inside_storage && ! empty( $pixgoo_base_norm ) ) {
								$path_norm  = wp_normalize_path( $current->getPathname() );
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
						if ( $item->isFile() ) {
							$total_size += (int) $item->getSize();
							$file_count++;

							if ( ( $stop_after_bytes > 0 && $total_size >= $stop_after_bytes ) || ( $stop_after_files > 0 && $file_count >= $stop_after_files ) ) {
								break 2;
							}
						}
					}
				} catch ( \Exception $e ) {
					// Fallback if directory iterator throws
				}
			}
		}

		return $total_size;
	}

	/**
	 * Create a new background job record and schedule the first chunk or manifest builder.
	 *
	 * @param string $job_type Job type ('delete', 'move', 'copy', 'zip').
	 * @param array  $paths Selected paths.
	 * @param array  $extra Extra parameters (destination, zip_name, format).
	 * @param int    $chunk_size Number of items per chunk (default 20 for memory safety on shared hosting).
	 * @return int Job ID.
	 */
	public static function create_job( string $job_type, array $paths, array $extra = array(), int $chunk_size = 20 ): int {
		global $wpdb;

		$needs_manifest = false;
		if ( 'copy' === $job_type || 'zip' === $job_type ) {
			foreach ( $paths as $p ) {
				$resolved = PixGoo_FM_Security::resolve_path( (string) $p );
				if ( $resolved && is_dir( $resolved ) ) {
					$needs_manifest = true;
					break;
				}
			}
		}

		$total_bytes = 0;
		if ( 'zip' === $job_type || 'copy' === $job_type ) {
			$total_size_file_count = 0;
			$total_bytes           = self::calculate_total_size( $paths, $total_size_file_count, 0, 0, true );
		}

		if ( $needs_manifest ) {
			$payload        = array_merge(
				$extra,
				array(
					'total_bytes'     => $total_bytes,
					'manifest_state'  => array(
						'sources'      => array_values( $paths ),
						'source_index' => 0,
						'cursor'       => 0,
						'manifest'     => array(),
					),
					'chunks'          => array(),
					'failed_items'    => array(),
					'succeeded_items' => array(),
				)
			);
			$initial_status = 'building_manifest';
		} else {
			$chunks         = array_chunk( $paths, max( 1, min( 250, $chunk_size ) ) );
			$payload        = array_merge(
				$extra,
				array(
					'total_bytes'     => $total_bytes,
					'chunks'          => $chunks,
					'failed_items'    => array(),
					'succeeded_items' => array(),
				)
			);
			$initial_status = 'queued';
		}

		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$now        = current_time( 'mysql', 1 );

		$inserted = $wpdb->insert(
			$table_name,
			array(
				'job_type'        => $job_type,
				'status'          => $initial_status,
				'total_items'     => count( $paths ),
				'completed_items' => 0,
				'created_by'      => get_current_user_id(),
				'payload'         => wp_json_encode( $payload ),
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return 0;
		}

		$job_id = (int) $wpdb->insert_id;

		if ( $needs_manifest ) {
			as_enqueue_async_action( 'pixgoo_fm_build_manifest', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
		} else {
			as_enqueue_async_action( 'pixgoo_fm_process_chunk', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
		}

		// Fire an immediate non-blocking loopback HTTP request right away to start processing
		// without waiting for the next WP-Cron pageview check.
		self::fire_immediate_kickoff( $job_id );

		return $job_id;
	}

	/**
	 * Action Scheduler callback to incrementally build a flat file copy manifest for directory trees.
	 *
	 * @param array $args Action arguments containing 'job_id'.
	 */
	public static function build_copy_manifest( $args = array() ): void {
		global $wpdb;

		$job_id = isset( $args['job_id'] ) ? (int) $args['job_id'] : 0;
		if ( $job_id <= 0 ) {
			return;
		}

		$exec_lock_key = 'pixgoo_fm_job_exec_lock_' . $job_id;
		$is_fallback   = ! empty( $args['is_fallback'] );

		// Concurrency Guard: If another process/worker holds the execution lock, exit immediately.
		if ( ! $is_fallback && function_exists( 'get_transient' ) && get_transient( $exec_lock_key ) ) {
			return;
		}

		// Set per-job execution lock (60s lease) at the very start of build_copy_manifest,
		// regardless of whether invoked by a real Action Scheduler worker, WP-Cron, or fallback driver.
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $exec_lock_key, time(), 60 );
		}

		try {
			$table_name = $wpdb->prefix . self::TABLE_NAME;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
			$job        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE id = %d", $job_id ) );

			if ( ! $job || in_array( $job->status, array( 'complete', 'complete_with_errors', 'failed_permission', 'failed' ), true ) ) {
				return;
			}

			// Atomic Claim for manifest building
			$now     = current_time( 'mysql', 1 );
			$claimed = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
					"UPDATE {$table_name} SET status = 'building_manifest', updated_at = %s WHERE id = %d AND updated_at = %s AND status IN ('queued', 'building_manifest')",
					$now,
					$job_id,
					$job->updated_at
				)
			);

			if ( ! $claimed ) {
				return;
			}

			$job->updated_at = $now;
			$job->status     = 'building_manifest';

		// Security Check: capability under created_by
		$created_by      = (int) $job->created_by;
		$current_user_id = get_current_user_id();
		$has_capability  = false;

		try {
			wp_set_current_user( $created_by );
			$has_capability = class_exists( 'PixGoo_FM_Security' ) ? PixGoo_FM_Security::can_user_manage() : current_user_can( 'manage_options' );
		} finally {
			wp_set_current_user( $current_user_id );
		}

		if ( ! $has_capability ) {
			$wpdb->update(
				$table_name,
				array(
					'status'     => 'failed_permission',
					'updated_at' => current_time( 'mysql', 1 ),
				),
				array( 'id' => $job_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
			return;
		}

		$payload = json_decode( $job->payload, true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$manifest_state = isset( $payload['manifest_state'] ) && is_array( $payload['manifest_state'] )
			? $payload['manifest_state']
			: array();

		$sources      = isset( $manifest_state['sources'] ) ? (array) $manifest_state['sources'] : array();
		$source_index = isset( $manifest_state['source_index'] ) ? (int) $manifest_state['source_index'] : 0;
		$cursor       = isset( $manifest_state['cursor'] ) ? (int) $manifest_state['cursor'] : 0;
		$manifest     = isset( $manifest_state['manifest'] ) ? (array) $manifest_state['manifest'] : array();

		$root            = PixGoo_FM_Security::get_root();
		$normalized_root = str_replace( '\\', '/', $root );
		$batch_limit     = 500;
		$scanned_in_tick = 0;
		$yielded         = false;
		$start_time      = microtime( true );

		while ( $source_index < count( $sources ) ) {
			$src_item = $sources[ $source_index ];
			$resolved = PixGoo_FM_Security::resolve_path( (string) $src_item );

			if ( false === $resolved || ! file_exists( $resolved ) || PixGoo_FM_Security::is_protected_file( $resolved ) ) {
				$source_index++;
				$cursor = 0;
				continue;
			}

			if ( is_file( $resolved ) ) {
				$normalized_item = str_replace( '\\', '/', $resolved );
				$rel_src         = ltrim( substr( $normalized_item, strlen( $normalized_root ) ), '/' );
				$manifest[]      = array(
					'src'      => $rel_src,
					'dest_sub' => basename( $resolved ),
					'is_dir'   => false,
				);
				$source_index++;
				$cursor = 0;
				continue;
			}

			if ( is_dir( $resolved ) ) {
				$base_folder_name           = basename( $resolved );
				$resolved_norm              = wp_normalize_path( $resolved );
				$upload_dir                 = wp_upload_dir();
				$pixgoo_base                = class_exists( 'PixGoo_Storage_Paths' )
					? PixGoo_Storage_Paths::get_base_dir()
					: wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/' );
				$pixgoo_base_norm           = wp_normalize_path( trailingslashit( $pixgoo_base ) );
				$is_explicit_inside_storage = ( 0 === strpos( trailingslashit( $resolved_norm ), $pixgoo_base_norm ) );

				// Always record the base directory entry to ensure the directory structure exists even if empty
				if ( 0 === $cursor ) {
					$rel_src    = ltrim( substr( $resolved_norm, strlen( $normalized_root ) ), '/' );
					$manifest[] = array(
						'src'      => $rel_src,
						'dest_sub' => $base_folder_name,
						'is_dir'   => true,
					);
				}

				try {
					$dir_iterator = new \RecursiveDirectoryIterator( $resolved, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );

					$filter_iterator = new \RecursiveCallbackFilterIterator(
						$dir_iterator,
						function ( $current, $key, $iterator ) use ( $pixgoo_base_norm, $is_explicit_inside_storage ) {
							if ( ! $is_explicit_inside_storage && ! empty( $pixgoo_base_norm ) ) {
								$path_norm  = wp_normalize_path( $current->getPathname() );
								$check_path = $current->isDir() ? trailingslashit( $path_norm ) : $path_norm;
								if ( 0 === strpos( $check_path, $pixgoo_base_norm ) ) {
									return false;
								}
							}
							return true;
						}
					);

					$iterator = new \RecursiveIteratorIterator( $filter_iterator, \RecursiveIteratorIterator::SELF_FIRST );

					$idx = 0;
					foreach ( $iterator as $item ) {
						if ( $idx < $cursor ) {
							$idx++;
							continue;
						}

						$item_path       = $item->getPathname();
						$normalized_item = wp_normalize_path( $item_path );
						$rel_src         = ltrim( substr( $normalized_item, strlen( $normalized_root ) ), '/' );
						$sub_path        = substr( $normalized_item, strlen( $resolved_norm ) + 1 );
						$dest_sub        = $base_folder_name . '/' . $sub_path;

						if ( $item->isDir() ) {
							$manifest[] = array(
								'src'      => $rel_src,
								'dest_sub' => $dest_sub,
								'is_dir'   => true,
							);
						} elseif ( $item->isFile() ) {
							$manifest[] = array(
								'src'      => $rel_src,
								'dest_sub' => $dest_sub,
								'is_dir'   => false,
							);
						}

						$idx++;
						$scanned_in_tick++;

						if ( $scanned_in_tick >= $batch_limit || self::should_stop_for_safety( $start_time ) ) {
							$cursor  = $idx;
							$yielded = true;
							break;
						}
					}

					if ( $yielded ) {
						break;
					}

					// Finished this directory
					$source_index++;
					$cursor = 0;

				} catch ( \Throwable $e ) {
					$source_index++;
					$cursor = 0;
				}
			}
		}

		if ( $yielded ) {
			// Save progress and re-schedule next batch of manifest building
			$manifest_state['source_index'] = $source_index;
			$manifest_state['cursor']       = $cursor;
			$manifest_state['manifest']     = $manifest;
			$payload['manifest_state']      = $manifest_state;

			$wpdb->update(
				$table_name,
				array(
					'status'     => 'building_manifest',
					'payload'    => wp_json_encode( $payload ),
					'updated_at' => current_time( 'mysql', 1 ),
				),
				array( 'id' => $job_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);

			as_schedule_single_action( time(), 'pixgoo_fm_build_manifest', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
			return;
		}

		// Manifest building complete! Chunk the manifest into batches.
		// For zip and copy jobs, use larger batches (200) since individual file operations are fast.
		$manifest_chunk_size = ( 'zip' === $job->job_type || 'copy' === $job->job_type ) ? 200 : 20;
		$chunks              = array_chunk( $manifest, $manifest_chunk_size );
		$total_files         = count( $manifest );

		unset( $payload['manifest_state'] );
		$payload['chunks']          = $chunks;
		$payload['succeeded_items'] = array();
		$payload['failed_items']    = array();

		if ( empty( $chunks ) ) {
			self::finalize_job( $job_id, $job, $payload, 0 );
			return;
		}

		$wpdb->update(
			$table_name,
			array(
				'status'          => 'processing',
				'total_items'     => $total_files,
				'completed_items' => 0,
				'payload'         => wp_json_encode( $payload ),
				'updated_at'      => current_time( 'mysql', 1 ),
			),
			array( 'id' => $job_id ),
			array( '%s', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);

		// Now schedule the first copy chunk
		as_enqueue_async_action( 'pixgoo_fm_process_chunk', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
		} finally {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
		}
	}

	/**
	 * Action Scheduler chunk processing callback.
	 *
	 * @param array $args Action arguments containing 'job_id'.
	 */
	public static function process_chunk( $args = array() ): void {
		global $wpdb;

		$job_id = isset( $args['job_id'] ) ? (int) $args['job_id'] : 0;
		if ( $job_id <= 0 ) {
			return;
		}

		$exec_lock_key = 'pixgoo_fm_job_exec_lock_' . $job_id;
		$is_fallback   = ! empty( $args['is_fallback'] );

		// Concurrency Guard: If another process/worker holds the execution lock, exit immediately.
		if ( ! $is_fallback && function_exists( 'get_transient' ) && get_transient( $exec_lock_key ) ) {
			return;
		}

		// Set per-job execution lock (60s lease) at the very start of process_chunk,
		// regardless of whether invoked by a real Action Scheduler worker, WP-Cron, or fallback driver.
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $exec_lock_key, time(), 60 );
		}

		try {
			$table_name = $wpdb->prefix . self::TABLE_NAME;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
			$job        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE id = %d", $job_id ) );

			if ( ! $job || in_array( $job->status, array( 'complete', 'complete_with_errors', 'failed_permission', 'failed' ), true ) ) {
				return;
			}

			// Atomic Claim: Transition status to processing while ensuring no concurrent worker has modified updated_at.
			$now     = current_time( 'mysql', 1 );
			$claimed = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
					"UPDATE {$table_name} SET status = 'processing', updated_at = %s WHERE id = %d AND updated_at = %s AND status IN ('queued', 'processing')",
					$now,
					$job_id,
					$job->updated_at
				)
			);

			if ( ! $claimed ) {
				// Another worker or cron tick already claimed this chunk. Exit immediately.
				return;
			}

			// Update in-memory job model to reflect claim
			$job->updated_at = $now;
			$job->status     = 'processing';

		// Decode the stored payload first: the scanner-lock retry logic below reads and updates it.
		$payload = json_decode( (string) $job->payload, true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		// 1. Concurrency Safety: Check if Media Scanner is currently locked / running.
		if ( self::is_scanner_locked() ) {
			$lock_retries = isset( $payload['lock_retries'] ) ? (int) $payload['lock_retries'] : 0;
			if ( $lock_retries < 5 ) {
				$payload['lock_retries'] = $lock_retries + 1;
				$wpdb->update(
					$table_name,
					array(
						'payload'    => wp_json_encode( $payload ),
						'updated_at' => current_time( 'mysql', 1 ),
					),
					array( 'id' => $job_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				as_schedule_single_action( time() + 30, 'pixgoo_fm_process_chunk', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
				// Redundant spawn_cron() removed to avoid loopback blocking stalls
				if ( function_exists( 'delete_transient' ) ) {
					delete_transient( $exec_lock_key );
				}
				return;
			}
			// Retried 5 times (150s) - auto-clear scanner lock and proceed so file operations are not blocked
			update_option( 'pixgoo_scan_lock', 'no' );
			update_option( 'pixgoo_scan_in_progress', 'no' );
			delete_option( 'pixgoo_scan_lock_time' );
		}

		// 2. Security Re-validation: Verify user capability under stored created_by ID safely.
		$created_by      = (int) $job->created_by;
		$current_user_id = get_current_user_id();
		$has_capability  = false;

		try {
			wp_set_current_user( $created_by );
			$has_capability = class_exists( 'PixGoo_FM_Security' ) ? PixGoo_FM_Security::can_user_manage() : current_user_can( 'manage_options' );
		} finally {
			wp_set_current_user( $current_user_id );
		}

		if ( ! $has_capability ) {
			$wpdb->update(
				$table_name,
				array(
					'status'     => 'failed_permission',
					'updated_at' => current_time( 'mysql', 1 ),
				),
				array( 'id' => $job_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
			return;
		}

		$payload = json_decode( $job->payload, true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$chunks = isset( $payload['chunks'] ) ? $payload['chunks'] : array();
		if ( empty( $chunks ) ) {
			self::finalize_job( $job_id, $job, $payload );
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
			return;
		}

		$current_chunk   = array_shift( $chunks );
		$succeeded_items = isset( $payload['succeeded_items'] ) ? $payload['succeeded_items'] : array();
		$failed_items    = isset( $payload['failed_items'] ) ? $payload['failed_items'] : array();

		// Fallback Micro-Chunking: For move/delete operations when triggered via client-polling
		// fallback driver, restrict batch size to 15 items so the AJAX request completes in <200-400ms.
		// For zip and copy jobs, individual file operations are fast, so allow standard chunk processing
		// bounded purely by should_stop_for_safety().
		if ( 'zip' !== $job->job_type && 'copy' !== $job->job_type ) {
			$max_fallback_slice = 15;
			if ( $is_fallback && count( $current_chunk ) > $max_fallback_slice ) {
				$slice_to_process = array_slice( $current_chunk, 0, $max_fallback_slice );
				$remaining_slice  = array_slice( $current_chunk, $max_fallback_slice );
				// Re-queue the remainder at the head of chunks for the subsequent poll tick
				array_unshift( $chunks, $remaining_slice );
				$current_chunk = $slice_to_process;
			}
		}

		// Initialize safety boundaries: ~75% memory limit and 80% time execution limit
		$start_time             = microtime( true );
		$completed_count        = (int) $job->completed_items;
		$last_checkpoint_time   = $start_time;
		$items_since_checkpoint = 0;
		$processed_chunk_items  = array();

		// 3. Process the current chunk per job type (with throttled in-memory checkpoints and safety limits).
		switch ( $job->job_type ) {
			case 'delete':
				$items_to_process = $current_chunk;
				$idx              = 0;
				$total_in_chunk   = count( $items_to_process );

				for ( ; $idx < $total_in_chunk; $idx++ ) {
					// Check safety limits before processing each individual item
					if ( self::should_stop_for_safety( $start_time ) ) {
						break;
					}

					$rel_p                   = $items_to_process[ $idx ];
					$processed_chunk_items[] = $rel_p;

					$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
					if ( false === $resolved || PixGoo_FM_Security::is_protected_file( $resolved ) ) {
						$failed_items[] = array( 'path' => $rel_p, 'error' => __( 'Security validation failed.', 'wpcodely-image-optimizer' ) );
					} else {
						$res = PixGoo_FM_Core::delete( array( $rel_p ) );
						if ( is_wp_error( $res ) ) {
							$failed_items[] = array( 'path' => $rel_p, 'error' => $res->get_error_message() );
						} elseif ( is_array( $res ) ) {
							if ( ! empty( $res['deleted'] ) && is_array( $res['deleted'] ) ) {
								$succeeded_items = array_merge( $succeeded_items, $res['deleted'] );
							}
							if ( ! empty( $res['failed'] ) && is_array( $res['failed'] ) ) {
								$failed_items = array_merge( $failed_items, $res['failed'] );
							}
						}
					}

					$completed_count++;
					$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
					self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
				}

				// Re-queue any unprocessed items back at the head of the pending chunks queue
				if ( $idx < $total_in_chunk ) {
					$unprocessed = array_slice( $items_to_process, $idx );
					array_unshift( $chunks, $unprocessed );
				}
				break;

			case 'move':
				$destination      = isset( $payload['destination'] ) ? $payload['destination'] : '';
				$items_to_process = $current_chunk;
				$idx              = 0;
				$total_in_chunk   = count( $items_to_process );

				for ( ; $idx < $total_in_chunk; $idx++ ) {
					// Check safety limits before processing each individual item
					if ( self::should_stop_for_safety( $start_time ) ) {
						break;
					}

					$rel_p                   = $items_to_process[ $idx ];
					$processed_chunk_items[] = $rel_p;

					$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
					if ( false === $resolved || PixGoo_FM_Security::is_protected_file( $resolved ) ) {
						$failed_items[] = array( 'path' => $rel_p, 'error' => __( 'Security validation failed.', 'wpcodely-image-optimizer' ) );
					} else {
						$res = PixGoo_FM_Core::move( array( $rel_p ), $destination );
						if ( is_wp_error( $res ) ) {
							$failed_items[] = array( 'path' => $rel_p, 'error' => $res->get_error_message() );
						} elseif ( is_array( $res ) ) {
							if ( ! empty( $res['moved'] ) && is_array( $res['moved'] ) ) {
								$succeeded_items = array_merge( $succeeded_items, $res['moved'] );
							}
							if ( ! empty( $res['failed'] ) && is_array( $res['failed'] ) ) {
								$failed_items = array_merge( $failed_items, $res['failed'] );
							}
						}
					}

					$completed_count++;
					$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
					self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
				}

				// Re-queue any unprocessed items back at the head of the pending chunks queue
				if ( $idx < $total_in_chunk ) {
					$unprocessed = array_slice( $items_to_process, $idx );
					array_unshift( $chunks, $unprocessed );
				}
				break;

			case 'copy':
				$destination   = isset( $payload['destination'] ) ? $payload['destination'] : '';
				$dest_resolved = PixGoo_FM_Security::resolve_path( $destination );
				if ( false === $dest_resolved || ! is_dir( $dest_resolved ) ) {
					foreach ( $current_chunk as $entry ) {
						$rel_p                   = is_array( $entry ) ? ( $entry['src'] ?? '' ) : (string) $entry;
						$processed_chunk_items[] = $entry;
						$failed_items[]          = array( 'path' => $rel_p, 'error' => __( 'Destination directory is invalid or does not exist.', 'wpcodely-image-optimizer' ) );
						$completed_count++;
					}
					self::checkpoint_item( $job_id, $completed_count, 'destination_invalid', $payload, $succeeded_items, $failed_items, array(), $chunks, $last_checkpoint_time, $items_since_checkpoint, true );
					break;
				}

				while ( ( ! empty( $current_chunk ) || ! empty( $chunks ) ) && ! self::should_stop_for_safety( $start_time ) ) {
					if ( empty( $current_chunk ) ) {
						$current_chunk = array_shift( $chunks );
					}

					$items_to_process = $current_chunk;
					$current_chunk    = array();
					$idx              = 0;
					$total_in_chunk   = count( $items_to_process );

					for ( ; $idx < $total_in_chunk; $idx++ ) {
						if ( self::should_stop_for_safety( $start_time ) ) {
							break;
						}

						$entry                   = $items_to_process[ $idx ];
						$processed_chunk_items[] = $entry;

						$rel_p    = is_array( $entry ) ? ( $entry['src'] ?? '' ) : (string) $entry;
						$dest_sub = is_array( $entry ) ? ( $entry['dest_sub'] ?? basename( $rel_p ) ) : basename( $rel_p );
						$is_dir   = is_array( $entry ) ? ! empty( $entry['is_dir'] ) : false;

						$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
						if ( false === $resolved || ! file_exists( $resolved ) || PixGoo_FM_Security::is_protected_file( $resolved ) ) {
							$failed_items[] = array( 'path' => $rel_p, 'error' => __( 'Security validation failed or item not found.', 'wpcodely-image-optimizer' ) );
						} else {
							$target_item_path = $dest_resolved . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $dest_sub );
							if ( ! PixGoo_FM_Security::is_within_root( $target_item_path ) ) {
								$failed_items[] = array( 'path' => $rel_p, 'error' => __( 'Target path is outside allowed root directory.', 'wpcodely-image-optimizer' ) );
							} else {
								$copied = false;
								if ( $is_dir || is_dir( $resolved ) ) {
									$copied = wp_mkdir_p( $target_item_path );
								} else {
									$target_parent_dir = dirname( $target_item_path );
									if ( ! is_dir( $target_parent_dir ) ) {
										wp_mkdir_p( $target_parent_dir );
									}
									// Use native PHP copy() with explicit chmod permission preservation
									if ( @copy( $resolved, $target_item_path ) ) {
										$copied = true;
										$perms  = @fileperms( $resolved );
										if ( false !== $perms ) {
											@chmod( $target_item_path, $perms & 0777 );
										}
									}
								}

								if ( $copied ) {
									$succeeded_items[] = $rel_p;
								} else {
									$failed_items[] = array( 'path' => $rel_p, 'error' => __( 'Filesystem copy error.', 'wpcodely-image-optimizer' ) );
								}
							}
						}

						$completed_count++;
						$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
						self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
					}

					if ( $idx < $total_in_chunk ) {
						$unprocessed = array_slice( $items_to_process, $idx );
						array_unshift( $chunks, $unprocessed );
						break;
					}
				}
				break;

			case 'zip':
				self::process_zip_chunk( $job_id, $current_chunk, $payload, $succeeded_items, $failed_items, $start_time, $chunks, $processed_chunk_items, $completed_count, $last_checkpoint_time, $items_since_checkpoint );
				break;
		}

		$payload['chunks']          = $chunks;
		$payload['succeeded_items'] = $succeeded_items;
		$payload['failed_items']    = $failed_items;

		if ( empty( $chunks ) ) {
			self::finalize_job( $job_id, $job, $payload, $completed_count );
		} else {
			// Single, unified persistence path: flush any un-persisted chunk progress before scheduling next tick
			self::checkpoint_item(
				$job_id,
				$completed_count,
				(string) ( $payload['last_completed_item'] ?? '' ),
				$payload,
				$succeeded_items,
				$failed_items,
				array(),
				$chunks,
				$last_checkpoint_time,
				$items_since_checkpoint,
				true
			);

			as_schedule_single_action( time(), 'pixgoo_fm_process_chunk', array( 'job_id' => $job_id ), 'pixgoo_fm_jobs' );
			// Redundant manual spawn_cron() removed: Action Scheduler natively manages queued action execution
		}
		} finally {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
		}
	}

	/**
	 * Persist progress checkpoint with throttling.
	 * Writes to the database only when forced, or when item count threshold (>= 5 items)
	 * or elapsed time threshold (>= 300ms) is reached.
	 *
	 * @param int    $job_id Job ID.
	 * @param int    $completed_count Updated completed count.
	 * @param string $last_item Identifier or path of completed item.
	 * @param array  $payload Full payload reference.
	 * @param array  $succeeded_items Succeeded items reference.
	 * @param array  $failed_items Failed items reference.
	 * @param array  $remaining_in_chunk Items still remaining in current chunk.
	 * @param array  $remaining_chunks Other remaining chunks.
	 * @param float  $last_checkpoint_time Reference to timestamp of last DB write.
	 * @param int    $items_since_checkpoint Reference to counter of items processed since last DB write.
	 * @param bool   $force Whether to force immediate DB persistence.
	 */
	public static function checkpoint_item(
		int $job_id,
		int $completed_count,
		string $last_item,
		array &$payload,
		array $succeeded_items,
		array $failed_items,
		array $remaining_in_chunk,
		array $remaining_chunks,
		float &$last_checkpoint_time,
		int &$items_since_checkpoint,
		bool $force = false
	): void {
		global $wpdb;

		$items_since_checkpoint++;
		$payload['last_completed_item'] = $last_item;
		$payload['succeeded_items']     = $succeeded_items;
		$payload['failed_items']        = $failed_items;

		// The persistent chunks queue always reflects:
		// [ remaining items of current chunk ] + [ all subsequent chunks ]
		$unprocessed_chunks = $remaining_chunks;
		if ( ! empty( $remaining_in_chunk ) ) {
			array_unshift( $unprocessed_chunks, array_values( $remaining_in_chunk ) );
		}
		$payload['chunks'] = $unprocessed_chunks;

		$now     = microtime( true );
		$elapsed = $now - $last_checkpoint_time;

		// Throttling condition: Only write if forced, or item threshold (>= 5) reached, or time threshold (>= 300ms) reached
		if ( ! $force && $items_since_checkpoint < 5 && $elapsed < 0.30 ) {
			return;
		}

		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$wpdb->update(
			$table_name,
			array(
				'status'          => 'processing',
				'completed_items' => $completed_count,
				'payload'         => wp_json_encode( $payload ),
				'updated_at'      => current_time( 'mysql', 1 ),
			),
			array( 'id' => $job_id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		$last_checkpoint_time   = $now;
		$items_since_checkpoint = 0;
	}

	/**
	 * Evaluate memory usage against memory_limit (~75%) and elapsed execution time against max_execution_time (80%).
	 *
	 * @param float $start_time Timestamp from microtime(true) when chunk started.
	 * @return bool True if either threshold is reached and processing should stop safely.
	 */
	public static function should_stop_for_safety( float $start_time ): bool {
		// 1. Memory check: stop early if usage exceeds ~75% of PHP memory_limit
		$memory_limit = ini_get( 'memory_limit' );
		if ( ! empty( $memory_limit ) && '-1' !== $memory_limit ) {
			$limit_bytes = self::convert_to_bytes( $memory_limit );
			if ( $limit_bytes > 0 ) {
				$current_usage = memory_get_usage( true );
				if ( ( $current_usage / $limit_bytes ) >= 0.75 ) {
					return true;
				}
			}
		}

		// 2. Execution time check: break with safety margin (80% of max_execution_time)
		$max_time = (int) ini_get( 'max_execution_time' );
		if ( $max_time > 0 ) {
			$elapsed_time = microtime( true ) - $start_time;
			if ( $elapsed_time >= ( $max_time * 0.80 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Convert ini memory limit string (e.g., '256M', '1G') to bytes.
	 *
	 * @param string $val Memory limit string.
	 * @return int Bytes.
	 */
	private static function convert_to_bytes( string $val ): int {
		$val  = trim( $val );
		$last = strtolower( substr( $val, -1 ) );
		$num  = (int) $val;

		switch ( $last ) {
			case 'g':
				$num *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$num *= 1024 * 1024;
				break;
			case 'k':
				$num *= 1024;
				break;
		}

		return max( 0, $num );
	}

	/**
	 * Append items to a zip archive for zip chunks. Streams files incrementally into the archive
	 * and safely supports multi-tick resumption for large directories without duplicate archiving.
	 *
	 * @param int   $job_id Job ID.
	 * @param array $chunk Current chunk items.
	 * @param array $payload Reference to job payload.
	 * @param array $succeeded_items Reference to succeeded items list.
	 * @param array $failed_items Reference to failed items list.
	 * @param float $start_time Start time of chunk.
	 * @param array $chunks Reference to remaining chunks array in process_chunk.
	 * @param array $processed_chunk_items Reference to items processed in this tick.
	 * @param int   $completed_count Reference to completed items count.
	 * @param float $last_checkpoint_time Reference to timestamp of last DB write.
	 * @param int   $items_since_checkpoint Reference to counter of items processed since last DB write.
	 */
	private static function process_zip_chunk(
		int $job_id,
		array $chunk,
		array &$payload,
		array &$succeeded_items,
		array &$failed_items,
		float $start_time = 0.0,
		array &$chunks = array(),
		array &$processed_chunk_items = array(),
		int &$completed_count = 0,
		float &$last_checkpoint_time = 0.0,
		int &$items_since_checkpoint = 0
	): void {
		// FIX 3: Raise memory limit at start of background zip processing
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			$failed_items[] = array( 'error' => __( 'ZipArchive extension missing.', 'wpcodely-image-optimizer' ) );
			return;
		}

		if ( $start_time <= 0.0 ) {
			$start_time = microtime( true );
		}

		if ( $last_checkpoint_time <= 0.0 ) {
			$last_checkpoint_time = $start_time;
		}

		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'downloads' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/downloads';
		wp_mkdir_p( $temp_dir );

		// FIX 1: Ensure unguessable random token in zip file name
		if ( empty( $payload['temp_zip_path'] ) ) {
			$zip_name = isset( $payload['zip_name'] ) ? sanitize_file_name( $payload['zip_name'] ) : ( 'archive_' . time() . '.zip' );
			if ( ! preg_match( '/_[a-f0-9]{16}\./i', $zip_name ) ) {
				try {
					$rand_token = bin2hex( random_bytes( 8 ) );
				} catch ( \Throwable $e ) {
					$rand_token = wp_generate_password( 16, false, false );
				}
				$ext_pos = strrpos( $zip_name, '.' );
				if ( false !== $ext_pos ) {
					$base_name = substr( $zip_name, 0, $ext_pos );
					$ext_str   = substr( $zip_name, $ext_pos );
				} else {
					$base_name = $zip_name;
					$ext_str   = '.zip';
				}
				$zip_name = $base_name . '_' . $rand_token . $ext_str;
			}
			$payload['temp_zip_path'] = trailingslashit( $temp_dir ) . $zip_name;
		}

		$zip      = new \ZipArchive();
		$zip_file = $payload['temp_zip_path'];

		if ( true !== $zip->open( $zip_file, \ZipArchive::CREATE ) ) {
			$failed_items[] = array( 'error' => __( 'Could not open zip archive for writing.', 'wpcodely-image-optimizer' ) );
			return;
		}

		// FIX 2: Compute storage base path for directory traversal exclusions
		$pixgoo_base       = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_base_dir()
			: wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/' );
		$pixgoo_base_norm  = wp_normalize_path( trailingslashit( $pixgoo_base ) );
		$temp_zip_realpath = realpath( $zip_file ) ? wp_normalize_path( realpath( $zip_file ) ) : wp_normalize_path( $zip_file );

		// FIX 7: List of media / archive extensions to store without re-compression
		$no_compress_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'zip', 'gz', 'bz2', '7z', 'rar', 'mp4', 'mov', 'webm', 'mp3' );

		$items_to_process = $chunk;
		$idx              = 0;
		$total_in_chunk   = count( $items_to_process );

		// Track cumulative uncompressed bytes added to archive in this tick regardless of compression method.
		// Bounded to 25MB to prevent $zip->close() from timing out during disk write operations.
		$accumulated_deflate_bytes  = 0;
		$max_deflate_bytes_per_tick = 25 * 1024 * 1024; // 25 MB

		for ( ; $idx < $total_in_chunk; $idx++ ) {
			// Check memory, execution time, and DEFLATE workload limits before starting each item
			if ( self::should_stop_for_safety( $start_time ) || $accumulated_deflate_bytes >= $max_deflate_bytes_per_tick ) {
				break;
			}

			$entry = $items_to_process[ $idx ];

			// Check if this is a pre-flattened manifest entry (from manifest builder)
			$is_manifest_entry = is_array( $entry ) && isset( $entry['src'] ) && isset( $entry['dest_sub'] );
			// Check if this is a resuming partial folder
			$is_partial = is_array( $entry ) && ! empty( $entry['is_partial_folder'] );
			$rel_p      = $is_manifest_entry ? ( $entry['src'] ?? '' ) : ( $is_partial ? ( $entry['rel_path'] ?? '' ) : (string) $entry );

			$resolved = PixGoo_FM_Security::resolve_path( $rel_p );
			if ( false === $resolved || ! file_exists( $resolved ) || PixGoo_FM_Security::is_protected_file( $resolved ) ) {
				$failed_items[]          = array( 'path' => $rel_p, 'error' => __( 'Security validation failed or file missing.', 'wpcodely-image-optimizer' ) );
				$processed_chunk_items[] = $entry;
				$completed_count++;
				$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
				self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
				continue;
			}

			if ( $is_manifest_entry ) {
				$dest_sub = (string) ( $entry['dest_sub'] ?? basename( $rel_p ) );
				$is_dir   = ! empty( $entry['is_dir'] );

				if ( $is_dir ) {
					$zip->addEmptyDir( $dest_sub );
				} else {
					$zip->addFile( $resolved, $dest_sub );

					$ext                   = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
					$is_already_compressed = in_array( $ext, $no_compress_exts, true ) || ( class_exists( 'PixGoo_FM_Core' ) && PixGoo_FM_Core::is_already_compressed( $rel_p ) );

					if ( $is_already_compressed && defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
						$zip->setCompressionName( $dest_sub, \ZipArchive::CM_STORE );
					}
					// FIX 1: Run counter for EVERY added file regardless of CM_STORE
					$accumulated_deflate_bytes += (int) @filesize( $resolved );
				}
				$succeeded_items[]       = $rel_p;
				$processed_chunk_items[] = $entry;
				$completed_count++;
				$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
				self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
				continue;
			}

			if ( is_file( $resolved ) ) {
				// Stream single file directly into archive by reference path
				$local_file_name = basename( $resolved );
				$zip->addFile( $resolved, $local_file_name );

				$ext                   = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
				$is_already_compressed = in_array( $ext, $no_compress_exts, true ) || ( class_exists( 'PixGoo_FM_Core' ) && PixGoo_FM_Core::is_already_compressed( $rel_p ) );

				if ( $is_already_compressed && defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
					$zip->setCompressionName( $local_file_name, \ZipArchive::CM_STORE );
				}
				// FIX 1: Run counter for EVERY added file regardless of CM_STORE
				$accumulated_deflate_bytes += (int) @filesize( $resolved );

				$succeeded_items[]       = $rel_p;
				$processed_chunk_items[] = $rel_p;
				$completed_count++;
				$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
				self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
			} elseif ( is_dir( $resolved ) ) {
				$base_folder_name           = basename( $resolved );
				$cursor                     = ( $is_partial && isset( $entry['cursor'] ) ) ? (int) $entry['cursor'] : 0;
				$resolved_norm              = wp_normalize_path( $resolved );
				$is_explicit_inside_storage = ( 0 === strpos( trailingslashit( $resolved_norm ), $pixgoo_base_norm ) );
				$interrupted_early          = false;
				$current_cursor             = 0;

				if ( 0 === $cursor ) {
					$zip->addEmptyDir( $base_folder_name );
				}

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
						if ( $current_cursor < $cursor ) {
							$current_cursor++;
							continue;
						}

						// Check safety and workload limits before streaming each sub-item
						if ( self::should_stop_for_safety( $start_time ) || $accumulated_deflate_bytes >= $max_deflate_bytes_per_tick ) {
							$interrupted_early = true;
							break;
						}

						$item_path      = $item->getPathname();
						$item_path_norm = wp_normalize_path( $item_path );
						$sub_path       = substr( $item_path_norm, strlen( $resolved_norm ) + 1 );
						$local_path     = $base_folder_name . '/' . $sub_path;

						if ( $item->isDir() ) {
							$zip->addEmptyDir( $local_path );
						} elseif ( $item->isFile() ) {
							$zip->addFile( $item_path, $local_path );

							$ext                   = strtolower( pathinfo( $item_path, PATHINFO_EXTENSION ) );
							$is_already_compressed = in_array( $ext, $no_compress_exts, true ) || ( class_exists( 'PixGoo_FM_Core' ) && PixGoo_FM_Core::is_already_compressed( $item_path ) );

							if ( $is_already_compressed && defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
								$zip->setCompressionName( $local_path, \ZipArchive::CM_STORE );
							}
							// FIX 1: Run counter for EVERY added file regardless of CM_STORE
							$accumulated_deflate_bytes += (int) @filesize( $item_path );
						}

						$current_cursor++;
					}
				} catch ( \Exception $e ) {
					$failed_items[]          = array( 'path' => $rel_p, 'error' => $e->getMessage() );
					$processed_chunk_items[] = $rel_p;
					$completed_count++;
					$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
					self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
					continue;
				}

				if ( $interrupted_early ) {
					// Save exact integer cursor for resuming on next tick with 0MB array memory allocation
					$items_to_process[ $idx ] = array(
						'is_partial_folder' => true,
						'rel_path'          => $rel_p,
						'cursor'            => $current_cursor,
					);
					// Persist partial folder cursor state immediately to database
					$remaining_in_chunk = array_slice( $items_to_process, $idx );
					self::checkpoint_item( $job_id, $completed_count, (string) $rel_p . ' (cursor: ' . $current_cursor . ')', $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, true );
					// Break outer loop immediately so $idx does not advance past this folder
					break;
				}

				// Folder streaming fully completed across all sub-items
				$succeeded_items[]       = $rel_p;
				$processed_chunk_items[] = $rel_p;
				$completed_count++;
				$remaining_in_chunk = array_slice( $items_to_process, $idx + 1 );
				self::checkpoint_item( $job_id, $completed_count, (string) $rel_p, $payload, $succeeded_items, $failed_items, $remaining_in_chunk, $chunks, $last_checkpoint_time, $items_since_checkpoint, false );
			}
		}

		if ( false === @$zip->close() ) {
			$failed_items[] = array( 'error' => __( 'Could not finalize zip archive file on disk.', 'wpcodely-image-optimizer' ) );
			return;
		}

		// Re-queue any unprocessed items from this chunk back at the head of the pending chunks queue
		if ( $idx < $total_in_chunk ) {
			$unprocessed = array_slice( $items_to_process, $idx );
			array_unshift( $chunks, $unprocessed );
		}
	}

	/**
	 * Finalize a completed background job.
	 */
	private static function finalize_job( int $job_id, object $job, array $payload, int $completed_count = 0 ): void {
		global $wpdb;

		$table_name   = $wpdb->prefix . self::TABLE_NAME;
		$failed_items = isset( $payload['failed_items'] ) ? $payload['failed_items'] : array();
		$final_status = empty( $failed_items ) ? 'complete' : 'complete_with_errors';
		$result_data  = array(
			'succeeded' => isset( $payload['succeeded_items'] ) ? $payload['succeeded_items'] : array(),
			'failed'    => $failed_items,
		);

		if ( 'zip' === $job->job_type && ! empty( $payload['temp_zip_path'] ) && file_exists( $payload['temp_zip_path'] ) ) {
			$upload_dir   = wp_upload_dir();
			$real_name    = basename( $payload['temp_zip_path'] );
			$download_url = class_exists( 'PixGoo_Storage_Paths' )
				? PixGoo_Storage_Paths::get_temp_url( 'downloads' ) . $real_name
				: $upload_dir['baseurl'] . '/wpcodely-image-optimizer/temp/downloads/' . $real_name;

			$result_data['download_url'] = $download_url;
			$result_data['zip_name']     = $real_name;
			$result_data['size']         = filesize( $payload['temp_zip_path'] );

			$destination   = isset( $payload['destination'] ) ? $payload['destination'] : '';
			$dest_resolved = PixGoo_FM_Security::resolve_path( $destination );
			if ( false !== $dest_resolved && is_dir( $dest_resolved ) ) {
				$dest_zip_file = $dest_resolved . DIRECTORY_SEPARATOR . $real_name;
				if ( @copy( $payload['temp_zip_path'], $dest_zip_file ) ) {
					$root                = PixGoo_FM_Security::get_root();
					$zip_rel_path        = ltrim( substr( str_replace( '\\', '/', $dest_zip_file ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
					$result_data['path'] = $zip_rel_path;
				} else {
					$last_err   = error_get_last();
					$err_reason = ! empty( $last_err['message'] ) ? $last_err['message'] : __( 'Permission denied or insufficient storage.', 'wpcodely-image-optimizer' );
					$warning    = sprintf(
						/* translators: 1: destination path, 2: error details */
						__( 'Archive created in temp directory, but could not be saved to destination "%1$s": %2$s. You can still download it via the link below.', 'wpcodely-image-optimizer' ),
						$destination,
						$err_reason
					);
					if ( class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'log' ) ) {
						PixGoo_FM_Logger::log( 'zip_copy_failed', "Job #{$job_id} failed to copy {$payload['temp_zip_path']} to {$dest_zip_file}: {$err_reason}" );
					}
					$root                   = PixGoo_FM_Security::get_root();
					$zip_rel_path           = ltrim( substr( str_replace( '\\', '/', $payload['temp_zip_path'] ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
					$result_data['path']    = $zip_rel_path;
					$result_data['warning'] = $warning;
				}
			} else {
				if ( ! empty( $destination ) ) {
					$warning = sprintf(
						/* translators: %s: destination path */
						__( 'Archive created in temp directory, but destination directory "%s" does not exist or is invalid.', 'wpcodely-image-optimizer' ),
						$destination
					);
					$result_data['warning'] = $warning;
				}
				$root                = PixGoo_FM_Security::get_root();
				$zip_rel_path        = ltrim( substr( str_replace( '\\', '/', $payload['temp_zip_path'] ), strlen( str_replace( '\\', '/', $root ) ) ), '/' );
				$result_data['path'] = $zip_rel_path;
			}

			if ( ! empty( $failed_items ) ) {
				$fail_warn = sprintf(
					/* translators: %d: number of failed items */
					__( '%d item(s) could not be added to the archive, so it may be incomplete.', 'wpcodely-image-optimizer' ),
					count( $failed_items )
				);
				if ( ! empty( $result_data['warning'] ) ) {
					$result_data['warning'] .= ' ' . $fail_warn;
				} else {
					$result_data['warning'] = $fail_warn;
				}
			}

			if ( function_exists( 'wp_schedule_single_event' ) ) {
				wp_schedule_single_event( time() + 3600, 'pixgoo_fm_delete_temp_file', array( $payload['temp_zip_path'] ) );
			}
		}

		$wpdb->update(
			$table_name,
			array(
				'status'          => $final_status,
				'completed_items' => $completed_count > 0 ? $completed_count : (int) $job->total_items,
				'payload'         => wp_json_encode( $payload ),
				'result_data'     => wp_json_encode( $result_data ),
				'updated_at'      => current_time( 'mysql', 1 ),
			),
			array( 'id' => $job_id ),
			array( '%s', '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Check if Media Scanner or Media Sync is currently locked/active.
	 */
	public static function is_scanner_locked(): bool {
		if ( class_exists( 'PixGoo_FM_Media_Sync' ) && method_exists( 'PixGoo_FM_Media_Sync', 'is_locked' ) ) {
			return PixGoo_FM_Media_Sync::is_locked();
		}

		$scan_in_progress = 'yes' === get_option( 'pixgoo_scan_in_progress', 'no' ) || true === get_option( 'pixgoo_scan_in_progress', false );
		$scan_lock        = 'yes' === get_option( 'pixgoo_scan_lock', 'no' );
		$lock_time        = (int) get_option( 'pixgoo_scan_lock_time', 0 );

		if ( $scan_in_progress || $scan_lock ) {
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
	 * Fire an immediate non-blocking loopback HTTP request to start processing
	 * Action Scheduler actions right away without waiting for the next WP-Cron pageview check.
	 *
	 * Uses timeout = 0.01 and blocking = false to ensure zero delay on the current thread,
	 * allowing the caller (e.g. an admin AJAX request) to respond to the browser instantly.
	 *
	 * @param int $job_id Optional ID of the created background job.
	 */
	public static function fire_immediate_kickoff( int $job_id = 0 ): void {
		// Micro-throttle guard: If an immediate kick-off loopback was already dispatched within the last
		// 3 seconds (in this PHP process or across concurrent threads via transient/lock), do not fire
		// duplicate HTTP loopbacks. The currently active QueueRunner continuously processes actions in
		// batches until all pending queue items are exhausted, avoiding request flooding.
		static $last_kickoff_time = 0.0;
		$now                      = microtime( true );
		if ( ( $now - $last_kickoff_time ) < 3.0 ) {
			return;
		}

		$transient_key = 'pixgoo_fm_kickoff_lock';
		if ( function_exists( 'get_transient' ) && get_transient( $transient_key ) ) {
			return;
		}

		$last_kickoff_time = $now;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $transient_key, 1, 3 ); // 3 second safety lock
		}

		// 1. Reset Action Scheduler's async-request-runner lock so it doesn't throttle immediate dispatch
		if ( class_exists( 'ActionScheduler' ) && method_exists( 'ActionScheduler', 'lock' ) ) {
			try {
				ActionScheduler::lock()->set( 'async-request-runner', 0 );
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fall through silently if locking backend differs.
			}
		}

		// 2. Dispatch the official ActionScheduler Async Request Runner directly if loaded
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			try {
				$runner = ActionScheduler_QueueRunner::instance();
				if ( is_object( $runner ) && method_exists( $runner, 'maybe_dispatch_async_request' ) ) {
					$runner->maybe_dispatch_async_request();
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fallback to manual HTTP loopback below.
			}
		}

		// 3. Fire an explicit non-blocking HTTP POST loopback to admin-ajax.php
		$admin_ajax_url    = admin_url( 'admin-ajax.php' );
		$action_identifier = 'as_async_request_queue_runner';
		$nonce             = wp_create_nonce( $action_identifier );

		$query_url = add_query_arg(
			array(
				'action' => $action_identifier,
				'nonce'  => $nonce,
			),
			$admin_ajax_url
		);

		$loopback_args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook; the plugin only reads it for its local loopback request and does not define it.
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'body'      => array(
				'action' => $action_identifier,
				'nonce'  => $nonce,
				'job_id' => $job_id,
			),
			'cookies'   => isset( $_COOKIE ) && is_array( $_COOKIE ) ? $_COOKIE : array(),
			'headers'   => array(
				'Cache-Control'              => 'no-cache',
				'X-PixGoo-Immediate-Kickoff' => '1',
			),
		);

		/**
		 * Filters the loopback arguments used for immediate background job kick-off.
		 *
		 * @param array $loopback_args Non-blocking HTTP request options.
		 * @param int   $job_id        The created job ID.
		 */
		$loopback_args = apply_filters( 'pixgoo_fm_immediate_kickoff_args', $loopback_args, $job_id );

		wp_remote_post( esc_url_raw( $query_url ), $loopback_args );

		// 4. Secondary fallback: Fire non-blocking spawn_cron() in case external loopback was filtered
		if ( function_exists( 'spawn_cron' ) ) {
			add_filter( 'cron_request', array( __CLASS__, 'filter_non_blocking_cron' ), 999 );
			spawn_cron();
			remove_filter( 'cron_request', array( __CLASS__, 'filter_non_blocking_cron' ), 999 );
		}
	}

	/**
	 * Filter cron request to strictly enforce non-blocking execution.
	 *
	 * @param array $cron_request Cron request parameters.
	 * @return array
	 */
	public static function filter_non_blocking_cron( array $cron_request ): array {
		$cron_request['args']['blocking'] = false;
		$cron_request['args']['timeout']  = 0.01;
		return $cron_request;
	}

	/**
	 * Check if WP-Cron appears to be active/enabled.
	 *
	 * @return bool
	 */
	public static function is_cron_enabled(): bool {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return false;
		}
		return true;
	}

	/**
	 * Client-polling fallback driver.
	 *
	 * When the frontend polls job status every 2 seconds (pixgoo_fm_get_job_status),
	 * this method checks whether the job's progress has stalled in the last 4-6 seconds
	 * (e.g. if the hosting environment blocks HTTP loopbacks or disables WP-Cron without
	 * a real server crontab). If stalled, it triggers a chunk-processing tick directly
	 * server-side within the current request, allowing the browser tab to act as a fallback
	 * execution engine.
	 *
	 * Concurrency & Collision Prevention:
	 * 1. Checks per-job execution lock (pixgoo_fm_job_exec_lock_{$job_id}). If a real
	 *    Action Scheduler worker or loopback thread is actively executing, skips immediately.
	 * 2. Checks Action Scheduler store for running claims matching this job_id.
	 * 3. Enforces database atomic compare-and-swap update inside process_chunk / build_manifest.
	 * 4. Tracks (completed_items, status) over time; resets stall timer upon every progress step.
	 *
	 * @param int $job_id Background job ID being polled.
	 * @return bool True if a fallback tick was triggered; false if skipped or not stalled.
	 */
	public static function maybe_fallback_driver( int $job_id ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$job        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE id = %d", $job_id ) );

		if ( ! $job ) {
			return false;
		}

		// Only active, incomplete jobs are candidates for fallback execution
		if ( in_array( $job->status, array( 'complete', 'complete_with_errors', 'failed_permission', 'failed', 'cancelled' ), true ) ) {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( 'pixgoo_fm_job_poll_' . $job_id );
				delete_transient( 'pixgoo_fm_job_exec_lock_' . $job_id );
			}
			return false;
		}

		// 1. Concurrency Check: If a worker holds the active execution lock, skip fallback
		$exec_lock_key = 'pixgoo_fm_job_exec_lock_' . $job_id;
		if ( function_exists( 'get_transient' ) && get_transient( $exec_lock_key ) ) {
			return false;
		}

		// 2. Action Scheduler Claim Check: If an action for this job is claimed/running in Action Scheduler, skip
		if ( class_exists( 'ActionScheduler_Store' ) ) {
			try {
				$store = ActionScheduler_Store::instance();
				if ( is_object( $store ) && method_exists( $store, 'query_actions' ) ) {
					$running_actions = $store->query_actions(
						array(
							'hook'     => ( 'building_manifest' === $job->status ) ? 'pixgoo_fm_build_manifest' : 'pixgoo_fm_process_chunk',
							'status'   => ActionScheduler_Store::STATUS_RUNNING,
							'args'     => array( 'job_id' => $job_id ),
							'per_page' => 1,
						)
					);
					if ( ! empty( $running_actions ) ) {
						return false;
					}
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Fall through to transient-based lock check
			}
		}

		// 3. Progress Stall Detection: Detect if no progress was made in the last 4-6 seconds
		$tracker_key       = 'pixgoo_fm_job_poll_' . $job_id;
		$now               = time();
		$current_completed = (int) $job->completed_items;
		$current_status    = $job->status;
		$last_updated_time = strtotime( $job->updated_at );
		$tracker           = function_exists( 'get_transient' ) ? get_transient( $tracker_key ) : false;

		$is_stalled = false;

		if ( is_array( $tracker ) && isset( $tracker['completed_items'], $tracker['status'], $tracker['last_progress_time'] ) ) {
			if ( (int) $tracker['completed_items'] !== $current_completed || $tracker['status'] !== $current_status ) {
				// Progress has advanced! Update tracker with current state and reset progress timestamp
				if ( function_exists( 'set_transient' ) ) {
					set_transient(
						$tracker_key,
						array(
							'completed_items'    => $current_completed,
							'status'             => $current_status,
							'last_progress_time' => $now,
						),
						300
					);
				}
				return false;
			}

			// Completed items and status have NOT changed since last poll check
			$stalled_seconds = $now - (int) $tracker['last_progress_time'];
			if ( $stalled_seconds >= 1 ) {
				$is_stalled = true;
			}
		} else {
			// First poll observation: check elapsed time since job was created or last updated in MySQL
			$seconds_since_db_update = $now - $last_updated_time;
			if ( $seconds_since_db_update >= 1 ) {
				$is_stalled = true;
			}

			if ( function_exists( 'set_transient' ) ) {
				set_transient(
					$tracker_key,
					array(
						'completed_items'    => $current_completed,
						'status'             => $current_status,
						'last_progress_time' => $is_stalled ? ( $now - 4 ) : $now,
					),
					300
				);
			}
		}

		if ( ! $is_stalled ) {
			return false;
		}

		// 4. Acquire execution lock for this fallback tick (60s lease)
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $exec_lock_key, $now, 60 );
		}

		try {
			// Execute a processing tick directly in the current PHP request thread with is_fallback flag
			if ( 'building_manifest' === $job->status ) {
				self::build_copy_manifest( array( 'job_id' => $job_id, 'is_fallback' => true ) );
			} else {
				self::process_chunk( array( 'job_id' => $job_id, 'is_fallback' => true ) );
			}

			// Update tracker so consecutive 2-second polls give the new chunk time before triggering another fallback
			if ( function_exists( 'set_transient' ) ) {
				set_transient(
					$tracker_key,
					array(
						'completed_items'    => $current_completed,
						'status'             => $current_status,
						'last_progress_time' => time(),
					),
					300
				);
			}

			return true;
		} finally {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $exec_lock_key );
			}
		}
	}

	/**
	 * Watchdog to recover or mark failed stale background jobs older than 10 minutes.
	 */
	public static function recover_stale_jobs(): void {
		global $wpdb;

		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - 600 ); // 10 minutes ago

		$stale_jobs = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
				"SELECT * FROM {$table_name} WHERE status IN ('queued', 'building_manifest', 'processing') AND updated_at < %s LIMIT 20",
				$cutoff
			)
		);

		if ( empty( $stale_jobs ) ) {
			return;
		}

		foreach ( $stale_jobs as $job ) {
			$payload = json_decode( $job->payload, true );
			$chunks  = ( is_array( $payload ) && isset( $payload['chunks'] ) ) ? $payload['chunks'] : array();

			if ( 'building_manifest' === $job->status && ( time() - strtotime( $job->updated_at ) ) < 1800 ) {
				$wpdb->update(
					$table_name,
					array(
						'updated_at' => current_time( 'mysql', 1 ),
					),
					array( 'id' => $job->id ),
					array( '%s' ),
					array( '%d' )
				);

				as_enqueue_async_action( 'pixgoo_fm_build_manifest', array( 'job_id' => $job->id ), 'pixgoo_fm_jobs' );
			} elseif ( ! empty( $chunks ) && ( time() - strtotime( $job->updated_at ) ) < 1800 ) {
				$wpdb->update(
					$table_name,
					array(
						'status'     => 'queued',
						'updated_at' => current_time( 'mysql', 1 ),
					),
					array( 'id' => $job->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				as_enqueue_async_action( 'pixgoo_fm_process_chunk', array( 'job_id' => $job->id ), 'pixgoo_fm_jobs' );
			} else {
				$result_data = array(
					'error' => __( 'Job timed out or process terminated unexpectedly.', 'wpcodely-image-optimizer' ),
				);
				$wpdb->update(
					$table_name,
					array(
						'status'      => 'failed',
						'result_data' => wp_json_encode( $result_data ),
						'updated_at'  => current_time( 'mysql', 1 ),
					),
					array( 'id' => $job->id ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * User ID of the person who started a background job (0 when the job does not exist).
	 *
	 * @param int $job_id Job ID.
	 * @return int
	 */
	public static function get_job_owner_id( int $job_id ): int {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT created_by FROM {$table_name} WHERE id = %d", $job_id ) );
	}

	/**
	 * Retrieve job status summary array.
	 *
	 * @param int $job_id Job ID.
	 * @return array|null
	 */
	public static function get_job_status( int $job_id ): ?array {
		global $wpdb;

		$table_name = $wpdb->prefix . self::TABLE_NAME;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$job        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE id = %d", $job_id ) );

		if ( ! $job ) {
			return null;
		}

		$result_data = json_decode( $job->result_data, true );
		if ( ! is_array( $result_data ) ) {
			$result_data = array();
		}

		$payload = json_decode( $job->payload, true );
		if ( ! is_array( $payload ) ) {
			$payload = array();
		}

		$succeeded_items = ! empty( $result_data['succeeded'] ) ? $result_data['succeeded'] : ( ! empty( $payload['succeeded_items'] ) ? $payload['succeeded_items'] : array() );
		$failed_items    = ! empty( $result_data['failed'] ) ? $result_data['failed'] : ( ! empty( $payload['failed_items'] ) ? $payload['failed_items'] : array() );

		$cron_warning = '';
		if ( in_array( $job->status, array( 'queued', 'building_manifest', 'processing' ), true ) && ( time() - strtotime( $job->updated_at ) ) > 120 && (int) $job->completed_items === 0 ) {
			if ( ! self::is_cron_enabled() ) {
				$cron_warning = __( 'WP-Cron appears disabled or unreachable (DISABLE_WP_CRON is true). Background jobs require either WP-Cron enabled or a real server cron job hitting wp-cron.php every minute.', 'wpcodely-image-optimizer' );
			} else {
				$cron_warning = __( 'Job processing appears delayed or stalled. Ensure WP-Cron or a server cron task is active and reaching wp-cron.php.', 'wpcodely-image-optimizer' );
			}
		}

		$total_bytes = isset( $payload['total_bytes'] ) ? (int) $payload['total_bytes'] : 0;

		return array(
			'job_id'          => (int) $job->id,
			'job_type'        => $job->job_type,
			'status'          => $job->status,
			'total_items'     => (int) $job->total_items,
			'completed_items' => (int) $job->completed_items,
			'total_bytes'     => $total_bytes,
			'succeeded_count' => count( $succeeded_items ),
			'failed_count'    => count( $failed_items ),
			'created_at'      => $job->created_at,
			'updated_at'      => $job->updated_at,
			'download_url'    => isset( $result_data['download_url'] ) ? $result_data['download_url'] : '',
			'zip_name'        => isset( $result_data['zip_name'] ) ? $result_data['zip_name'] : '',
			'failed_items'    => $failed_items,
			'cron_warning'    => $cron_warning,
			'warning'         => isset( $result_data['warning'] ) ? (string) $result_data['warning'] : '',
		);
	}

	/**
	 * Retrieve active incomplete jobs ('queued', 'building_manifest', 'processing') for the current user or site.
	 *
	 * Filters out abandoned jobs older than 10 minutes (staleness cutoff) and triggers an immediate
	 * fallback driver stall check (maybe_fallback_driver) so resumed jobs resume execution without delay.
	 *
	 * @param int $user_id Optional user ID filter. Defaults to 0 (auto-detect current user).
	 * @return array List of job status summary arrays.
	 */
	public static function get_active_jobs_for_user( int $user_id = 0 ): array {
		global $wpdb;

		if ( $user_id <= 0 && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - 600 ); // 10-minute staleness cutoff

		// Administrators can view and resume all active background jobs; standard users only their own
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
					"SELECT id FROM {$table_name} WHERE status IN ('queued', 'building_manifest', 'processing') AND updated_at >= %s ORDER BY id ASC LIMIT 50",
					$cutoff
				)
			);
		} else {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
					"SELECT id FROM {$table_name} WHERE status IN ('queued', 'building_manifest', 'processing') AND updated_at >= %s AND (created_by = %d OR created_by = 0) ORDER BY id ASC LIMIT 50",
					$cutoff,
					$user_id
				)
			);
		}

		if ( empty( $results ) ) {
			return array();
		}

		$active_jobs = array();
		foreach ( $results as $row ) {
			$job_id = (int) $row->id;

			// Trigger fallback driver stall check immediately to kickstart stalled jobs on resume
			self::maybe_fallback_driver( $job_id );

			$status = self::get_job_status( $job_id );
			if ( $status && in_array( $status['status'], array( 'queued', 'building_manifest', 'processing' ), true ) ) {
				$active_jobs[] = $status;
			}
		}

		return $active_jobs;
	}

	/**
	 * Daily cron cleanup for orphaned .part and .meta.json upload files older than 24 hours.
	 */
	public static function cleanup_orphaned_uploads(): void {
		$upload_dir = wp_upload_dir();
		$temp_dir   = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_temp_dir( 'chunks' )
			: $upload_dir['basedir'] . '/wpcodely-image-optimizer/temp/chunks';

		if ( ! is_dir( $temp_dir ) ) {
			return;
		}

		$cutoff     = time() - ( 24 * 3600 ); // 24 hours ago
		$part_files = glob( $temp_dir . '/*.part' );

		if ( is_array( $part_files ) ) {
			foreach ( $part_files as $part_file ) {
				if ( is_file( $part_file ) && filemtime( $part_file ) < $cutoff ) {
					wp_delete_file( $part_file );

					// Delete corresponding .meta.json if present
					$meta_file = preg_replace( '/\.part$/', '.meta.json', $part_file );
					if ( file_exists( $meta_file ) ) {
						wp_delete_file( $meta_file );
					}
				}
			}
		}

		// Also clean up any isolated .meta.json files older than 24 hours
		$meta_files = glob( $temp_dir . '/*.meta.json' );
		if ( is_array( $meta_files ) ) {
			foreach ( $meta_files as $meta_file ) {
				if ( is_file( $meta_file ) && filemtime( $meta_file ) < $cutoff ) {
					wp_delete_file( $meta_file );
				}
			}
		}
	}
}
