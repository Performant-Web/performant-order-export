<?php
/**
 * Tax-by-rate columns against the fixture orders.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_Order;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Columns\TaxColumns through Columns::tax_rate_columns() (SPEC F2, §7).
 */
class TaxColumnsTest extends WP_UnitTestCase {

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
	 * The rate ids on an order's tax lines.
	 *
	 * @param WC_Order $order The order.
	 * @return list<int>
	 */
	private function rate_ids( WC_Order $order ): array {
		return array_values( array_map( static fn( $tax ): int => (int) $tax->get_rate_id(), $order->get_taxes() ) );
	}

	public function test_one_column_per_rate_with_key_and_label() {
		$ids     = $this->rate_ids( $this->orders['taxed'] );
		$columns = Columns::tax_rate_columns( $ids );
		$this->assertCount( 2, $columns );
		foreach ( $columns as $i => $column ) {
			$this->assertInstanceOf( Column::class, $column );
			$this->assertSame( 'tax_rate:' . $ids[ $i ], $column->key() );
			$this->assertSame( 'taxes', $column->group() );
			$this->assertFalse( $column->is_personal() );
			$this->assertArrayHasKey( $column->group(), Columns::groups() );
		}
		$labels = array_map( static fn( Column $column ): string => $column->label(), $columns );
		$this->assertContains( sprintf( '%s (%s)', \WC_Tax::get_rate_label( $ids[0] ), \WC_Tax::get_rate_code( $ids[0] ) ), $labels );
		$this->assertStringContainsString( 'VAT', implode( ' ', $labels ) );
	}

	public function test_the_rate_columns_sum_to_the_orders_total_tax() {
		foreach ( array( 'taxed', 'partial_refund', 'second_currency' ) as $name ) {
			$order = $this->orders[ $name ];
			$sum   = 0.0;
			foreach ( Columns::tax_rate_columns( $this->rate_ids( $order ) ) as $column ) {
				$value = $column->read( $order );
				$this->assertIsFloat( $value );
				$this->assertGreaterThan( 0.0, $value, "{$column->key()} on {$name} is not zero." );
				$sum += $value;
			}
			$this->assertEqualsWithDelta( (float) $order->get_total_tax(), $sum, 0.0001, $name );
		}
	}

	public function test_a_rate_the_order_does_not_have_is_zero() {
		$column = Columns::tax_rate_columns( array( 999999 ) )[0];
		$this->assertSame( 0.0, $column->read( $this->orders['taxed'] ) );
	}

	public function test_get_builds_a_rate_column_by_key() {
		$id     = $this->rate_ids( $this->orders['taxed'] )[0];
		$column = Columns::get( 'tax_rate:' . $id );
		$this->assertInstanceOf( Column::class, $column );
		$this->assertSame( 'tax_rate:' . $id, $column->key() );
		$this->assertNull( Columns::get( 'tax_rate:' ) );
		$this->assertNull( Columns::get( 'tax_rate:abc' ) );
	}

	public function test_duplicate_and_invalid_ids_are_dropped() {
		$id = $this->rate_ids( $this->orders['taxed'] )[0];
		$this->assertCount( 1, Columns::tax_rate_columns( array( $id, $id, 0, -3 ) ) );
	}

	public function test_the_tax_by_rate_group_is_a_marker_column_a_profile_keeps() {
		$column = Columns::get( 'tax_rate:all' );
		$this->assertInstanceOf( Column::class, $column );
		$this->assertSame( 'Tax by rate', $column->label() );
		$this->assertSame( 'taxes', $column->group() );
		$this->assertNull( $column->read( $this->orders['taxed'] ) );
		$profile = \Performant\OrderExport\Profile::from_array( array( 'columns' => array( 'order_number', 'tax_rate:all' ) ) );
		$this->assertSame( array( 'order_number', 'tax_rate:all' ), $profile->column_keys() );
	}

	public function test_store_rate_ids_lists_every_rate() {
		$ids = \Performant\OrderExport\Columns\TaxColumns::store_rate_ids();
		foreach ( $this->rate_ids( $this->orders['taxed'] ) as $id ) {
			$this->assertContains( $id, $ids );
		}
	}
}
