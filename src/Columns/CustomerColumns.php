<?php
/**
 * The customer and address columns.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Columns;

use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;

/**
 * The customer id and the billing and shipping addresses (SPEC F2). Every name, email, phone and
 * address column is personal (Must never 2); the customer id is not contact data, so it is not.
 */
final class CustomerColumns {

	/**
	 * The customer id, then billing, then shipping fields.
	 *
	 * @return list<Column>
	 */
	public static function all(): array {
		$columns = array(
			new Column( 'customer_id', __( 'Customer ID', 'performant-order-export-for-woocommerce' ), 'customer', false, static fn( \WC_Order $o ): int => $o->get_customer_id() ),
		);
		foreach ( self::fields() as $key => $label ) {
			$columns[] = new Column( $key, $label, 'customer', true, static fn( \WC_Order $o ) => self::field( $o, $key ) );
		}
		return $columns;
	}

	/**
	 * Column key (also the order's getter, minus `get_`) => translated label.
	 *
	 * @return array<string, string>
	 */
	private static function fields(): array {
		return array(
			'billing_first_name'  => __( 'Billing first name', 'performant-order-export-for-woocommerce' ),
			'billing_last_name'   => __( 'Billing last name', 'performant-order-export-for-woocommerce' ),
			'billing_company'     => __( 'Billing company', 'performant-order-export-for-woocommerce' ),
			'billing_email'       => __( 'Billing email', 'performant-order-export-for-woocommerce' ),
			'billing_phone'       => __( 'Billing phone', 'performant-order-export-for-woocommerce' ),
			'billing_address_1'   => __( 'Billing address 1', 'performant-order-export-for-woocommerce' ),
			'billing_address_2'   => __( 'Billing address 2', 'performant-order-export-for-woocommerce' ),
			'billing_city'        => __( 'Billing city', 'performant-order-export-for-woocommerce' ),
			'billing_state'       => __( 'Billing state', 'performant-order-export-for-woocommerce' ),
			'billing_postcode'    => __( 'Billing postcode', 'performant-order-export-for-woocommerce' ),
			'billing_country'     => __( 'Billing country', 'performant-order-export-for-woocommerce' ),
			'shipping_first_name' => __( 'Shipping first name', 'performant-order-export-for-woocommerce' ),
			'shipping_last_name'  => __( 'Shipping last name', 'performant-order-export-for-woocommerce' ),
			'shipping_company'    => __( 'Shipping company', 'performant-order-export-for-woocommerce' ),
			'shipping_address_1'  => __( 'Shipping address 1', 'performant-order-export-for-woocommerce' ),
			'shipping_address_2'  => __( 'Shipping address 2', 'performant-order-export-for-woocommerce' ),
			'shipping_city'       => __( 'Shipping city', 'performant-order-export-for-woocommerce' ),
			'shipping_state'      => __( 'Shipping state', 'performant-order-export-for-woocommerce' ),
			'shipping_postcode'   => __( 'Shipping postcode', 'performant-order-export-for-woocommerce' ),
			'shipping_country'    => __( 'Shipping country', 'performant-order-export-for-woocommerce' ),
			'shipping_phone'      => __( 'Shipping phone', 'performant-order-export-for-woocommerce' ),
		);
	}

	/**
	 * One address field through the order's own getter, or null when empty.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $key   A key from fields().
	 */
	private static function field( \WC_Order $order, string $key ): ?string {
		$getter = 'get_' . $key;
		return is_callable( array( $order, $getter ) ) ? Columns::text( $order->$getter() ) : null;
	}
}
