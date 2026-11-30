<?php
/**
 * Plugin Name:       WPCodely Image Optimizer & Media Cleaner
 * Description:       Compress image size and convert images to WebP/AVIF. And use the Media Cleaner to remove unused and duplicate files that waste disk space.
 * Version:           1.0.0
 * Author:            WPCodely
 * Author URI:        https://wpcodely.com/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       wpcodely-image-optimizer
 * Requires at least: 5.8
 * Requires PHP:      7.4
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( function_exists( 'pixgoo_fs' ) ) {
	// The other version (Free or Premium) of WPCodely is already loaded, for example while the Premium zip
	// is being activated over the Free version. Tell the SDK about this file and stop here, so nothing
	// (constants, classes, hooks) is declared twice. The Freemius deploy sets the first argument to false in the Free zip.
	pixgoo_fs()->set_basename( true, __FILE__ );
	return;
}

if ( ! function_exists( 'pixgoo_fs' ) ) {
	// Create a helper function for easy SDK access.
	function pixgoo_fs() {
		global $pixgoo_fs;

		if ( ! isset( $pixgoo_fs ) ) {
			// Include Freemius SDK.
			require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

			$pixgoo_fs = fs_dynamic_init( array(
				'id'                  => '42060',
				'slug'                => 'wpcodely-image-optimizer',
				'type'                => 'plugin',
				'public_key'          => 'pk_7cc06741047ae19f7145419e74629',
				'is_premium'          => false,
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'menu'                => array(
					'slug'    => 'pixgoo',
					'contact' => false,
					'support' => false,
				),
			) );
		}

		return $pixgoo_fs;
	}

	// Init Freemius.
	pixgoo_fs();
	// Signal that SDK was initiated.
	do_action( 'pixgoo_fs_loaded' );
}

// Define Plugin Constants.
define( 'PIXGOO_VERSION', '1.0.0' );
define( 'PIXGOO_PLUGIN_FILE', __FILE__ );
define( 'PIXGOO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PIXGOO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PIXGOO_PLUGIN_DIR_URL', plugin_dir_url( __FILE__ ) );
define( 'PIXGOO_OPTION_KEY', 'pixgoo_settings' );
define( 'PIXGOO_CRON_HOOK', 'pixgoo_daily_trash_purge' ); // Same hook PixGoo_Cron::CRON_HOOK registers (the old 'pixgoo_auto_purge_trash' duplicate was removed).
define( 'PIXGOO_TEMP_CLEANUP_CRON_HOOK', 'pixgoo_cleanup_temp_files' );
define( 'PIXGOO_DAILY_SNAPSHOT_CRON_HOOK', 'pixgoo_daily_snapshot_event' );

/**
 * Require Action Scheduler library early (before plugins_loaded).
 */
if ( file_exists( PIXGOO_PLUGIN_DIR . 'lib/action-scheduler/action-scheduler.php' ) ) {
	require_once PIXGOO_PLUGIN_DIR . 'lib/action-scheduler/action-scheduler.php';
}

/**
 * Require core plugin classes.
 */
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-storage-paths.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-settings.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-request.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-permissions.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-license.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-quota.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-cloud-client.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-scanner.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-image-hasher.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-duplicate-finder.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-optimization-stats.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-optimizer-engine.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-optimization-queue.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-usage-indexer.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-integrations.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-logger.php';
// Premium build only: plan detection and the File Manager (Pro). Freemius removes this block from the free zip.
if ( pixgoo_fs()->is__premium_only() ) {
	require_once PIXGOO_PLUGIN_DIR . 'includes/premium/loader__premium_only.php';
}
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-base.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-scanner.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-trash.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-settings.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-export.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-duplicates.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-logs.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-permissions.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-optimizer.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-scheduled-actions.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-notifications.php';
// Premium build only: Replace References (Duplicate Images) needs the AJAX base class loaded above.
if ( pixgoo_fs()->is__premium_only() ) {
	require_once PIXGOO_PLUGIN_DIR . 'includes/ajax/class-pixgoo-ajax-references.php';
}
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-external-optimizers.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-media-library-column.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-cron.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-nextgen-delivery.php';
require_once PIXGOO_PLUGIN_DIR . 'includes/class-pixgoo-htaccess.php';
require_once PIXGOO_PLUGIN_DIR . 'admin/class-pixgoo-admin-page.php';
require_once PIXGOO_PLUGIN_DIR . 'admin/pages/class-pixgoo-page-used-files.php';

/**
 * Main Plugin Bootstrap Class.
 */
final class PixGoo_Plugin {

	/**
	 * Single instance of the class.
	 *
	 * @var PixGoo_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Main Instance Gateway.
	 *
	 * @return PixGoo_Plugin
	 */
	public static function get_instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->init_hooks();
	}

	/**
	 * Register plugin hooks.
	 */
	private function init_hooks() {
		// Initialize PixGoo_Settings singleton
		PixGoo_Settings::instance();
		PixGoo_Permissions::init();

		if ( is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			new PixGoo_Admin_Page();
			new PixGoo_Ajax_Scanner();
			new PixGoo_Ajax_Settings();
			new PixGoo_Ajax_Export();
			new PixGoo_Ajax_Duplicates();
			if ( pixgoo_fs()->is__premium_only() ) {
				new PixGoo_Ajax_References();
			}
			new PixGoo_Ajax_Logs();
			new PixGoo_Ajax_Permissions();
			new PixGoo_Ajax_Optimizer();
			new PixGoo_Ajax_Scheduled_Actions();
			new PixGoo_Ajax_Notifications();
			new PixGoo_Media_Library_Column();
		}

		// Initialize Trash AJAX & Global Deletion Interceptors in all contexts (Admin, AJAX, REST, WP-CLI)
		new PixGoo_Ajax_Trash();
		PixGoo_Duplicate_Finder::register_hooks();

		// Initialize Background Queue, Cron & Next-Gen Delivery Handlers.
		new PixGoo_Optimization_Queue();
		if ( class_exists( 'PixGoo_FM_Background_Jobs' ) ) {
			PixGoo_FM_Background_Jobs::init();
		}
		new PixGoo_Cron();
		// Next-Gen delivery (<picture> tags) is part of every plan.
		PixGoo_NextGen_Delivery::get_instance();
		// Premium build only: Scheduled Scan / Auto-Trash. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			new PixGoo_Scheduler();
		}
	}

	/**
	 * Plugin Activation Handler.
	 */
	public static function activate() {
		// Seed the FULL default settings array using PixGoo_Settings::instance()->get_defaults()
		if ( false === get_option( PIXGOO_OPTION_KEY ) && class_exists( 'PixGoo_Settings' ) ) {
			$defaults = PixGoo_Settings::instance()->get_defaults();
			add_option( PIXGOO_OPTION_KEY, $defaults, '', 'no' );
		}

		// Create optimization queue table
		if ( class_exists( 'PixGoo_Optimization_Queue' ) ) {
			PixGoo_Optimization_Queue::create_table();
		}

		// Create File Manager background jobs table
		if ( class_exists( 'PixGoo_FM_Background_Jobs' ) ) {
			PixGoo_FM_Background_Jobs::create_table();
		}

		// Create File Manager ACL rules table
		if ( class_exists( 'PixGoo_FM_ACL' ) ) {
			PixGoo_FM_ACL::create_table();
		}

		// Create File Manager Operation Restrictions table
		if ( class_exists( 'PixGoo_FM_Operation_Restrictions' ) ) {
			PixGoo_FM_Operation_Restrictions::create_table();
		}

		// Create database-backed logs table
		if ( class_exists( 'PixGoo_Logger' ) ) {
			PixGoo_Logger::create_table();
		}

		// Create usage indexer custom table and launch initial background scan
		if ( class_exists( 'PixGoo_Usage_Indexer' ) ) {
			PixGoo_Usage_Indexer::create_table();
			PixGoo_Usage_Indexer::start_background_scan();
		}

		// Initialize dedicated backup storage and unified storage structure (.htaccess, index.php)
		if ( class_exists( 'PixGoo_Storage_Paths' ) ) {
			PixGoo_Storage_Paths::init_storage();
		}
		if ( class_exists( 'PixGoo_Optimizer_Engine' ) ) {
			PixGoo_Optimizer_Engine::init_backup_storage();
		}

		// Set default options if not already set.
		if ( false === get_option( 'pixgoo_queue_worker_secret' ) ) {
			add_option( 'pixgoo_queue_worker_secret', wp_generate_password( 32, false, false ), '', 'no' );
		}

		if ( false === get_option( 'pixgoo_trash_days' ) ) {
			add_option( 'pixgoo_trash_days', 7 );
		}

		// Premium build only: the File Manager code editor settings. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			$code_editor_defaults = array(
				'theme'        => 'dark',
				'fullscreen'   => false,
				'font_size'    => 14,
				'tab_size'     => '4',
				'auto_save'    => '30',
				'code_folding' => true,
			);
			add_option( 'pixgoo_fm_code_editor_settings', $code_editor_defaults, '', 'no' );
		}

		// Schedule the daily maintenance events (auto-purge trash, temp cleanup, library snapshot).
		// A task the admin explicitly disabled from Settings > Scheduled Actions stays disabled.
		$pixgoo_daily_hooks = array( PIXGOO_CRON_HOOK, PIXGOO_TEMP_CLEANUP_CRON_HOOK );
		// Premium build only: the library snapshot belongs to Media Trends. Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			$pixgoo_daily_hooks[] = PIXGOO_DAILY_SNAPSHOT_CRON_HOOK;
		}
		foreach ( $pixgoo_daily_hooks as $pixgoo_daily_hook ) {
			if ( class_exists( 'PixGoo_Cron' ) && PixGoo_Cron::is_hook_disabled( $pixgoo_daily_hook ) ) {
				continue;
			}
			if ( ! wp_next_scheduled( $pixgoo_daily_hook ) ) {
				wp_schedule_event( time(), 'daily', $pixgoo_daily_hook );
			}
		}

		// Remove the legacy duplicate trash-purge event created by older versions.
		wp_clear_scheduled_hook( 'pixgoo_auto_purge_trash' );

		// Premium build only: capture an immediate day-1 snapshot on activation if none exists yet (Media Trends).
		if ( pixgoo_fs()->is__premium_only() ) {
			if ( class_exists( 'PixGoo_Scanner' ) && class_exists( 'PixGoo_License' ) && PixGoo_License::can_use__premium_only( 'media_trends' ) ) {
				$existing_snapshots = get_option( 'pixgoo_daily_snapshots', array() );
				if ( empty( $existing_snapshots ) ) {
					PixGoo_Scanner::take_daily_snapshot__premium_only();
				}
			}
		}

		// One-time cleanup routine: purge legacy orphaned trash-created backups from backups/
		if ( ! get_option( 'pixgoo_trash_backups_purged_v1' ) ) {
			if ( class_exists( 'PixGoo_Optimizer_Engine' ) ) {
				PixGoo_Optimizer_Engine::purge_orphaned_trash_backups( true );
			}
			update_option( 'pixgoo_trash_backups_purged_v1', 1 );
		}
	}

	/**
	 * Plugin Deactivation Handler.
	 */
	public static function deactivate() {
		// Take the WPCodely rewrite rules out of .htaccess (only the block that belongs to this plugin).
		PixGoo_Htaccess::disable();

		// Clear every recurring / chained cron event this plugin registers so nothing is left behind.
		$pixgoo_cron_hooks = array(
			PIXGOO_CRON_HOOK,
			'pixgoo_daily_trash_purge',
			'pixgoo_auto_purge_trash',
			'pixgoo_execute_purge_batch',
			PIXGOO_TEMP_CLEANUP_CRON_HOOK,
			PIXGOO_DAILY_SNAPSHOT_CRON_HOOK,
			'pixgoo_scheduled_scan',
			'pixgoo_process_optimization_queue',
			'pixgoo_send_summary_digest',
			'pixgoo_hourly_unused_alert_check',
			'pixgoo_fm_watchdog_cron',
			'pixgoo_fm_cleanup_orphaned_uploads',
			'pixgoo_weekly_reconcile_orphans',
			'pixgoo_reconcile_orphans_batch',
			'pixgoo_process_dirty_queue_event',
			'pixgoo_process_background_batch',
		);

		foreach ( array_unique( $pixgoo_cron_hooks ) as $pixgoo_cron_hook ) {
			wp_clear_scheduled_hook( $pixgoo_cron_hook );
		}
	}
}

// Register Activation and Deactivation Hooks at file level.
register_activation_hook( __FILE__, array( 'PixGoo_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PixGoo_Plugin', 'deactivate' ) );

/**
 * Instantiate WPCodely.
 */
function pixgoo_init() {
	return PixGoo_Plugin::get_instance();
}

// Fire up the plugin.
add_action( 'plugins_loaded', 'pixgoo_init' );

// Premium build only: the scan webhook (sends only when enabled in Settings > Integrations). Freemius removes this block from the free zip.
if ( pixgoo_fs()->is__premium_only() ) {
	PixGoo_Webhook::register_hooks();
}

/**
 * Free build only matters: show a notice when the site has a valid license but is still running the
 * free code (Premium version not installed yet). The premium build never shows it.
 */
function pixgoo_premium_install_notice() {
	if ( ! function_exists( 'pixgoo_fs' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$fs = pixgoo_fs();
	if ( $fs->is_premium() || ! $fs->can_use_premium_code() ) {
		return;
	}

	$account_url = method_exists( $fs, 'get_account_url' ) ? $fs->get_account_url() : '';

	echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'WPCodely:', 'wpcodely-image-optimizer' ) . '</strong> ';
	echo esc_html__( 'Your license is active, but the Premium version is not installed yet. Install it from the WPCodely Account page, or upload the Premium zip from your purchase email (Plugins > Add New > Upload Plugin).', 'wpcodely-image-optimizer' );
	if ( is_string( $account_url ) && '' !== $account_url ) {
		echo ' <a href="' . esc_url( $account_url ) . '">' . esc_html__( 'Open Account page', 'wpcodely-image-optimizer' ) . '</a>';
	}
	echo '</p></div>';
}
add_action( 'admin_notices', 'pixgoo_premium_install_notice' );

/**
 * Add Settings link to the plugin action links on the Plugins list page.
 *
 * @param array $links Array of existing action links.
 * @return array Modified array of action links with Settings prepended.
 */
function pixgoo_add_plugin_action_links( $links ) {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=pixgoo-settings' ) ),
		__( 'Settings', 'wpcodely-image-optimizer' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'pixgoo_add_plugin_action_links' );

/**
 * Freemius uninstall cleanup handler.
 *
 * Runs automatically when the plugin is uninstalled via Freemius after_uninstall hook.
 */
function pixgoo_fs_uninstall_cleanup() {
	global $wpdb;

	// Take the WPCodely rewrite rules out of .htaccess (only the block that belongs to this plugin).
	PixGoo_Htaccess::disable();

	$settings = get_option( 'pixgoo_settings', array() );

	// 1. Unschedule all WP-Cron hooks (every recurring and chained event the plugin registers).
	$pixgoo_cron_hooks = array(
		'pixgoo_scheduled_scan',
		'pixgoo_auto_purge_trash',
		'pixgoo_purge_old_backups',
		'pixgoo_send_summary_digest',
		'pixgoo_hourly_unused_alert_check',
		'pixgoo_daily_trash_purge',
		'pixgoo_execute_purge_batch',
		'pixgoo_cleanup_temp_files',
		'pixgoo_daily_snapshot_event',
		'pixgoo_process_optimization_queue',
		'pixgoo_fm_watchdog_cron',
		'pixgoo_fm_cleanup_orphaned_uploads',
		'pixgoo_weekly_reconcile_orphans',
		'pixgoo_reconcile_orphans_batch',
		'pixgoo_process_dirty_queue_event',
		'pixgoo_process_background_batch',
		'pixgoo_hash_single_attachment',
		'pixgoo_fm_delete_temp_file',
		'pixgoo_auto_trash_continue',
		'pixgoo_fm_build_manifest',
		'pixgoo_fm_process_chunk',
		'pixgoo_fm_send_activity_digest',
	);
	foreach ( $pixgoo_cron_hooks as $pixgoo_cron_hook ) {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( $pixgoo_cron_hook ); // Removes events regardless of their arguments.
		} else {
			wp_clear_scheduled_hook( $pixgoo_cron_hook );
		}
	}

	// 2. Remove all options, postmeta, and storage folders if "deleteDataOnUninstall" is enabled.
	if ( ! empty( $settings['deleteDataOnUninstall'] ) ) {
		// Delete Plugin Options and Transients
		delete_option( 'pixgoo_settings' );
		delete_option( 'pixgoo_trash_days' );
		delete_option( 'pixgoo_scan_history' );
		delete_option( 'pixgoo_audit_log' );
		delete_option( 'pixgoo_purge_errors' );
		delete_option( 'pixgoo_unused_alert_active' );
		delete_option( 'pixgoo_fm_notify_queue' );
		delete_option( 'pixgoo_bell_events' );
		delete_option( 'pixgoo_last_trash_purge' );
		delete_option( 'pixgoo_fm_notify_retries' );
		delete_metadata( 'user', 0, 'pixgoo_bell_read', '', true );
		delete_option( 'pixgoo_fm_acl_db_version' );
		delete_option( 'pixgoo_fm_operation_restrictions_db_version' );
		delete_option( 'pixgoo_fm_code_editor_settings' );
		delete_option( 'pixgoo_fm_settings' );
		delete_option( 'pixgoo_fm_audit_log' );
		delete_option( 'pixgoo_fm_root_scope' );
		delete_option( 'pixgoo_fm_media_sync_enabled' );
		delete_option( 'pixgoo_daily_snapshots' );
		delete_option( 'pixgoo_last_stale_backup_cleanup' );
		delete_option( 'pixgoo_last_stale_backup_cleanup_cleared' );
		delete_option( 'pixgoo_nextgen_meta_backfilled_v2' );
		delete_option( 'pixgoo_queue_worker_secret' );
		delete_option( 'pixgoo_scan_in_progress' );
		delete_option( 'pixgoo_scan_lock_time' );
		delete_option( 'pixgoo_scan_lock' );
		delete_option( 'pixgoo_disabled_cron_hooks' );
		delete_option( 'pixgoo_scan_status' );
		delete_option( 'pixgoo_trash_backups_purged_v1' );
		delete_option( 'pixgoo_undo_operations_log' );
		delete_option( 'pixgoo_usage_schema_version' );
		delete_option( 'pixgoo_v1_false_positive_cleanup_run' );
		delete_option( 'pixgoo_permissions' );
		delete_option( 'pixgoo_quota_usage' );
		delete_option( 'pixgoo_account_started_at' );
		delete_option( 'pixgoo_cloud_down_since' );
		delete_option( 'pixgoo_cloud_fallback_day' );
		delete_option( 'pixgoo_cloud_notice' );
		delete_option( 'pixgoo_cloud_pending_consume' );
		delete_option( 'pixgoo_cloud_quota' );
		delete_option( 'pixgoo_replace_lock' );
		delete_option( 'pixgoo_usage_table_db_version' );

		// Every remaining option that starts with "pixgoo_" (undo-operation options, scan finalize guards and any option added in a later version) and every WPCodely transient with its timeout row.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'pixgoo_' ) . '%',
				$wpdb->esc_like( '_transient_pixgoo_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_pixgoo_' ) . '%'
			)
		);
		delete_transient( 'pixgoo_scan_lock' );
		delete_transient( 'pixgoo_last_unused_alert_check' );

		// Drop custom database tables
		$tables_to_drop = array(
			"{$wpdb->prefix}pixgoo_logs",
			"{$wpdb->prefix}pixgoo_attachment_usage",
			"{$wpdb->prefix}pixgoo_usage_index",
			"{$wpdb->prefix}pixgoo_optimization_queue",
			"{$wpdb->prefix}pixgoo_fm_jobs",
			"{$wpdb->prefix}pixgoo_fm_acl_rules",
			"{$wpdb->prefix}pixgoo_fm_operation_restrictions",
		);
		foreach ( $tables_to_drop as $table_name ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
			$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
		}

		// Remove only WPCodely's own Action Scheduler jobs (group 'pixgoo_fm_jobs').
		// The Action Scheduler tables themselves are shared with other plugins and are never dropped.
		$pixgoo_as_groups  = $wpdb->prefix . 'actionscheduler_groups';
		$pixgoo_as_actions = $wpdb->prefix . 'actionscheduler_actions';
		$pixgoo_as_logs    = $wpdb->prefix . 'actionscheduler_logs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pixgoo_as_groups ) ) === $pixgoo_as_groups
			&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pixgoo_as_actions ) ) === $pixgoo_as_actions ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
			$pixgoo_as_group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$pixgoo_as_groups} WHERE slug = %s", 'pixgoo_fm_jobs' ) );
			if ( $pixgoo_as_group_id > 0 ) {
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pixgoo_as_logs ) ) === $pixgoo_as_logs ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
					$wpdb->query( $wpdb->prepare( "DELETE l FROM {$pixgoo_as_logs} l INNER JOIN {$pixgoo_as_actions} a ON l.action_id = a.action_id WHERE a.group_id = %d", $pixgoo_as_group_id ) );
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$pixgoo_as_actions} WHERE group_id = %d", $pixgoo_as_group_id ) );
				$wpdb->delete( $pixgoo_as_groups, array( 'group_id' => $pixgoo_as_group_id ), array( '%d' ) );
			}
		}

		// Remove every WPCodely post meta key (they all start with "_pixgoo_"), including keys added in later versions.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_pixgoo_' ) . '%'
			)
		);

		// Helper for recursive folder removal
		$pixgoo_delete_dir_recursive = function( $dir ) use ( &$pixgoo_delete_dir_recursive ) {
			if ( is_link( $dir ) ) {
				wp_delete_file( $dir );
				return;
			}
			if ( ! file_exists( $dir ) || ! is_dir( $dir ) ) {
				return;
			}
			$items = array_diff( scandir( $dir ), array( '.', '..' ) );
			foreach ( $items as $item ) {
				$path = $dir . DIRECTORY_SEPARATOR . $item;
				if ( is_link( $path ) ) {
					wp_delete_file( $path );
				} elseif ( is_dir( $path ) ) {
					$pixgoo_delete_dir_recursive( $path );
				} else {
					wp_delete_file( $path );
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty plugin-owned folder; the call may fail on some hosts and WP_Filesystem is not available during uninstall.
			@rmdir( $dir );
		};

		// Remove parent PixGooBackups directory (wp-content/uploads/PixGooBackups/)
		$upload_dir         = wp_upload_dir();
		$normalized_basedir = wp_normalize_path( $upload_dir['basedir'] );

		$pixgoo_backups = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'PixGooBackups' );
		$pixgoo_delete_dir_recursive( $pixgoo_backups );

		// Remove consolidated WPCodely directory (wp-content/uploads/pixgoo/)
		$pixgoo_dir = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . 'pixgoo' );
		if ( 0 === strpos( $pixgoo_dir, $normalized_basedir ) ) {
			$pixgoo_delete_dir_recursive( $pixgoo_dir );
		}

		// Remove temporary processing directories
		$pixgoo_temp_dirs = array( 'pixgoo-temp', 'pixgoo-fm-temp', 'pixgoo-fm-uploads' );
		foreach ( $pixgoo_temp_dirs as $temp_dir_name ) {
			$temp_dir = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . $temp_dir_name );
			if ( 0 === strpos( $temp_dir, $normalized_basedir ) ) {
				$pixgoo_delete_dir_recursive( $temp_dir );
			}
		}

		// Also remove configured custom backup directory only if strictly inside uploads (prevents accidental deletion of WordPress core, plugins, or themes).
		if ( ! empty( $settings['backupDirectory'] ) && is_string( $settings['backupDirectory'] ) ) {
			$raw_backup     = $settings['backupDirectory'];
			$normalized_raw = str_replace( '\\', '/', $raw_backup );

			// Reject path traversal ('..' segments) or NUL bytes
			$has_nul_byte  = ( false !== strpos( $raw_backup, "\0" ) );
			$segments      = explode( '/', $normalized_raw );
			$has_traversal = in_array( '..', $segments, true );

			if ( ! $has_nul_byte && ! $has_traversal && class_exists( 'PixGoo_Settings' ) ) {
				$candidate_path = rtrim( PixGoo_Settings::backup_dir_to_path( $raw_backup ), '/' );
				$real_basedir   = realpath( $upload_dir['basedir'] );

				if ( false !== $real_basedir ) {
					$norm_basedir       = wp_normalize_path( $real_basedir );
					$norm_basedir_slash = trailingslashit( $norm_basedir );

					// If candidate is a symlink located inside uploads, remove the symlink itself without following it
					if ( is_link( $candidate_path ) ) {
						$parent_real = realpath( dirname( $candidate_path ) );
						if ( false !== $parent_real ) {
							$norm_parent = wp_normalize_path( $parent_real );
							if ( $norm_parent === $norm_basedir || 0 === strpos( $norm_parent, $norm_basedir_slash ) ) {
								wp_delete_file( $candidate_path );
							}
						}
					} else {
						$real_candidate = realpath( $candidate_path );
						if ( false !== $real_candidate ) {
							$norm_candidate = wp_normalize_path( $real_candidate );

							// Strictly inside basedir: must start with basedir/ and be longer than basedir
							$is_strictly_inside = ( 0 === strpos( $norm_candidate, $norm_basedir_slash ) ) && ( strlen( $norm_candidate ) > strlen( $norm_basedir ) );

							// Belt-and-braces: protect uploads root, WP_CONTENT_DIR, and ABSPATH
							$wp_content_real = realpath( WP_CONTENT_DIR );
							$abspath_real    = realpath( ABSPATH );
							$protected_roots = array(
								$norm_basedir,
								$wp_content_real ? wp_normalize_path( $wp_content_real ) : '',
								$abspath_real ? wp_normalize_path( $abspath_real ) : '',
							);

							$is_protected = in_array( $norm_candidate, array_filter( $protected_roots ), true );

							if ( $is_strictly_inside && ! $is_protected ) {
								$pixgoo_delete_dir_recursive( $real_candidate );
							}
						}
					}
				}
			}
		}

		// Remove Media Scanner Trash directory (wp-content/uploads/.pixgoo-trash/)
		$scanner_trash = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . '.pixgoo-trash' );
		$pixgoo_delete_dir_recursive( $scanner_trash );

		// Remove File Manager Trash directory (wp-content/.pixgoo-fm-trash/)
		$fm_trash = wp_normalize_path( WP_CONTENT_DIR . '/.pixgoo-fm-trash' );
		$pixgoo_delete_dir_recursive( $fm_trash );
	}

}

if ( function_exists( 'pixgoo_fs' ) ) {
	pixgoo_fs()->add_action( 'after_uninstall', 'pixgoo_fs_uninstall_cleanup' );

	// Account / license changed: drop the cached cloud quota so the next page load shows fresh state.
	foreach ( array( 'after_account_delete', 'after_license_deactivation', 'after_license_activation', 'after_account_connection' ) as $pixgoo_fs_event ) {
		pixgoo_fs()->add_action( $pixgoo_fs_event, 'pixgoo_clear_cloud_quota_cache' );
	}

	// Every "Upgrade" link that Freemius builds itself (Account page, notices, checkout cancel link)
	// goes to our pricing page on wpcodely.com.
	pixgoo_fs()->add_filter( 'pricing_url', 'pixgoo_fs_pricing_url' );
	// Freemius' own Upgrade menu item and Plugins-list link cannot open in a new tab. Hide them and
	// use our own links below, which open the pricing page in a new tab.
	pixgoo_fs()->add_filter( 'is_pricing_page_visible', '__return_false' );
}

/**
 * Delete the cached cloud quota snapshot (and its refresh throttle) after an account or license change.
 * Settings and plugin data are not touched.
 */
function pixgoo_clear_cloud_quota_cache() {
	if ( class_exists( 'PixGoo_Cloud_Client' ) ) {
		delete_option( PixGoo_Cloud_Client::OPT_QUOTA );
	}
	delete_transient( 'pixgoo_cloud_quota_try' );
}

/**
 * Pricing URL for Freemius' own links.
 *
 * @param string|null $url URL Freemius built (ignored).
 * @return string
 */
function pixgoo_fs_pricing_url( $url ) {
	return class_exists( 'PixGoo_License' ) ? PixGoo_License::get_upgrade_url( 'freemius_link' ) : (string) $url;
}

/**
 * "Upgrade" link in the Plugins list row. Opens the pricing page in a new tab.
 *
 * @param array $links Existing action links.
 * @return array
 */
function pixgoo_plugin_row_upgrade_link( $links ) {
	if ( ! class_exists( 'PixGoo_License' ) || ! PixGoo_License::can_upgrade() ) {
		return $links;
	}

	$label = ( 'business' === PixGoo_License::get_plan() )
		? __( 'Upgrade to Professional', 'wpcodely-image-optimizer' )
		: __( 'Upgrade', 'wpcodely-image-optimizer' );

	$links['pixgoo_upgrade'] = '<a href="' . esc_url( PixGoo_License::get_upgrade_url( 'plugins_list' ) ) . '" target="_blank" rel="noopener noreferrer" style="font-weight:600;color:#A61E69;">' . esc_html( $label ) . '</a>';

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'pixgoo_plugin_row_upgrade_link' );

/**
 * "Connect Account" item in the WPCodely admin menu.
 *
 * The Freemius SDK adds its own "Account" item only when the site is registered. When the user skipped the
 * opt-in, is waiting for the e-mail confirmation or disconnected, this item gives a way back.
 * In SDK activation mode all submenu items are removed and the top-level page already is the connect screen,
 * so nothing is added then.
 */
function pixgoo_add_account_menu_item() {
	global $submenu;

	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) ) {
		return;
	}
	if ( ! isset( $submenu['pixgoo'] ) ) {
		return;
	}

	$account = PixGoo_License::get_account_state();
	if ( $account['connected'] ) {
		return; // The SDK shows its own Account item.
	}

	$hook = add_submenu_page(
		'pixgoo',
		$account['label'],
		$account['label'],
		'manage_options',
		'pixgoo-account-link',
		'pixgoo_render_account_link_page'
	);
	if ( $hook ) {
		add_action( 'load-' . $hook, 'pixgoo_redirect_account_link' );
	}
}
add_action( 'admin_menu', 'pixgoo_add_account_menu_item', 99 );

/**
 * Send the click on "Connect Account" to the right SDK page (same tab, same site).
 */
function pixgoo_redirect_account_link() {
	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) ) {
		return;
	}
	$account = PixGoo_License::get_account_state();
	$url     = '' !== $account['url'] ? $account['url'] : admin_url( 'admin.php?page=pixgoo' );
	wp_safe_redirect( $url );
	exit;
}

/**
 * Fallback body of the Connect Account page (only seen if the redirect could not run).
 */
function pixgoo_render_account_link_page() {
	if ( ! class_exists( 'PixGoo_License' ) ) {
		return;
	}
	$account = PixGoo_License::get_account_state();
	echo '<div class="wrap"><p><a class="button button-primary" href="' . esc_url( $account['url'] ) . '">' . esc_html( $account['label'] ) . '</a></p></div>';
}

/**
 * "Connect Account" / "Account" link in the Plugins list row (administrators only).
 *
 * @param array $links Existing action links.
 * @return array
 */
function pixgoo_plugin_row_account_link( $links ) {
	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) ) {
		return $links;
	}
	$account = PixGoo_License::get_account_state();
	if ( '' === $account['url'] ) {
		return $links;
	}
	$links['pixgoo_account'] = '<a href="' . esc_url( $account['url'] ) . '">' . esc_html( $account['label'] ) . '</a>';
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'pixgoo_plugin_row_account_link' );

/**
 * Premium build: the site is connected but the license is not active (for example after "Deactivate License").
 * Show a clear notice with a button to the Account page so the license can be activated again.
 * Shown on the Dashboard, the Plugins list and WPCodely screens only.
 */
function pixgoo_license_inactive_notice() {
	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) || ! function_exists( 'get_current_screen' ) ) {
		return;
	}
	$screen = get_current_screen();
	$id     = ( $screen && ! empty( $screen->id ) ) ? (string) $screen->id : '';
	if ( 'dashboard' !== $id && 'plugins' !== $id && false === strpos( $id, 'pixgoo' ) ) {
		return;
	}

	$account = PixGoo_License::get_account_state();
	if ( ! $account['connected'] || $account['license_active'] || '' === $account['url'] ) {
		return;
	}

	echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'WPCodely: Your license is inactive.', 'wpcodely-image-optimizer' ) . '</strong> ';
	echo esc_html__( 'Please open your account settings to reactivate it.', 'wpcodely-image-optimizer' );
	echo ' <a class="button button-primary" style="margin-left:8px;" href="' . esc_url( $account['url'] ) . '">' . esc_html__( 'Manage account', 'wpcodely-image-optimizer' ) . '</a></p></div>';
}
add_action( 'admin_notices', 'pixgoo_license_inactive_notice' );

/**
 * Menu label of the Upgrade item: a crown icon + "Upgrade to Pro" text, centered. The full-width filled
 * background in the plugin's primary colour (#A61E69) is drawn by the CSS on the menu row
 * (see pixgoo_upgrade_menu_style). Pure inline SVG, so no extra request and no icon font is needed.
 *
 * @return string HTML (the WordPress menu prints the title as it is).
 */
function pixgoo_upgrade_menu_label() {
	$crown = '<svg class="pixgoo-upgrade-ico" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M2.5 7.2c-.3-.8.6-1.5 1.3-1l4.1 3 3.4-5.1c.4-.6 1.3-.6 1.7 0l3.4 5.1 4.1-3c.7-.5 1.6.2 1.3 1l-2.4 8.3c-.1.4-.5.7-.9.7H5.8c-.4 0-.8-.3-.9-.7L2.5 7.2z"/><rect x="5" y="18.2" width="14" height="2.3" rx="1.1"/></svg>';

	return '<span class="pixgoo-upgrade-pill">' . $crown . '<span class="pixgoo-upgrade-text">' . esc_html__( 'Upgrade to Pro', 'wpcodely-image-optimizer' ) . '</span></span>';
}

/**
 * "Upgrade" item in the WPCodely admin menu (not shown to Professional sites).
 */
function pixgoo_add_upgrade_menu_item() {
	global $submenu;

	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) || ! PixGoo_License::can_upgrade() ) {
		return;
	}
	if ( ! isset( $submenu['pixgoo'] ) ) {
		return;
	}

	add_submenu_page(
		'pixgoo',
		__( 'Upgrade to Pro', 'wpcodely-image-optimizer' ),
		pixgoo_upgrade_menu_label(),
		'manage_options',
		'pixgoo-upgrade-link',
		'pixgoo_render_upgrade_link_page'
	);
}
add_action( 'admin_menu', 'pixgoo_add_upgrade_menu_item', 99 );

/**
 * Keep the Upgrade item at the very bottom of the WPCodely menu.
 *
 * The Freemius SDK adds its "Account" item very late (priority 999999999), so the Upgrade item would end
 * up above it. This runs after everything else and moves Upgrade to the end of the list.
 */
function pixgoo_move_upgrade_menu_item_to_bottom() {
	global $submenu;

	if ( empty( $submenu['pixgoo'] ) || ! is_array( $submenu['pixgoo'] ) ) {
		return;
	}

	$upgrade_item = null;
	foreach ( $submenu['pixgoo'] as $key => $item ) {
		if ( isset( $item[2] ) && 'pixgoo-upgrade-link' === $item[2] ) {
			$upgrade_item = $item;
			unset( $submenu['pixgoo'][ $key ] );
			break;
		}
	}

	if ( null !== $upgrade_item ) {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Moves this plugin's own submenu item; this is the documented way to reorder a submenu.
		$submenu['pixgoo'][] = $upgrade_item; // Appended = last position.
	}
}
add_action( 'admin_menu', 'pixgoo_move_upgrade_menu_item_to_bottom', PHP_INT_MAX );

/**
 * Fallback page for the Upgrade menu item (only seen if the new-tab script did not run).
 */
function pixgoo_render_upgrade_link_page() {
	if ( ! class_exists( 'PixGoo_License' ) ) {
		return;
	}
	echo '<div class="wrap"><p><a href="' . esc_url( PixGoo_License::get_upgrade_url( 'admin_menu' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the WPCodely pricing page', 'wpcodely-image-optimizer' ) . '</a></p></div>';
}

/**
 * Style of the Upgrade menu item (full-width #A61E69 fill, centered white text).
 * Loaded on every admin screen because the WordPress menu is visible everywhere.
 */
function pixgoo_upgrade_menu_style() {
	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) || ! PixGoo_License::can_upgrade() ) {
		return;
	}

	$css = '
#adminmenu .wp-submenu li.pixgoo-upgrade-li,
#adminmenu .wp-submenu li:has(.pixgoo-upgrade-pill){padding:0;margin-top:8px;}
#adminmenu .wp-submenu li.pixgoo-upgrade-li a,
#adminmenu .wp-submenu li a:has(.pixgoo-upgrade-pill){display:block;padding:8px 12px;margin:0;background:#A61E69;color:#fff;text-align:center;border-radius:0;transition:background-color .15s ease;}
#adminmenu .pixgoo-upgrade-pill{display:flex;align-items:center;justify-content:center;gap:6px;color:#fff;font-weight:600;font-size:13px;line-height:1.4;text-align:center;}
#adminmenu .pixgoo-upgrade-pill svg{flex:0 0 auto;display:block;color:#fff;}
#adminmenu .wp-submenu li.pixgoo-upgrade-li a:hover,
#adminmenu .wp-submenu li.pixgoo-upgrade-li a:focus,
#adminmenu .wp-submenu li a:has(.pixgoo-upgrade-pill):hover,
#adminmenu .wp-submenu li a:has(.pixgoo-upgrade-pill):focus{background:#8F1B5A;color:#fff;box-shadow:none;}
';

	// Handle without a file: only carries the small inline style.
	wp_register_style( 'pixgoo-upgrade-menu', false, array(), PIXGOO_VERSION );
	wp_enqueue_style( 'pixgoo-upgrade-menu' );
	wp_add_inline_style( 'pixgoo-upgrade-menu', $css );
}
add_action( 'admin_enqueue_scripts', 'pixgoo_upgrade_menu_style', 99 );

/**
 * Make the menu item open the pricing page in a new tab.
 */
function pixgoo_upgrade_menu_new_tab_script() {
	if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'PixGoo_License' ) || ! PixGoo_License::can_upgrade() ) {
		return;
	}

	$url = PixGoo_License::get_upgrade_url( 'admin_menu' );

	// Handle without a file: only carries the small inline script below (printed in the footer).
	wp_register_script( 'pixgoo-upgrade-menu', false, array(), PIXGOO_VERSION, true );
	wp_enqueue_script( 'pixgoo-upgrade-menu' );
	wp_add_inline_script(
		'pixgoo-upgrade-menu',
		'(function(){var a=document.querySelector(\'#adminmenu a[href$="page=pixgoo-upgrade-link"]\');if(a){a.href=' . wp_json_encode( $url ) . ';a.target="_blank";a.rel="noopener noreferrer";if(a.parentNode){a.parentNode.classList.add("pixgoo-upgrade-li");}}})();'
	);
}
add_action( 'admin_enqueue_scripts', 'pixgoo_upgrade_menu_new_tab_script', 99 );