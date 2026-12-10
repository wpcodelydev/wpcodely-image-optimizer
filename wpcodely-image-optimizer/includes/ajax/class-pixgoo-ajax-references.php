<?php
/**
 * AJAX controller: preview / replace / undo references to a duplicate attachment.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Ajax_References extends PixGoo_Ajax_Base {

	const LOCK_OPTION = 'pixgoo_replace_lock';
	const LOCK_TTL    = 300;

	public function __construct() {
		add_action( 'wp_ajax_pixgoo_get_replacement_preview', array( $this, 'get_replacement_preview' ) );
		add_action( 'wp_ajax_pixgoo_replace_references', array( $this, 'replace_references' ) );
		add_action( 'wp_ajax_pixgoo_undo_replacement', array( $this, 'undo_replacement' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function get_valid_attachment( $id ) {
		$id   = absint( $id );
		$post = $id ? get_post( $id ) : null;
		return ( $post && 'attachment' === $post->post_type ) ? $post : null;
	}

	private function can_touch( $loc ) {
		switch ( $loc['kind'] ) {
			case 'post_content':
			case 'postmeta':
				return $loc['post_id'] && current_user_can( 'edit_post', $loc['post_id'] );
			case 'termmeta':
				return $loc['term_id'] && current_user_can( 'edit_term', $loc['term_id'] );
			default:
				return current_user_can( 'manage_options' );
		}
	}

	private function location_urls( $loc ) {
		$view = '';
		$edit = '';
		if ( in_array( $loc['kind'], array( 'post_content', 'postmeta' ), true ) && $loc['post_id'] ) {
			$status = isset( $loc['post_status'] ) ? $loc['post_status'] : '';
			if ( 'publish' === $status ) {
				$view = (string) get_permalink( $loc['post_id'] );
			}
			if ( current_user_can( 'edit_post', $loc['post_id'] ) ) {
				$edit = (string) get_edit_post_link( $loc['post_id'], 'raw' );
			}
		} elseif ( 'termmeta' === $loc['kind'] && $loc['term_id'] ) {
			if ( current_user_can( 'edit_term', $loc['term_id'] ) ) {
				$edit = (string) get_edit_term_link( $loc['term_id'] );
			}
		} elseif ( 'option' === $loc['kind'] && current_user_can( 'manage_options' ) ) {
			$name = (string) $loc['option_name'];
			if ( 0 === strpos( $name, 'theme_mods_' ) || in_array( $name, array( 'site_icon', 'site_logo' ), true ) ) {
				$edit = admin_url( 'customize.php' );
			} elseif ( 0 === strpos( $name, 'widget_' ) ) {
				$edit = admin_url( 'widgets.php' );
			}
		}
		return array( $view, $edit );
	}

	private function shape_location( $loc ) {
		list( $view, $edit ) = $this->location_urls( $loc );
		return array(
			'kind'          => $loc['kind'],
			'post_id'       => $loc['post_id'] ? (int) $loc['post_id'] : null,
			'term_id'       => $loc['term_id'] ? (int) $loc['term_id'] : null,
			'meta_id'       => (int) $loc['meta_id'],
			'post_title'    => wp_strip_all_tags( (string) $loc['post_title'] ),
			'field_name'    => (string) $loc['field_name'],
			'post_type'     => (string) $loc['post_type'],
			'post_status'   => (string) $loc['post_status'],
			'manual'        => ! empty( $loc['ambiguous'] ) || ! empty( $loc['unsafe'] ),
			'manual_reason' => ! empty( $loc['unsafe'] )
				? __( 'Contains data this plugin cannot safely edit.', 'wpcodely-image-optimizer' )
				: ( ! empty( $loc['ambiguous'] ) ? __( 'Looks like an image ID but cannot be confirmed. Check it manually.', 'wpcodely-image-optimizer' ) : '' ),
			'can_edit'      => (bool) $this->can_touch( $loc ),
			'view_url'      => $view,
			'edit_url'      => $edit,
		);
	}

	private function acquire_lock() {
		$existing = get_option( self::LOCK_OPTION );
		if ( $existing && ( time() - (int) $existing ) < self::LOCK_TTL ) {
			return false;
		}
		if ( $existing ) {
			delete_option( self::LOCK_OPTION );
		}
		return (bool) add_option( self::LOCK_OPTION, time(), '', 'no' );
	}

	private function release_lock() {
		delete_option( self::LOCK_OPTION );
	}

	private function refresh_usage( $ids ) {
		$status = '';
		if ( ! class_exists( 'PixGoo_Usage_Indexer' ) ) {
			return $status;
		}
		foreach ( $ids as $i => $id ) {
			$usage = PixGoo_Usage_Indexer::pixgoo_is_attachment_used( $id );
			PixGoo_Usage_Indexer::update_attachment_usage_record( $id, $usage );
			if ( 0 === $i ) {
				$status = isset( $usage['status'] ) ? (string) $usage['status'] : '';
			}
		}
		if ( class_exists( 'PixGoo_Duplicate_Finder' ) ) {
			PixGoo_Duplicate_Finder::invalidate_cache( '', true );
		}
		return $status;
	}

	private function raw_meta_value( $table_type, $meta_id ) {
		global $wpdb;
		$table = ( 'term' === $table_type ) ? $wpdb->termmeta : $wpdb->postmeta;
		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE meta_id = %d", $meta_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function raw_option_value( $name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function raw_post_content( $post_id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Write post_content without kses rewriting other content; revisions + save_post hooks still run. */
	private function write_post_content( $post_id, $content ) {
		$restore = false;
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			kses_remove_filters();
			$restore = true;
		}
		$res = wp_update_post(
			wp_slash( array(
				'ID'           => $post_id,
				'post_content' => $content,
			) ),
			true
		);
		if ( $restore ) {
			kses_init_filters();
		}
		return $res;
	}

	/* ------------------------------------------------------------------ */
	/* Preview                                                            */
	/* ------------------------------------------------------------------ */

	public function get_replacement_preview() {
		$this->verify_permission( 'duplicate', 'pixgoo_admin_nonce' );
		PixGoo_License::require_feature__premium_only( 'duplicate_replace_refs' );

		$dup = $this->get_valid_attachment( isset( $_POST['duplicate_id'] ) ? wp_unslash( $_POST['duplicate_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $dup ) {
			wp_send_json_error( array( 'message' => __( 'Specified ID is not a valid media attachment.', 'wpcodely-image-optimizer' ) ) );
		}
		if ( ! current_user_can( 'edit_post', $dup->ID ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this attachment.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$report    = PixGoo_Reference_Replacer::find_all_references( $dup->ID );
		$locations = array();
		foreach ( $report['locations'] as $loc ) {
			$locations[] = $this->shape_location( $loc );
		}

		wp_send_json_success( array(
			'locations' => $locations,
			'truncated' => ! empty( $report['truncated'] ),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Replace                                                            */
	/* ------------------------------------------------------------------ */

	public function replace_references() {
		$this->verify_permission( 'duplicate', 'pixgoo_admin_nonce' );
		PixGoo_License::require_feature__premium_only( 'duplicate_replace_refs' );

		$dup  = $this->get_valid_attachment( isset( $_POST['duplicate_id'] ) ? wp_unslash( $_POST['duplicate_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$orig = $this->get_valid_attachment( isset( $_POST['original_id'] ) ? wp_unslash( $_POST['original_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! $dup || ! $orig || $dup->ID === $orig->ID ) {
			wp_send_json_error( array( 'message' => __( 'Invalid or identical duplicate/original attachments.', 'wpcodely-image-optimizer' ) ) );
		}
		if ( ! current_user_can( 'edit_post', $dup->ID ) || ! current_user_can( 'edit_post', $orig->ID ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for these attachments.', 'wpcodely-image-optimizer' ) ), 403 );
		}

		$ctx = PixGoo_Reference_Replacer::build_context( $dup->ID, $orig->ID );
		if ( empty( $ctx['valid'] ) || empty( $ctx['orig'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not read the file paths of one of the attachments.', 'wpcodely-image-optimizer' ) ) );
		}

		if ( ! $this->acquire_lock() ) {
			wp_send_json_error( array( 'message' => __( 'Another replacement is already running. Please wait a moment and try again.', 'wpcodely-image-optimizer' ) ), 409 );
		}

		try {
			$payload = $this->run_replacement( $dup->ID, $orig->ID, $ctx );
		} catch ( \Throwable $e ) {
			$this->release_lock();
			wp_send_json_error( array( 'message' => __( 'Replacement stopped because of an unexpected error. Nothing more was changed.', 'wpcodely-image-optimizer' ) ) );
		}
		$this->release_lock();

		wp_send_json_success( $payload );
	}

	private function run_replacement( $duplicate_id, $original_id, $ctx ) {
		$report       = PixGoo_Reference_Replacer::find_all_references( $duplicate_id );
		$operation_id = 'pixgoo_undo_' . time() . '_' . strtolower( wp_generate_password( 8, false ) );
		$backup       = array();
		$results      = array();
		$has_errors   = false;

		foreach ( $report['locations'] as $loc ) {
			$field = (string) $loc['field_name'];
			$title = wp_strip_all_tags( (string) $loc['post_title'] );
			$row   = array(
				'status'     => 'success',
				'kind'       => $loc['kind'],
				'location'   => $field,
				'post_id'    => $loc['post_id'] ? (int) $loc['post_id'] : null,
				'term_id'    => $loc['term_id'] ? (int) $loc['term_id'] : null,
				'post_title' => $title,
				'message'    => '',
			);

			if ( ! $this->can_touch( $loc ) ) {
				$has_errors     = true;
				$row['status']  = 'error';
				$row['message'] = __( 'Permission denied for this location.', 'wpcodely-image-optimizer' );
				$results[]      = $row;
				continue;
			}
			if ( ! empty( $loc['ambiguous'] ) || ! empty( $loc['unsafe'] ) ) {
				$row['status']  = 'manual';
				$row['message'] = ! empty( $loc['unsafe'] )
					? __( 'Contains data this plugin cannot safely edit. Change it manually.', 'wpcodely-image-optimizer' )
					: __( 'Looks like an image ID but cannot be confirmed. Check it manually.', 'wpcodely-image-optimizer' );
				$results[]      = $row;
				continue;
			}

			if ( 'post_content' === $loc['kind'] ) {
				$old = $this->raw_post_content( $loc['post_id'] );
				if ( null === $old ) {
					$row['status']  = 'error';
					$row['message'] = __( 'Post not found.', 'wpcodely-image-optimizer' );
					$has_errors     = true;
					$results[]      = $row;
					continue;
				}
				$t = PixGoo_Reference_Replacer::transform_text( $old, $ctx, true, true );
				if ( $t[0] === $old ) {
					$row['status']  = 'manual';
					$row['message'] = $t[1]
						? __( 'The reference points to another host and was left unchanged.', 'wpcodely-image-optimizer' )
						: __( 'Nothing to change (already updated).', 'wpcodely-image-optimizer' );
					$results[]      = $row;
					continue;
				}
				$res = $this->write_post_content( $loc['post_id'], $t[0] );
				if ( is_wp_error( $res ) || ! $res ) {
					$has_errors     = true;
					$row['status']  = 'error';
					$row['message'] = is_wp_error( $res ) ? $res->get_error_message() : __( 'Could not save the post.', 'wpcodely-image-optimizer' );
					$results[]      = $row;
					continue;
				}
				$stored         = $this->raw_post_content( $loc['post_id'] );
				$backup[]       = array(
					'type'       => 'post_content',
					'post_id'    => (int) $loc['post_id'],
					'old_value'  => $old,
					'new_value'  => (string) $stored,
					'post_title' => $title,
				);
				$row['message'] = __( 'Updated post content.', 'wpcodely-image-optimizer' );
				$results[]      = $row;
				continue;
			}

			if ( 'postmeta' === $loc['kind'] || 'termmeta' === $loc['kind'] ) {
				$type = ( 'termmeta' === $loc['kind'] ) ? 'term' : 'post';
				$old  = $this->raw_meta_value( $type, $loc['meta_id'] );
				if ( null === $old ) {
					$row['status']  = 'error';
					$row['message'] = __( 'Meta row not found.', 'wpcodely-image-optimizer' );
					$has_errors     = true;
					$results[]      = $row;
					continue;
				}
				$r = PixGoo_Reference_Replacer::process_stored_value( $field, $old, $ctx, true );
				if ( ! $r['changed'] ) {
					$row['status']  = 'manual';
					$row['message'] = $r['found']
						? __( 'The reference could not be rewritten safely. Change it manually.', 'wpcodely-image-optimizer' )
						: __( 'Nothing to change (already updated).', 'wpcodely-image-optimizer' );
					$results[]      = $row;
					continue;
				}
				$write  = is_serialized( $old ) ? maybe_unserialize( $r['value'] ) : $r['value'];
				$ok     = update_metadata_by_mid( $type, $loc['meta_id'], $write );
				$stored = $this->raw_meta_value( $type, $loc['meta_id'] );
				if ( ! $ok && $stored === $old ) {
					$has_errors     = true;
					$row['status']  = 'error';
					$row['message'] = __( 'Could not save the field.', 'wpcodely-image-optimizer' );
					$results[]      = $row;
					continue;
				}
				if ( 'post' === $type && '_elementor_data' === $field ) {
					delete_post_meta( $loc['post_id'], '_elementor_css' ); // Force Elementor to rebuild its CSS.
				}
				$backup[]       = array(
					'type'       => $type . 'meta',
					'meta_id'    => (int) $loc['meta_id'],
					'post_id'    => (int) $loc['post_id'],
					'term_id'    => (int) $loc['term_id'],
					'old_value'  => $old,
					'new_value'  => (string) $stored,
					'post_title' => $title,
				);
				$row['message'] = sprintf( /* translators: %s: meta key */ __( 'Updated field %s.', 'wpcodely-image-optimizer' ), $field );
				$results[]      = $row;
				continue;
			}

			// Option.
			$name = (string) $loc['option_name'];
			$old  = $this->raw_option_value( $name );
			if ( null === $old ) {
				$row['status']  = 'error';
				$row['message'] = __( 'Option not found.', 'wpcodely-image-optimizer' );
				$has_errors     = true;
				$results[]      = $row;
				continue;
			}
			$r = PixGoo_Reference_Replacer::process_stored_value( $name, $old, $ctx, true );
			if ( ! $r['changed'] ) {
				$row['status']  = 'manual';
				$row['message'] = $r['found']
					? __( 'The reference could not be rewritten safely. Change it manually.', 'wpcodely-image-optimizer' )
					: __( 'Nothing to change (already updated).', 'wpcodely-image-optimizer' );
				$results[]      = $row;
				continue;
			}
			$write = is_serialized( $old ) ? maybe_unserialize( $r['value'] ) : $r['value'];
			update_option( $name, $write );
			$stored = $this->raw_option_value( $name );
			if ( $stored === $old ) {
				$has_errors     = true;
				$row['status']  = 'error';
				$row['message'] = __( 'Could not save the option.', 'wpcodely-image-optimizer' );
				$results[]      = $row;
				continue;
			}
			$backup[]       = array(
				'type'        => 'option',
				'option_name' => $name,
				'old_value'   => $old,
				'new_value'   => (string) $stored,
				'post_title'  => $title,
			);
			$row['message'] = sprintf( /* translators: %s: option name */ __( 'Updated option %s.', 'wpcodely-image-optimizer' ), $name );
			$results[]      = $row;
		}

		if ( ! empty( $backup ) ) {
			update_option(
				$operation_id,
				array(
					'user_id'      => get_current_user_id(),
					'created'      => time(),
					'duplicate_id' => $duplicate_id,
					'original_id'  => $original_id,
					'items'        => $backup,
				),
				false
			);
			$log = get_option( 'pixgoo_undo_operations_log', array() );
			if ( ! is_array( $log ) ) {
				$log = array();
			}
			$log[ $operation_id ] = time();
			update_option( 'pixgoo_undo_operations_log', $log, false );
		} else {
			$operation_id = '';
		}

		// Re-check the real state after the changes.
		$after     = PixGoo_Reference_Replacer::find_all_references( $duplicate_id );
		$remaining = array();
		foreach ( array_slice( $after['locations'], 0, 50 ) as $loc ) {
			$remaining[] = $this->shape_location( $loc );
		}
		$usage_status = $this->refresh_usage( array( $duplicate_id, $original_id ) );

		$remaining_total = (int) $after['total'];
		$can_mark_safe   = ! $has_errors && 0 === $remaining_total && 'unused' === $usage_status && empty( $after['truncated'] );

		if ( class_exists( 'PixGoo_Logger' ) ) {
			PixGoo_Logger::log(
				$has_errors ? 'Warning' : 'Success',
				'Reference replacement executed',
				array(
					'type'      => 'Reference',
					'source'    => 'Reference Replacer',
					'details'   => sprintf( 'Replaced references to duplicate #%d with original #%d. Changed: %d, remaining: %d.', $duplicate_id, $original_id, count( $backup ), $remaining_total ),
					'object_id' => $duplicate_id,
				)
			);
		}

		return array(
			'can_mark_safe_to_delete' => $can_mark_safe,
			'operation_id'            => $operation_id,
			'results'                 => $results,
			'remaining'               => $remaining,
			'remaining_total'         => $remaining_total,
			'usage_status'            => $usage_status,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Undo                                                               */
	/* ------------------------------------------------------------------ */

	public function undo_replacement() {
		$this->verify_permission( 'duplicate', 'pixgoo_admin_nonce' );

		$operation_id = isset( $_POST['operation_id'] ) ? sanitize_key( wp_unslash( $_POST['operation_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $operation_id || 0 !== strpos( $operation_id, 'pixgoo_undo_' ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid or missing operation ID for undo.', 'wpcodely-image-optimizer' ) ) );
		}

		$op = get_option( $operation_id );
		if ( ! is_array( $op ) || empty( $op['items'] ) || ! is_array( $op['items'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Undo backup data expired or not found.', 'wpcodely-image-optimizer' ) ) );
		}
		if ( (int) $op['user_id'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Only the user who made this change (or an administrator) can undo it.', 'wpcodely-image-optimizer' ) ), 403 );
		}
		if ( ! $this->acquire_lock() ) {
			wp_send_json_error( array( 'message' => __( 'Another replacement is running. Please try again in a moment.', 'wpcodely-image-optimizer' ) ), 409 );
		}

		$restored = 0;
		$skipped  = 0;
		try {
			foreach ( $op['items'] as $item ) {
				$type = isset( $item['type'] ) ? $item['type'] : '';

				if ( 'post_content' === $type ) {
					if ( ! current_user_can( 'edit_post', $item['post_id'] ) || $this->raw_post_content( $item['post_id'] ) !== $item['new_value'] ) {
						$skipped++;
						continue;
					}
					$res = $this->write_post_content( $item['post_id'], $item['old_value'] );
					( is_wp_error( $res ) || ! $res ) ? $skipped++ : $restored++;

				} elseif ( 'postmeta' === $type || 'termmeta' === $type ) {
					$mt = ( 'termmeta' === $type ) ? 'term' : 'post';
					$ok = ( 'term' === $mt )
						? current_user_can( 'edit_term', $item['term_id'] )
						: current_user_can( 'edit_post', $item['post_id'] );
					if ( ! $ok || $this->raw_meta_value( $mt, $item['meta_id'] ) !== $item['new_value'] ) {
						$skipped++;
						continue;
					}
					$write = is_serialized( $item['old_value'] ) ? maybe_unserialize( $item['old_value'] ) : $item['old_value'];
					update_metadata_by_mid( $mt, $item['meta_id'], $write );
					if ( $this->raw_meta_value( $mt, $item['meta_id'] ) !== $item['new_value'] ) {
						$restored++;
					} else {
						$skipped++;
					}

				} elseif ( 'option' === $type ) {
					if ( ! current_user_can( 'manage_options' ) || $this->raw_option_value( $item['option_name'] ) !== $item['new_value'] ) {
						$skipped++;
						continue;
					}
					$write = is_serialized( $item['old_value'] ) ? maybe_unserialize( $item['old_value'] ) : $item['old_value'];
					update_option( $item['option_name'], $write );
					if ( $this->raw_option_value( $item['option_name'] ) !== $item['new_value'] ) {
						$restored++;
					} else {
						$skipped++;
					}
				}
			}
		} catch ( \Throwable $e ) {
			$this->release_lock();
			wp_send_json_error( array( 'message' => __( 'Undo stopped because of an unexpected error.', 'wpcodely-image-optimizer' ) ) );
		}
		$this->release_lock();

		if ( 0 === $skipped ) {
			delete_option( $operation_id );
			$log = get_option( 'pixgoo_undo_operations_log', array() );
			if ( is_array( $log ) && isset( $log[ $operation_id ] ) ) {
				unset( $log[ $operation_id ] );
				update_option( 'pixgoo_undo_operations_log', $log, false );
			}
		}

		$this->refresh_usage( array_filter( array( (int) $op['duplicate_id'], (int) $op['original_id'] ) ) );

		if ( class_exists( 'PixGoo_Logger' ) ) {
			PixGoo_Logger::info(
				'Undo reference replacement executed',
				array(
					'type'    => 'Reference',
					'source'  => 'Reference Replacer',
					'details' => sprintf( 'Restored %d location(s), skipped %d (Operation: %s).', $restored, $skipped, $operation_id ),
				)
			);
		}

		$msg = sprintf( /* translators: %d: number of restored locations */ __( 'Restored %d location(s) to the previous state.', 'wpcodely-image-optimizer' ), $restored );
		if ( $skipped ) {
			$msg .= ' ' . sprintf( /* translators: %d: number of skipped locations */ __( '%d location(s) were changed by someone else since, so they were left as they are.', 'wpcodely-image-optimizer' ), $skipped );
		}

		wp_send_json_success( array(
			'message'        => $msg,
			'restored_count' => $restored,
			'skipped_count'  => $skipped,
		) );
	}
}
