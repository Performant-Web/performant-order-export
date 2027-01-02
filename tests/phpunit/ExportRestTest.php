<?php
/**
 * The export screen's REST routes, through rest_do_request().
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Summary;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers Admin\ExportRest (SPEC §7, F1).
 */
class ExportRestTest extends WP_UnitTestCase {

	private const BASE = '/perfexport/v1';

	/**
	 * Job ids started by a test, cancelled at tear-down so their files go.
	 *
	 * @var string[]
	 */
	private array $jobs = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A fresh server, so rest_api_init registers our routes.
		rest_get_server();
		Profiles::save( $this->profile( 'Test', array( 'order_number', 'total' ) ) );
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' ); // WooCommerce's role caps are not installed in the test site.
		wp_set_current_user( $admin->ID );
	}

	public function tear_down() {
		foreach ( $this->jobs as $id ) {
			ExportJob::cancel( $id );
			$status = ExportJob::status( $id );
			if ( $status && isset( $status['file_id'] ) ) {
				wp_delete_file( (string) Files::path_for( $status['file_id'] ) );
			}
		}
		delete_option( 'perfexport_job_running' );
		delete_option( Profiles::OPTION );
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's server, reset.
		parent::tear_down();
	}

	/**
	 * A profile with the given columns and layout.
	 *
	 * @param string               $name   Its name (its id is the slug).
	 * @param string[]             $keys   Column keys.
	 * @param array<string, mixed> $layout Rows layout.
	 */
	private function profile( string $name, array $keys, array $layout = array() ): Profile {
		return Profile::from_array(
			array(
				'name'    => $name,
				'columns' => $keys,
				'layout'  => $layout,
			)
		);
	}

	/**
	 * Completed orders, each with $items lines of their own product.
	 *
	 * @param int $count How many orders.
	 * @param int $items Lines per order.
	 * @return int[] Their ids, ascending.
	 */
	private function make_orders( int $count, int $items = 1 ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$order = wc_create_order();
			for ( $j = 0; $j < $items; $j++ ) {
				$product = new \WC_Product_Simple();
				$product->set_name( 'Mug ' . $j );
				$product->set_regular_price( '10' );
				$product->save();
				$order->add_product( $product, 1 );
			}
			$order->calculate_totals( false );
			$order->set_status( 'completed' );
			$order->save();
			$ids[] = $order->get_id();
		}
		return $ids;
	}

	/**
	 * Send a request to one of our routes.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under our namespace.
	 * @param array<string, mixed> $body   Parameters.
	 */
	private function request( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::BASE . $path );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_do_request( $request );
		if ( isset( $response->get_data()['id'] ) && is_string( $response->get_data()['id'] ) ) {
			$this->jobs[] = $response->get_data()['id'];
		}
		return $response;
	}

	/**
	 * Run the job's queued batches by calling the action's callback.
	 *
	 * @param string $id The job id.
	 */
	private function run_batches( string $id ): void {
		$batches = 0;
		while ( $batches++ < 20 && 'running' === ExportJob::status( $id )['status'] ) {
			as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
			ExportJob::run_batch( $id );
		}
	}

	public function test_start_then_status_gives_done_with_a_download_url(): void {
		$this->make_orders( 2 );
		$start = $this->request( 'POST', '/exports', array( 'profile' => 'test' ) );
		$this->assertSame( 201, $start->get_status() );
		$id = $start->get_data()['id'];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $id );
		$this->assertSame( 'running', $start->get_data()['status'] );
		$this->assertSame( 2, $start->get_data()['total'] );

		$current = $this->request( 'GET', '/exports/current' );
		$this->assertSame( 200, $current->get_status() );
		$this->assertSame( $id, $current->get_data()['id'] );

		$this->run_batches( $id );
		$status = $this->request( 'GET', '/exports/' . $id );
		$this->assertSame( 200, $status->get_status() );
		$this->assertSame( 'done', $status->get_data()['status'] );
		$this->assertSame( 2, $status->get_data()['written'] );
		$this->assertStringContainsString( 'action=perfexport_download', $status->get_data()['download_url'] );

		$this->assertSame( 409, $this->request( 'DELETE', '/exports/' . $id )->get_status(), 'A finished job cannot be cancelled.' );
		$this->assertSame( 204, $this->request( 'GET', '/exports/current' )->get_status() );
	}

	public function test_starting_with_order_ids_forgets_the_ticked_orders(): void {
		$ids = $this->make_orders( 2 );
		\Performant\OrderExport\Admin\BulkExport::remember( get_current_user_id(), $ids );
		$start = $this->request(
			'POST',
			'/exports',
			array(
				'profile'   => 'test',
				'order_ids' => $ids,
			)
		);
		$this->assertSame( 201, $start->get_status() );
		$this->assertSame( 2, $start->get_data()['total'] );
		$this->assertSame( array(), \Performant\OrderExport\Admin\BulkExport::selection( get_current_user_id() ) );
	}

	public function test_cancel_of_a_running_job_and_a_second_start_is_busy(): void {
		$this->make_orders( 1 );
		$id   = $this->request( 'POST', '/exports', array( 'profile' => 'test' ) )->get_data()['id'];
		$busy = $this->request( 'POST', '/exports', array( 'profile' => 'test' ) );
		$this->assertSame( 409, $busy->get_status() );
		$this->assertSame( 'perfexport_busy', $busy->get_data()['code'] );

		$cancel = $this->request( 'DELETE', '/exports/' . $id );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertSame( 'cancelled', $cancel->get_data()['status'] );
	}

	public function test_errors_unknown_profile_bad_dates_unknown_id(): void {
		$missing = $this->request( 'POST', '/exports', array( 'profile' => 'nope' ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'perfexport_profile_not_found', $missing->get_data()['code'] );

		foreach ( array( '/exports', '/preview' ) as $path ) {
			$bad = $this->request(
				'POST',
				$path,
				array(
					'profile' => 'test',
					'from'    => '2026-02-01',
					'to'      => '2026-01-01',
				)
			);
			$this->assertSame( 400, $bad->get_status(), $path );
			$this->assertSame( 'perfexport_invalid_filters', $bad->get_data()['code'] );
			$this->assertSame( 'The &quot;from&quot; date is after the &quot;to&quot; date.', $bad->get_data()['message'] );
		}

		$this->assertSame( 404, $this->request( 'GET', '/exports/' . str_repeat( 'a', 32 ) )->get_status() );
		$this->assertSame( 404, $this->request( 'DELETE', '/exports/' . str_repeat( 'a', 32 ) )->get_status() );
	}

	public function test_a_subscriber_is_refused_on_every_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$id     = str_repeat( 'a', 32 );
		$routes = array(
			array( 'POST', '/exports' ),
			array( 'GET', '/exports/current' ),
			array( 'GET', '/exports/' . $id ),
			array( 'DELETE', '/exports/' . $id ),
			array( 'POST', '/preview' ),
		);
		foreach ( $routes as list( $method, $path ) ) {
			$params = array(
				'profile'          => 'test',
				'coupons'          => 'spring',
				'shipping_methods' => array( 'flat_rate' ),
			);
			$this->assertSame( 403, $this->request( $method, $path, $params )->get_status(), $method . ' ' . $path );
		}
		$this->assertNull( ExportJob::current(), 'Nothing started.' );
	}

	public function test_preview_gives_the_header_and_five_rows_in_id_order_without_a_job(): void {
		$ids     = $this->make_orders( 7 );
		$preview = $this->request( 'POST', '/preview', array( 'profile' => 'test' ) );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( array( 'Order number', 'Total' ), $preview->get_data()['columns'] );
		$numbers = array_map( static fn( array $row ): int => (int) $row[0], $preview->get_data()['rows'] );
		$this->assertSame( array_slice( $ids, 0, 5 ), $numbers );
		$this->assertContainsOnly( 'string', $preview->get_data()['rows'][0] );
		$this->assertNull( ExportJob::current(), 'The preview starts no job.' );
	}

	public function test_preview_of_a_summary_profile_gives_the_summary_of_the_first_orders(): void {
		Profiles::save( $this->profile( 'Sums', array( 'order_number' ), array( 'per' => 'summary' ) ) );
		$ids     = $this->make_orders( 3, 2 );
		$preview = $this->request( 'POST', '/preview', array( 'profile' => 'sums' ) );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( Summary::header(), $preview->get_data()['columns'] );
		$this->assertTrue( $preview->get_data()['summary'] );

		$expected = new Summary();
		foreach ( $ids as $id ) {
			$expected->add_order( wc_get_order( $id ) );
		}
		$this->assertSame( array_slice( $expected->rows( array() ), 0, 5 ), $preview->get_data()['rows'] );
		$this->assertCount( 5, $preview->get_data()['rows'], 'Six products, five rows.' );
	}

	public function test_a_summary_preview_of_filters_matching_no_order_has_the_header_and_no_rows(): void {
		Profiles::save( $this->profile( 'Sums', array( 'order_number' ), array( 'per' => 'summary' ) ) );
		$this->make_orders( 2 );
		$preview = $this->request(
			'POST',
			'/preview',
			array(
				'profile' => 'sums',
				'coupons' => 'nosuchcoupon',
			)
		);
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( Summary::header(), $preview->get_data()['columns'] );
		$this->assertSame( array(), $preview->get_data()['rows'] );
	}

	public function test_a_summary_preview_of_orders_without_line_items_has_no_rows(): void {
		Profiles::save( $this->profile( 'Sums', array( 'order_number' ), array( 'per' => 'summary' ) ) );
		$this->make_orders( 2, 0 );
		$preview = $this->request( 'POST', '/preview', array( 'profile' => 'sums' ) );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( array(), $preview->get_data()['rows'] );
	}

	public function test_a_summary_preview_is_refused_without_the_capability(): void {
		Profiles::save( $this->profile( 'Sums', array( 'order_number' ), array( 'per' => 'summary' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->request( 'POST', '/preview', array( 'profile' => 'sums' ) )->get_status() );
	}

	public function test_preview_counts_rows_not_orders_in_item_layout(): void {
		Profiles::save( $this->profile( 'Items', array( 'order_number', 'item_name' ), array( 'per' => 'item' ) ) );
		$first   = $this->make_orders( 1, 3 )[0];
		$others  = $this->make_orders( 3 );
		$preview = $this->request( 'POST', '/preview', array( 'profile' => 'items' ) );
		$numbers = array_map( static fn( array $row ): int => (int) $row[0], $preview->get_data()['rows'] );
		$this->assertSame( array( $first, $first, $first, $others[0], $others[1] ), $numbers );
	}

	public function test_preview_with_a_product_matching_no_order_has_no_rows(): void {
		$this->make_orders( 2 );
		$preview = $this->request(
			'POST',
			'/preview',
			array(
				'profile'    => 'test',
				'product_id' => 999999,
			)
		);
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( array(), $preview->get_data()['rows'] );
	}

	public function test_preview_and_export_apply_coupon_and_shipping_overrides(): void {
		$ids  = $this->make_orders( 3 );
		$tags = array(
			0 => array( 'Spring', 'flat_rate' ),
			2 => array( 'vip', 'local_pickup' ),
		);
		foreach ( $tags as $at => $pair ) {
			$order  = wc_get_order( $ids[ $at ] );
			$coupon = new \WC_Order_Item_Coupon();
			$coupon->set_code( strtolower( $pair[0] ) );
			$order->add_item( $coupon );
			$line = new \WC_Order_Item_Shipping();
			$line->set_method_id( $pair[1] );
			$order->add_item( $line );
			$order->save();
		}

		$both    = array(
			'profile'          => 'test',
			'coupons'          => 'SPRING, vip',
			'shipping_methods' => array( 'flat_rate', 'local_pickup' ),
		);
		$preview = $this->request( 'POST', '/preview', $both );
		$this->assertSame( 200, $preview->get_status() );
		$numbers = array_map( static fn( array $row ): int => (int) $row[0], $preview->get_data()['rows'] );
		$this->assertSame( array( $ids[0], $ids[2] ), $numbers );

		$mismatch = array(
			'profile'          => 'test',
			'coupons'          => array( 'vip' ),
			'shipping_methods' => array( 'flat_rate' ),
		);
		$one      = $this->request( 'POST', '/preview', $mismatch );
		$this->assertSame( array(), $one->get_data()['rows'] );

		$vip   = array(
			'profile' => 'test',
			'coupons' => array( 'vip' ),
		);
		$start = $this->request( 'POST', '/exports', $vip );
		$this->assertSame( 201, $start->get_status() );
		$id = $start->get_data()['id'];
		$this->run_batches( $id );
		$this->assertSame( 1, ExportJob::status( $id )['written'] );
	}

	public function test_starting_an_excel_profile_without_zip_is_a_400(): void {
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Excel',
					'columns' => array( 'order_number' ),
					'file'    => array( 'format' => 'xlsx' ),
				)
			)
		);
		$property = perfexport_accessible( new \ReflectionProperty( \Performant\OrderExport\XlsxWriter::class, 'zip_class' ) );
		$property->setValue( null, 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );
		try {
			$response = $this->request( 'POST', '/exports', array( 'profile' => 'excel' ) );
		} finally {
			$property->setValue( null, 'ZipArchive' );
		}
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfexport_no_zip', $response->get_data()['code'] );
	}
}
