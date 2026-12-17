<?php
/**
 * Plugin entry point.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §7, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		// Delete export files older than 24 hours (SPEC Must never 4, Decision 4).
		add_action( Files::PRUNE_HOOK, array( Files::class, 'prune_expired' ) );

		// The only route to an export's body: an authenticated, nonce-checked request (SPEC Must never 4).
		add_action( 'admin_post_' . Download::ACTION, array( Download::class, 'handle' ) );

		// One batch of a background export (SPEC §7 ExportJob, §8).
		add_action( ExportJob::HOOK, array( ExportJob::class, 'run_batch' ) );

		// The export screen's routes: start, progress, cancel and the preview (SPEC F1).
		add_action( 'rest_api_init', array( Admin\ExportRest::class, 'register' ) );

		// wp performant-orders export (SPEC F7), only under WP-CLI.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-orders export', array( Cli::class, 'export' ) );
		}

		// WooCommerce → Order Export (SPEC F1, Decision 7), in the admin only.
		if ( is_admin() ) {
			Admin\ExportScreen::register();
			// The profile editor's save and delete (SPEC F4).
			Admin\ProfileActions::register();
			// "Export with Order Export" on the Orders list (SPEC F1).
			Admin\BulkExport::register();
			// Past exports' Delete (SPEC F6).
			Admin\PastExports::register();
			// Our facts in Site Health → Info (SPEC F8, CORE C8).
			SiteHealth::register();
			// "Keep data" on uninstall (SPEC §10, CORE C12).
			Lifecycle::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfexport_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFEXPORT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFEXPORT_FILE, true );
		}
	}
}
