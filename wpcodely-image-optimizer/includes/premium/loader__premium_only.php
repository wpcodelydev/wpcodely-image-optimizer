<?php
/**
 * Premium-only loader for WPCodely.
 *
 * Included from wpcodely-image-optimizer.php inside an pixgoo_fs()->is__premium_only() block, so it never
 * exists in the free zip. It loads the plan class and, for licensed sites only, the File Manager
 * (a Pro feature).
 *
 * @package WPCodely
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once __DIR__ . '/class-pixgoo-premium-features__premium_only.php';

// Pro features that need no base class. Each class still checks the plan before it does anything.
// The files listed here are also named in the "@fs_premium_only" header of wpcodely-image-optimizer.php, so they are not in the free zip.
require_once __DIR__ . '/class-pixgoo-webhook__premium_only.php';
require_once dirname( __DIR__ ) . '/class-pixgoo-reference-replacer.php';
require_once dirname( __DIR__ ) . '/class-pixgoo-scheduler.php';

// File Manager is a Pro feature: load it only when the site has a paid plan (or the dev override).
// Order matters: same order the main file used before the split.
if ( 'free' !== PixGoo_Premium_Features::get_plan() ) {
	$pixgoo_fm_files = array(
		'class-pixgoo-fm-security.php',
		'class-pixgoo-fm-core.php',
		'class-pixgoo-fm-media-sync.php',
		'class-pixgoo-fm-logger.php',
		'class-pixgoo-fm-background-jobs.php',
		'class-pixgoo-fm-acl.php',
		'class-pixgoo-fm-operation-restrictions.php',
		'class-pixgoo-fm-ajax.php',
	);
	foreach ( $pixgoo_fm_files as $pixgoo_fm_file ) {
		require_once PIXGOO_PLUGIN_DIR . 'includes/' . $pixgoo_fm_file;
	}
	unset( $pixgoo_fm_files, $pixgoo_fm_file );
}
