<?php
/**
 * Customer and address columns against the fixture orders.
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
 * Covers Columns\CustomerColumns (SPEC F2, Must never 2).
 */
class CustomerColumnsTest extends WP_UnitTestCase {

	private const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' );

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
	 * The customer group's columns.
	 *
	 * @return array<string, Column>
	 */
	private function customer_columns(): array {
		return array_filter( Columns::all(), static fn( Column $column ): bool => 'customer' === $column->group() );
	}

	public function test_every_billing_and_shipping_field_is_a_column() {
		$keys = array_keys( $this->customer_columns() );
		foreach ( self::ADDRESS_FIELDS as $field ) {
			$this->assertContains( 'billing_' . $field, $keys );
			$this->assertContains( 'shipping_' . $field, $keys );
		}
		$this->assertContains( 'billing_email', $keys );
		$this->assertContains( 'customer_id', $keys );
		$this->assertCount( 22, $keys );
	}

	public function test_every_customer_column_is_personal_except_the_id() {
		foreach ( $this->customer_columns() as $key => $column ) {
			$this->assertSame( 'customer_id' !== $key, $column->is_personal(), "{$key} personal flag." );
		}
	}

	public function test_the_guest_order() {
		$order = $this->orders['guest'];
		$this->assertSame( 0, Columns::get( 'customer_id' )->read( $order ) );
		$this->assertSame( 'ada@example.com', Columns::get( 'billing_email' )->read( $order ) );
		$this->assertSame( 'Ada', Columns::get( 'billing_first_name' )->read( $order ) );
		$this->assertSame( 'GB', Columns::get( 'billing_country' )->read( $order ) );
		$this->assertNull( Columns::get( 'billing_company' )->read( $order ), 'Empty is null.' );
	}

	public function test_values_come_from_the_orders_getters() {
		$order = $this->orders['taxed'];
		$order->set_shipping_city( 'London' );
		$order->set_shipping_phone( '+44 20 7946 0000' );
		$order->set_billing_postcode( 'SW1A 1AA' );
		$this->assertSame( 'London', Columns::get( 'shipping_city' )->read( $order ) );
		$this->assertSame( '+44 20 7946 0000', Columns::get( 'shipping_phone' )->read( $order ) );
		$this->assertSame( 'SW1A 1AA', Columns::get( 'billing_postcode' )->read( $order ) );
		$this->assertSame( 'Lovelace', Columns::get( 'billing_last_name' )->read( $order ) );
	}
}
