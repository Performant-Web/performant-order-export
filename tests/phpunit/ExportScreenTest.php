<?php
/**
 * The export screen: WooCommerce → Order Export.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Admin\BulkExport;
use Performant\OrderExport\Admin\ExportScreen;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Query;
use WP_UnitTestCase;

/**
 * Covers Admin\ExportScreen (SPEC F1, Decision 7, §8).
 */
class ExportScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A clean menu per test.
	}

	public function tear_down() {
		delete_option( Profiles::OPTION );
		unset( $_GET['profile'], $_GET['selection'], $_GET['_wpnonce'] );
		BulkExport::forget( get_current_user_id() );
		wp_dequeue_script( ExportScreen::SCRIPT );
		parent::tear_down();
	}

	/**
	 * An administrator who may manage WooCommerce (its role caps are not installed in the test site).
	 */
	private function as_admin(): void {
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin->ID );
	}

	/**
	 * The screen's HTML.
	 */
	private function render(): string {
		ob_start();
		ExportScreen::render();
		return (string) ob_get_clean();
	}

	public function test_a_remembered_selection_shows_its_count_and_no_filters(): void {
		$this->as_admin();
		BulkExport::remember( get_current_user_id(), array( 7, 4 ) );
		$_GET['selection'] = '1';
		$html              = $this->render();

		$this->assertStringContainsString( 'Exporting the 2 orders you ticked in the Orders list.', $html );
		$this->assertStringNotContainsString( 'type="date"', $html );
		$this->assertStringNotContainsString( 'Any currency', $html );
		$this->assertStringContainsString( '<select id="profile"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="order_ids[]" value="7" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="order_ids[]" value="4" />', $html );
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$this->assertStringContainsString( '<input type="hidden" name="statuses[]" value="' . $status . '" />', $html );
		}
		$this->assertStringContainsString( 'Choose orders by filter instead', $html );
		$this->assertSame( array( 7, 4 ), BulkExport::selection( get_current_user_id() ), 'Kept until an export starts.' );
	}

	public function test_no_remembered_selection_shows_the_notice_and_the_filters(): void {
		$this->as_admin();
		$_GET['selection'] = '1';
		$html              = $this->render();

		$this->assertStringContainsString( 'The ticked orders are no longer remembered. Tick them again in the Orders list.', $html );
		$this->assertStringContainsString( 'type="date"', $html );
		$this->assertStringNotContainsString( 'order_ids[]', $html );
	}

	public function test_choosing_filters_instead_forgets_the_selection_only_with_the_nonce(): void {
		$this->as_admin();
		BulkExport::remember( get_current_user_id(), array( 7 ) );
		$_GET['selection'] = '0';
		$_GET['_wpnonce']  = 'wrong';
		$this->render();
		$this->assertSame( array( 7 ), BulkExport::selection( get_current_user_id() ) );

		$_GET['_wpnonce'] = wp_create_nonce( 'perfexport_forget_selection' );
		$html             = $this->render();
		$this->assertSame( array(), BulkExport::selection( get_current_user_id() ) );
		$this->assertStringContainsString( 'type="date"', $html );
		$this->assertStringNotContainsString( 'no longer remembered', $html );
	}

	public function test_render_shows_the_profile_dates_and_default_statuses(): void {
		$this->as_admin();
		$html = $this->render();

		$this->assertMatchesRegularExpression( '#<select id="profile"[^>]*>\s*<option value="bookkeeping"[^>]*selected[^>]*>Bookkeeping</option>#', $html );
		foreach ( array( 'Date created', 'Date paid', 'Date completed' ) as $type ) {
			$this->assertStringContainsString( '>' . $type . '</option>', $html );
		}
		$defaults = Query::default_statuses();
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			$checkbox = '<input type="checkbox" name="statuses[]" value="' . $status . '"';
			$this->assertStringContainsString( $checkbox, $html );
			$this->assertSame( in_array( $status, $defaults, true ), str_contains( $html, $checkbox . " checked='checked'" ), $status );
		}

		$first = new \DateTimeImmutable( 'first day of last month', wp_timezone() );
		$this->assertStringContainsString( 'id="from" name="from" value="' . $first->format( 'Y-m-d' ) . '"', $html );
		$this->assertStringContainsString( 'id="to" name="to" value="' . $first->modify( 'last day of this month' )->format( 'Y-m-d' ) . '"', $html );
		$this->assertStringContainsString( 'Any currency', $html );
		$this->assertStringContainsString( 'Any payment method', $html );
		$this->assertStringContainsString( 'woocommerce_json_search_products_and_variations', $html );
	}

	public function test_profile_in_the_url_shows_its_saved_filters_and_an_unknown_one_the_first(): void {
		$this->as_admin();
		Profiles::save( Profile::starter() );
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Quarter',
					'columns' => array( 'order_number' ),
					'filters' => array(
						'date_type' => 'paid',
						'from'      => '2026-01-01',
						'to'        => '2026-03-31',
						'statuses'  => array( 'wc-on-hold' ),
					),
				)
			)
		);

		$_GET['profile'] = 'quarter';
		$html            = $this->render();
		$this->assertMatchesRegularExpression( '#<option value="quarter"[^>]*selected#', $html );
		$this->assertStringContainsString( 'value="2026-01-01"', $html );
		$this->assertMatchesRegularExpression( "#<option value=\"paid\" selected='selected'>#", $html );
		$this->assertStringContainsString( 'value="wc-on-hold" checked=\'checked\'', $html );

		$_GET['profile'] = 'no-such-profile';
		$this->assertMatchesRegularExpression( '#<option value="bookkeeping"[^>]*selected#', $this->render() );
	}

	public function test_a_subscriber_gets_no_menu_and_the_page_dies(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ExportScreen::add_menu();
		global $submenu;
		$this->assertEmpty( $submenu['woocommerce'] ?? array() );

		$this->expectException( \WPDieException::class );
		ExportScreen::render(); // It dies before any output.
	}

	public function test_an_administrator_gets_woocommerce_order_export(): void {
		$this->as_admin();
		ExportScreen::add_menu();
		global $submenu;
		$this->assertSame( 'Order Export', $submenu['woocommerce'][0][0] );
		$this->assertSame( 'perfexport', $submenu['woocommerce'][0][2] );
	}

	public function test_the_script_loads_on_this_screen_only(): void {
		$this->as_admin();
		ExportScreen::add_menu();

		ExportScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( ExportScreen::SCRIPT, 'enqueued' ) );

		ExportScreen::enqueue( (string) get_plugin_page_hookname( 'perfexport', 'woocommerce' ) );
		$this->assertTrue( wp_script_is( ExportScreen::SCRIPT, 'enqueued' ) );
	}

	public function test_render_runs_six_queries_or_fewer_with_fifty_orders(): void {
		$this->as_admin();
		for ( $i = 0; $i < 50; $i++ ) {
			$order = wc_create_order();
			$order->set_status( 'completed' );
			$order->save();
		}

		global $wpdb;
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}
}
