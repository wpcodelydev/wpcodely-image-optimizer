<?php
/**
 * Premium-only: the scan webhook (Business / Professional plans).
 *
 * This file lives in /includes/premium/ and has the __premium_only suffix, so Freemius removes it from the free zip.
 * The free code only touches this class inside blocks that Freemius also removes.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Webhook {

	const MAX_URL_LEN = 2048;
	const MAX_SECRET  = 200;

	/**
	 * Send the webhook after every finished scan.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'pixgoo_scan_completed', array( __CLASS__, 'on_scan_completed' ), 20, 2 );
	}

	/**
	 * Check a webhook URL: https only, valid, no credentials in the URL.
	 *
	 * @param string $url Raw URL.
	 * @return array{ok:bool,url:string,error:string} Empty URL is ok (webhook off).
	 */
	public static function validate_webhook_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return array( 'ok' => true, 'url' => '', 'error' => '' );
		}
		if ( strlen( $url ) > self::MAX_URL_LEN ) {
			return array( 'ok' => false, 'url' => '', 'error' => __( 'The webhook URL is too long.', 'wpcodely-image-optimizer' ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return array( 'ok' => false, 'url' => '', 'error' => __( 'The webhook URL must start with https://', 'wpcodely-image-optimizer' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return array( 'ok' => false, 'url' => '', 'error' => __( 'The webhook URL must not contain a username or password.', 'wpcodely-image-optimizer' ) );
		}
		$clean = esc_url_raw( $url, array( 'https' ) );
		if ( '' === $clean || ! wp_http_validate_url( $clean ) ) {
			return array( 'ok' => false, 'url' => '', 'error' => __( 'The webhook URL is not valid or points to a private/local address.', 'wpcodely-image-optimizer' ) );
		}
		return array( 'ok' => true, 'url' => $clean, 'error' => '' );
	}

	/**
	 * Clean a secret: no control characters, trimmed, max 200 chars. Not run through text filters on purpose.
	 *
	 * @param mixed $secret Raw secret.
	 * @return string
	 */
	public static function sanitize_webhook_secret( $secret ) {
		$secret = preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $secret );
		$secret = trim( (string) $secret );
		return substr( $secret, 0, self::MAX_SECRET );
	}

	/**
	 * Small JSON body. No file paths and no user data.
	 *
	 * @param string     $event  Event name.
	 * @param array|null $status Final scan status.
	 * @param array|null $entry  Scan history entry.
	 * @return array
	 */
	public static function build_payload( $event, $status = null, $entry = null ) {
		$status = is_array( $status ) ? $status : array();
		$entry  = is_array( $entry ) ? $entry : array();
		return array(
			'event'             => (string) $event,
			'site_url'          => home_url(),
			'scan_type'         => isset( $status['scan_type'] ) ? sanitize_key( (string) $status['scan_type'] ) : '',
			'trigger'           => isset( $status['trigger'] ) ? sanitize_key( (string) $status['trigger'] ) : '',
			'used_count'        => isset( $entry['usedCount'] ) ? (int) $entry['usedCount'] : 0,
			'unused_count'      => isset( $entry['unusedCount'] ) ? (int) $entry['unusedCount'] : 0,
			'unused_size_bytes' => isset( $entry['unusedSizeBytes'] ) ? (int) $entry['unusedSizeBytes'] : 0,
			'unused_size'       => isset( $entry['formattedUnusedSize'] ) ? (string) $entry['formattedUnusedSize'] : '0 B',
			'timestamp'         => gmdate( 'c' ),
		);
	}

	/**
	 * Headers for a webhook request (signature only when a secret is set).
	 *
	 * @param string $event  Event name.
	 * @param string $body   JSON body.
	 * @param string $secret Secret or ''.
	 * @return array
	 */
	public static function build_headers( $event, $body, $secret ) {
		$headers = array(
			'Content-Type'   => 'application/json; charset=utf-8',
			'X-PixGoo-Event' => (string) $event,
			'User-Agent'     => 'WPCodely/' . ( defined( 'PIXGOO_VERSION' ) ? PIXGOO_VERSION : '1' ),
		);
		if ( '' !== $secret ) {
			$headers['X-PixGoo-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}
		return $headers;
	}

	/**
	 * Send the request. Never logs the URL or the secret.
	 *
	 * @param string $url      Validated https URL.
	 * @param string $secret   Secret or ''.
	 * @param array  $payload  Payload.
	 * @param bool   $blocking true for the test button, false for real scans.
	 * @return array{ok:bool,message:string,code:int}
	 */
	public static function send( $url, $secret, $payload, $blocking ) {
		$body = wp_json_encode( $payload );
		$res  = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => $blocking ? 10 : 5,
				'redirection' => 0,
				'blocking'    => (bool) $blocking,
				'sslverify'   => true,
				'headers'     => self::build_headers( (string) $payload['event'], (string) $body, (string) $secret ),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				/* translators: %s: error text from WordPress HTTP API */
				'message' => sprintf( __( 'Could not send the request: %s', 'wpcodely-image-optimizer' ), $res->get_error_message() ),
			);
		}
		if ( ! $blocking ) {
			return array( 'ok' => true, 'code' => 0, 'message' => '' );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			/* translators: %d: HTTP status code */
			return array( 'ok' => true, 'code' => $code, 'message' => sprintf( __( 'Test sent. The server answered with HTTP %d.', 'wpcodely-image-optimizer' ), $code ) );
		}
		if ( $code >= 300 && $code < 400 ) {
			/* translators: %d: HTTP status code */
			return array( 'ok' => false, 'code' => $code, 'message' => sprintf( __( 'The server answered with a redirect (HTTP %d). Use the final URL.', 'wpcodely-image-optimizer' ), $code ) );
		}
		/* translators: %d: HTTP status code */
		return array( 'ok' => false, 'code' => $code, 'message' => sprintf( __( 'The server answered with HTTP %d.', 'wpcodely-image-optimizer' ), $code ) );
	}

	/**
	 * Hook: a scan finished. Sends the webhook (non-blocking) when enabled and valid.
	 *
	 * @param array $status Final scan status.
	 * @param array $entry  History entry.
	 */
	public static function on_scan_completed( $status = array(), $entry = array() ) {
		try {
			if ( ! class_exists( 'PixGoo_Settings' ) ) {
				return;
			}
			$settings = PixGoo_Settings::instance()->get_settings();
			if ( ! is_array( $settings ) || empty( $settings['enablePlugin'] ) ) {
				return;
			}
			// Business / Professional feature: nothing is sent on the Free plan, whatever is stored.
			if ( ! class_exists( 'PixGoo_License' ) || ! PixGoo_License::can_use__premium_only( 'webhook' ) ) {
				return;
			}
			$check = self::validate_webhook_url( isset( $settings['webhookUrl'] ) ? $settings['webhookUrl'] : '' );
			if ( ! $check['ok'] || '' === $check['url'] ) {
				return;
			}
			$secret = isset( $settings['webhookSecret'] ) ? (string) $settings['webhookSecret'] : '';
			self::send( $check['url'], $secret, self::build_payload( 'scan.completed', $status, $entry ), false );
		} catch ( \Throwable $e ) {
			// A webhook problem must never break the scan.
			return;
		}
	}
}
