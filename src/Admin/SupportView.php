<?php
/**
 * The export screen's Copy diagnostics view.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Diagnostics;

/**
 * `view=support` of the export screen: the Diagnostics block in a read-only textarea (works without
 * JavaScript) and a Copy button the script reveals (SPEC F8, CORE C8). The facts are built only here.
 */
final class SupportView {

	public const SCRIPT = 'perfexport-admin-support';

	/**
	 * The copy script.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/admin-support.js', PERFEXPORT_FILE ), array( 'wp-a11y', 'wp-i18n' ), PERFEXPORT_VERSION, true );
		wp_set_script_translations( self::SCRIPT, 'performant-order-export-for-woocommerce' );
	}

	/**
	 * The view. ExportScreen::render() checks the capability first.
	 */
	public static function render(): void {
		$back = add_query_arg( 'page', ExportScreen::SLUG, admin_url( 'admin.php' ) );
		?>
		<div class="wrap" id="perfexport-support">
			<h1><?php esc_html_e( 'Copy diagnostics', 'performant-order-export-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'Paste this into a support request. It holds versions and settings only: no customer, order, user, profile or file names.', 'performant-order-export-for-woocommerce' ); ?></p>
			<p><label for="perfexport-diagnostics"><?php esc_html_e( 'Diagnostics', 'performant-order-export-for-woocommerce' ); ?></label></p>
			<textarea id="perfexport-diagnostics" class="large-text code" rows="24" readonly><?php echo esc_textarea( Diagnostics::text() ); ?></textarea>
			<p>
				<button type="button" class="button button-primary" id="perfexport-copy-diagnostics" hidden><?php esc_html_e( 'Copy diagnostics', 'performant-order-export-for-woocommerce' ); ?></button>
				<span id="perfexport-copy-status"></span>
			</p>
			<p><a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Back to Order Export', 'performant-order-export-for-woocommerce' ); ?></a></p>
		</div>
		<?php
	}
}
