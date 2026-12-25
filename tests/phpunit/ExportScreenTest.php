<?php
/**
 * The export screen: WooCommerce → Order Export.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Admin\BulkExport;
use Performant\OrderExport\Admin\ExportScreen;
use Performant\OrderExport\Admin\PastExports;
use Performant\OrderExport\Files;
use Performant\OrderExport\History;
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
		foreach ( History::all() as $entry ) {
			History::delete( $entry['file_id'] );
		}
		delete_option( History::OPTION );
		unset( $_GET['file'] );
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

	public function test_render_shows_the_saved_coupons_and_a_checkbox_per_shipping_method(): void {
		$this->as_admin();
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Shipping',
					'columns' => array( 'order_number' ),
					'filters' => array(
						'coupons'          => 'SPRING, summer',
						'shipping_methods' => array( 'flat_rate', 'gone_method' ),
					),
				)
			)
		);
		$_GET['profile'] = 'shipping';
		$html            = $this->render();

		$this->assertStringContainsString( 'id="coupons" name="coupons" value="spring, summer"', $html );
		$this->assertStringContainsString( 'Orders that used any of these codes, separated by commas.', $html );
		$this->assertMatchesRegularExpression( '#name="shipping_methods\[\]" value="flat_rate" checked=\'checked\'#', $html );
		$this->assertMatchesRegularExpression( '#name="shipping_methods\[\]" value="free_shipping"(?! checked)#', $html );
		$this->assertMatchesRegularExpression( '#value="gone_method" checked=\'checked\' /> gone_method \(unavailable\)#', $html );
	}

	public function test_the_filter_rows_add_no_queries_over_the_old_ones(): void {
		$filters = ExportScreen::filters( Profile::starter() );
		global $wpdb;
		$count = function ( array $f ) use ( $wpdb ): int {
			$before = $wpdb->num_queries;
			ob_start();
			\Performant\OrderExport\Admin\FilterRows::render( $f );
			ob_end_clean();
			return $wpdb->num_queries - $before;
		};
		$count( $filters ); // Warm caches.
		$without = $filters;
		unset( $without['coupons'], $without['shipping_methods'] );
		$this->assertLessThanOrEqual( $count( $without ), $count( $filters ) );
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

	/**
	 * Record a past export whose file is $age seconds old, or has no file when $age is null.
	 *
	 * @param int      $finished When it finished.
	 * @param string   $name     The profile's name.
	 * @param int|null $age      The file's age in seconds, or null for none.
	 * @param int      $user_id  Who ran it.
	 */
	private function past( int $finished, string $name, ?int $age, int $user_id ): string {
		$id = Files::new_id();
		if ( null !== $age ) {
			$this->assertNull( Files::ensure_dir() );
			$path = (string) Files::path_for( $id );
			file_put_contents( $path, Files::STUB ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			touch( $path, time() - $age ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
		History::record(
			array(
				'file_id'      => $id,
				'profile_name' => $name,
				'finished'     => $finished,
				'orders'       => 2,
				'rows'         => 3,
				'bytes'        => 2048,
				'user_id'      => $user_id,
			)
		);
		return $id;
	}

	public function test_past_exports_list_newest_first_with_expiry_and_who(): void {
		$this->as_admin();
		$me      = get_current_user_id();
		$gone_id = self::factory()->user->create();
		wp_delete_user( $gone_id );
		// Recorded oldest first, so the list is newest first only because History sorts it.
		$pruned = $this->past( time() - 7200, 'Pruned profile', null, $gone_id );
		$fresh  = $this->past( time() - 3600, 'Fresh profile', HOUR_IN_SECONDS, $me );
		$html   = $this->render();

		$this->assertStringContainsString( '<h2>Past exports</h2>', $html );
		$this->assertLessThan( strpos( $html, 'Pruned profile' ), strpos( $html, 'Fresh profile' ), 'Newest first.' );
		$this->assertStringContainsString( 'Expires in 23 hours', $html );
		$this->assertStringContainsString( '>Expired<', $html );
		$this->assertStringContainsString( '>2 KB<', $html );
		$this->assertStringContainsString( '>' . wp_get_current_user()->display_name . '<', $html );
		$this->assertStringContainsString( '>Deleted user<', $html );
		$this->assertStringContainsString( 'file=' . $fresh, $html, 'Download and Delete on the live row.' );
		$this->assertStringNotContainsString( 'file=' . $pruned, $html, 'No Download or Delete on the expired row.' );
	}

	public function test_no_past_exports_shows_the_empty_message(): void {
		$this->as_admin();

		$this->assertStringContainsString( 'No exports yet. Finished exports are listed here for 24 hours.', $this->render() );
	}

	public function test_render_runs_six_queries_or_fewer_with_past_exports(): void {
		$this->as_admin();
		$this->past( time() - 60, 'One', HOUR_IN_SECONDS, get_current_user_id() );
		$this->render();

		global $wpdb;
		$before = $wpdb->num_queries;
		wp_cache_delete( History::OPTION, 'options' );
		$this->render();
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before );
	}

	/**
	 * Run the Delete handler and return the wp_die() status, or 0 when it got past the guard.
	 *
	 * @param string $file_id The file id.
	 * @param string $nonce   The nonce.
	 */
	private function delete_status( string $file_id, string $nonce ): int {
		$_GET['file']     = $file_id;
		$_GET['_wpnonce'] = $nonce;
		add_filter( 'wp_redirect', static fn() => false );
		try {
			PastExports::handle_delete();
		} catch ( \WPDieException $e ) {
			return (int) $e->getCode();
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
		return 0;
	}

	public function test_delete_refuses_a_wrong_nonce_and_a_subscriber(): void {
		$this->as_admin();
		$file = $this->past( time(), 'Keep', HOUR_IN_SECONDS, get_current_user_id() );

		$this->assertSame( 403, $this->delete_status( $file, 'wrong' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->delete_status( $file, wp_create_nonce( PastExports::NONCE_PREFIX . $file ) ) );

		$this->assertSame( array( $file ), array_column( History::all(), 'file_id' ), 'Nothing was deleted.' );
		$this->assertFileExists( (string) Files::path_for( $file ) );
	}
}
