<?php
/**
 * Cron Scheduling and Background Execution Handler Class.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Scheduler {

	/**
	 * Constructor. Register hooks.
	 */
	public function __construct() {
		// Custom cron schedules
		add_filter( 'cron_schedules', array( $this, 'register_cron_intervals' ) );

		// Scheduled scan event hook
		add_action( 'pixgoo_scheduled_scan', array( $this, 'run_scheduled_background_scan' ) );

		// Runs after ANY scan finished. Only scheduled scans act on it (auto-trash).
		add_action( 'pixgoo_scan_completed', array( $this, 'handle_scan_completed' ), 10, 2 );

		// Continues auto-trash when the time budget of one run was used up.
		add_action( 'pixgoo_auto_trash_continue', array( $this, 'continue_auto_trash' ), 10, 3 );
	}

	/**
	 * Register custom cron intervals for 7, 15, 30, and 60 days.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array Modified schedules.
	 */
	public function register_cron_intervals( $schedules = array() ) {
		$schedules['pixgoo_every_7_days']  = array(
			'interval' => 7 * DAY_IN_SECONDS,
			'display'  => did_action( 'init' ) ? esc_html__( 'Every 7 Days', 'wpcodely-image-optimizer' ) : 'Every 7 Days',
		);
		$schedules['pixgoo_every_15_days'] = array(
			'interval' => 15 * DAY_IN_SECONDS,
			'display'  => did_action( 'init' ) ? esc_html__( 'Every 15 Days', 'wpcodely-image-optimizer' ) : 'Every 15 Days',
		);
		$schedules['pixgoo_every_30_days'] = array(
			'interval' => 30 * DAY_IN_SECONDS,
			'display'  => did_action( 'init' ) ? esc_html__( 'Every 30 Days', 'wpcodely-image-optimizer' ) : 'Every 30 Days',
		);
		$schedules['pixgoo_every_60_days'] = array(
			'interval' => 60 * DAY_IN_SECONDS,
			'display'  => did_action( 'init' ) ? esc_html__( 'Every 60 Days', 'wpcodely-image-optimizer' ) : 'Every 60 Days',
		);
		return $schedules;
	}

	/**
	 * Handle settings saving and reschedule WP-Cron if necessary.
	 * This helper is called by settings saving logic.
	 *
	 * @param bool $enabled True if scheduled scan is enabled.
	 * @param int  $frequency Frequency in days.
	 */
	public static function update_schedule( $enabled, $frequency ) {
		if ( class_exists( 'PixGoo_Cron' ) ) {
			PixGoo_Cron::sync_scheduled_scan_cron__premium_only();
		}
	}

	/**
	 * Load plugin settings merged with defaults.
	 *
	 * @return array
	 */
	private function get_merged_settings() {
		$settings = get_option( 'pixgoo_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		if ( class_exists( 'PixGoo_Settings' ) ) {
			$defaults = PixGoo_Settings::instance()->get_defaults();
			$settings = wp_parse_args( $settings, $defaults );
		}
		// Free plan: Scheduled Scan and Auto-Trash Unused Files are forced OFF (this reads the raw option).
		if ( class_exists( 'PixGoo_License' ) ) {
			if ( ! PixGoo_License::can_use__premium_only( 'scheduled_scan' ) ) {
				$settings['enableScheduledScan'] = false;
			}
			if ( ! PixGoo_License::can_use__premium_only( 'auto_trash_unused' ) ) {
				$settings['autoTrashUnusedFiles'] = false;
			}
		}
		return $settings;
	}

	/**
	 * Background Scheduled Scan Action Callback.
	 *
	 * Starts the shared scan engine (Smart or Full, from the "Scan Method" setting).
	 * The engine checks files in batches through WP-Cron, writes the scan history and then fires
	 * 'pixgoo_scan_completed', which runs handle_scan_completed() below.
	 */
	public function run_scheduled_background_scan() {
		// 1. Check if plugin & scheduled scanning are enabled in settings
		$settings = $this->get_merged_settings();

		if ( empty( $settings['enablePlugin'] ) || empty( $settings['enableScheduledScan'] ) ) {
			if ( class_exists( 'PixGoo_Cron' ) ) {
				PixGoo_Cron::sync_scheduled_scan_cron__premium_only( $settings );
			}
			return;
		}

		if ( ! class_exists( 'PixGoo_Usage_Indexer' ) || ! PixGoo_Usage_Indexer::is_usage_tracking_enabled() ) {
			return;
		}

		// 2. Start the shared engine. It refuses to start when another scan is already running.
		$scan_type = PixGoo_Usage_Indexer::normalize_scan_type( isset( $settings['defaultScanType'] ) ? $settings['defaultScanType'] : 'smart' );
		$started   = PixGoo_Usage_Indexer::start_background_scan( false, $scan_type, 'scheduled' );

		if ( ! $started && class_exists( 'PixGoo_Logger' ) ) {
			PixGoo_Logger::warning(
				'Scheduled Scan Skipped',
				array(
					'type'    => 'Scan',
					'source'  => 'Scheduled Scan',
					'details' => 'Scheduled background scan skipped because another scan was already running.',
				)
			);
		}
	}

	/**
	 * Sum the genuine (non protection-rule) usage locations of a live usage check item.
	 *
	 * @param array|null $usage_item Item returned by PixGoo_Usage_Indexer::check_attachments_usage().
	 * @return int
	 */
	private function count_genuine_usage( $usage_item ) {
		$genuine = 0;
		if ( ! empty( $usage_item['locations'] ) && is_array( $usage_item['locations'] ) ) {
			foreach ( $usage_item['locations'] as $loc ) {
				$ft = isset( $loc['field_type'] ) ? $loc['field_type'] : '';
				if ( 'exclusion_rule' !== $ft && 'min_age_rule' !== $ft ) {
					$genuine++;
				}
			}
		}
		return $genuine;
	}

	/**
	 * Runs after a scan finished. For scheduled scans: optional auto-trash of old unused files.
	 *
	 * @param array $status Final scan status.
	 * @param array $entry  Scan history entry written by the engine.
	 */
	public function handle_scan_completed( $status, $entry ) {
		if ( ! is_array( $status ) || empty( $status['trigger'] ) || 'scheduled' !== $status['trigger'] ) {
			return;
		}

		$settings = $this->get_merged_settings();
		$entry_id = ( is_array( $entry ) && ! empty( $entry['id'] ) ) ? (string) $entry['id'] : '';

		if ( empty( $settings['autoTrashUnusedFiles'] ) ) {
			if ( class_exists( 'PixGoo_Logger' ) ) {
				PixGoo_Logger::info(
					'Scheduled Scan Completed (Auto-Trash Disabled)',
					array(
						'type'    => 'Scan',
						'source'  => 'Scheduled Scan',
						'details' => 'Auto-trashing was skipped because the "Auto Trash Unused Files" setting is disabled.',
					)
				);
			}
			return;
		}

		$this->run_auto_trash( $settings, $entry_id, 0, 0 );
	}

	/**
	 * Cron callback: continue an auto-trash run that ran out of time.
	 *
	 * @param string $entry_id      Scan history entry to update.
	 * @param int    $prev_trashed  Files already trashed by earlier runs of this scan.
	 * @param int    $prev_bytes    Bytes already trashed by earlier runs of this scan.
	 */
	public function continue_auto_trash( $entry_id = '', $prev_trashed = 0, $prev_bytes = 0 ) {
		$settings = $this->get_merged_settings();

		if ( empty( $settings['enablePlugin'] ) || empty( $settings['enableScheduledScan'] ) || empty( $settings['autoTrashUnusedFiles'] ) ) {
			return;
		}

		// Never trash while a scan is running (its results are not final yet).
		$scan_status = get_option( 'pixgoo_scan_status', array() );
		if ( is_array( $scan_status ) && isset( $scan_status['state'] ) && 'running' === $scan_status['state'] ) {
			wp_schedule_single_event( time() + 120, 'pixgoo_auto_trash_continue', array( (string) $entry_id, (int) $prev_trashed, (int) $prev_bytes ) );
			return;
		}

		$this->run_auto_trash( $settings, (string) $entry_id, (int) $prev_trashed, (int) $prev_bytes );
	}

	/**
	 * Move verified, old, unused files to the plugin Trash.
	 *
	 * Candidates: scanned, clean, unused, older than the minimum file age. Every candidate gets one more
	 * live usage check right before it is trashed. When the time budget is used up the rest is
	 * continued by a one-time cron event.
	 *
	 * @param array  $settings     Merged settings.
	 * @param string $entry_id     Scan history entry to update ('' = none).
	 * @param int    $prev_trashed Files trashed by earlier runs of the same scan.
	 * @param int    $prev_bytes   Bytes trashed by earlier runs of the same scan.
	 */
	private function run_auto_trash( array $settings, $entry_id, $prev_trashed, $prev_bytes ) {
		global $wpdb;

		// Last line of defence: never trash anything on a plan without Auto-Trash Unused Files.
		if ( class_exists( 'PixGoo_License' ) && ( ! PixGoo_License::can_use__premium_only( 'auto_trash_unused' ) || ! PixGoo_License::can_use__premium_only( 'scheduled_scan' ) ) ) {
			return;
		}

		if ( ! class_exists( 'PixGoo_Usage_Indexer' ) || ! class_exists( 'PixGoo_Ajax_Trash' ) ) {
			return;
		}

		$start_time = microtime( true );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Auto-trash runs in the background and needs more than the default limit; the call is skipped where it is disabled.
			set_time_limit( 300 );
		}
		$deadline = $start_time + (int) apply_filters( 'pixgoo_auto_trash_time_budget', 40 );

		$usage_table   = esc_sql( PixGoo_Usage_Indexer::get_table_name() );
		$min_age_days  = isset( $settings['minFileAgeDays'] ) ? absint( $settings['minFileAgeDays'] ) : 7;
		$age_cutoff    = gmdate( 'Y-m-d H:i:s', time() - ( $min_age_days * DAY_IN_SECONDS ) );
		$trashed_count = 0;
		$trashed_bytes = 0;
		$trashed_items = array();
		$failed_ids    = array();
		$skipped       = 0;
		$deferred      = false;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$candidates = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT u.attachment_id
				 FROM {$usage_table} u
				 INNER JOIN {$wpdb->posts} p ON u.attachment_id = p.ID
				 LEFT JOIN {$wpdb->postmeta} pm_trashed ON p.ID = pm_trashed.post_id AND pm_trashed.meta_key = '_pixgoo_trashed'
				 WHERE u.status = 'unused'
				   AND u.is_dirty = 0
				   AND u.last_scanned_at IS NOT NULL
				   AND p.post_type = 'attachment'
				   AND p.post_status = 'inherit'
				   AND (pm_trashed.meta_value IS NULL OR pm_trashed.meta_value != '1')
				   AND p.post_date_gmt <= %s
				 ORDER BY u.attachment_id ASC",
				$age_cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! empty( $candidates ) ) {
			foreach ( $candidates as $candidate_id ) {
				$att_id = (int) $candidate_id;

				if ( microtime( true ) > $deadline ) {
					$deferred = true;
					break;
				}

				// Skip if path is excluded.
				if ( PixGoo_Usage_Indexer::is_attachment_path_excluded( $att_id ) ) {
					continue;
				}

				// Final real-time usage verification (same safety gate the manual trash actions use).
				// Never trash on the cached index alone.
				$live_check = PixGoo_Usage_Indexer::check_attachments_usage( array( $att_id ), true );
				$live_item  = ! empty( $live_check['items'][0] ) ? $live_check['items'][0] : null;
				if ( ! $live_item || $this->count_genuine_usage( $live_item ) > 0 ) {
					$skipped++;
					continue;
				}

				$item_meta = PixGoo_Ajax_Trash::pixgoo_get_attachment_item_meta( $att_id );
				$result    = PixGoo_Ajax_Trash::pixgoo_soft_delete_attachment( $att_id );

				if ( ! empty( $result['success'] ) ) {
					$trashed_count++;
					$trashed_bytes  += isset( $item_meta['size'] ) ? (int) $item_meta['size'] : 0;
					$trashed_items[] = $item_meta;
				} else {
					$failed_ids[] = $att_id;
					if ( class_exists( 'PixGoo_Logger' ) ) {
						PixGoo_Logger::warning(
							'Failed to Auto-Trash Media',
							array(
								'type'      => 'Delete',
								'source'    => 'Scheduled Scan',
								'details'   => sprintf( 'Could not auto-trash attachment "%s" (ID: #%d): %s', isset( $item_meta['title'] ) ? $item_meta['title'] : '', $att_id, isset( $result['message'] ) ? $result['message'] : 'Unknown error' ),
								'object_id' => $att_id,
							)
						);
					}
				}
			}
		}

		if ( class_exists( 'PixGoo_Logger' ) ) {
			if ( $skipped > 0 || $deferred ) {
				PixGoo_Logger::info(
					'Scheduled Scan Auto-Trash Safety Report',
					array(
						'type'    => 'Scan',
						'source'  => 'Scheduled Scan',
						'details' => sprintf(
							'%d candidate(s) skipped because the final live usage check found them in use%s.',
							$skipped,
							$deferred ? '; the remaining candidates will continue in a moment (time budget reached)' : ''
						),
					)
				);
			}

			if ( 1 === $trashed_count ) {
				$item = $trashed_items[0];
				PixGoo_Logger::success(
					'Scheduled Scan Auto-Trashed Media',
					array(
						'type'      => 'Delete',
						'source'    => 'Scheduled Scan',
						'details'   => sprintf( 'Auto-trashed unused media "%s" (ID: #%d, %s) older than %d days.', $item['title'], $item['id'], $item['size_formatted'], $min_age_days ),
						'object_id' => $item['id'],
					)
				);
			} elseif ( $trashed_count > 1 ) {
				$details_str = sprintf( 'Scheduled scan auto-trashed %d unused media items (%s) older than %d days.', $trashed_count, size_format( $trashed_bytes, 2 ), $min_age_days );
				if ( ! empty( $failed_ids ) ) {
					$details_str .= sprintf( ' (%d failed)', count( $failed_ids ) );
				}
				PixGoo_Logger::success(
					'Scheduled Scan Auto-Trashed Media',
					array(
						'type'      => 'Delete',
						'source'    => 'Scheduled Scan',
						'details'   => array(
							'summary'        => $details_str,
							'count'          => $trashed_count,
							'total_bytes'    => $trashed_bytes,
							'formatted_size' => size_format( $trashed_bytes, 2 ),
							'min_age_days'   => $min_age_days,
							'failed_count'   => count( $failed_ids ),
							'items'          => $trashed_items,
						),
						'object_id' => $trashed_items[0]['id'],
					)
				);
			}
		}

		// Invalidate duplicate finder cache if items were trashed.
		if ( $trashed_count > 0 && class_exists( 'PixGoo_Duplicate_Finder' ) ) {
			PixGoo_Duplicate_Finder::invalidate_cache( sprintf( 'Scheduled scan auto-trashed %d item(s)', $trashed_count ) );
		}

		// Reflect the result in the scan history entry written by the engine.
		$total_trashed = (int) $prev_trashed + $trashed_count;
		$total_bytes   = (int) $prev_bytes + $trashed_bytes;

		if ( $trashed_count > 0 ) {
			delete_transient( 'pixgoo_dashboard_stats_cache' );
		}

		if ( '' !== $entry_id && $trashed_count > 0 ) {
			$stats_now = PixGoo_Usage_Indexer::get_dashboard_stats( true );
			$fields    = array( 'deletedCount' => $total_trashed );

			if ( isset( $stats_now['unused_count'] ) ) {
				$fields['unusedCount'] = (int) $stats_now['unused_count'];
			}
			// Unused size = size recorded by the scan minus what was trashed since.
			$history = get_option( 'pixgoo_scan_history', array() );
			if ( is_array( $history ) ) {
				foreach ( $history as $row ) {
					if ( is_array( $row ) && isset( $row['id'] ) && (string) $row['id'] === $entry_id ) {
						$base_bytes                    = isset( $row['unusedSizeBytes'] ) ? (int) $row['unusedSizeBytes'] : 0;
						$new_bytes                     = max( 0, $base_bytes - $trashed_bytes );
						$formatted                     = size_format( $new_bytes, 2 );
						$fields['unusedSizeBytes']     = $new_bytes;
						$fields['formattedUnusedSize'] = $formatted ? $formatted : '0 B';
						break;
					}
				}
			}
			PixGoo_Usage_Indexer::update_scan_history_entry( $entry_id, $fields );
		}

		// Out of time: continue with the rest in one minute.
		if ( $deferred ) {
			wp_schedule_single_event( time() + 60, 'pixgoo_auto_trash_continue', array( $entry_id, $total_trashed, $total_bytes ) );
		}
	}

	/**
	 * Log helper for Audit trail (deprecated - PixGoo_Logger is used directly).
	 */
	private function log_audit_entry( $action, $details ) {
		// Deprecated: stopped writing to pixgoo_audit_log option to prevent database bloat.
		return;
	}
}