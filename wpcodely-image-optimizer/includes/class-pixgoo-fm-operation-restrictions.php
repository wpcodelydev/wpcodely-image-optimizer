<?php
/**
 * WPCodely File Manager Operation Restrictions Schema & Storage
 *
 * Manages the custom database table schema and persistence for granular
 * forbidden operations and workspace interface restrictions (toolbar/context menu)
 * per role and per user.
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
 * Class PixGoo_FM_Operation_Restrictions
 */
class PixGoo_FM_Operation_Restrictions {

	/**
	 * Table name constant (without prefix).
	 */
	public const TABLE_NAME = 'pixgoo_fm_operation_restrictions';

	/**
	 * Schema version constant.
	 */
	public const DB_VERSION = '1.0.0';

	/**
	 * Stored DB version option name.
	 */
	public const OPTION_DB_VERSION = 'pixgoo_fm_operation_restrictions_db_version';

	/**
	 * Subject types.
	 */
	public const SUBJECT_TYPE_ROLE = 'role';
	public const SUBJECT_TYPE_USER = 'user';

	/**
	 * Canonical valid operation keys that can be forbidden.
	 *
	 * UI vocabulary only. Mapping from AJAX handlers to these keys lives in PixGoo_FM_Security (added in a later stage).
	 */
	public const ALLOWED_OPERATIONS = array(
		'upload',
		'mkfile',
		'mkdir',
		'duplicate',
		'edit',
		'rename',
		'cut',
		'copy',
		'paste',
		'resize',
		'delete',
		'trash',
		'archive',
		'extract',
		'info',
		'search',
		'download',
	);

	/**
	 * Get the full operation restrictions table name with WordPress DB prefix.
	 *
	 * @return string Full prefixed table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create or upgrade the custom operation restrictions database table schema using dbDelta.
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
			forbidden_operations text NOT NULL,
			disable_toolbar tinyint(1) NOT NULL DEFAULT 0,
			disable_context_menu tinyint(1) NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY subject (subject_type, subject_id)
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
	 * Formats a raw database row for API response.
	 *
	 * @param array $row Raw database associative array.
	 * @return array Standardized array.
	 */
	public static function format_rule_row( array $row ): array {
		$raw_ops  = isset( $row['forbidden_operations'] ) ? (string) $row['forbidden_operations'] : '';
		$ops_list = array_values( array_filter( array_map( 'trim', explode( '|', $raw_ops ) ) ) );

		return array(
			'id'                   => (int) $row['id'],
			'subject_type'         => (string) $row['subject_type'],
			'subject_id'           => (string) $row['subject_id'],
			'forbidden_operations' => $ops_list,
			'disabledOperations'   => $ops_list,
			'disable_toolbar'      => ! empty( $row['disable_toolbar'] ),
			'disableToolbar'       => ! empty( $row['disable_toolbar'] ),
			'disable_context_menu' => ! empty( $row['disable_context_menu'] ),
			'disableContextMenu'   => ! empty( $row['disable_context_menu'] ),
			'created_by'           => (int) ( $row['created_by'] ?? 1 ),
			'created_at'           => (string) ( $row['created_at'] ?? '' ),
			'updated_at'           => (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Fetch all operation restrictions ordered chronologically by created_at.
	 *
	 * @return array Array of formatted restriction rules.
	 */
	public static function get_all_rules(): array {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = esc_sql( self::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
		$rows       = $wpdb->get_results( "SELECT * FROM {$table_name} ORDER BY id ASC", ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( __CLASS__, 'format_rule_row' ), $rows );
	}

	/**
	 * Fetch a single restriction rule by ID.
	 *
	 * @param int $id Rule ID.
	 * @return array|null Formatted rule or null if not found.
	 */
	public static function get_rule_by_id( int $id ): ?array {
		global $wpdb;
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
	 * Fetch restriction rule by subject_type and subject_id.
	 *
	 * @param string $subject_type 'role' or 'user'.
	 * @param string $subject_id Role slug or user ID/login.
	 * @return array|null Formatted rule or null if not found.
	 */
	public static function get_rule_by_subject( string $subject_type, string $subject_id ): ?array {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = esc_sql( self::get_table_name() );
		$row        = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix (the plugin's own table) and cannot be a placeholder; no user input.
				"SELECT * FROM {$table_name} WHERE subject_type = %s AND subject_id = %s LIMIT 1",
				$subject_type,
				$subject_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row ) ) {
			return null;
		}

		return self::format_rule_row( $row );
	}

	/**
	 * Creates or updates an Operation Restriction rule via UPSERT.
	 *
	 * If a rule with the same subject_type + subject_id already exists, it updates that record.
	 * Otherwise, it inserts a new record.
	 *
	 * @param array $data Input data { id, subject_type, subject_id, forbidden_operations, disable_toolbar, disable_context_menu }.
	 * @return array|WP_Error Saved rule array on success, WP_Error on validation or DB failure.
	 */
	public static function save_rule( array $data ) {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = self::get_table_name();

		// Validation: Subject Type
		$subject_type = isset( $data['subject_type'] ) ? sanitize_key( (string) $data['subject_type'] ) : '';
		if ( ! in_array( $subject_type, array( self::SUBJECT_TYPE_ROLE, self::SUBJECT_TYPE_USER ), true ) ) {
			return new WP_Error( 'invalid_subject_type', __( 'Invalid subject type. Must be "role" or "user".', 'wpcodely-image-optimizer' ) );
		}

		// Validation: Subject ID
		$subject_id = isset( $data['subject_id'] ) ? sanitize_text_field( (string) $data['subject_id'] ) : '';
		if ( '' === trim( $subject_id ) ) {
			return new WP_Error( 'empty_subject_id', __( 'Subject identifier (role name or username/ID) cannot be empty.', 'wpcodely-image-optimizer' ) );
		}

		// Sanitize and filter forbidden operations against allowed canonical list
		$raw_ops = isset( $data['forbidden_operations'] ) ? $data['forbidden_operations'] : array();
		if ( is_string( $raw_ops ) ) {
			$raw_ops = explode( '|', $raw_ops );
		}
		if ( ! is_array( $raw_ops ) ) {
			$raw_ops = array();
		}

		$clean_ops = array();
		foreach ( $raw_ops as $op ) {
			$op_key = sanitize_key( (string) $op );
			if ( in_array( $op_key, self::ALLOWED_OPERATIONS, true ) && ! in_array( $op_key, $clean_ops, true ) ) {
				$clean_ops[] = $op_key;
			}
		}
		$forbidden_operations_str = implode( '|', $clean_ops );

		// Flags for toolbar and context menu
		$disable_toolbar      = ( ! empty( $data['disable_toolbar'] ) || ! empty( $data['disableToolbar'] ) ) ? 1 : 0;
		$disable_context_menu = ( ! empty( $data['disable_context_menu'] ) || ! empty( $data['disableContextMenu'] ) ) ? 1 : 0;

		$now = current_time( 'mysql' );

		// Check for existing rule by explicit ID or by subject_type + subject_id
		$rule_id             = ( isset( $data['id'] ) && is_numeric( $data['id'] ) && (int) $data['id'] > 0 ) ? (int) $data['id'] : 0;
		$existing_by_subject = self::get_rule_by_subject( $subject_type, $subject_id );

		$target_id = 0;
		if ( $rule_id > 0 ) {
			$target_id = $rule_id;
		} elseif ( $existing_by_subject && ! empty( $existing_by_subject['id'] ) ) {
			$target_id = (int) $existing_by_subject['id'];
		}

		if ( $target_id > 0 ) {
			// Update existing rule (preserve id, created_by, created_at)
			$update_data = array(
				'subject_type'         => $subject_type,
				'subject_id'           => $subject_id,
				'forbidden_operations' => $forbidden_operations_str,
				'disable_toolbar'      => $disable_toolbar,
				'disable_context_menu' => $disable_context_menu,
				'updated_at'           => $now,
			);

			$updated = $wpdb->update(
				$table_name,
				$update_data,
				array( 'id' => $target_id ),
				array( '%s', '%s', '%s', '%d', '%d', '%s' ),
				array( '%d' )
			);

			if ( false === $updated ) {
				return new WP_Error( 'db_update_error', __( 'Failed to update operation restriction rule in the database.', 'wpcodely-image-optimizer' ) );
			}

			return self::get_rule_by_id( $target_id ) ?? array();
		} else {
			// Insert new rule
			$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 1;
			if ( $current_user_id <= 0 ) {
				$current_user_id = 1;
			}

			$insert_data = array(
				'subject_type'         => $subject_type,
				'subject_id'           => $subject_id,
				'forbidden_operations' => $forbidden_operations_str,
				'disable_toolbar'      => $disable_toolbar,
				'disable_context_menu' => $disable_context_menu,
				'created_by'           => $current_user_id,
				'created_at'           => $now,
				'updated_at'           => $now,
			);

			$inserted = $wpdb->insert(
				$table_name,
				$insert_data,
				array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
			);

			if ( false === $inserted || $wpdb->insert_id <= 0 ) {
				return new WP_Error( 'db_insert_error', __( 'Failed to insert operation restriction rule into the database.', 'wpcodely-image-optimizer' ) );
			}

			return self::get_rule_by_id( (int) $wpdb->insert_id ) ?? array();
		}
	}

	/**
	 * Deletes a restriction rule by ID.
	 *
	 * @param int $id Rule ID.
	 * @return bool True if deleted, false otherwise.
	 */
	public static function delete_rule( int $id ): bool {
		global $wpdb;
		self::ensure_table_exists();

		$table_name = self::get_table_name();
		$deleted    = $wpdb->delete( $table_name, array( 'id' => $id ), array( '%d' ) );

		return ( false !== $deleted && $deleted > 0 );
	}
}
