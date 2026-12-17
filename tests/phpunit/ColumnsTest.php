<?php
/**
 * The column registry against the fixture orders.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_Order;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Columns and Column (SPEC §7, F2).
 */
class ColumnsTest extends WP_UnitTestCase {

	/**
	 * The fixture orders.
	 *
	 * @var array<string, WC_Order>
	 */
	private array $orders = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->orders = Orders::create();
	}

	/**
	 * Read a column by key.
	 *
	 * @param string   $key   Column key.
	 * @param WC_Order $order The order.
	 * @return mixed
	 */
	private function read( string $key, WC_Order $order ) {
		$column = Columns::get( $key );
		$this->assertInstanceOf( Column::class, $column, "Column {$key} is registered." );
		return $column->read( $order );
	}

	public function test_the_fixture_has_what_spec_9_asks_for() {
		$this->assertCount( 2, $this->orders['taxed']->get_taxes(), 'Two tax rates.' );
		$this->assertCount( 1, $this->orders['taxed']->get_fees(), 'A fee.' );
		$this->assertSame( array( 'save10' ), $this->orders['taxed']->get_coupon_codes(), 'A coupon.' );
		$this->assertEqualsWithDelta( 5.0, $this->orders['partial_refund']->get_total_refunded(), 0.001 );
		$this->assertSame( 'refunded', $this->orders['full_refund']->get_status() );
		$this->assertSame( 0, $this->orders['guest']->get_customer_id() );
		$this->assertSame( 'EUR', $this->orders['second_currency']->get_currency() );
	}

	public function test_totals_equal_the_orders_own_stored_totals() {
		foreach ( $this->orders as $name => $order ) {
			$fees = 0.0;
			foreach ( $order->get_fees() as $fee ) {
				$fees += (float) $fee->get_total();
			}
			$expected = array(
				'subtotal'       => (float) $order->get_subtotal(),
				'discount_total' => (float) $order->get_discount_total(),
				'shipping_total' => (float) $order->get_shipping_total(),
				'fee_total'      => $fees,
				'total_tax'      => (float) $order->get_total_tax(),
				'total'          => (float) $order->get_total(),
				'total_refunded' => (float) $order->get_total_refunded(),
				'net_total'      => (float) $order->get_total() - (float) $order->get_total_refunded(),
				'shipping_cost'  => (float) $order->get_shipping_total(),
			);
			foreach ( $expected as $key => $value ) {
				$actual = $this->read( $key, $order );
				$this->assertIsFloat( $actual, "{$key} on {$name} is a float." );
				$this->assertEqualsWithDelta( $value, $actual, 0.0001, "{$key} on {$name}." );
			}
		}
	}

	public function test_the_taxed_order_has_non_zero_amounts_in_every_total() {
		$order = $this->orders['taxed'];
		foreach ( array( 'subtotal', 'discount_total', 'shipping_total', 'fee_total', 'total_tax', 'total' ) as $key ) {
			$this->assertGreaterThan( 0.0, $this->read( $key, $order ), "{$key} is not zero, so the test proves something." );
		}
	}

	public function test_order_columns() {
		$order = $this->orders['taxed'];
		$this->assertSame( $order->get_order_number(), $this->read( 'order_number', $order ) );
		$this->assertSame( 'USD', $this->read( 'currency', $order ) );
		$this->assertSame( 'EUR', $this->read( 'currency', $this->orders['second_currency'] ) );
		$this->assertSame( wc_get_order_status_name( 'completed' ), $this->read( 'status', $order ) );
		$this->assertSame( 'Direct bank transfer', $this->read( 'payment_method', $order ) );
		$this->assertSame( 'Leave at the door', $this->read( 'customer_note', $order ) );
		$this->assertNull( $this->read( 'customer_note', $this->orders['guest'] ) );
	}

	public function test_dates_are_the_orders_own_dates_or_null() {
		$order = $this->orders['taxed'];
		$this->assertEquals( $order->get_date_created(), $this->read( 'date_created', $order ) );
		$this->assertInstanceOf( \WC_DateTime::class, $this->read( 'date_paid', $order ) );
		$this->assertEquals( $order->get_date_paid(), $this->read( 'date_paid', $order ) );
		$this->assertEquals( $order->get_date_completed(), $this->read( 'date_completed', $order ) );
		$this->assertNull( $this->read( 'date_paid', $this->orders['guest'] ), 'An unpaid order has no date paid.' );
		$this->assertNull( $this->read( 'date_completed', $this->orders['guest'] ) );
	}

	public function test_shipping_method_and_coupons() {
		$this->assertSame( 'Flat rate', $this->read( 'shipping_method', $this->orders['taxed'] ) );
		$this->assertNull( $this->read( 'shipping_method', $this->orders['guest'] ), 'No shipping is null.' );
		$this->assertSame( 'save10', $this->read( 'coupons', $this->orders['taxed'] ) );
		$this->assertNull( $this->read( 'coupons', $this->orders['guest'] ) );
	}

	public function test_order_meta_by_key() {
		$order = $this->orders['taxed'];
		$this->assertSame( 'INV-0001', $this->read( 'meta:_invoice_number', $order ), 'A _-prefixed key works.' );
		$this->assertSame( '["am","pm"]', $this->read( 'meta:delivery_slots', $order ), 'Arrays are JSON.' );
		$this->assertNull( $this->read( 'meta:no_such_key', $order ) );
		$this->assertNull( Columns::get( 'meta:' ), 'A meta column needs a key.' );
		$this->assertSame( 'meta', Columns::get( 'meta:delivery_slots' )->group() );
	}

	public function test_registry_shape() {
		$all    = Columns::all();
		$groups = Columns::groups();
		$this->assertSame( 'order_number', array_key_first( $all ) );
		foreach ( $all as $key => $column ) {
			$this->assertSame( $key, $column->key() );
			$this->assertArrayHasKey( $column->group(), $groups );
			$this->assertNotSame( '', $column->label() );
			$personal = 'customer_note' === $key || ( 'customer' === $column->group() && 'customer_id' !== $key );
			$this->assertSame( $personal, $column->is_personal(), "{$key} personal flag." );
		}
		$this->assertNull( Columns::get( 'no_such_column' ) );
	}

	public function test_the_filter_adds_a_column_and_drops_what_is_not_a_column() {
		$this->setExpectedIncorrectUsage( Columns::class . '::all' );
		$extra = new Column( 'order_id', 'Order ID', 'order', false, static fn( WC_Order $order ): int => $order->get_id() );
		add_filter(
			'perfexport_columns',
			static function ( array $columns ) use ( $extra ): array {
				$columns['order_id'] = $extra;
				$columns['broken']   = array( 'label' => 'Not a Column' );
				return $columns;
			}
		);

		$all = Columns::all();
		$this->assertSame( $extra, $all['order_id'] );
		$this->assertArrayNotHasKey( 'broken', $all );
		$this->assertSame( $this->orders['taxed']->get_id(), $this->read( 'order_id', $this->orders['taxed'] ) );
	}

	public function test_no_column_reads_the_posts_table_with_hpos_on() {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'HPOS is off in this test database.' );
		}
		global $wpdb;
		$order   = $this->orders['taxed'];
		$queries = array();
		$watch   = static function ( string $sql ) use ( &$queries ): string {
			$queries[] = $sql;
			return $sql;
		};
		wp_cache_flush();
		add_filter( 'query', $watch );
		$item = current( $order->get_items() );
		foreach ( Columns::all() as $column ) {
			$column->read( $order, $item );
		}
		Columns::get( 'attr:color' )->read( $order, $item );
		Columns::get( 'pmeta:_price' )->read( $order, $item );
		Columns::get( 'meta:_invoice_number' )->read( $order );
		remove_filter( 'query', $watch );

		// WooCommerce may read a line item's product post; what must never happen is reading the order there.
		$order_id = '/\\b' . $order->get_id() . '\\b/';
		foreach ( $queries as $sql ) {
			if ( ! str_contains( $sql, $wpdb->posts ) ) {
				continue;
			}
			$this->assertStringNotContainsString( 'shop_order', $sql );
			$this->assertDoesNotMatchRegularExpression( $order_id, $sql, 'The order is read from the posts table.' );
		}
		$this->assertNotEmpty( $queries, 'The cache was flushed, so reading the columns queried the database.' );
	}
}
