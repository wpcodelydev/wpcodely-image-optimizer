<?php
/**
 * AJAX controller for the Dashboard notification bell.
 *
 * Returns the notifications the server knows about (scheduled tasks running late, uploads folder not
 * writable, finished or failed image optimization, Trash auto-delete, and - only while the File Manager is
 * active - important File Manager events). The browser shows them in the bell next to the scan, account and
 * quota notices it already builds itself.
 *
 * Security model:
 * - A valid nonce is required (same nonce as the rest of the admin screens).
 * - Every group of notifications has its own permission check, so a user only receives what they may open
 *   anyway. A user who may open nothing of the plugin gets a 403.
 * - Read-only: nothing is changed in the database except a short-lived cache of one count.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Ajax_Notifications extends PixGoo_Ajax_Base {

	/**
	 * Cache key of the "Trash items about to expire" count (10 minutes).
	 */
	const TRASH_SOON_TRANSIENT = 'pixgoo_bell_trash_soon';

	/**
	 * Option written by the Trash auto-delete: [ first => timestamp, time => timestamp, count => int ].
	 */
	const LAST_PURGE_OPTION = 'pixgoo_last_trash_purge';

	/**
	 * User meta: ids of the notifications this user has already read (kept on the server, so the
	 * read/unread state is the same in every browser and on every device).
	 */
	const READ_META_KEY = 'pixgoo_bell_read';

	/**
	 * Most read ids kept per user (the oldest are dropped).
	 */
	const READ_META_MAX = 300;

	/**
	 * Constructor. Register the AJAX action.
	 */
	public function __construct() {
		add_action( 'wp_ajax_pixgoo_get_notifications', array( $this, 'get_notifications' ) );
		add_action( 'wp_ajax_pixgoo_bell_mark_read', array( $this, 'mark_read' ) );
	}

	/**
	 * Handler: pixgoo_get_notifications.
	 *
	 * @return void
	 */
	public function get_notifications() {
		check_ajax_referer( 'pixgoo_admin_nonce', 'nonce' );

		$user_id   = get_current_user_id();
		$has_perms = class_exists( 'PixGoo_Permissions' );
		$is_admin  = $has_perms ? PixGoo_Permissions::is_administrator() : current_user_can( 'manage_options' );
		$can_dash  = $has_perms ? PixGoo_Permissions::can( 'dashboard' ) : $is_admin;
		$can_optim = $has_perms ? PixGoo_Permissions::can( 'optimization' ) : $is_admin;
		$can_trash = $has_perms ? PixGoo_Permissions::can( 'trash_view' ) : $is_admin;
		$fm_user   = class_exists( 'PixGoo_FM_Security' ) && PixGoo_FM_Security::can_user_manage();

		if ( ! $can_dash && ! $fm_user && ! $is_admin ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$items = array();

		if ( $is_admin ) {
			$items = array_merge( $items, $this->get_system_items() );
		}
		if ( $can_optim ) {
			$items = array_merge( $items, $this->get_optimization_items() );
		}
		if ( $can_trash ) {
			$items = array_merge( $items, $this->get_trash_items() );
		}
		if ( $fm_user && class_exists( 'PixGoo_FM_Logger' ) && method_exists( 'PixGoo_FM_Logger', 'get_bell_items' ) ) {
			$items = array_merge( $items, PixGoo_FM_Logger::get_bell_items( (int) $user_id, (bool) $is_admin ) );
		}

		// Most urgent first, then newest first.
		$rank = array(
			'error'   => 0,
			'warning' => 1,
			'info'    => 2,
			'success' => 3,
		);
		usort(
			$items,
			static function ( $a, $b ) use ( $rank ) {
				$ra = isset( $rank[ $a['severity'] ] ) ? $rank[ $a['severity'] ] : 2;
				$rb = isset( $rank[ $b['severity'] ] ) ? $rank[ $b['severity'] ] : 2;
				if ( $ra !== $rb ) {
					return $ra <=> $rb;
				}
				return (int) $b['ts'] <=> (int) $a['ts'];
			}
		);

		wp_send_json_success(
			array(
				'items'    => array_slice( array_values( $items ), 0, 30 ),
				'read_ids' => $this->get_read_ids( (int) $user_id ),
			)
		);
	}

	/**
	 * Handler: pixgoo_bell_mark_read. Saves which notifications the current user has read.
	 * Expects "ids": a JSON array of notification ids (at most 100 per request).
	 *
	 * @return void
	 */
	public function mark_read() {
		check_ajax_referer( 'pixgoo_admin_nonce', 'nonce' );

		if ( ! $this->user_can_use_bell() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$ids = PixGoo_Request::json_post( 'ids' );
		if ( ! is_array( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'wpcodely-image-optimizer' ) ), 400 );
		}

		$clean = array();
		foreach ( array_slice( $ids, 0, 100 ) as $id ) {
			if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9._:\-]{1,120}$/', $id ) ) {
				$clean[] = $id;
			}
		}

		$user_id = get_current_user_id();
		$merged  = array_values( array_unique( array_merge( $this->get_read_ids( (int) $user_id ), $clean ) ) );
		if ( count( $merged ) > self::READ_META_MAX ) {
			$merged = array_slice( $merged, -self::READ_META_MAX );
		}
		update_user_meta( $user_id, self::READ_META_KEY, $merged );

		wp_send_json_success( array( 'read_ids' => $merged ) );
	}

	/**
	 * Notification ids the user has already read.
	 *
	 * @param int $user_id User id.
	 * @return string[]
	 */
	private function get_read_ids( $user_id ) {
		$ids = get_user_meta( (int) $user_id, self::READ_META_KEY, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_filter( $ids, 'is_string' ) );
	}

	/**
	 * Whether the current user may use the bell at all (same rule as get_notifications()).
	 *
	 * @return bool
	 */
	private function user_can_use_bell() {
		$has_perms = class_exists( 'PixGoo_Permissions' );
		$is_admin  = $has_perms ? PixGoo_Permissions::is_administrator() : current_user_can( 'manage_options' );
		$can_dash  = $has_perms ? PixGoo_Permissions::can( 'dashboard' ) : $is_admin;
		$fm_user   = class_exists( 'PixGoo_FM_Security' ) && PixGoo_FM_Security::can_user_manage();

		return $is_admin || $can_dash || $fm_user;
	}

	/**
	 * Build one notification array in the shape the React bell expects.
	 *
	 * @param string $id       Stable id (changes when the situation is new).
	 * @param string $severity error | warning | info | success.
	 * @param string $kind     Icon group: system | optimize | trash | file | security.
	 * @param string $title    Short title.
	 * @param string $detail   One or two sentences.
	 * @param string $target   App page to open on click.
	 * @param int    $ts       Unix time of the event (0 = unknown).
	 * @return array
	 */
	private function make_item( $id, $severity, $kind, $title, $detail, $target, $ts = 0 ) {
		return array(
			'id'       => (string) $id,
			'severity' => (string) $severity,
			'kind'     => (string) $kind,
			'title'    => (string) $title,
			'detail'   => (string) $detail,
			'target'   => (string) $target,
			'ts'       => (int) $ts,
		);
	}

	/**
	 * Site health notices (Administrators only).
	 *
	 * @return array[]
	 */
	private function get_system_items() {
		$items = array();

		// 1) Scheduled tasks are running late. Works for WP-Cron AND for a server cron job: it only looks at
		// whether the daily task is overdue, so a site with a correct server cron never gets a false alarm.
		$next = wp_next_scheduled( 'pixgoo_daily_trash_purge' );
		if ( $next && (int) $next < ( time() - ( 3 * HOUR_IN_SECONDS ) ) ) {
			$detail = __( 'Scheduled scans, Trash auto-delete and cleanup tasks are running late. Check that WP-Cron can run, or that a server cron job calls wp-cron.php.', 'wpcodely-image-optimizer' );
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				$detail = __( 'WP-Cron is switched off on this site, and the scheduled tasks are running late. Make sure a server cron job calls wp-cron.php regularly.', 'wpcodely-image-optimizer' );
			}
			$items[] = $this->make_item(
				'cron-late-' . (int) floor( (int) $next / DAY_IN_SECONDS ),
				'warning',
				'system',
				__( 'Scheduled tasks are not running on time', 'wpcodely-image-optimizer' ),
				$detail,
				'scheduled_actions',
				(int) $next
			);
		}

		// 2) The uploads folder cannot be written.
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) || ! wp_is_writable( $upload['basedir'] ) ) {
			$items[] = $this->make_item(
				'uploads-not-writable',
				'error',
				'system',
				__( 'The uploads folder is not writable', 'wpcodely-image-optimizer' ),
				__( 'WPCodely cannot save backups, Trash files or optimized images until WordPress can write to the uploads folder. Ask your host to fix the folder permissions.', 'wpcodely-image-optimizer' ),
				'settings',
				0
			);
		}

		return $items;
	}

	/**
	 * Result of the latest image optimization run.
	 *
	 * @return array[]
	 */
	private function get_optimization_items() {
		if ( ! class_exists( 'PixGoo_Optimization_Queue' ) || ! method_exists( 'PixGoo_Optimization_Queue', 'get_status_counts' ) ) {
			return array();
		}

		try {
			$q = PixGoo_Optimization_Queue::get_status_counts();
		} catch ( \Throwable $e ) {
			return array();
		}
		if ( ! is_array( $q ) || ! empty( $q['is_running'] ) || empty( $q['total'] ) ) {
			return array();
		}

		$finished = isset( $q['finished_at'] ) ? (int) $q['finished_at'] : 0;
		if ( $finished <= 0 || ( time() - $finished ) > ( 3 * DAY_IN_SECONDS ) ) {
			return array();
		}

		$id        = 'optimize-run-' . $finished;
		$failed    = isset( $q['failed'] ) ? (int) $q['failed'] : 0;
		$optimized = isset( $q['optimized'] ) ? (int) $q['optimized'] : 0;
		$saved     = isset( $q['bytes_saved'] ) ? (int) $q['bytes_saved'] : 0;

		if ( $failed > 0 ) {
			return array(
				$this->make_item(
					$id,
					'error',
					'optimize',
					sprintf(
						/* translators: %d: number of images */
						_n( '%d image could not be optimized', '%d images could not be optimized', $failed, 'wpcodely-image-optimizer' ),
						$failed
					),
					sprintf(
						/* translators: %d: number of images that were optimized */
						_n( '%d image was optimized. Open Image Optimization to see the reasons for the others.', '%d images were optimized. Open Image Optimization to see the reasons for the others.', $optimized, 'wpcodely-image-optimizer' ),
						$optimized
					),
					'image_optimization',
					$finished
				),
			);
		}

		if ( ! empty( $q['stop_message'] ) ) {
			return array(
				$this->make_item(
					$id,
					'warning',
					'optimize',
					__( 'Image optimization stopped', 'wpcodely-image-optimizer' ),
					wp_strip_all_tags( (string) $q['stop_message'] ),
					'image_optimization',
					$finished
				),
			);
		}

		if ( $optimized > 0 ) {
			$size_text = $saved > 0 ? size_format( $saved ) : false;
			return array(
				$this->make_item(
					$id,
					'success',
					'optimize',
					__( 'Image optimization finished', 'wpcodely-image-optimizer' ),
					$size_text
						? sprintf(
							/* translators: 1: number of images, 2: saved space, e.g. 2.4 MB */
							_n( '%1$d image optimized, %2$s saved.', '%1$d images optimized, %2$s saved.', $optimized, 'wpcodely-image-optimizer' ),
							$optimized,
							$size_text
						)
						: sprintf(
							/* translators: %d: number of images */
							_n( '%d image optimized.', '%d images optimized.', $optimized, 'wpcodely-image-optimizer' ),
							$optimized
						),
					'image_optimization',
					$finished
				),
			);
		}

		return array();
	}

	/**
	 * Trash notices: what the automatic delete removed, and what is about to be removed.
	 *
	 * @return array[]
	 */
	private function get_trash_items() {
		$items    = array();
		$settings = class_exists( 'PixGoo_Settings' ) ? PixGoo_Settings::instance()->get_settings() : array();
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		// Premium build only: the Trash auto-delete notices (scheduled auto-delete is a Business / Professional feature).
		// Freemius removes this block from the free zip.
		if ( pixgoo_fs()->is__premium_only() ) {
			$items = array_merge( $items, $this->get_trash_auto_delete_items__premium_only( $settings ) );
		}

		return $items;
	}

	/**
	 * Premium only. Trash notices for the scheduled auto-delete: what it removed, and what it will remove soon.
	 *
	 * @param array $settings Plugin settings.
	 * @return array[]
	 */
	private function get_trash_auto_delete_items__premium_only( $settings ) {
		$items = array();

		// 1) What the automatic delete removed (written by the daily purge).
		$last = get_option( self::LAST_PURGE_OPTION, array() );
		if ( is_array( $last ) && ! empty( $last['time'] ) && (int) ( $last['count'] ?? 0 ) > 0 && ( time() - (int) $last['time'] ) < ( 3 * DAY_IN_SECONDS ) ) {
			$count   = (int) $last['count'];
			$items[] = $this->make_item(
				'trash-purged-' . (int) ( $last['first'] ?? $last['time'] ),
				'info',
				'trash',
				sprintf(
					/* translators: %d: number of files */
					_n( '%d file was deleted from Trash automatically', '%d files were deleted from Trash automatically', $count, 'wpcodely-image-optimizer' ),
					$count
				),
				__( 'They reached the Trash retention period set in Settings.', 'wpcodely-image-optimizer' ),
				'trash',
				(int) $last['time']
			);
		}

		// 2) Files that the automatic delete will remove soon.
		$auto_on = ! empty( $settings['autoPurgeTrashEnabled'] )
			&& ( ! class_exists( 'PixGoo_License' ) || PixGoo_License::can_use__premium_only( 'trash_auto_purge' ) );
		if ( $auto_on ) {
			$retention = isset( $settings['retentionDays'] ) ? absint( $settings['retentionDays'] ) : 7;
			if ( $retention > 0 ) {
				$soon = $this->count_trash_expiring_soon__premium_only( $retention );
				if ( $soon > 0 ) {
					$items[] = $this->make_item(
						'trash-expiring-' . gmdate( 'Ymd' ),
						'warning',
						'trash',
						sprintf(
							/* translators: %d: number of files */
							_n( '%d file in Trash will be deleted soon', '%d files in Trash will be deleted soon', $soon, 'wpcodely-image-optimizer' ),
							$soon
						),
						__( 'They will be deleted permanently within about a day. Restore the ones you still need.', 'wpcodely-image-optimizer' ),
						'trash',
						time()
					);
				}
			}
		}

		return $items;
	}

	/**
	 * Premium only. Number of Trash files that reach the retention period within about a day.
	 * The result is cached for 10 minutes because this runs whenever the bell refreshes.
	 *
	 * @param int $retention Retention period in days (1 or more).
	 * @return int
	 */
	private function count_trash_expiring_soon__premium_only( $retention ) {
		$retention = max( 1, (int) $retention );
		$cached    = get_transient( self::TRASH_SOON_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['retention'], $cached['count'] ) && (int) $cached['retention'] === $retention ) {
			return (int) $cached['count'];
		}

		global $wpdb;
		// The trash date is stored in site time; compare it with the same format.
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - ( ( $retention - 1 ) * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached in a transient right below.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} t ON ( p.ID = t.post_id AND t.meta_key = '_pixgoo_trashed' AND t.meta_value = '1' )
				 INNER JOIN {$wpdb->postmeta} d ON ( p.ID = d.post_id AND d.meta_key = '_pixgoo_trashed_date' )
				 WHERE p.post_type = 'attachment' AND d.meta_value >= '1970-01-02' AND d.meta_value <= %s",
				$cutoff
			)
		);

		set_transient(
			self::TRASH_SOON_TRANSIENT,
			array(
				'retention' => $retention,
				'count'     => $count,
			),
			10 * MINUTE_IN_SECONDS
		);

		return $count;
	}
}