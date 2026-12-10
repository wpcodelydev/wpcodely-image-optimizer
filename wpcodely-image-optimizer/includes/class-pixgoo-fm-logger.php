<?php
/**
 * WPCodely File Manager Audit Logger Class
 *
 * Provides dedicated event logging and query functionality for File Manager activities,
 * seamlessly integrating with the core database-backed PixGoo_Logger engine.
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

require_once __DIR__ . '/class-pixgoo-logger.php';

/**
 * Class PixGoo_FM_Logger
 */
class PixGoo_FM_Logger {

	/**
	 * Log source constant.
	 */
	public const LOG_SOURCE = 'File Manager';

	/**
	 * Cron hook that sends the grouped activity email, and the option that holds the waiting events.
	 */
	public const NOTIFY_HOOK         = 'pixgoo_fm_send_activity_digest';
	public const NOTIFY_QUEUE_OPTION = 'pixgoo_fm_notify_queue';

	/**
	 * Counts how many times in a row the digest e-mail could not be sent (reset after a successful send).
	 */
	public const NOTIFY_RETRY_OPTION = 'pixgoo_fm_notify_retries';

	/**
	 * When wp_mail() fails the events stay queued and the digest is tried again after this many seconds,
	 * at most NOTIFY_MAX_RETRIES times in a row. After that the events wait for the next digest.
	 */
	private const NOTIFY_RETRY_DELAY = HOUR_IN_SECONDS;
	private const NOTIFY_MAX_RETRIES = 6;

	/**
	 * Seconds to wait after the first action, so all actions of a day become one email (one email per day).
	 */
	private const NOTIFY_DELAY = DAY_IN_SECONDS;

	/**
	 * Most events kept for one email; older ones are dropped (every action is still in the File Manager log).
	 * Raised because one email now covers a whole day.
	 */
	private const NOTIFY_MAX_QUEUE = 1000;

	/**
	 * Option that holds the latest File Manager events shown in the Dashboard notification bell.
	 */
	public const BELL_OPTION = 'pixgoo_bell_events';

	/**
	 * Most events kept for the bell, how long (seconds) an event stays in it, and the window (seconds)
	 * in which repeated blocked attempts of one user become ONE bell entry.
	 */
	private const BELL_MAX_EVENTS    = 50;
	private const BELL_EVENT_TTL     = 7 * DAY_IN_SECONDS;
	private const BELL_DENIED_WINDOW = 600;

	/**
	 * Logged action => [ bell kind, severity ]. Only events an administrator should notice are listed:
	 * deletes, extracting archives and access-rule changes. Blocked attempts ("*_denied") are handled separately.
	 */
	private const BELL_ACTIONS = array(
		'delete'                   => array( 'delete', 'warning' ),
		'permanent_delete'         => array( 'delete', 'warning' ),
		'empty_trash'              => array( 'delete', 'warning' ),
		'unzip'                    => array( 'unzip', 'info' ),
		'unzip_replace'            => array( 'unzip', 'warning' ),
		'acl_save_rule'            => array( 'acl', 'warning' ),
		'acl_delete_rule'          => array( 'acl', 'warning' ),
		'restrictions_save_rule'   => array( 'acl', 'warning' ),
		'restrictions_delete_rule' => array( 'acl', 'warning' ),
	);

	/**
	 * Logged action => [ notification kind, setting that switches the email on ].
	 */
	private const NOTIFY_ACTIONS = array(
		'upload'           => array( 'upload', 'fileManagerNotifyOnUpload' ),
		'upload_chunked'   => array( 'upload', 'fileManagerNotifyOnUpload' ),
		'download'         => array( 'download', 'fileManagerNotifyOnDownload' ),
		'download_temp'    => array( 'download', 'fileManagerNotifyOnDownload' ),
		'write_file'       => array( 'edit', 'fileManagerNotifyOnEdit' ),

		// Changes to existing files: one switch ("Email me when files are deleted, renamed, moved or extracted").
		'delete'           => array( 'delete', 'fileManagerNotifyOnChanges' ),
		'delete_bg_queued' => array( 'delete', 'fileManagerNotifyOnChanges' ),
		'permanent_delete' => array( 'delete', 'fileManagerNotifyOnChanges' ),
		'empty_trash'      => array( 'delete', 'fileManagerNotifyOnChanges' ),
		'rename'           => array( 'rename', 'fileManagerNotifyOnChanges' ),
		'move'             => array( 'move', 'fileManagerNotifyOnChanges' ),
		'move_bg_queued'   => array( 'move', 'fileManagerNotifyOnChanges' ),
		'unzip'            => array( 'unzip', 'fileManagerNotifyOnChanges' ),
	);

	/**
	 * Log a File Manager user action.
	 *
	 * @param string   $action   Action type (create, delete, rename, move, copy, read_file, write_file, upload, download, zip, unzip).
	 * @param string   $path     Affected file or directory path.
	 * @param int|null $user_id  Optional user ID. Defaults to current logged in user.
	 * @param array    $extra    Optional extra context data to store in details.
	 * @return int|false Inserted log record ID or false on failure.
	 */
	public static function log( string $action, string $path, ?int $user_id = null, array $extra = array() ) {
		if ( empty( $user_id ) && function_exists( 'get_current_user_id' ) ) {
			$user_id = get_current_user_id();
		}

		$user_login = 'system';
		if ( ! empty( $user_id ) && function_exists( 'get_userdata' ) ) {
			$userdata = get_userdata( (int) $user_id );
			if ( $userdata ) {
				$user_login = $userdata->user_login;
			}
		}

		$client_ip = PixGoo_Logger::get_client_ip();
		$action    = strtolower( trim( $action ) );
		$level     = in_array( $action, array( 'delete', 'write_file', 'unzip' ), true ) ? PixGoo_Logger::LEVEL_WARNING : PixGoo_Logger::LEVEL_INFO;

		$message = sprintf( '[File Manager] %s: %s', strtoupper( $action ), $path );

		$details_payload = array_merge(
			array(
				'fm_action' => $action,
				'path'      => $path,
				'ip'        => $client_ip,
				'timestamp' => current_time( 'mysql' ),
			),
			$extra
		);

		$args = array(
			'type'       => 'File',
			'source'     => self::LOG_SOURCE,
			'details'    => $details_payload,
			'user_id'    => $user_id ?: 0,
			'user_login' => $user_login,
			'user_ip'    => $client_ip,
		);

		$log_id = PixGoo_Logger::log( $level, $message, $args );

		self::maybe_queue_notification( $action, $path, (string) $user_login, (string) $client_ip, (int) $user_id );
		self::maybe_record_bell_event( $action, $path, (int) $user_id, (string) $user_login, $extra );

		return $log_id;
	}

	/**
	 * Remember an upload/download/edit for the grouped email, when that email is switched on.
	 * Logging is never affected by anything that goes wrong here.
	 *
	 * @param string $action     Logged action name.
	 * @param string $path       Affected path.
	 * @param string $user_login User who did it.
	 * @param string $ip         Client IP address.
	 * @return void
	 */
	private static function maybe_queue_notification( string $action, string $path, string $user_login, string $ip, int $user_id = 0 ): void {
		if ( ! isset( self::NOTIFY_ACTIONS[ $action ] ) || ! class_exists( 'PixGoo_Settings' ) ) {
			return;
		}

		try {
			list( $kind, $setting_key ) = self::NOTIFY_ACTIONS[ $action ];

			$settings = PixGoo_Settings::instance()->get_settings();
			if ( empty( $settings['enablePlugin'] ) || empty( $settings[ $setting_key ] ) ) {
				return;
			}

			// Nobody needs an e-mail about their own download: skip it when the person who downloaded
			// is the person who receives the e-mail. Downloads by anybody else are still reported.
			if ( 'download' === $kind && $user_id > 0 ) {
				$recipient = ! empty( $settings['notificationEmail'] ) ? sanitize_email( (string) $settings['notificationEmail'] ) : (string) get_option( 'admin_email' );
				$actor     = get_userdata( $user_id );
				if ( $actor && ! empty( $actor->user_email ) && '' !== $recipient && 0 === strcasecmp( (string) $actor->user_email, $recipient ) ) {
					return;
				}
			}

			$queue = get_option( self::NOTIFY_QUEUE_OPTION, array() );
			if ( ! is_array( $queue ) ) {
				$queue = array();
			}
			$queue[] = array(
				'time' => current_time( 'mysql' ),
				'kind' => $kind,
				'path' => $path,
				'user' => $user_login,
				'ip'   => $ip,
			);
			if ( count( $queue ) > self::NOTIFY_MAX_QUEUE ) {
				$queue = array_slice( $queue, -self::NOTIFY_MAX_QUEUE );
			}
			update_option( self::NOTIFY_QUEUE_OPTION, $queue, false );

			if ( ! wp_next_scheduled( self::NOTIFY_HOOK ) ) {
				wp_schedule_single_event( time() + self::NOTIFY_DELAY, self::NOTIFY_HOOK );
			}
		} catch ( \Throwable $e ) {
			// A notification problem must never break the File Manager.
			return;
		}
	}

	/**
	 * Cron callback: send ONE plain-text email that sums up the waiting File Manager events.
	 * Goes to Settings > General > Notification Email, or the WordPress admin email when that is empty.
	 *
	 * @return void
	 */
	public static function send_activity_digest(): void {
		$queue = get_option( self::NOTIFY_QUEUE_OPTION, array() );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			return;
		}
		$queued = count( $queue );

		// File Manager is off or the plugin is disabled: no activity e-mails, so the waiting events are dropped
		// (every action is still saved in the File Manager log).
		$settings = class_exists( 'PixGoo_Settings' ) ? PixGoo_Settings::instance()->get_settings() : array();
		if ( ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::file_manager_active__premium_only() ) || empty( $settings['enablePlugin'] ) ) {
			self::clear_notify_queue( $queued );
			return;
		}

		// No usable address: keep the events. They are sent with the next digest once the address is fixed.
		$to = ! empty( $settings['notificationEmail'] ) ? sanitize_email( (string) $settings['notificationEmail'] ) : (string) get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}

		$counts = array(
			'upload'   => 0,
			'download' => 0,
			'edit'     => 0,
			'delete'   => 0,
			'rename'   => 0,
			'move'     => 0,
			'unzip'    => 0,
		);
		$lines  = array();
		foreach ( $queue as $event ) {
			if ( ! is_array( $event ) || empty( $event['kind'] ) || ! isset( $counts[ $event['kind'] ] ) ) {
				continue;
			}
			++$counts[ $event['kind'] ];
			$lines[] = sprintf(
				'%s | %s | %s | %s | IP %s',
				(string) ( $event['time'] ?? '' ),
				strtoupper( (string) $event['kind'] ),
				(string) ( $event['user'] ?? '' ),
				(string) ( $event['path'] ?? '' ),
				(string) ( $event['ip'] ?? '' )
			);
		}
		$total = array_sum( $counts );
		if ( 0 === $total ) {
			self::clear_notify_queue( $queued );
			return;
		}

		$shown = array_slice( $lines, 0, 50 );
		$more  = count( $lines ) - count( $shown );

		$site_name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: 1: site name, 2: number of events */
			__( '[%1$s] File Manager activity: %2$d event(s)', 'wpcodely-image-optimizer' ),
			$site_name,
			$total
		);

		$message  = sprintf( __( 'File Manager activity on %s', 'wpcodely-image-optimizer' ), $site_name ) . "\n\n";
		$message .= sprintf(
			/* translators: 1: uploads, 2: downloads, 3: edits */
			__( 'Uploads: %1$d  |  Downloads: %2$d  |  Edits: %3$d', 'wpcodely-image-optimizer' ),
			$counts['upload'],
			$counts['download'],
			$counts['edit']
		) . "\n";
		if ( ( $counts['delete'] + $counts['rename'] + $counts['move'] + $counts['unzip'] ) > 0 ) {
			$message .= sprintf(
				/* translators: 1: deleted, 2: renamed, 3: moved, 4: extracted archives */
				__( 'Deleted: %1$d  |  Renamed: %2$d  |  Moved: %3$d  |  Extracted: %4$d', 'wpcodely-image-optimizer' ),
				$counts['delete'],
				$counts['rename'],
				$counts['move'],
				$counts['unzip']
			) . "\n";
		}
		$message .= "\n";
		$message .= implode( "\n", array_map( static function ( $line ) {
			return preg_replace( '/[\r\n]+/', ' ', $line );
		}, $shown ) ) . "\n";
		if ( $more > 0 ) {
			$message .= sprintf( __( '... and %d more.', 'wpcodely-image-optimizer' ), $more ) . "\n";
		}
		$message .= "\n" . __( 'Every action is also saved in the File Manager log.', 'wpcodely-image-optimizer' ) . "\n";

		$sent = PixGoo_Settings::send_plugin_mail( $to, $subject, $message );

		if ( $sent ) {
			// Only now are the reported events removed (events that arrived meanwhile stay for the next digest).
			self::clear_notify_queue( $queued );
			delete_option( self::NOTIFY_RETRY_OPTION );
			return;
		}

		// The e-mail could not be sent: the events stay queued and the digest is tried again later.
		$tries = (int) get_option( self::NOTIFY_RETRY_OPTION, 0 );
		if ( $tries < self::NOTIFY_MAX_RETRIES && ! wp_next_scheduled( self::NOTIFY_HOOK ) ) {
			update_option( self::NOTIFY_RETRY_OPTION, $tries + 1, false );
			wp_schedule_single_event( time() + self::NOTIFY_RETRY_DELAY, self::NOTIFY_HOOK );
		}
	}

	/**
	 * Remove the first $count events from the digest queue (the ones that were just reported or dropped).
	 * Events that were added in the meantime stay, and get a new digest scheduled.
	 *
	 * @param int $count Number of events at the start of the queue to remove.
	 * @return void
	 */
	private static function clear_notify_queue( int $count ): void {
		$current = get_option( self::NOTIFY_QUEUE_OPTION, array() );
		if ( ! is_array( $current ) ) {
			delete_option( self::NOTIFY_QUEUE_OPTION );
			return;
		}
		$rest = array_slice( array_values( $current ), max( 0, $count ) );
		if ( empty( $rest ) ) {
			delete_option( self::NOTIFY_QUEUE_OPTION );
			return;
		}
		update_option( self::NOTIFY_QUEUE_OPTION, $rest, false );
		if ( ! wp_next_scheduled( self::NOTIFY_HOOK ) ) {
			wp_schedule_single_event( time() + self::NOTIFY_DELAY, self::NOTIFY_HOOK );
		}
	}

	/**
	 * Remember an important File Manager event for the Dashboard notification bell.
	 * Only while the File Manager is active (Professional plan + switched ON). Logging is never affected
	 * by anything that goes wrong here.
	 *
	 * @param string $action     Logged action name.
	 * @param string $path       Affected path or short description.
	 * @param int    $user_id    User who did it.
	 * @param string $user_login Login name of that user.
	 * @param array  $extra      Extra log context (item_count is used when present).
	 * @return void
	 */
	private static function maybe_record_bell_event( string $action, string $path, int $user_id, string $user_login, array $extra ): void {
		try {
			if ( '_denied' === substr( $action, -7 ) ) {
				$kind = 'denied';
				$sev  = 'warning';
			} elseif ( isset( self::BELL_ACTIONS[ $action ] ) ) {
				list( $kind, $sev ) = self::BELL_ACTIONS[ $action ];
			} else {
				return;
			}

			if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::file_manager_active__premium_only() ) {
				return;
			}

			$now        = time();
			$events     = self::read_bell_events();
			$detail     = self::bell_short_text( $path );
			$count      = isset( $extra['item_count'] ) ? max( 0, (int) $extra['item_count'] ) : 0;
			$last_index = count( $events ) - 1;
			$last       = $last_index >= 0 ? $events[ $last_index ] : null;
			$same_user  = is_array( $last ) && (int) ( $last['uid'] ?? 0 ) === $user_id;

			if ( 'denied' === $kind && $same_user && 'denied' === ( $last['kind'] ?? '' ) && ( $now - (int) ( $last['t'] ?? 0 ) ) < self::BELL_DENIED_WINDOW ) {
				// Repeated blocked attempts of the same user: one entry with a counter.
				$last['n']             = max( 1, (int) ( $last['n'] ?? 1 ) ) + 1;
				$last['t']             = $now;
				$last['detail']        = $detail;
				$last['id']            = 'denied-' . $user_id . '-' . (int) ( $last['ft'] ?? $now ) . '-' . $last['n'];
				$events[ $last_index ] = $last;
			} else {
				// "unzip" is followed by "unzip_replace" in the same request: keep only the more useful second entry.
				if ( 'unzip_replace' === $action && $same_user && 'unzip' === ( $last['kind'] ?? '' ) && ( $now - (int) ( $last['t'] ?? 0 ) ) <= 10 ) {
					array_pop( $events );
				}
				$events[] = array(
					'id'     => ( 'denied' === $kind ? 'denied-' . $user_id . '-' . $now . '-1' : 'ev-' . $now . '-' . wp_rand( 1000, 9999 ) ),
					't'      => $now,
					'ft'     => $now,
					'kind'   => $kind,
					'sev'    => $sev,
					'uid'    => $user_id,
					'user'   => $user_login,
					'detail' => $detail,
					'n'      => ( 'denied' === $kind ) ? 1 : $count,
				);
			}

			if ( count( $events ) > self::BELL_MAX_EVENTS ) {
				$events = array_slice( $events, -self::BELL_MAX_EVENTS );
			}
			update_option( self::BELL_OPTION, array_values( $events ), false );
		} catch ( \Throwable $e ) {
			// A bell problem must never break the File Manager.
			return;
		}
	}

	/**
	 * Stored bell events without the ones that are too old.
	 *
	 * @return array
	 */
	private static function read_bell_events(): array {
		$events = get_option( self::BELL_OPTION, array() );
		if ( ! is_array( $events ) ) {
			return array();
		}
		$cutoff = time() - self::BELL_EVENT_TTL;
		$clean  = array();
		foreach ( $events as $event ) {
			if ( is_array( $event ) && ! empty( $event['id'] ) && (int) ( $event['t'] ?? 0 ) >= $cutoff ) {
				$clean[] = $event;
			}
		}
		return $clean;
	}

	/**
	 * One-line, tag-free text of at most 120 characters for a bell entry.
	 *
	 * @param string $text Raw text (a path or a short description).
	 * @return string
	 */
	private static function bell_short_text( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text ) > 120 ) {
				$text = mb_substr( $text, 0, 117 ) . '...';
			}
		} elseif ( strlen( $text ) > 120 ) {
			$text = substr( $text, 0, 117 ) . '...';
		}
		return $text;
	}

	/**
	 * File Manager entries for the Dashboard notification bell (newest first).
	 *
	 * Nothing is returned unless the File Manager is active (Professional plan + switched ON).
	 * Administrators see everything. Other File Manager users only see the deletes, archive extractions
	 * and background jobs they started themselves, never blocked attempts or access-rule changes.
	 *
	 * @param int  $user_id  Current user.
	 * @param bool $is_admin Whether the current user is an Administrator.
	 * @return array[] Items with id, severity, kind, title, detail, target, ts.
	 */
	public static function get_bell_items( int $user_id, bool $is_admin ): array {
		if ( class_exists( 'PixGoo_License' ) && ! PixGoo_License::file_manager_active__premium_only() ) {
			return array();
		}

		$items = array();
		foreach ( array_reverse( self::read_bell_events() ) as $event ) {
			$kind = (string) ( $event['kind'] ?? '' );
			if ( in_array( $kind, array( 'denied', 'acl' ), true ) ) {
				if ( ! $is_admin ) {
					continue;
				}
			} elseif ( ! $is_admin && (int) ( $event['uid'] ?? 0 ) !== $user_id ) {
				continue;
			}
			$item = self::format_bell_event( $event );
			if ( null !== $item ) {
				$items[] = $item;
			}
			if ( count( $items ) >= 15 ) {
				break;
			}
		}

		return array_merge( $items, self::get_bell_job_items( $user_id, $is_admin ) );
	}

	/**
	 * Turn one stored event into a bell item.
	 *
	 * @param array $event Stored event.
	 * @return array|null
	 */
	private static function format_bell_event( array $event ): ?array {
		$kind   = (string) ( $event['kind'] ?? '' );
		$user   = (string) ( $event['user'] ?? '' );
		$detail = (string) ( $event['detail'] ?? '' );
		$n      = max( 0, (int) ( $event['n'] ?? 0 ) );
		$sev    = ( 'info' === ( $event['sev'] ?? '' ) ) ? 'info' : 'warning';
		$by     = '' !== $user
			/* translators: %s: user name */
			? sprintf( __( 'By %s.', 'wpcodely-image-optimizer' ), $user )
			: '';

		switch ( $kind ) {
			case 'denied':
				$title = sprintf(
					/* translators: %d: number of blocked attempts */
					_n( '%d blocked File Manager attempt', '%d blocked File Manager attempts', max( 1, $n ), 'wpcodely-image-optimizer' ),
					max( 1, $n )
				);
				$text = sprintf(
					/* translators: 1: user name, 2: path or action */
					__( '%1$s tried an action without permission. Last: %2$s', 'wpcodely-image-optimizer' ),
					'' !== $user ? $user : __( 'A user', 'wpcodely-image-optimizer' ),
					$detail
				);
				$sev  = ( $n >= 5 ) ? 'error' : 'warning';
				$type = 'security';
				break;

			case 'acl':
				$title = __( 'File Manager access rules changed', 'wpcodely-image-optimizer' );
				$text  = trim( $by . ' ' . $detail );
				$type  = 'security';
				break;

			case 'delete':
				$title = ( $n > 0 )
					? sprintf(
						/* translators: %d: number of deleted items */
						_n( '%d item deleted in File Manager', '%d items deleted in File Manager', $n, 'wpcodely-image-optimizer' ),
						$n
					)
					: __( 'Items deleted in File Manager', 'wpcodely-image-optimizer' );
				$text = trim( $by . ' ' . $detail );
				$type = 'file';
				break;

			case 'unzip':
				$title = ( 'warning' === $sev )
					? __( 'Archive extracted, existing files were replaced', 'wpcodely-image-optimizer' )
					: __( 'Archive extracted in File Manager', 'wpcodely-image-optimizer' );
				$text  = trim( $by . ' ' . $detail );
				$type  = 'file';
				break;

			default:
				return null;
		}

		return array(
			'id'       => (string) ( $event['id'] ?? '' ),
			'severity' => $sev,
			'kind'     => $type,
			'title'    => $title,
			'detail'   => $text,
			'target'   => 'wp_file_manager',
			'ts'       => (int) ( $event['t'] ?? 0 ),
		);
	}

	/**
	 * Finished background jobs (delete, move, copy, zip) of the last 2 days as bell items.
	 * Read-only: the job table is never changed here.
	 *
	 * @param int  $user_id  Current user.
	 * @param bool $is_admin Whether the current user is an Administrator (sees every user's jobs).
	 * @return array[]
	 */
	private static function get_bell_job_items( int $user_id, bool $is_admin ): array {
		if ( ! class_exists( 'PixGoo_FM_Background_Jobs' ) ) {
			return array();
		}

		global $wpdb;
		$table = $wpdb->prefix . PixGoo_FM_Background_Jobs::TABLE_NAME;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks that the plugin's own table exists.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 2 * DAY_IN_SECONDS ) );
		if ( $is_admin ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
			$sql = $wpdb->prepare( "SELECT id, job_type, status, total_items, updated_at FROM {$table} WHERE status IN ('complete', 'complete_with_errors', 'failed', 'failed_permission') AND updated_at >= %s ORDER BY updated_at DESC LIMIT 5", $cutoff );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and cannot be a placeholder; no user input.
			$sql = $wpdb->prepare( "SELECT id, job_type, status, total_items, updated_at FROM {$table} WHERE status IN ('complete', 'complete_with_errors', 'failed', 'failed_permission') AND updated_at >= %s AND created_by = %d ORDER BY updated_at DESC LIMIT 5", $cutoff, $user_id );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Live job state: a cached result would show stale jobs.
		$rows = $wpdb->get_results( $sql );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$labels = array(
			'delete' => __( 'delete', 'wpcodely-image-optimizer' ),
			'move'   => __( 'move', 'wpcodely-image-optimizer' ),
			'copy'   => __( 'copy', 'wpcodely-image-optimizer' ),
			'zip'    => __( 'zip', 'wpcodely-image-optimizer' ),
		);

		$items = array();
		foreach ( $rows as $row ) {
			$label = isset( $labels[ $row->job_type ] ) ? $labels[ $row->job_type ] : __( 'background', 'wpcodely-image-optimizer' );
			$total = (int) $row->total_items;

			if ( 'complete' === $row->status ) {
				$severity = 'success';
				/* translators: %s: job type, e.g. delete, move, copy, zip */
				$title = sprintf( __( 'File Manager %s job finished', 'wpcodely-image-optimizer' ), $label );
			} elseif ( 'complete_with_errors' === $row->status ) {
				$severity = 'warning';
				/* translators: %s: job type, e.g. delete, move, copy, zip */
				$title = sprintf( __( 'File Manager %s job finished with errors', 'wpcodely-image-optimizer' ), $label );
			} else {
				$severity = 'error';
				/* translators: %s: job type, e.g. delete, move, copy, zip */
				$title = sprintf( __( 'File Manager %s job failed', 'wpcodely-image-optimizer' ), $label );
			}

			$detail = sprintf(
				/* translators: 1: job number, 2: number of items */
				_n( 'Job #%1$d, %2$d item.', 'Job #%1$d, %2$d items.', max( 1, $total ), 'wpcodely-image-optimizer' ),
				(int) $row->id,
				$total
			);
			if ( 'success' !== $severity ) {
				$detail .= ' ' . __( 'Open the File Manager to see what happened.', 'wpcodely-image-optimizer' );
			}

			$items[] = array(
				'id'       => 'fmjob-' . (int) $row->id . '-' . $row->status,
				'severity' => $severity,
				'kind'     => 'file',
				'title'    => $title,
				'detail'   => $detail,
				'target'   => 'wp_file_manager',
				'ts'       => (int) strtotime( $row->updated_at . ' UTC' ),
			);
		}

		return $items;
	}

	/**
	 * Query File Manager audit log entries with pagination and optional filters.
	 *
	 * @param int         $page          Page number (1-based).
	 * @param int         $per_page      Items per page.
	 * @param string|null $filter_action Optional action type filter (e.g. 'delete', 'upload').
	 * @param array       $filters       Additional filters (user, date_start, date_end, search).
	 * @return array Array containing items, total, page, per_page, total_pages.
	 */
	public static function get_logs( int $page = 1, int $per_page = 20, ?string $filter_action = null, array $filters = array() ): array {
		global $wpdb;

		PixGoo_Logger::ensure_table_exists();
		$table_name = PixGoo_Logger::get_table_name();

		$page     = max( 1, $page );
		$per_page = max( 1, min( 500, $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_clauses = array( 'source = %s' );
		$where_values  = array( self::LOG_SOURCE );

		// Action filter
		if ( ! empty( $filter_action ) && 'all' !== strtolower( $filter_action ) ) {
			$clean_action    = strtolower( trim( $filter_action ) );
			$where_clauses[] = '(message LIKE %s OR details LIKE %s)';
			$where_values[]  = '%' . $wpdb->esc_like( '[' . strtoupper( $clean_action ) . ']' ) . '%';
			$where_values[]  = '%' . $wpdb->esc_like( '"fm_action":"' . $clean_action . '"' ) . '%';
		}

		// User filter (user_login or user_id)
		if ( ! empty( $filters['user'] ) && 'all' !== strtolower( (string) $filters['user'] ) ) {
			$user_val = trim( (string) $filters['user'] );
			if ( is_numeric( $user_val ) ) {
				$where_clauses[] = '(user_id = %d OR user_login = %s)';
				$where_values[]  = (int) $user_val;
				$where_values[]  = $user_val;
			} else {
				$where_clauses[] = 'user_login LIKE %s';
				$where_values[]  = '%' . $wpdb->esc_like( $user_val ) . '%';
			}
		}

		// Date Range Filters
		if ( ! empty( $filters['date_start'] ) ) {
			$where_clauses[] = 'timestamp >= %s';
			$where_values[]  = gmdate( 'Y-m-d 00:00:00', strtotime( (string) $filters['date_start'] ) );
		}
		if ( ! empty( $filters['date_end'] ) ) {
			$where_clauses[] = 'timestamp <= %s';
			$where_values[]  = gmdate( 'Y-m-d 23:59:59', strtotime( (string) $filters['date_end'] ) );
		}

		// Text Search Filter (message, details, user_ip)
		if ( ! empty( $filters['search'] ) ) {
			$search_like     = '%' . $wpdb->esc_like( trim( (string) $filters['search'] ) ) . '%';
			$where_clauses[] = '(message LIKE %s OR details LIKE %s OR user_ip LIKE %s)';
			$where_values[]  = $search_like;
			$where_values[]  = $search_like;
			$where_values[]  = $search_like;
		}

		$where_sql = implode( ' AND ', $where_clauses );

		// Count total records
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated dynamically and every value is bound through $wpdb->prepare() as an array; no user input is concatenated.
		$count_sql = $wpdb->prepare( "SELECT COUNT(id) FROM {$table_name} WHERE {$where_sql}", $where_values );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		$total     = (int) $wpdb->get_var( $count_sql );

		// Fetch items
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are generated dynamically and every value is bound through $wpdb->prepare() as an array; no user input is concatenated.
		$query_sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
			"SELECT * FROM {$table_name} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d",
			array_merge( $where_values, array( $per_page, $offset ) )
		);

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Query text is fixed SQL plus the plugin's own escaped table names and %s/%d placeholders; all values are bound through $wpdb->prepare().
		$rows  = $wpdb->get_results( $query_sql );
		$items = array();

		if ( ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				$formatted = PixGoo_Logger::format_log_item( $row );
				
				// Extract fm_action and path from details if present
				$fm_action = '';
				$path      = '';
				if ( ! empty( $row->details ) ) {
					$decoded = json_decode( $row->details, true );
					if ( is_array( $decoded ) ) {
						if ( isset( $decoded['fm_action'] ) ) {
							$fm_action = (string) $decoded['fm_action'];
						}
						if ( isset( $decoded['path'] ) ) {
							$path = (string) $decoded['path'];
						}
					}
				}

				$formatted['fm_action'] = $fm_action;
				$formatted['path']      = $path;
				$items[]                = $formatted;
			}
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
		);
	}
}
