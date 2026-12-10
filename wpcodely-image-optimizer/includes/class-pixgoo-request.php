<?php
/**
 * Reads structured (JSON) values that the admin screens send with AJAX requests.
 *
 * Every value is cleaned while it is read, so the handlers only ever work with plain, sanitized data:
 * the raw text is sanitized, then decoded, then every string in the result is sanitized again and every
 * value that is not text, a number, a true/false or a list is dropped.
 *
 * The AJAX handlers check the nonce and the user's permission before they call these methods.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PixGoo_Request {

	/**
	 * How many levels of nested lists are kept. Anything deeper is dropped.
	 */
	const MAX_DEPTH = 8;

	/**
	 * Reads a POST field that holds JSON (or an already nested list) and returns it as a cleaned array.
	 *
	 * @param string $key POST field name.
	 * @return array|null The cleaned list, or null when the field is missing or is not a list.
	 */
	public static function json_post( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The calling AJAX handler has already checked the nonce.
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by the calling handler; an array is cleaned value by value in clean_value().
		$posted = wp_unslash( $_POST[ $key ] );
		if ( is_array( $posted ) ) {
			return self::clean_value( $posted, 0 );
		}
		if ( ! is_string( $posted ) ) {
			return null;
		}

		return self::json_to_array( sanitize_textarea_field( $posted ) );
	}

	/**
	 * Decodes JSON text and returns it as a cleaned array.
	 *
	 * @param string $json JSON text.
	 * @return array|null The cleaned list, or null when the text is not a JSON list or object.
	 */
	public static function json_to_array( $json ) {
		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}

		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		return self::clean_value( $decoded, 0 );
	}

	/**
	 * Cleans one value from decoded JSON. Text is sanitized, numbers and true/false are kept, lists are cleaned
	 * value by value, and everything else becomes null.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $depth Current nesting level.
	 * @return mixed
	 */
	private static function clean_value( $value, $depth ) {
		if ( is_array( $value ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return array();
			}
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean_key           = is_int( $key ) ? $key : sanitize_text_field( (string) $key );
				$clean[ $clean_key ] = self::clean_value( $item, $depth + 1 );
			}
			return $clean;
		}

		if ( is_string( $value ) ) {
			return sanitize_textarea_field( $value );
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}

		return null;
	}
}
