<?php
/**
 * Used Files Page Class for WPCodely.
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class PixGoo_Page_Used_Files {

	/**
	 * Render the Used Files page HTML.
	 */
	public function render() {
		if ( ! ( class_exists( 'PixGoo_Settings' ) ? PixGoo_Settings::can_user_access_pixgoo() : current_user_can( 'manage_options' ) ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wpcodely-image-optimizer' ) );
		}
		?>
		<div class="wrap pixgoo-wrap">
			<div id="pixgoo-plugin-root"></div>
		</div>
		<?php
	}
}
