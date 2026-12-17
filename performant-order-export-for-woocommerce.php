<?php
/**
 * Plugin Name:       Performant Order Export for WooCommerce
 * Description:       Export WooCommerce orders to CSV with exactly the columns your bookkeeper wants. Big stores export without timeouts.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.3
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-order-export-for-woocommerce
 *
 * @package Performant\OrderExport
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFEXPORT_VERSION', '0.1.0' );
define( 'PERFEXPORT_FILE', __FILE__ );
define( 'PERFEXPORT_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\OrderExport\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\OrderExport\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\OrderExport\Autoloader::register( __DIR__ . '/src' );

// The daily clean-up of expired export files (SPEC Decision 4). Deactivation stops it and every pending batch (SPEC §10).
register_activation_hook( __FILE__, array( Performant\OrderExport\Files::class, 'schedule' ) );
register_deactivation_hook( __FILE__, array( Performant\OrderExport\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\OrderExport\Plugin::class, 'boot' ) );
