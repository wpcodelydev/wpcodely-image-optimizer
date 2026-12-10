<?php
/**
 * WPCodely File Manager Access Control List (ACL) Schema & Storage
 *
 * Manages the custom database table schema and persistence for granular
 * per-folder and per-role/per-user permission rules.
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

/**
 * Class PixGoo_FM_ACL
 */
class PixGoo_FM_ACL {

	/**
	 * Table name constant (without prefix).
	 */
	public const TABLE_NAME = 'pixgoo_fm_acl_rules';

	/**
	 * Schema version constant.
	 */
	public const DB_VERSION = '1.0.0';

	/**
	 * Stored DB version option name.
	 */
	public const OPTION_DB_VERSION = 'pixgoo_fm_acl_db_version';

	/**
	 * Subject types.
	 */
	public const SUBJECT_TYPE_ROLE = 'role';
	public const SUBJECT_TYPE_USER = 'user';

	/**
	 * Permission levels.
	 */
	public const PERM_VIEW = 'view';
	public const PERM_EDIT = 'edit';
	public const PERM_FULL = 'full';

	/**
	 * Get the full ACL rules table name with WordPress DB prefix.
	 *
	 * @return string Full prefixed table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create or upgrade the custom ACL database table schema using dbDelta.
	 *
	 * @return void
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subject_type enum('role','user') NOT NULL,
			subject_id varchar(60) NOT NULL,
			folder_path varchar(500) NOT NULL,
			permission_level enum('view','edit','full') NOT NULL,
			include_subfolders tinyint(1) NOT NULL DEFAULT 1,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY subject (subject_type, subject_id),
			KEY folder_path (folder_path(191))
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Ensure table exists on demand and is at the current schema version.
	 *
	 * @return bool True if table was created or upgraded, false if already up-to-date.
	 */
	public static function ensure_table_exists(): bool {
		global $wpdb;

		$table_name      = self::get_table_name();
		$current_version = get_option( self::OPTION_DB_VERSION, '0' );

		// Check if table physically exists or schema version is outdated.
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );

		if ( $table_exists !== $table_name || version_compare( (string) $current_version, self::DB_VERSION, '<' ) ) {
			self::create_table();
			return true;
		}

		return false;
	}

	/**
	 * Fetch all ACL rules ordered chronologically by created_at.
	 *
	 * @return array List of ACL rule associative arrays.
	 */
	public static function get_all_rules(): array {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$results    = $wpdb->get_results( "SELECT * FROM {$table_name} ORDER BY created_at ASC", ARRAY_A );

		if ( ! is_array( $results ) ) {
			return array();
		}

		return array_map( array( __CLASS__, 'format_rule_row' ), $results );
	}

	/**
	 * Fetch a single ACL rule by primary ID.
	 *
	 * @param int $id Rule primary ID.
	 * @return array|null Rule data array or null if not found.
	 */
	public static function get_rule_by_id( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}

		self::ensure_table_exists();
		$table_name = esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$row        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_name} WHERE id = %d LIMIT 1", $id ), ARRAY_A );

		if ( ! is_array( $row ) || empty( $row ) ) {
			return null;
		}

		return self::format_rule_row( $row );
	}

	/**
	 * Creates or updates an ACL rule.
	 *
	 * @param array $data Input data { id, subject_type, subject_id, folder_path, permission_level, include_subfolders }.
	 * @return array|WP_Error Saved rule array on success, WP_Error on validation or DB failure.
	 */
	public static function save_rule( array $data ) {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = esc_sql( self::get_table_name() );

		// Validation: Subject Type
		$subject_type = isset( $data['subject_type'] ) ? sanitize_key( (string) $data['subject_type'] ) : '';
		if ( ! in_array( $subject_type, array( self::SUBJECT_TYPE_ROLE, self::SUBJECT_TYPE_USER ), true ) ) {
			return new WP_Error( 'invalid_subject_type', __( 'Invalid subject type. Must be "role" or "user".', 'wpcodely-image-optimizer' ) );
		}

		// Validation: Subject ID
		$subject_id = isset( $data['subject_id'] ) ? sanitize_text_field( (string) $data['subject_id'] ) : '';
		if ( '' === trim( $subject_id ) ) {
			return new WP_Error( 'empty_subject_id', __( 'Subject identifier (role name or username) cannot be empty.', 'wpcodely-image-optimizer' ) );
		}

		// Validation: Folder Path (sanitize, trim leading/trailing slashes, check traversal)
		$raw_folder_path = isset( $data['folder_path'] ) ? (string) $data['folder_path'] : '';
		$normalized_path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $raw_folder_path ) : str_replace( '\\', '/', $raw_folder_path );
		$clean_folder    = trim( sanitize_text_field( $normalized_path ), '/' );

		if ( '' === $clean_folder ) {
			return new WP_Error( 'empty_folder_path', __( 'Folder path is required and cannot be empty.', 'wpcodely-image-optimizer' ) );
		}

		if ( false !== strpos( $clean_folder, '..' ) ) {
			return new WP_Error( 'invalid_folder_path', __( 'Directory traversal sequences ("..") are strictly forbidden in folder paths.', 'wpcodely-image-optimizer' ) );
		}

		if ( strlen( $clean_folder ) > 480 ) {
			return new WP_Error( 'folder_path_too_long', __( 'The folder path is too long (480 characters at most).', 'wpcodely-image-optimizer' ) );
		}

		// Validation: Permission Level
		$permission_level = isset( $data['permission_level'] ) ? sanitize_key( (string) $data['permission_level'] ) : '';
		if ( ! in_array( $permission_level, array( self::PERM_VIEW, self::PERM_EDIT, self::PERM_FULL ), true ) ) {
			return new WP_Error( 'invalid_permission_level', __( 'Invalid permission level. Must be "view", "edit", or "full".', 'wpcodely-image-optimizer' ) );
		}

		// Include Subfolders flag
		$include_subfolders = ! empty( $data['include_subfolders'] ) ? 1 : 0;

		$now     = current_time( 'mysql' );
		$rule_id = ( isset( $data['id'] ) && is_numeric( $data['id'] ) && (int) $data['id'] > 0 ) ? (int) $data['id'] : 0;

		// The same subject and folder must not get two rules: update the existing one instead of adding a duplicate.
		if ( 0 === $rule_id ) {
			$duplicate_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
					"SELECT id FROM {$table_name} WHERE subject_type = %s AND subject_id = %s AND folder_path = %s LIMIT 1",
					$subject_type,
					$subject_id,
					$clean_folder
				)
			);
			if ( $duplicate_id > 0 ) {
				$rule_id = $duplicate_id;
			}
		}

		if ( $rule_id > 0 ) {
			// Update existing rule
			$existing = self::get_rule_by_id( $rule_id );
			if ( ! $existing ) {
				return new WP_Error( 'rule_not_found', __( 'Rule to update was not found.', 'wpcodely-image-optimizer' ) );
			}

			$update_data = array(
				'subject_type'       => $subject_type,
				'subject_id'         => $subject_id,
				'folder_path'        => $clean_folder,
				'permission_level'   => $permission_level,
				'include_subfolders' => $include_subfolders,
				'updated_at'         => $now,
			);

			$updated = $wpdb->update(
				$table_name,
				$update_data,
				array( 'id' => $rule_id ),
				array( '%s', '%s', '%s', '%s', '%d', '%s' ),
				array( '%d' )
			);

			if ( false === $updated ) {
				return new WP_Error( 'db_update_error', __( 'Failed to update ACL rule in the database.', 'wpcodely-image-optimizer' ) );
			}

			return self::get_rule_by_id( $rule_id ) ?? array();
		} else {
			// Insert new rule
			$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 1;
			if ( $current_user_id <= 0 ) {
				$current_user_id = 1;
			}

			$insert_data = array(
				'subject_type'       => $subject_type,
				'subject_id'         => $subject_id,
				'folder_path'        => $clean_folder,
				'permission_level'   => $permission_level,
				'include_subfolders' => $include_subfolders,
				'created_by'         => $current_user_id,
				'created_at'         => $now,
				'updated_at'         => $now,
			);

			$inserted = $wpdb->insert(
				$table_name,
				$insert_data,
				array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
			);

			if ( false === $inserted ) {
				return new WP_Error( 'db_insert_error', __( 'Failed to create ACL rule in the database.', 'wpcodely-image-optimizer' ) );
			}

			$new_id = (int) $wpdb->insert_id;
			return self::get_rule_by_id( $new_id ) ?? array();
		}
	}

	/**
	 * Delete an ACL rule by primary ID.
	 *
	 * @param int $id Rule primary ID.
	 * @return bool True on successful deletion, false otherwise.
	 */
	public static function delete_rule( int $id ): bool {
		global $wpdb;
		if ( $id <= 0 ) {
			return false;
		}

		self::ensure_table_exists();
		$table_name = self::get_table_name();
		$deleted    = $wpdb->delete(
			$table_name,
			array( 'id' => $id ),
			array( '%d' )
		);

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Formats a raw database row into a structured, type-safe array.
	 *
	 * @param array $row Raw DB associative array.
	 * @return array Typed rule array.
	 */
	private static function format_rule_row( array $row ): array {
		return array(
			'id'                 => (int) ( $row['id'] ?? 0 ),
			'subject_type'       => (string) ( $row['subject_type'] ?? self::SUBJECT_TYPE_ROLE ),
			'subject_id'         => (string) ( $row['subject_id'] ?? '' ),
			'folder_path'        => (string) ( $row['folder_path'] ?? '' ),
			'permission_level'   => (string) ( $row['permission_level'] ?? self::PERM_VIEW ),
			'include_subfolders' => (int) ( $row['include_subfolders'] ?? 1 ) === 1,
			'created_by'         => (int) ( $row['created_by'] ?? 0 ),
			'created_at'         => (string) ( $row['created_at'] ?? '' ),
			'updated_at'         => (string) ( $row['updated_at'] ?? '' ),
		);
	}
}
