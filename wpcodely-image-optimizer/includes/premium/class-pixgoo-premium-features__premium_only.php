<?php
/**
 * Premium-only: real plan detection for WPCodely.
 *
 * This file exists ONLY in the premium zip. Freemius removes it (and everything in /includes/premium/)
 * when it generates the free zip. The free code never references this class outside blocks that
 * Freemius also removes.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Premium_Features {

	/**
	 * Current plan: 'free' | 'business' | 'professional'.
	 *
	 * @return string
	 */
	public static function get_plan() {
		// Developer test override (only for testing with WP_FS__DEV_MODE enabled).
		if ( defined( 'PIXGOO_DEV_PRO' ) && defined( 'WP_FS__DEV_MODE' ) && WP_FS__DEV_MODE ) {
			if ( 'business' === PIXGOO_DEV_PRO ) {
				return 'business';
			}
			if ( 'professional' === PIXGOO_DEV_PRO || true === PIXGOO_DEV_PRO ) {
				return 'professional';
			}
			if ( false === PIXGOO_DEV_PRO ) {
				return 'free';
			}
		}

		if ( ! function_exists( 'pixgoo_fs' ) ) {
			return 'free';
		}

		if ( pixgoo_fs()->can_use_premium_code() ) {
			if ( pixgoo_fs()->is_plan( 'professional', true ) ) {
				return 'professional';
			}
			if ( pixgoo_fs()->is_plan( 'business', true ) ) {
				return 'business';
			}
		}

		return 'free';
	}

	/**
	 * License key of the active paid license (used to authenticate with the optimization server).
	 *
	 * @return string Empty string when there is no active paid license.
	 */
	public static function get_license_key() {
		if ( ! function_exists( 'pixgoo_fs' ) || 'free' === self::get_plan() ) {
			return '';
		}
		if ( ! method_exists( pixgoo_fs(), '_get_license' ) ) {
			return '';
		}
		$license = pixgoo_fs()->_get_license();
		if ( is_object( $license ) && ! empty( $license->secret_key ) ) {
			return (string) $license->secret_key;
		}
		return '';
	}
}