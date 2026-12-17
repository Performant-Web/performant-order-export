<?php
/**
 * The column registry.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use Performant\OrderExport\Columns\CustomerColumns;
use Performant\OrderExport\Columns\ItemColumns;
use Performant\OrderExport\Columns\RefundColumns;
use Performant\OrderExport\Columns\TaxColumns;

/**
 * Every column an export can have, in registry order (SPEC §7, F2). Values are read only through
 * WooCommerce's order object (Must never 3), and amounts come from the order's own stored totals,
 * never recomputed from its items.
 */
final class Columns {

	private const META_PREFIX = 'meta:';

	/**
	 * Every column, keyed by its key, after the `perfexport_columns` filter. Tax-by-rate columns depend
	 * on the orders exported, so they come from tax_rate_columns() or get( 'tax_rate:<id>' ), not here.
	 *
	 * @return array<string, Column>
	 */
	public static function all(): array {
		$columns = array();
		foreach ( array_merge( self::order_columns(), self::total_columns(), self::shipping_columns(), self::coupon_columns(), RefundColumns::all(), ItemColumns::all(), CustomerColumns::all() ) as $column ) {
			$columns[ $column->key() ] = $column;
		}

		/**
		 * Filters the export columns: add a Column to offer it in the picker and in exports.
		 *
		 * @param mixed $columns Columns keyed by their key (array<string, Column>). Entries that are not a Column are dropped.
		 */
		$filtered = apply_filters( 'perfexport_columns', $columns );

		$valid = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $key => $column ) {
			if ( ! $column instanceof Column ) {
				_doing_it_wrong(
					__METHOD__,
					/* translators: %s: the array key of the entry that was dropped. */
					esc_html( sprintf( __( 'perfexport_columns entry "%s" is not a Column and was dropped.', 'performant-order-export-for-woocommerce' ), (string) $key ) ),
					'0.1.0'
				);
				continue;
			}
			$valid[ $column->key() ] = $column;
		}
		return $valid;
	}

	/**
	 * One column by key. `meta:<meta_key>` builds an order-meta column for any key typed by name,
	 * `tax_rate:<rate_id>` the column for one tax rate, and `attr:<name>` and `pmeta:<key>` a line
	 * item's product attribute or product meta.
	 *
	 * @param string $key Column key.
	 */
	public static function get( string $key ): ?Column {
		if ( ItemColumns::handles( $key ) ) {
			return ItemColumns::from_key( $key );
		}
		if ( str_starts_with( $key, TaxColumns::PREFIX ) ) {
			return TaxColumns::from_key( $key );
		}
		if ( str_starts_with( $key, self::META_PREFIX ) ) {
			$meta_key = substr( $key, strlen( self::META_PREFIX ) );
			return '' === $meta_key ? null : self::meta_column( $meta_key );
		}
		return self::all()[ $key ] ?? null;
	}

	/**
	 * One column per tax rate, keyed `tax_rate:<rate_id>`: the order's tax for that rate, 0 when it has none.
	 *
	 * @param array<int|string, mixed> $rate_ids Tax rate ids, found by the export job from the orders it writes.
	 * @return list<Column>
	 */
	public static function tax_rate_columns( array $rate_ids ): array {
		return TaxColumns::for_rates( $rate_ids );
	}

	/**
	 * The groups, in picker order: group key => translated label.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'order'    => __( 'Order', 'performant-order-export-for-woocommerce' ),
			'totals'   => __( 'Totals', 'performant-order-export-for-woocommerce' ),
			'taxes'    => __( 'Tax by rate', 'performant-order-export-for-woocommerce' ),
			'shipping' => __( 'Shipping', 'performant-order-export-for-woocommerce' ),
			'coupons'  => __( 'Coupons', 'performant-order-export-for-woocommerce' ),
			'refunds'  => __( 'Refunds', 'performant-order-export-for-woocommerce' ),
			'items'    => __( 'Line items', 'performant-order-export-for-woocommerce' ),
			'customer' => __( 'Customer and addresses', 'performant-order-export-for-woocommerce' ),
			'meta'     => __( 'Order meta', 'performant-order-export-for-woocommerce' ),
		);
	}

	/**
	 * Order number, dates, status, payment method, currency and customer note.
	 *
	 * @return list<Column>
	 */
	private static function order_columns(): array {
		return array(
			new Column( 'order_number', __( 'Order number', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => self::text( $o->get_order_number() ) ),
			new Column( 'date_created', __( 'Date created', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => $o->get_date_created() ),
			new Column( 'date_paid', __( 'Date paid', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => $o->get_date_paid() ),
			new Column( 'date_completed', __( 'Date completed', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => $o->get_date_completed() ),
			new Column( 'status', __( 'Status', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => self::text( wc_get_order_status_name( $o->get_status() ) ) ),
			new Column( 'payment_method', __( 'Payment method', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => self::text( '' !== $o->get_payment_method_title() ? $o->get_payment_method_title() : $o->get_payment_method() ) ),
			new Column( 'currency', __( 'Currency', 'performant-order-export-for-woocommerce' ), 'order', false, static fn( \WC_Order $o ) => self::text( $o->get_currency() ) ),
			// Free text the customer typed, so personal (Must never 2).
			new Column( 'customer_note', __( 'Customer note', 'performant-order-export-for-woocommerce' ), 'order', true, static fn( \WC_Order $o ) => self::text( $o->get_customer_note() ) ),
		);
	}

	/**
	 * The order's stored totals.
	 *
	 * @return list<Column>
	 */
	private static function total_columns(): array {
		return array(
			new Column( 'subtotal', __( 'Subtotal', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_subtotal() ),
			new Column( 'discount_total', __( 'Discount', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_discount_total() ),
			new Column( 'shipping_total', __( 'Shipping', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_shipping_total() ),
			new Column( 'fee_total', __( 'Fees', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_total_fees() ),
			new Column( 'total_tax', __( 'Tax', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_total_tax() ),
			new Column( 'total', __( 'Total', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_total() ),
			new Column( 'total_refunded', __( 'Refunded', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => (float) $o->get_total_refunded() ),
			// Rounded to the store's decimals so float noise (12.299999…) never reaches a cell.
			new Column( 'net_total', __( 'Net', 'performant-order-export-for-woocommerce' ), 'totals', false, static fn( \WC_Order $o ) => round( (float) $o->get_total() - (float) $o->get_total_refunded(), wc_get_price_decimals() ) ),
		);
	}

	/**
	 * Shipping method and cost.
	 *
	 * @return list<Column>
	 */
	private static function shipping_columns(): array {
		return array(
			new Column( 'shipping_method', __( 'Shipping method', 'performant-order-export-for-woocommerce' ), 'shipping', false, static fn( \WC_Order $o ) => self::joined( array_map( static fn( $item ) => $item->get_name(), array_values( $o->get_items( 'shipping' ) ) ) ) ),
			new Column( 'shipping_cost', __( 'Shipping cost', 'performant-order-export-for-woocommerce' ), 'shipping', false, static fn( \WC_Order $o ) => (float) $o->get_shipping_total() ),
		);
	}

	/**
	 * The coupon codes used.
	 *
	 * @return list<Column>
	 */
	private static function coupon_columns(): array {
		return array(
			new Column( 'coupons', __( 'Coupons', 'performant-order-export-for-woocommerce' ), 'coupons', false, static fn( \WC_Order $o ) => self::joined( $o->get_coupon_codes() ) ),
		);
	}

	/**
	 * A column for one order meta key. `_`-prefixed keys are allowed: bookkeepers ask for them.
	 *
	 * @param string $meta_key The meta key.
	 */
	private static function meta_column( string $meta_key ): Column {
		return new Column(
			self::META_PREFIX . $meta_key,
			/* translators: %s: an order meta key. */
			sprintf( __( 'Order meta: %s', 'performant-order-export-for-woocommerce' ), $meta_key ),
			'meta',
			false,
			static fn( \WC_Order $o ) => self::meta_value( $o, $meta_key )
		);
	}

	/**
	 * A meta value of an order or product: scalars as they are, arrays and objects as JSON, null when
	 * missing. Shared by the group classes.
	 *
	 * @param \WC_Data $data     The order or product.
	 * @param string   $meta_key The meta key.
	 * @return string|int|float|null
	 */
	public static function meta_value( \WC_Data $data, string $meta_key ) {
		if ( ! $data->meta_exists( $meta_key ) ) {
			return null;
		}
		$value = $data->get_meta( $meta_key, true );
		if ( is_array( $value ) || is_object( $value ) ) {
			$json = wp_json_encode( $value );
			return false === $json ? null : $json;
		}
		if ( is_bool( $value ) ) {
			return (int) $value;
		}
		return is_scalar( $value ) ? $value : null;
	}

	/**
	 * Non-empty strings joined with the separator, or null when there are none. Shared by the group classes.
	 *
	 * @param array<int|string, mixed> $values    Values.
	 * @param string                   $separator Separator.
	 */
	public static function joined( array $values, string $separator = ', ' ): ?string {
		return self::text( implode( $separator, array_filter( array_map( 'strval', $values ), static fn( string $value ): bool => '' !== $value ) ) );
	}

	/**
	 * A string, or null when it is empty. Shared by the group classes.
	 *
	 * @param mixed $value The value.
	 */
	public static function text( $value ): ?string {
		$text = is_scalar( $value ) ? (string) $value : '';
		return '' === $text ? null : $text;
	}
}
