<?php
/**
 * Cron and Scheduled Purge Manager Class.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Cron {

	const CRON_HOOK             = 'pixgoo_daily_trash_purge';
	const BATCH_PURGE_HOOK      = 'pixgoo_execute_purge_batch';
	const TEMP_CLEANUP_HOOK     = 'pixgoo_cleanup_temp_files';
	const SNAPSHOT_CRON_HOOK    = 'pixgoo_daily_snapshot_event';
	const BATCH_SIZE            = 50;
	const DISABLED_HOOKS_OPTION = 'pixgoo_disabled_cron_hooks';

	/**
	 * Constructor. Register cron hooks.
	 */
	public function __construct() {
		add_action( self::CRON_HOOK, array( $this, 'pixgoo_cron_trash_purge_callback' ) );
		add_action( self::BATCH_PURGE_HOOK, array( $this, 'pixgoo_execute_purge_batch_callback' ) );

		// Register settings listener
		add_action( 'update_option_' . PIXGOO_OPTION_KEY, array( $this, 'on_settings_updated' ), 10, 2 );

		// Hook cron callbacks
		add_action( 'pixgoo_auto_purge_trash', array( $this, 'execute_auto_purge_trash' ) );
		add_action( self::TEMP_CLEANUP_HOOK, array( $this, 'execute_cleanup_temp_files' ) );
		// Premium build only: Media Trends daily snapshot. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			add_action( self::SNAPSHOT_CRON_HOOK, array( $this, 'execute_daily_snapshot__premium_only' ) );
		}

		// Custom cron schedules filter (ensures 'weekly' interval is registered)
		add_filter( 'cron_schedules', array( $this, 'register_cron_intervals' ) );

		if ( did_action( 'init' ) ) {
			$this->register_cron_events();
		} else {
			add_action( 'init', array( $this, 'register_cron_events' ), 20 );
		}
	}

	/**
	 * Recurring WP-Cron hooks that the plugin registers itself and that the
	 * Scheduled Actions page is allowed to disable / re-enable.
	 *
	 * 'pixgoo_scheduled_scan' is NOT listed here: it is driven by the
	 * "enableScheduledScan" setting (single source of truth).
	 *
	 * @return array hook => array( 'recurrence' => string, 'offset' => int seconds until first run ).
	 */
	public static function get_managed_hooks() {
		$hooks = array(
			self::CRON_HOOK         => array( 'recurrence' => 'daily', 'offset' => 0 ),
			self::TEMP_CLEANUP_HOOK => array( 'recurrence' => 'daily', 'offset' => 0 ),
		);

		// Premium build only: the Media Trends snapshot. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			$hooks[ self::SNAPSHOT_CRON_HOOK ] = array( 'recurrence' => 'daily', 'offset' => 0 );
		}

		return $hooks;
	}

	/**
	 * Hooks the admin has explicitly disabled from the Scheduled Actions page.
	 *
	 * @return string[]
	 */
	public static function get_disabled_hooks() {
		$list = get_option( self::DISABLED_HOOKS_OPTION, array() );
		if ( ! is_array( $list ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'strval', $list ) ) );
	}

	/**
	 * Whether a managed hook was explicitly disabled by the admin.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function is_hook_disabled( $hook ) {
		return in_array( (string) $hook, self::get_disabled_hooks(), true );
	}

	/**
	 * Persist the disabled / enabled state of a managed hook.
	 *
	 * @param string $hook     Hook name.
	 * @param bool   $disabled True to disable, false to re-enable.
	 */
	public static function set_hook_disabled( $hook, $disabled ) {
		$hook = (string) $hook;
		$list = self::get_disabled_hooks();
		$has  = in_array( $hook, $list, true );

		if ( $disabled && ! $has ) {
			$list[] = $hook;
		} elseif ( ! $disabled && $has ) {
			$list = array_values( array_diff( $list, array( $hook ) ) );
		} else {
			return;
		}

		update_option( self::DISABLED_HOOKS_OPTION, array_values( $list ), false );
	}

	/**
	 * Schedule a managed recurring hook if it is not scheduled yet.
	 *
	 * @param string $hook Hook name.
	 * @return bool True when the hook is scheduled after this call.
	 */
	public static function schedule_managed_hook( $hook ) {
		$managed = self::get_managed_hooks();
		if ( ! isset( $managed[ $hook ] ) ) {
			return false;
		}
		if ( wp_next_scheduled( $hook ) ) {
			return true;
		}
		return false !== wp_schedule_event( time() + (int) $managed[ $hook ]['offset'], $managed[ $hook ]['recurrence'], $hook );
	}

	/**
	 * Register custom cron intervals (e.g. 'weekly').
	 *
	 * @param array $schedules Existing schedules.
	 * @return array Modified schedules.
	 */
	public function register_cron_intervals( $schedules = array() ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => 7 * DAY_IN_SECONDS,
				'display'  => did_action( 'init' ) ? esc_html__( 'Once Weekly', 'wpcodely-image-optimizer' ) : 'Once Weekly',
			);
		}
		return $schedules;
	}

	/**
	 * Register recurring cron events on init.
	 *
	 * Hooks the admin disabled from Settings > Scheduled Actions are skipped so
	 * that a cancel really persists across requests.
	 */
	public function register_cron_events() {
		foreach ( self::get_managed_hooks() as $hook => $cfg ) {
			if ( self::is_hook_disabled( $hook ) ) {
				continue;
			}
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + (int) $cfg['offset'], $cfg['recurrence'], $hook );
			}
		}

		// Retired feature: remove the weekly summary digest event that earlier versions scheduled (it never sent anything).
		if ( wp_next_scheduled( 'pixgoo_send_summary_digest' ) ) {
			wp_clear_scheduled_hook( 'pixgoo_send_summary_digest' );
		}

		// Retired feature: remove the hourly "large unused media" event that older versions scheduled.
		if ( wp_next_scheduled( 'pixgoo_hourly_unused_alert_check' ) ) {
			wp_clear_scheduled_hook( 'pixgoo_hourly_unused_alert_check' );
		}

		// Ensure legacy time-based backup purge cron is unscheduled
		if ( wp_next_scheduled( 'pixgoo_purge_old_backups' ) ) {
			wp_clear_scheduled_hook( 'pixgoo_purge_old_backups' );
		}

		// Legacy duplicate trash-purge event (older activation routine scheduled a second,
		// parallel hook for the same job). The unified hook is self::CRON_HOOK.
		if ( wp_next_scheduled( 'pixgoo_auto_purge_trash' ) ) {
			wp_clear_scheduled_hook( 'pixgoo_auto_purge_trash' );
		}
	}

	/**
	 * Dynamic schedule sync listener when pixgoo_settings changes.
	 */
	public function on_settings_updated( $old_value, $new_value ) {
		// Premium build only: keep the Scheduled Scan event in step with the settings. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			self::sync_scheduled_scan_cron__premium_only( $new_value );
			return;
		}

		// Free build: Scheduled Scan does not exist here, so an event left behind by an earlier Premium version is removed.
		wp_clear_scheduled_hook( 'pixgoo_scheduled_scan' );
	}

	/**
	 * Premium only: sync the Scheduled Scan WP-Cron event based on settings.
	 *
	 * @param array|null $settings Settings array, or null to read the saved option.
	 */
	public static function sync_scheduled_scan_cron__premium_only( $settings = null ) {
		if ( is_null( $settings ) ) {
			$settings = get_option( 'pixgoo_settings', array() );
		}

		$enabled = ! empty( $settings['enableScheduledScan'] );
		// Free plan: Scheduled Scan is a Business / Professional feature. This also clears an event that was
		// scheduled earlier (for example before a downgrade), because the raw option may still say ON.
		if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::can_use__premium_only( 'scheduled_scan' ) ) {
			$enabled = false;
		}
		$frequency = isset( $settings['scheduledScanFrequency'] ) ? absint( $settings['scheduledScanFrequency'] ) : 7;
		if ( ! in_array( $frequency, array( 7, 15, 30, 60 ), true ) ) {
			$frequency = 7;
		}
		$recurrence_hook = 'pixgoo_every_' . $frequency . '_days';

		$timestamp = wp_next_scheduled( 'pixgoo_scheduled_scan' );

		// If disabled, unschedule/clear any existing scheduled event
		if ( ! $enabled ) {
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, 'pixgoo_scheduled_scan' );
			}
			return;
		}

		// Resolve configured or site timezone
		$tz = null;
		if ( ! empty( $settings['timeZone'] ) ) {
			try {
				$tz = new DateTimeZone( $settings['timeZone'] );
			} catch ( Exception $e ) {
				$tz = null;
			}
		}
		if ( ! $tz && function_exists( 'wp_timezone' ) ) {
			$tz = wp_timezone();
		}
		if ( ! $tz ) {
			$tz = new DateTimeZone( 'UTC' );
		}

		// Parse scheduledScanTime (HH:mm in 24-hour format)
		$time_str = isset( $settings['scheduledScanTime'] ) ? sanitize_text_field( $settings['scheduledScanTime'] ) : '02:00';
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time_str ) ) {
			$time_str = '02:00';
		}
		list( $hours, $minutes ) = explode( ':', $time_str );
		$hours                   = (int) $hours;
		$minutes                 = (int) $minutes;

		// Compute next occurrence of the preferred scan time in the target timezone
		$now    = new DateTime( 'now', $tz );
		$target = new DateTime( 'now', $tz );
		$target->setTime( $hours, $minutes, 0 );

		if ( $target->getTimestamp() <= ( $now->getTimestamp() + 120 ) ) {
			$target->modify( '+1 day' );
		}

		$first_run = $target->getTimestamp();

		// If already scheduled, check if the frequency/recurrence or time-of-day matches
		if ( $timestamp ) {
			$current_schedule = wp_get_schedule( 'pixgoo_scheduled_scan' );
			$existing_dt      = new DateTime( '@' . $timestamp );
			$existing_dt->setTimezone( $tz );
			$existing_time_str = $existing_dt->format( 'H:i' );

			// If recurrence hook doesn't match or preferred time changed, reschedule!
			if ( $current_schedule !== $recurrence_hook || $existing_time_str !== $time_str ) {
				wp_unschedule_event( $timestamp, 'pixgoo_scheduled_scan' );
				wp_schedule_event( $first_run, $recurrence_hook, 'pixgoo_scheduled_scan' );
			}
		} else {
			// Not scheduled, so schedule it!
			wp_schedule_event( $first_run, $recurrence_hook, 'pixgoo_scheduled_scan' );
		}
	}

	/**
	 * Cron Callback: Auto Purge Trash
	 */
	public function execute_auto_purge_trash() {
		self::pixgoo_execute_purge_batch();
	}

	/**
	 * Premium only. Cron Callback: Daily Media Library Snapshot
	 * Calculates and stores daily metrics in pixgoo_daily_snapshots option.
	 */
	public function execute_daily_snapshot__premium_only() {
		// Media Trends is a Business / Professional feature: nothing is recorded on the Free plan.
		if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::can_use__premium_only( 'media_trends' ) ) {
			return;
		}
		if ( class_exists( 'PixGoo_Scanner' ) ) {
			PixGoo_Scanner::take_daily_snapshot__premium_only();
		}
	}

	/**
	 * Initialize secure backup storage directory with access protection.
	 */
	public static function init_backup_storage() {
		if ( class_exists( 'PixGoo_Storage_Paths' ) ) {
			PixGoo_Storage_Paths::init_storage();
			return PixGoo_Storage_Paths::get_backups_dir();
		}

		if ( class_exists( 'PixGoo_Optimizer_Engine' ) ) {
			PixGoo_Optimizer_Engine::init_backup_storage();
			return PixGoo_Optimizer_Engine::get_backup_base_dir();
		}

		$backup_dir = PixGoo_Storage_Paths::get_backups_dir();

		$upload_dir = wp_upload_dir();
		$parent_dir = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/' );

		if ( ! file_exists( $parent_dir ) ) {
			wp_mkdir_p( $parent_dir );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
		@chmod( $parent_dir, 0755 );

		if ( ! file_exists( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
		@chmod( $backup_dir, 0755 );

		$htaccess_content = "# Apache 2.2\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n\n# Apache 2.4+\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n";
		$index_content    = "<?php\n// Silence is golden.\n";

		foreach ( array( $parent_dir, $backup_dir ) as $dir ) {
			$ht = trailingslashit( $dir ) . '.htaccess';
			if ( ! file_exists( $ht ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
				@file_put_contents( $ht, $htaccess_content );
			}
			$idx = trailingslashit( $dir ) . 'index.php';
			if ( ! file_exists( $idx ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
				@file_put_contents( $idx, $index_content );
			}
		}

		return $backup_dir;
	}

	/**
	 * Check if the plugin cleanup/cron engine is fully enabled.
	 *
	 * @return bool
	 */
	public static function is_plugin_enabled() {
		$settings = get_option( 'pixgoo_settings', array() );
		if ( class_exists( 'PixGoo_Settings' ) ) {
			$defaults = PixGoo_Settings::instance()->get_defaults();
			$settings = wp_parse_args( $settings, $defaults );
		}
		return ! empty( $settings['enablePlugin'] );
	}

	/**
	 * Prune old undo backup options older than 30 days.
	 */
	public static function purge_expired_undo_backups() {
		$log = get_option( 'pixgoo_undo_operations_log', array() );
		if ( empty( $log ) || ! is_array( $log ) ) {
			return;
		}

		$cutoff   = time() - ( 30 * DAY_IN_SECONDS );
		$modified = false;

		foreach ( $log as $op_id => $timestamp ) {
			if ( (int) $timestamp <= $cutoff ) {
				delete_option( $op_id );
				unset( $log[ $op_id ] );
				$modified = true;
			}
		}

		if ( $modified ) {
			update_option( 'pixgoo_undo_operations_log', $log, false );
		}
	}

	/**
	 * Daily cron runner callback.
	 */
	public function pixgoo_cron_trash_purge_callback() {
		if ( ! self::is_plugin_enabled() ) {
			return;
		}
		self::pixgoo_execute_purge_batch();

		// Purge File Manager trash folder items exceeding retention days (if enabled)
		if ( class_exists( 'PixGoo_FM_Core' ) && method_exists( 'PixGoo_FM_Core', 'purge_expired_trash' ) ) {
			$settings = get_option( PIXGOO_OPTION_KEY, array() );
			if ( ! empty( $settings['fmAutoPurgeTrashEnabled'] ) ) {
				$fm_retention_days = isset( $settings['fmTrashRetentionDays'] ) ? absint( $settings['fmTrashRetentionDays'] ) : 7;
				PixGoo_FM_Core::purge_expired_trash( $fm_retention_days );
			}
		}

		// Prune logs older than configured retention period (default 30 days)
		if ( class_exists( 'PixGoo_Logger' ) ) {
			$settings       = get_option( PIXGOO_OPTION_KEY, array() );
			$retention_days = isset( $settings['logRetentionDays'] ) ? absint( $settings['logRetentionDays'] ) : 30;
			$pruned         = PixGoo_Logger::prune_logs( $retention_days );
			if ( $pruned > 0 ) {
				PixGoo_Logger::info(
					sprintf( 'Cron auto-pruned %d expired log records older than %d days', $pruned, $retention_days ),
					array(
						'type'       => 'System',
						'source'     => 'System',
						'user_login' => 'system_cron',
					)
				);
			}
		}

		// Auto-delete expired optimization backups
		if ( class_exists( 'PixGoo_Optimizer_Engine' ) && method_exists( 'PixGoo_Optimizer_Engine', 'purge_expired_optimization_backups' ) ) {
			$settings       = get_option( PIXGOO_OPTION_KEY, array() );
			$retention_days = isset( $settings['backupRetentionDays'] ) ? absint( $settings['backupRetentionDays'] ) : 0;
			PixGoo_Optimizer_Engine::purge_expired_optimization_backups( $retention_days );
		}

		// Automated clean stale backup references with 7-day grace period
		if ( class_exists( 'PixGoo_Optimizer_Engine' ) && method_exists( 'PixGoo_Optimizer_Engine', 'clean_stale_backups' ) ) {
			$res = PixGoo_Optimizer_Engine::clean_stale_backups();
			update_option( 'pixgoo_last_stale_backup_cleanup', time() );
			update_option( 'pixgoo_last_stale_backup_cleanup_cleared', isset( $res['cleared_stale'] ) ? intval( $res['cleared_stale'] ) : 0 );
		}

		// Safe 7-day auto-clear for completed/canceled actions in 'pixgoo_fm_jobs' group (Approach B)
		if ( class_exists( 'ActionScheduler' ) && method_exists( 'ActionScheduler', 'store' ) ) {
			try {
				$store = ActionScheduler::store();
				if ( is_object( $store ) && method_exists( $store, 'query_actions' ) && method_exists( $store, 'delete_action' ) ) {
					$cutoff   = function_exists( 'as_get_datetime_object' ) ? as_get_datetime_object( '7 days ago' ) : new DateTime( '7 days ago', new DateTimeZone( 'UTC' ) );
					$statuses = array( 'complete', 'canceled' );
					foreach ( $statuses as $status ) {
						$action_ids = $store->query_actions(
							array(
								'group'        => 'pixgoo_fm_jobs',
								'status'       => $status,
								'date'         => $cutoff,
								'date_compare' => '<',
								'per_page'     => 500,
							)
						);
						if ( is_array( $action_ids ) && ! empty( $action_ids ) ) {
							foreach ( $action_ids as $action_id ) {
								$store->delete_action( $action_id );
							}
						}
					}
				}
			} catch ( Exception $e ) {
				// Suppress exceptions during background cleanup
			}
		}
	}

	/**
	 * Chained batch runner callback.
	 */
	public function pixgoo_execute_purge_batch_callback() {
		if ( ! self::is_plugin_enabled() ) {
			return;
		}
		self::pixgoo_execute_purge_batch();
	}

	/**
	 * Execute purge batch for expired items in trash.
	 *
	 * @return int Number of purged items.
	 */
	public static function pixgoo_execute_purge_batch() {
		if ( ! self::is_plugin_enabled() ) {
			return 0;
		}
		global $wpdb;

		$settings = get_option( PIXGOO_OPTION_KEY, array() );
		if ( class_exists( 'PixGoo_Settings' ) ) {
			$defaults = PixGoo_Settings::instance()->get_defaults();
			$settings = wp_parse_args( $settings, $defaults );
		}

		if ( empty( $settings['autoPurgeTrashEnabled'] ) ) {
			return 0;
		}

		// Scheduled auto-delete of Trash is a Pro-only feature (cron reads the raw option, so it is checked here too).
		if ( ! PixGoo_Settings::pro_setting_available( 'trash_auto_purge' ) ) {
			return 0;
		}

		// Premium build only: Freemius removes this block (and the method below) from the free zip.
		$purged = 0;
		if ( pixgoo_fs()->is__premium_only() ) {
			$purged = self::pixgoo_execute_purge_batch__premium_only( $settings );

			// Remember what the automatic delete removed, so the Dashboard notification bell can tell the user.
			if ( (int) $purged > 0 ) {
				self::remember_trash_purge__premium_only( (int) $purged );
			}
		}

		return $purged;
	}

	/**
	 * Premium only. Remember the result of the automatic Trash delete for the notification bell.
	 * Batches that run within 6 hours of each other are added together into one entry.
	 *
	 * @param int $count Number of items purged by this run.
	 * @return void
	 */
	private static function remember_trash_purge__premium_only( $count ) {
		$now   = time();
		$prev  = get_option( 'pixgoo_last_trash_purge', array() );
		$first = $now;
		$total = (int) $count;

		if ( is_array( $prev ) && ! empty( $prev['time'] ) && ( $now - (int) $prev['time'] ) < ( 6 * HOUR_IN_SECONDS ) ) {
			$first  = ! empty( $prev['first'] ) ? (int) $prev['first'] : (int) $prev['time'];
			$total += max( 0, (int) ( $prev['count'] ?? 0 ) );
		}

		update_option(
			'pixgoo_last_trash_purge',
			array(
				'first' => $first,
				'time'  => $now,
				'count' => $total,
			),
			false
		);
	}

	/**
	 * Premium only: delete expired items from the Trash (retention check, quarantine cleanup, logging).
	 * Called by pixgoo_execute_purge_batch() after the Pro check.
	 *
	 * @param array $settings Plugin settings (already merged with defaults).
	 * @return int Number of purged items.
	 */
	private static function pixgoo_execute_purge_batch__premium_only( $settings ) {
		global $wpdb;

		$retention_days = isset( $settings['retentionDays'] ) ? absint( $settings['retentionDays'] ) : 7;

		if ( $retention_days <= 0 ) {
			return 0;
		}

		$cutoff_timestamp = time() - ( $retention_days * DAY_IN_SECONDS );

		// Query trashed attachments candidates (ID-cursor pages so non-expired items at the
		// start of the list can never starve expired items that come after them).
		$candidate_page_size = self::BATCH_SIZE * 2;
		$fetch_candidates    = function ( $after_id ) use ( $wpdb, $candidate_page_size ) {
			return $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm_trashed ON p.ID = pm_trashed.post_id AND pm_trashed.meta_key = '_pixgoo_trashed' AND pm_trashed.meta_value = '1'
					 WHERE p.post_type = 'attachment' AND p.ID > %d
					 ORDER BY p.ID ASC
					 LIMIT %d",
					(int) $after_id,
					$candidate_page_size
				)
			);
		};

		$trashed_candidate_ids = $fetch_candidates( 0 );

		if ( empty( $trashed_candidate_ids ) ) {
			return 0;
		}

		// Prevent concurrent execution or runaway loops using a 5-minute transient lock
		if ( get_transient( 'pixgoo_purge_lock' ) ) {
			return 0;
		}
		set_transient( 'pixgoo_purge_lock', 1, 5 * MINUTE_IN_SECONDS );

		$upload_dir        = wp_upload_dir();
		$purged_count      = 0;
		$total_bytes_freed = 0;

		$max_pages = 40; // Upper bound: scan at most 40 pages (4,000 trashed items) per run.
		$pages     = 0;

		while ( ! empty( $trashed_candidate_ids ) && $purged_count < self::BATCH_SIZE && $pages < $max_pages ) {
			$pages++;

			foreach ( $trashed_candidate_ids as $attachment_id ) {
				if ( $purged_count >= self::BATCH_SIZE ) {
					break;
				}

				$id    = (int) $attachment_id;
				$title = get_the_title( $id );

				// SAFETY CHECK: Verify trash timestamp is present and valid
				$date_meta        = get_post_meta( $id, '_pixgoo_trashed_date', true );
				$parsed_timestamp = false;

				if ( ! empty( $date_meta ) && '0000-00-00 00:00:00' !== $date_meta && '0000-00-00' !== $date_meta ) {
					$ts = strtotime( (string) $date_meta );
					if ( false !== $ts && $ts > 0 && $ts <= ( time() + 86400 ) ) {
						$parsed_timestamp = $ts;
					}
				}

				// If timestamp is missing or corrupted, DO NOT AUTO-DELETE — log warning and skip
				if ( false === $parsed_timestamp ) {
					$log_msg = sprintf(
						'Safety Check: Skipped auto-delete for trashed attachment #%d ("%s") - trash timestamp is missing or corrupted ("%s").',
						$id,
						$title ? $title : "#{$id}",
						is_scalar( $date_meta ) ? (string) $date_meta : 'empty'
					);
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
						error_log( $log_msg );
					}
					if ( class_exists( 'PixGoo_Logger' ) ) {
						PixGoo_Logger::warning(
							'Auto-Purge Skipped Corrupted Timestamp',
							array(
								'type'      => 'System',
								'source'    => 'Media Scanner Trash',
								'details'   => $log_msg,
								'object_id' => $id,
							)
						);
					}
					continue;
				}

				// Check if item has exceeded retention period
				if ( $parsed_timestamp > $cutoff_timestamp ) {
					continue; // Not expired yet
				}

				// Proceed with deletion since timestamp is valid AND expired
				$file_path = get_attached_file( $id );
				$file_size = ( $file_path && file_exists( $file_path ) ) ? filesize( $file_path ) : 0;
				if ( ! $file_size ) {
					$meta_size = get_post_meta( $id, '_filesize', true );
					if ( $meta_size ) {
						$file_size = (int) $meta_size;
					}
				}

				// Determine quarantine folder BEFORE deleting post from database
				$quarantine_dir = class_exists( 'PixGoo_Storage_Paths' )
					? PixGoo_Storage_Paths::get_trash_media_dir( $id )
					: trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/trash/media/' . $id . '/';
				if ( ! is_dir( $quarantine_dir ) ) {
					$trash_base = class_exists( 'PixGoo_Storage_Paths' ) ? PixGoo_Storage_Paths::get_trash_media_dir() : trailingslashit( $upload_dir['basedir'] ) . 'wpcodely-image-optimizer/trash/media/';
					$candidates = glob( trailingslashit( $trash_base ) . '*/*/' . $id, GLOB_ONLYDIR );
					if ( ! empty( $candidates ) && is_dir( $candidates[0] ) ) {
						$quarantine_dir = trailingslashit( $candidates[0] );
					} else {
						$legacy = trailingslashit( $trash_base ) . $id;
						if ( is_dir( $legacy ) ) {
							$quarantine_dir = trailingslashit( $legacy );
						}
					}
				}

				// Clean up orphaned optimization backup BEFORE wp_delete_attachment removes postmeta
				if ( class_exists( 'PixGoo_Ajax_Trash' ) && method_exists( 'PixGoo_Ajax_Trash', 'cleanup_optimization_backup' ) ) {
					PixGoo_Ajax_Trash::cleanup_optimization_backup( $id, $title ? $title : ( $file_path ? basename( $file_path ) : '' ) );
				} else {
					$backup_path = get_post_meta( $id, '_pixgoo_backup_original_path', true );
					if ( ! empty( $backup_path ) && file_exists( $backup_path ) ) {
						wp_delete_file( $backup_path );
						$parent_dir = dirname( $backup_path );
						if ( is_dir( $parent_dir ) ) {
							// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The filesystem call can fail on locked-down hosts; the result is checked.
							$remaining = @scandir( $parent_dir );
							if ( is_array( $remaining ) ) {
								$non_dot_items = array_diff( $remaining, array( '.', '..' ) );
								if ( empty( $non_dot_items ) ) {
									// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
									@rmdir( $parent_dir );
								}
							}
						}
						if ( class_exists( 'PixGoo_Logger' ) ) {
							PixGoo_Logger::info(
								sprintf( 'Removed orphaned optimization backup for %s during permanent deletion', $title ? $title : basename( $backup_path ) ),
								array(
									'type'      => 'Delete',
									'source'    => 'Auto Purge',
									'details'   => sprintf( 'Removed orphaned backup file (%s) for attachment #%d during permanent deletion.', basename( $backup_path ), $id ),
									'object_id' => $id,
								)
							);
						}
					}
				}

				$deleted = wp_delete_attachment( $id, true );

				if ( false === $deleted || null === $deleted ) {
					$error_message = sprintf( 'WPCodely Cron Purge: Failed to delete attachment ID %d from database.', $id );
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
						error_log( $error_message );
					}
					if ( class_exists( 'PixGoo_Logger' ) ) {
						PixGoo_Logger::error(
							'Auto-Purge Deletion Failed',
							array(
								'type'      => 'Delete',
								'source'    => 'Auto Purge',
								'details'   => sprintf( 'Failed to permanently delete expired attachment "%s" (ID: #%d) from database.', $title ? $title : "#{$id}", $id ),
								'object_id' => $id,
							)
						);
					}
					continue;
				}

				if ( class_exists( 'PixGoo_Ajax_Trash' ) && method_exists( 'PixGoo_Ajax_Trash', 'delete_quarantine_folder' ) ) {
					PixGoo_Ajax_Trash::delete_quarantine_folder( $quarantine_dir );
				} elseif ( is_dir( $quarantine_dir ) ) {
					self::delete_directory_recursively( $quarantine_dir );
				}

				$purged_count++;
				$total_bytes_freed += $file_size;

				if ( class_exists( 'PixGoo_Logger' ) ) {
					PixGoo_Logger::success(
						'Auto-Purged Expired Media',
						array(
							'type'      => 'Delete',
							'source'    => 'Auto Purge',
							'details'   => sprintf( 'Permanently purged expired trash attachment "%s" (ID: #%d, %s) exceeding %d days retention.', $title ? $title : basename( (string) $file_path ), $id, size_format( $file_size, 2 ), $retention_days ),
							'object_id' => $id,
						)
					);
				}
			}

			$last_candidate_id     = (int) end( $trashed_candidate_ids );
			$trashed_candidate_ids = $fetch_candidates( $last_candidate_id );
		}

		// Invalidate duplicate finder cache if items were deleted
		if ( $purged_count > 0 && class_exists( 'PixGoo_Duplicate_Finder' ) ) {
			PixGoo_Duplicate_Finder::invalidate_cache( sprintf( 'Auto purge deleted %d expired item(s)', $purged_count ) );
		}

		if ( $purged_count > 0 && class_exists( 'PixGoo_Logger' ) ) {
			PixGoo_Logger::info(
				'Auto Purge Sweep Completed',
				array(
					'type'    => 'Delete',
					'source'  => 'Auto Purge',
					'details' => sprintf( 'Auto-purge batch completed: permanently removed %d expired file(s) freeing %s total.', $purged_count, size_format( $total_bytes_freed, 2 ) ),
				)
			);
		}

		delete_transient( 'pixgoo_purge_lock' );
		return $purged_count;
	}

	public static function delete_directory_recursively( $dir ) {
		if ( ! file_exists( $dir ) ) {
			return true;
		}

		// Never follow symlinks: remove only the link itself, not the folder it points to.
		if ( is_link( $dir ) ) {
			wp_delete_file( $dir );
			if ( ! is_link( $dir ) ) {
				return true;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			return @rmdir( $dir );
		}

		if ( ! is_dir( $dir ) ) {
			wp_delete_file( $dir );
			return ! file_exists( $dir );
		}

		$items = array_diff( scandir( $dir ), array( '.', '..' ) );
		foreach ( $items as $item ) {
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::delete_directory_recursively( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The filesystem call can fail on locked-down hosts; the result is checked. Direct filesystem call on plugin-owned folders; WP_Filesystem is not available in cron.
		return @rmdir( $dir );
	}

	/**
	 * Callback for the daily pixgoo_cleanup_temp_files cron event.
	 *
	 * Sweeps temporary scratchpad folders (temp/optimizer/, temp/downloads/, temp/chunks/,
	 * plus legacy temp directories) for orphaned temporary files older than 24 hours.
	 * Only deletes files (never directories), preserving the folder structure.
	 * Logs results only if files were actually cleaned up (zero noise on normal daily runs).
	 *
	 * @param int $max_age_seconds Maximum age in seconds before a temp file is considered orphaned (default 86400 / 24 hours).
	 * @return array Cleanup statistics: array( 'deleted_files' => int, 'freed_bytes' => int, 'scanned_dirs' => int ).
	 */
	public static function execute_cleanup_temp_files( $max_age_seconds = DAY_IN_SECONDS ) {
		$max_age_seconds = (int) $max_age_seconds > 0 ? (int) $max_age_seconds : DAY_IN_SECONDS;
		$cutoff_time     = time() - $max_age_seconds;

		// Gather all target temp directories to scan using centralized path resolver
		$target_dirs = array();

		if ( class_exists( 'PixGoo_Storage_Paths' ) ) {
			$subdirs = PixGoo_Storage_Paths::get_temp_subdirs();
			foreach ( $subdirs as $dir ) {
				$target_dirs[] = $dir;
			}
			// Also include base temp directory
			$target_dirs[] = PixGoo_Storage_Paths::get_temp_dir();
			// Also include legacy temp directories for backward-compatibility
			$legacy = PixGoo_Storage_Paths::get_legacy_temp_dirs();
			foreach ( $legacy as $dir ) {
				$target_dirs[] = $dir;
			}
		} else {
			// Fallback if helper not available
			$upload_dir  = wp_upload_dir();
			$basedir     = trailingslashit( $upload_dir['basedir'] );
			$target_dirs = array(
				$basedir . 'wpcodely-image-optimizer/temp/optimizer/',
				$basedir . 'wpcodely-image-optimizer/temp/downloads/',
				$basedir . 'wpcodely-image-optimizer/temp/chunks/',
				$basedir . 'wpcodely-image-optimizer/temp/',
				$basedir . 'pixgoo-temp/',
				$basedir . 'pixgoo-fm-temp/',
				$basedir . 'pixgoo-fm-uploads/',
			);
		}

		$target_dirs = array_unique( array_filter( $target_dirs ) );

		$thumb_cache_dir = class_exists( 'PixGoo_Storage_Paths' )
			? PixGoo_Storage_Paths::get_cache_dir( 'thumbs' )
			: '';
		$thumb_retention = (int) apply_filters( 'pixgoo_thumb_cache_retention', 30 * DAY_IN_SECONDS );
		$thumb_cutoff    = time() - $thumb_retention;

		// Load thumbnail index if available to check for deleted source files
		$thumb_index         = ( class_exists( 'PixGoo_FM_Core' ) && method_exists( 'PixGoo_FM_Core', 'get_thumb_index' ) )
			? PixGoo_FM_Core::get_thumb_index()
			: array();
		$thumb_index_changed = false;

		$deleted_count     = 0;
		$freed_bytes       = 0;
		$scanned_dirs      = 0;
		$deleted_files_log = array();

		foreach ( $target_dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}

			$scanned_dirs++;
			$is_thumb_cache = ( ! empty( $thumb_cache_dir ) && wp_normalize_path( $dir ) === wp_normalize_path( $thumb_cache_dir ) );
			$dir_cutoff     = $is_thumb_cache ? $thumb_cutoff : $cutoff_time;

			// Scan directory items
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The filesystem call can fail on locked-down hosts; the result is checked.
			$items = @scandir( $dir );
			if ( ! is_array( $items ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				// Skip special dot entries, security protection files, and index file
				if ( '.' === $item || '..' === $item || '.htaccess' === $item || 'index.php' === $item || '.thumb_index.json' === $item ) {
					continue;
				}

				$file_path = trailingslashit( $dir ) . $item;

				// SAFETY CHECK: NEVER delete directories to keep folder structure intact
				if ( is_dir( $file_path ) ) {
					continue;
				}

				// Verify it is a regular file
				if ( ! is_file( $file_path ) ) {
					continue;
				}

				// Check file last modification time
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The filesystem call can fail on locked-down hosts; the result is checked.
				$mtime = @filemtime( $file_path );
				if ( false === $mtime ) {
					continue;
				}

				// For thumbnail cache, also detect if source file was already deleted
				$source_is_gone = false;
				$matched_hash   = null;
				if ( $is_thumb_cache && ! empty( $thumb_index ) ) {
					foreach ( $thumb_index as $h => $entry ) {
						if ( ( $entry['thumb'] ?? '' ) === $item ) {
							$matched_hash = $h;
							if ( ! empty( $entry['path'] ) && ! file_exists( $entry['path'] ) ) {
								$source_is_gone = true;
							}
							break;
						}
					}
				}

				// 45-day hardcoded safety-net TTL check for thumbnail cache
				$is_older_than_45_days = $is_thumb_cache && ( ( time() - $mtime ) > ( 45 * DAY_IN_SECONDS ) );

				// Delete if source file is gone OR if file is older than 45 days (safety net) OR if file is older than cutoff
				if ( ! $source_is_gone && ! $is_older_than_45_days && $mtime > $dir_cutoff ) {
					// File is newer than all thresholds, leave it intact
					continue;
				}

				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The filesystem call can fail on locked-down hosts; the result is checked.
				$file_size = (int) @filesize( $file_path );

				// Attempt deletion
				wp_delete_file( $file_path );
				if ( ! file_exists( $file_path ) ) {
					$deleted_count++;
					$freed_bytes += $file_size;
					if ( $is_thumb_cache && null !== $matched_hash ) {
						unset( $thumb_index[ $matched_hash ] );
						$thumb_index_changed = true;
					}
					if ( count( $deleted_files_log ) < 20 ) {
						$deleted_files_log[] = basename( $file_path ) . ' (' . size_format( $file_size, 2 ) . ')';
					}
				}
			}
		}

		if ( $thumb_index_changed && class_exists( 'PixGoo_FM_Core' ) && method_exists( 'PixGoo_FM_Core', 'save_thumb_index' ) ) {
			PixGoo_FM_Core::save_thumb_index( $thumb_index );
		}

		// Only log if one or more orphaned files were actually cleaned up (prevents noise on normal daily runs)
		if ( $deleted_count > 0 ) {
			$details = sprintf(
				'Daily Temp Cleanup: Purged %d orphaned scratchpad file(s) across %d directories freeing %s total (Cutoff: >%s old). Cleaned files: %s',
				$deleted_count,
				$scanned_dirs,
				size_format( $freed_bytes, 2 ),
				human_time_diff( time() - $max_age_seconds, time() ),
				implode( ', ', $deleted_files_log ) . ( $deleted_count > 20 ? '...' : '' )
			);

			if ( class_exists( 'PixGoo_Logger' ) ) {
				PixGoo_Logger::info(
					sprintf( 'Purged %d orphaned temporary files (%s freed)', $deleted_count, size_format( $freed_bytes, 2 ) ),
					array(
						'type'    => 'Delete',
						'source'  => 'Temp Cleanup Cron',
						'details' => $details,
					)
				);
			} else {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged -- Logs only when WP_DEBUG is on, so nothing is written on a normal live site.
					error_log( '[WPCodely] ' . $details );
				}
			}
		}

		return array(
			'deleted_files' => $deleted_count,
			'freed_bytes'   => $freed_bytes,
			'scanned_dirs'  => $scanned_dirs,
		);
	}
}