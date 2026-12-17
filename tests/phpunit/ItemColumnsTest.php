<?php
/**
 * Line-item columns against the fixture orders and a variable product.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Columns\ItemColumns and the item scope of Column (SPEC F2).
 */
class ItemColumnsTest extends WP_UnitTestCase {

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
	 * Read an item column by key.
	 *
	 * @param string                $key   Column key.
	 * @param WC_Order_Item_Product $item  The line item.
	 * @param WC_Order              $order The order.
	 * @return mixed
	 */
	private function read( string $key, WC_Order_Item_Product $item, WC_Order $order ) {
		$column = Columns::get( $key );
		$this->assertInstanceOf( Column::class, $column, "Column {$key} is registered." );
		$this->assertSame( Column::SCOPE_ITEM, $column->scope(), "{$key} is an item column." );
		return $column->read( $order, $item );
	}

	/**
	 * The order's product line items.
	 *
	 * @param WC_Order $order The order.
	 * @return list<WC_Order_Item_Product>
	 */
	private function items( WC_Order $order ): array {
		return array_values( array_filter( $order->get_items(), static fn( $item ): bool => $item instanceof WC_Order_Item_Product ) );
	}

	/**
	 * An order with one of the product, saved and read back.
	 *
	 * @param \WC_Product $product The product.
	 */
	private function order_with( \WC_Product $product ): WC_Order {
		$order = new WC_Order();
		$order->add_product( $product, 3 );
		$order->calculate_totals();
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * A variable product with a custom "Size" attribute, product meta on the parent and the variation,
	 * and its "Large" variation.
	 */
	private function variation(): WC_Product_Variation {
		$size = new WC_Product_Attribute();
		$size->set_name( 'Size' );
		$size->set_options( array( 'Small', 'Large' ) );
		$size->set_variation( true );
		$size->set_visible( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'T-shirt' );
		$parent->set_attributes( array( $size ) );
		$parent->update_meta_data( 'supplier', 'Acme' );
		$parent->update_meta_data( 'bin', 'P-1' );
		$parent->update_meta_data(
			'dimensions',
			array(
				'w' => 30,
				'h' => 40,
			)
		);
		$parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => 'Large' ) );
		$variation->set_regular_price( '12' );
		$variation->set_sku( 'TS-L' );
		$variation->update_meta_data( 'bin', 'V-7' );
		$variation->save();
		return $variation;
	}

	public function test_the_fixed_item_columns_are_registered_in_the_items_group() {
		$all  = Columns::all();
		$keys = array( 'item_name', 'item_sku', 'item_quantity', 'item_price', 'item_subtotal', 'item_total', 'item_tax', 'item_product_id', 'item_variation_id' );
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $all );
			$this->assertSame( 'items', $all[ $key ]->group() );
			$this->assertSame( Column::SCOPE_ITEM, $all[ $key ]->scope() );
			$this->assertFalse( $all[ $key ]->is_personal() );
		}
		$this->assertArrayHasKey( 'items', Columns::groups() );
		$this->assertSame( Column::SCOPE_ORDER, $all['order_number']->scope(), 'Order columns keep the default scope.' );
		$this->assertNull( $all['item_name']->read( $this->orders['taxed'] ), 'An item column without an item is empty.' );
		$this->assertNull( Columns::get( 'attr:' ) );
		$this->assertNull( Columns::get( 'pmeta:' ) );
	}

	public function test_amounts_equal_the_stored_item_values_and_sum_to_the_order() {
		foreach ( $this->orders as $name => $order ) {
			$lines = 0.0;
			$tax   = 0.0;
			$items = $this->items( $order );
			$this->assertNotEmpty( $items, $name );
			foreach ( $items as $item ) {
				$this->assertSame( 'Notebook', $this->read( 'item_name', $item, $order ) );
				$this->assertSame( 'NB-1', $this->read( 'item_sku', $item, $order ) );
				$this->assertSame( $item->get_quantity(), $this->read( 'item_quantity', $item, $order ) );
				$this->assertSame( (float) $item->get_subtotal(), $this->read( 'item_subtotal', $item, $order ) );
				$this->assertSame( (float) $item->get_total(), $this->read( 'item_total', $item, $order ) );
				$this->assertSame( (float) $item->get_total_tax(), $this->read( 'item_tax', $item, $order ) );
				$this->assertSame( 10.0, $this->read( 'item_price', $item, $order ) );
				$this->assertSame( $item->get_product_id(), $this->read( 'item_product_id', $item, $order ) );
				$this->assertNull( $this->read( 'item_variation_id', $item, $order ), 'A simple product has no variation.' );
				$lines += $this->read( 'item_total', $item, $order ) + $this->read( 'item_tax', $item, $order );
				$tax   += $this->read( 'item_tax', $item, $order );
			}
			// Cart tax includes the fees' tax; the line items' share is what is left.
			$fee_tax  = array_sum( array_map( static fn( $fee ): float => (float) $fee->get_total_tax(), $order->get_fees() ) );
			$item_tax = (float) $order->get_cart_tax() - $fee_tax;
			$expected = (float) $order->get_subtotal() - (float) $order->get_discount_total() + $item_tax;
			$this->assertEqualsWithDelta( $expected, $lines, 0.0001, "{$name}: item totals plus tax match the order's line totals." );
			$this->assertEqualsWithDelta( $item_tax, $tax, 0.0001, $name );
		}
		$this->assertGreaterThan( 0.0, (float) $this->orders['taxed']->get_cart_tax(), 'The fixture has item tax, so the sum proves something.' );
		$this->assertGreaterThan( 0.0, (float) $this->orders['taxed']->get_discount_total(), 'And a discount.' );
	}

	public function test_a_variation_reads_its_stored_attribute_and_meta_variation_first() {
		$variation = $this->variation();
		$order     = $this->order_with( $variation );
		$item      = $this->items( $order )[0];

		// The shop renames the variation's size after the sale: the item keeps what was bought.
		$variation->set_attributes( array( 'size' => 'Small' ) );
		$variation->save();

		$this->assertSame( 'Large', $this->read( 'attr:size', $item, $order ) );
		$this->assertSame( 'Large', $this->read( 'attr:Size', $item, $order ) );
		$this->assertSame( 'TS-L', $this->read( 'item_sku', $item, $order ) );
		$this->assertSame( $variation->get_parent_id(), $this->read( 'item_product_id', $item, $order ) );
		$this->assertSame( $variation->get_id(), $this->read( 'item_variation_id', $item, $order ) );
		$this->assertSame( 'V-7', $this->read( 'pmeta:bin', $item, $order ), 'The variation first.' );
		$this->assertSame( 'Acme', $this->read( 'pmeta:supplier', $item, $order ), 'Then the parent.' );
		$this->assertSame( '{"w":30,"h":40}', $this->read( 'pmeta:dimensions', $item, $order ), 'Arrays are JSON.' );
		$this->assertNull( $this->read( 'pmeta:no_such_key', $item, $order ) );
		$this->assertNull( $this->read( 'attr:colour', $item, $order ) );
	}

	public function test_a_variation_reads_a_global_attribute_as_its_term_name() {
		$attribute_id = wc_create_attribute(
			array(
				'name' => 'Colour',
				'slug' => 'colour',
			)
		);
		$this->assertIsInt( $attribute_id );
		register_taxonomy( 'pa_colour', 'product' );
		wp_insert_term( 'Deep Red', 'pa_colour', array( 'slug' => 'deep-red' ) );

		$variation = $this->variation();
		$order     = $this->order_with( $variation );
		$item      = $this->items( $order )[0];
		$item->update_meta_data( 'pa_colour', 'deep-red' );
		$item->save();

		$this->assertSame( 'Deep Red', $this->read( 'attr:colour', $item, $order ) );
		$this->assertSame( 'Deep Red', $this->read( 'attr:pa_colour', $item, $order ) );
	}

	public function test_a_simple_product_reads_the_product_attribute() {
		$material = new WC_Product_Attribute();
		$material->set_name( 'Material' );
		$material->set_options( array( 'Paper', 'Card' ) );
		$material->set_visible( true );

		$product = new WC_Product_Simple();
		$product->set_name( 'Sketchbook' );
		$product->set_regular_price( '7' );
		$product->set_attributes( array( $material ) );
		$product->update_meta_data( 'supplier', 'Paperworks' );
		$product->save();

		$order = $this->order_with( $product );
		$item  = $this->items( $order )[0];
		// WooCommerce joins a custom attribute's values with " | ".
		$this->assertSame( 'Paper | Card', $this->read( 'attr:material', $item, $order ) );
		$this->assertSame( 'Paperworks', $this->read( 'pmeta:supplier', $item, $order ) );
		$this->assertNull( $this->read( 'item_sku', $item, $order ), 'No SKU is empty.' );
		$this->assertSame( 7.0, $this->read( 'item_price', $item, $order ) );
	}

	public function test_a_deleted_product_still_exports_name_and_amounts() {
		$variation = $this->variation();
		$order     = $this->order_with( $variation );
		$parent    = wc_get_product( $variation->get_parent_id() );
		$variation->delete( true );
		$parent->delete( true );

		$order = wc_get_order( $order->get_id() );
		$item  = $this->items( $order )[0];
		$this->assertStringContainsString( 'T-shirt', $this->read( 'item_name', $item, $order ) );
		$this->assertSame( 3, $this->read( 'item_quantity', $item, $order ) );
		$this->assertSame( 36.0, $this->read( 'item_subtotal', $item, $order ) );
		$this->assertSame( 36.0, $this->read( 'item_total', $item, $order ) );
		$this->assertSame( 12.0, $this->read( 'item_price', $item, $order ) );
		$this->assertNull( $this->read( 'item_sku', $item, $order ) );
		$this->assertNull( $this->read( 'attr:size', $item, $order ) );
		$this->assertNull( $this->read( 'pmeta:bin', $item, $order ) );
		$this->assertNull( $this->read( 'pmeta:supplier', $item, $order ) );
	}
}
