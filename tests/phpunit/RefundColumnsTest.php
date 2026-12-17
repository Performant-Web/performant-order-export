<?php
/**
 * Refund columns against the fixture orders.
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
 * Covers Columns\RefundColumns (SPEC F2).
 */
class RefundColumnsTest extends WP_UnitTestCase {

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
		$this->assertSame( 'refunds', $column->group() );
		$this->assertFalse( $column->is_personal() );
		return $column->read( $order );
	}

	public function test_partial_refund() {
		$order = $this->orders['partial_refund'];
		$this->assertSame( 1, $this->read( 'refund_count', $order ) );
		$this->assertEqualsWithDelta( (float) $order->get_total_refunded(), $this->read( 'refund_amount', $order ), 0.0001 );
		$this->assertEqualsWithDelta( 5.0, $this->read( 'refund_amount', $order ), 0.0001 );
		$this->assertSame( 'Damaged box', $this->read( 'refund_reasons', $order ) );
		$refund = $order->get_refunds()[0];
		$this->assertSame( $refund->get_date_created()->date( 'Y-m-d H:i:s' ), $this->read( 'refund_dates', $order ) );
	}

	public function test_full_refund_equals_the_order_total() {
		$order = $this->orders['full_refund'];
		$this->assertSame( 1, $this->read( 'refund_count', $order ) );
		$this->assertEqualsWithDelta( (float) $order->get_total(), $this->read( 'refund_amount', $order ), 0.0001 );
		$this->assertSame( 'Returned', $this->read( 'refund_reasons', $order ) );
	}

	public function test_an_order_without_refunds() {
		$order = $this->orders['taxed'];
		$this->assertSame( 0, $this->read( 'refund_count', $order ) );
		$this->assertSame( 0.0, $this->read( 'refund_amount', $order ) );
		$this->assertNull( $this->read( 'refund_dates', $order ) );
		$this->assertNull( $this->read( 'refund_reasons', $order ) );
	}

	public function test_several_refunds_are_joined() {
		$order = $this->orders['partial_refund'];
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '1',
				'reason'   => 'Late',
			)
		);
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 2, $this->read( 'refund_count', $order ) );
		$this->assertEqualsWithDelta( 6.0, $this->read( 'refund_amount', $order ), 0.0001 );
		$reasons = explode( ' | ', (string) $this->read( 'refund_reasons', $order ) );
		sort( $reasons );
		$this->assertSame( array( 'Damaged box', 'Late' ), $reasons );
		$this->assertCount( 2, explode( ', ', (string) $this->read( 'refund_dates', $order ) ) );
	}
}
