<?php
/**
 * Query against the fixture orders.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Query;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_DateTime;
use WC_Order;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Query (SPEC §7, F1).
 */
class QueryTest extends WP_UnitTestCase {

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

	public function tear_down() {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * Fixture ids by name.
	 *
	 * @param string ...$names Fixture names.
	 * @return int[] Sorted ascending.
	 */
	private function ids( string ...$names ): array {
		$ids = array_map( fn( string $name ): int => $this->orders[ $name ]->get_id(), $names );
		sort( $ids );
		return $ids;
	}

	/**
	 * Every id the filters select, read in one page.
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @return int[]
	 */
	private function select( array $filters ): array {
		return Query::page( $filters, 0, 100 );
	}

	public function test_default_statuses_are_paid_plus_refunded(): void {
		$this->assertSame( $this->ids( 'taxed', 'partial_refund', 'full_refund', 'second_currency' ), $this->select( array() ) );
		$this->assertSame( 4, Query::count( array() ) );
	}

	public function test_each_filter_alone(): void {
		$this->assertSame( $this->ids( 'guest' ), $this->select( array( 'statuses' => array( 'wc-pending' ) ) ) );
		$this->assertSame( $this->ids( 'second_currency' ), $this->select( array( 'currency' => 'EUR' ) ) );
		$this->assertSame( array(), $this->select( array( 'payment_method' => 'cod' ) ) );
		$this->assertSame( $this->ids( 'taxed', 'partial_refund', 'full_refund', 'second_currency' ), $this->select( array( 'payment_method' => 'bacs' ) ) );
		$both = array(
			'order_ids' => $this->ids( 'taxed', 'guest' ),
			'statuses'  => array( 'wc-completed', 'wc-pending' ),
		);
		$this->assertSame( $this->ids( 'taxed', 'guest' ), $this->select( $both ) );
	}

	public function test_order_ids_return_only_those_ids(): void {
		$this->assertSame( $this->ids( 'taxed', 'full_refund' ), $this->select( array( 'order_ids' => $this->ids( 'taxed', 'full_refund' ) ) ) );
		$this->assertSame( array(), $this->select( array( 'order_ids' => array( 'nope' ) ) ) );
	}

	public function test_two_filters_together(): void {
		$filters = array(
			'statuses' => array( 'wc-processing' ),
			'currency' => 'USD',
		);
		$this->assertSame( $this->ids( 'partial_refund' ), $this->select( $filters ) );
		$this->assertSame( 1, Query::count( $filters ) );
	}

	public function test_only_orders_never_refunds(): void {
		foreach ( $this->select( array( 'statuses' => array_keys( wc_get_order_statuses() ) ) ) as $id ) {
			$this->assertSame( 'shop_order', wc_get_order( $id )->get_type() );
		}
	}

	/**
	 * Set a date on an order, in site time.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $type  created, paid or completed.
	 * @param string   $local Y-m-d H:i:s in the site's timezone.
	 */
	private function set_date( WC_Order $order, string $type, string $local ): void {
		$date = new WC_DateTime( $local, wp_timezone() );
		$order->{"set_date_{$type}"}( $date->getTimestamp() );
		$order->save();
	}

	/**
	 * By created, paid and completed: 23:30 site time on the last day is in, 00:30 the next day is out.
	 *
	 * @dataProvider date_types
	 *
	 * @param string $type The date type.
	 */
	public function test_date_range_includes_whole_last_day_in_site_time( string $type ): void {
		update_option( 'timezone_string', 'America/New_York' );
		$in  = $this->orders['taxed'];
		$out = $this->orders['second_currency'];
		$out->update_status( 'completed' );
		$this->set_date( $in, $type, '2026-03-10 23:30:00' );
		$this->set_date( $out, $type, '2026-03-11 00:30:00' );
		foreach ( array( 'partial_refund', 'full_refund' ) as $name ) {
			$this->set_date( $this->orders[ $name ], $type, '2026-01-01 12:00:00' );
		}

		$filters = array(
			'date_type' => $type,
			'from'      => '2026-03-01',
			'to'        => '2026-03-10',
		);
		$this->assertSame( $this->ids( 'taxed' ), $this->select( $filters ) );
		$next_day = array(
			'date_type' => $type,
			'from'      => '2026-03-11',
		);
		$this->assertSame( $this->ids( 'second_currency' ), $this->select( $next_day ) );
		$up_to = array(
			'date_type' => $type,
			'to'        => '2026-03-10',
		);
		$this->assertSame( $this->ids( 'taxed', 'partial_refund', 'full_refund' ), $this->select( $up_to ) );
	}

	/**
	 * The date types.
	 *
	 * @return array<string, array{string}>
	 */
	public function date_types(): array {
		return array(
			'created'   => array( 'created' ),
			'paid'      => array( 'paid' ),
			'completed' => array( 'completed' ),
		);
	}

	public function test_paging_is_ascending_without_repeat_or_gap_and_picks_up_new_orders(): void {
		$all   = $this->select( array() );
		$extra = $this->orders['guest'];
		$extra->set_status( 'completed' );
		$extra->save();
		$expected = $this->ids( 'taxed', 'partial_refund', 'full_refund', 'guest', 'second_currency' );

		$seen  = array();
		$after = 0;
		$pages = 0;
		do {
			$page = Query::page( array(), $after, 2 );
			if ( 1 === $pages ) {
				$late = wc_create_order();
				$late->set_status( 'processing' );
				$late->save();
				$expected[] = $late->get_id();
			}
			$this->assertLessThanOrEqual( 2, count( $page ) );
			$seen  = array_merge( $seen, $page );
			$after = $page ? (int) end( $page ) : $after;
			++$pages;
		} while ( $page && $pages < 10 );

		$this->assertCount( 4, $all );
		$this->assertSame( $expected, $seen );
	}

	public function test_never_reads_posts_table(): void {
		global $wpdb;
		$this->assertSame( 'yes', get_option( 'woocommerce_custom_orders_table_enabled' ) );
		$this->assertSame( 'no', get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) );

		$queries = array();
		$log     = static function ( string $sql ) use ( &$queries ): string {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$page  = Query::page( array( 'currency' => 'USD' ), 0, 2 );
		$next  = Query::page( array( 'currency' => 'USD' ), (int) end( $page ), 2 );
		$count = Query::count( array( 'currency' => 'USD' ) );
		remove_filter( 'query', $log );

		$this->assertSame( $this->ids( 'taxed', 'partial_refund', 'full_refund' ), array_merge( $page, $next ) );
		$this->assertSame( 3, $count );
		foreach ( $queries as $sql ) {
			$this->assertStringNotContainsString( $wpdb->posts, $sql );
		}
	}

	public function test_matches_product_for_simple_and_variation_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => 'M' ) );
		$variation->set_regular_price( '20' );
		$variation->save();

		$order = wc_create_order();
		$order->add_product( wc_get_product( $variation->get_id() ), 1 );
		$order->save();

		$other = new WC_Product_Simple();
		$other->set_name( 'Other' );
		$other->save();

		$this->assertTrue( Query::matches_product( $order, $parent->get_id() ) );
		$this->assertTrue( Query::matches_product( $order, $variation->get_id() ) );
		$this->assertFalse( Query::matches_product( $order, $other->get_id() ) );
		$this->assertFalse( Query::matches_product( $this->orders['taxed'], $parent->get_id() ) );
	}

	/**
	 * An order with the given coupon codes and shipping method ids.
	 *
	 * @param string[] $coupons Coupon codes (created when missing).
	 * @param string[] $methods Shipping method ids, one line each.
	 * @param string   $payment Payment method.
	 */
	private function order_with( array $coupons, array $methods, string $payment = 'bacs' ): WC_Order {
		$order = wc_create_order();
		$order->set_payment_method( $payment );
		foreach ( $methods as $method ) {
			$line = new \WC_Order_Item_Shipping();
			$line->set_method_id( $method );
			$line->set_total( '1' );
			$order->add_item( $line );
		}
		foreach ( $coupons as $code ) {
			$order->add_item(
				( static function () use ( $code ) {
					$item = new \WC_Order_Item_Coupon();
					$item->set_code( $code );
					return $item;
				} )()
			);
		}
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	public function test_coupon_filter(): void {
		$spring = $this->order_with( array( 'spring' ), array() );
		$both   = $this->order_with( array( 'spring', 'vip' ), array() );
		$none   = $this->order_with( array(), array() );

		$this->assertTrue( Query::matches( $spring, array( 'coupons' => array( 'spring' ) ) ) );
		$this->assertTrue( Query::matches( $spring, array( 'coupons' => array( 'SPRING' ) ) ) );
		$this->assertTrue( Query::matches( $both, array( 'coupons' => array( 'vip', 'other' ) ) ) );
		$this->assertFalse( Query::matches( $none, array( 'coupons' => array( 'spring' ) ) ) );
		$this->assertFalse( Query::matches( $spring, array( 'coupons' => array( 'nobody-used-this' ) ) ) );
		$this->assertTrue( Query::matches( $none, array( 'coupons' => array() ) ) );
		$this->assertSame( Query::coupon_codes( array( 'spring', 'vip' ) ), Query::coupon_codes( ' Spring , VIP,,spring' ) );
	}

	public function test_shipping_method_filter(): void {
		$flat  = $this->order_with( array(), array( 'flat_rate' ) );
		$twice = $this->order_with( array(), array( 'flat_rate', 'flat_rate', 'local_pickup' ) );
		$none  = $this->order_with( array(), array() );

		$this->assertTrue( Query::matches( $flat, array( 'shipping_methods' => array( 'flat_rate' ) ) ) );
		$this->assertTrue( Query::matches( $twice, array( 'shipping_methods' => array( 'free_shipping', 'local_pickup' ) ) ) );
		$this->assertFalse( Query::matches( $flat, array( 'shipping_methods' => array( 'local_pickup' ) ) ) );
		$this->assertFalse( Query::matches( $none, array( 'shipping_methods' => array( 'flat_rate' ) ) ) );
		$this->assertTrue( Query::matches( $none, array() ) );
	}

	public function test_filters_combine_by_and(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->save();
		$order = $this->order_with( array( 'spring' ), array( 'flat_rate' ) );
		$order->add_product( $product, 1 );
		$order->save();
		$all = array(
			'coupons'          => array( 'spring' ),
			'shipping_methods' => array( 'flat_rate' ),
			'product_id'       => $product->get_id(),
			'payment_method'   => 'bacs',
			'from'             => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ),
			'to'               => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
		);

		$this->assertTrue( Query::matches( $order, $all ) );
		$this->assertContains( $order->get_id(), Query::page( array_merge( $all, array( 'statuses' => array( 'wc-pending' ) ) ), 0, 100 ) );
		foreach ( array(
			array( 'coupons' => array( 'other' ) ),
			array( 'shipping_methods' => array( 'local_pickup' ) ),
			array( 'product_id' => $product->get_id() + 1000 ),
		) as $fail ) {
			$this->assertFalse( Query::matches( $order, array_merge( $all, $fail ) ) );
		}
		$cod = array(
			'statuses'       => array( 'wc-pending' ),
			'payment_method' => 'cod',
		);
		$this->assertNotContains( $order->get_id(), Query::page( array_merge( $all, $cod ), 0, 100 ) );
	}

	public function test_the_new_filters_add_no_queries_to_page_or_count(): void {
		$run = function ( array $filters ): array {
			$queries = array();
			$log     = static function ( string $sql ) use ( &$queries ): string {
				$queries[] = $sql;
				return $sql;
			};
			add_filter( 'query', $log );
			Query::page( $filters, 0, 2 );
			Query::count( $filters );
			remove_filter( 'query', $log );
			return $queries;
		};
		$run( array( 'currency' => 'USD' ) ); // Warm WooCommerce's one-off caches.
		$this->assertSame(
			$run( array( 'currency' => 'USD' ) ),
			$run(
				array(
					'currency'         => 'USD',
					'coupons'          => array( 'save10' ),
					'shipping_methods' => array( 'flat_rate' ),
				)
			)
		);
	}

	public function test_unknown_date_type_throws(): void {
		$this->expectException( \InvalidArgumentException::class );
		Query::page( array( 'date_type' => 'shipped' ), 0, 10 );
	}

	public function test_from_after_to_throws(): void {
		$this->expectException( \InvalidArgumentException::class );
		Query::count(
			array(
				'from' => '2026-03-02',
				'to'   => '2026-03-01',
			)
		);
	}
}
