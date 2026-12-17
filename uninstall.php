<?php
/**
 * Uninstall: removes the options, transients, scheduled events and exports folder on every site, unless
 * the site ticked "Keep data" (SPEC §10). Lifecycle::uninstall() does the work.
 *
 * @package Performant\OrderExport
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// On a PHP or WordPress too old for the plugin, it never ran, so stored nothing; its classes would not load.
if ( Performant\OrderExport\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\OrderExport\Autoloader::register( __DIR__ . '/src' );
	Performant\OrderExport\Lifecycle::uninstall();
}
