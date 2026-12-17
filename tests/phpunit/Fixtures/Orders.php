<?php
/**
 * The shared fixture orders (SPEC §9), built with WooCommerce's own API.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests\Fixtures;

use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Shipping;
use WC_Product_Simple;
use WC_Tax;

/**
 * Builds the SPEC §9 orders: taxes with two rates, a fee, a coupon, a partial refund, a full refund,
 * a guest order and an order in a second currency. Every later test reads these, so keep them stable.
 */
final class Orders {

	/**
	 * Build every fixture order. Call inside a WP_UnitTestCase: its transaction rolls them back.
	 *
	 * @return array<string, WC_Order> Name => order, saved and read back from the data store.
	 */
	public static function create(): array {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_currency', 'USD' );
		self::create_tax_rates();
		self::create_coupon( 'save10' );
		$product = self::create_product();

		$orders = array(
			'taxed'           => self::taxed( $product ),
			'partial_refund'  => self::refunded( $product, false ),
			'full_refund'     => self::refunded( $product, true ),
			'guest'           => self::guest( $product ),
			'second_currency' => self::second_currency( $product ),
		);

		return array_map( static fn( WC_Order $order ): WC_Order => self::reload( $order ), $orders );
	}

	/**
	 * Two standard rates (20% VAT and a 5% local tax) for every location.
	 */
	private static function create_tax_rates(): void {
		WC_Tax::_insert_tax_rate( self::rate( 'VAT', '20.0000', 1 ) );
		WC_Tax::_insert_tax_rate( self::rate( 'Local', '5.0000', 2 ) );
	}

	/**
	 * A tax rate row as WC_Tax::_insert_tax_rate() takes it.
	 *
	 * @param string $name     Rate name.
	 * @param string $rate     Percent.
	 * @param int    $priority Priority (one rate per priority applies).
	 * @return array<string, string|int>
	 */
	private static function rate( string $name, string $rate, int $priority ): array {
		return array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => $rate,
			'tax_rate_name'     => $name,
			'tax_rate_priority' => $priority,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => $priority,
			'tax_rate_class'    => '',
		);
	}

	/**
	 * A 10% coupon.
	 *
	 * @param string $code Coupon code.
	 */
	private static function create_coupon( string $code ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
	}

	/**
	 * A taxable simple product at 10.00.
	 */
	private static function create_product(): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Notebook' );
		$product->set_sku( 'NB-1' );
		$product->set_regular_price( '10' );
		$product->set_tax_status( 'taxable' );
		$product->save();
		return $product;
	}

	/**
	 * A new order with billing details, two of the product and flat-rate shipping.
	 *
	 * @param WC_Product_Simple $product  The product.
	 * @param bool              $shipping Whether to add a shipping line.
	 */
	private static function base_order( WC_Product_Simple $product, bool $shipping = true ): WC_Order {
		$order = new WC_Order();
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_last_name( 'Lovelace' );
		$order->set_billing_email( 'ada@example.com' );
		$order->set_billing_country( 'GB' );
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$order->add_product( $product, 2 );
		if ( $shipping ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_method_title( 'Flat rate' );
			$item->set_method_id( 'flat_rate' );
			$item->set_total( '4' );
			$order->add_item( $item );
		}
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	/**
	 * Two tax rates, a fee, a coupon, a customer note and order meta; paid and completed.
	 *
	 * @param WC_Product_Simple $product The product.
	 */
	private static function taxed( WC_Product_Simple $product ): WC_Order {
		$order = self::base_order( $product );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Gift wrap' );
		$fee->set_total( '3' );
		$fee->set_tax_status( 'taxable' );
		$order->add_item( $fee );

		$order->apply_coupon( 'save10' );
		$order->calculate_totals();
		$order->set_customer_note( 'Leave at the door' );
		$order->update_meta_data( '_invoice_number', 'INV-0001' );
		$order->update_meta_data( 'delivery_slots', array( 'am', 'pm' ) );
		$order->save();
		$order->payment_complete();
		$order->update_status( 'completed' );
		return $order;
	}

	/**
	 * A paid order with a partial (5.00) or full refund.
	 *
	 * @param WC_Product_Simple $product The product.
	 * @param bool              $full    Refund the whole order.
	 */
	private static function refunded( WC_Product_Simple $product, bool $full ): WC_Order {
		$order = self::base_order( $product );
		$order->payment_complete();
		wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $full ? $order->get_total() : '5',
				'reason'         => $full ? 'Returned' : 'Damaged box',
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);
		return $order;
	}

	/**
	 * A guest order, not yet paid and without shipping: its date paid and shipping method are empty.
	 *
	 * @param WC_Product_Simple $product The product.
	 */
	private static function guest( WC_Product_Simple $product ): WC_Order {
		$order = self::base_order( $product, false );
		$order->set_customer_id( 0 );
		$order->set_status( 'pending' );
		$order->save();
		return $order;
	}

	/**
	 * A paid order in euros.
	 *
	 * @param WC_Product_Simple $product The product.
	 */
	private static function second_currency( WC_Product_Simple $product ): WC_Order {
		$order = self::base_order( $product );
		$order->set_currency( 'EUR' );
		$order->save();
		$order->payment_complete();
		return $order;
	}

	/**
	 * The order as the data store returns it, not the object we built.
	 *
	 * @param WC_Order $order The order.
	 * @throws \RuntimeException When the order did not save.
	 */
	private static function reload( WC_Order $order ): WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof WC_Order ) {
			throw new \RuntimeException( 'Fixture order did not save.' );
		}
		return $fresh;
	}
}
