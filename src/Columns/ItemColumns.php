<?php
/**
 * The line-item columns.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Columns;

use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;

/**
 * Columns read from one line item of an order (SPEC F2): name, SKU, quantity, amounts, and any product
 * attribute (`attr:<name>`) or product meta key (`pmeta:<key>`) typed by name. Amounts are the item's
 * stored values, never recomputed. When the product was deleted, the name and amounts still come from
 * the stored item; SKU, attributes and product meta are empty.
 */
final class ItemColumns {

	public const ATTRIBUTE_PREFIX = 'attr:';
	public const META_PREFIX      = 'pmeta:';

	/**
	 * The fixed item columns.
	 *
	 * @return list<Column>
	 */
	public static function all(): array {
		$columns = array();
		foreach ( self::readers() as $key => list( $label, $reader ) ) {
			$columns[] = new Column( $key, $label, 'items', false, $reader, Column::SCOPE_ITEM );
		}
		return $columns;
	}

	/**
	 * Whether the key is an `attr:` or `pmeta:` key, which only this class builds.
	 *
	 * @param string $key Column key.
	 */
	public static function handles( string $key ): bool {
		return str_starts_with( $key, self::ATTRIBUTE_PREFIX ) || str_starts_with( $key, self::META_PREFIX );
	}

	/**
	 * The column for an `attr:<name>` or `pmeta:<key>` key, or null when the name is empty.
	 *
	 * @param string $key Column key.
	 */
	public static function from_key( string $key ): ?Column {
		if ( str_starts_with( $key, self::ATTRIBUTE_PREFIX ) ) {
			$name = substr( $key, strlen( self::ATTRIBUTE_PREFIX ) );
			/* translators: %s: a product attribute name. */
			$label = __( 'Product attribute: %s', 'performant-order-export-for-woocommerce' );
			$read  = static fn( \WC_Order_Item_Product $item ) => self::attribute( $item, $name );
		} elseif ( str_starts_with( $key, self::META_PREFIX ) ) {
			$name = substr( $key, strlen( self::META_PREFIX ) );
			/* translators: %s: a product meta key. */
			$label = __( 'Product meta: %s', 'performant-order-export-for-woocommerce' );
			$read  = static fn( \WC_Order_Item_Product $item ) => self::product_meta( $item, $name );
		} else {
			return null;
		}
		return '' === $name ? null : new Column( $key, sprintf( $label, $name ), 'items', false, $read, Column::SCOPE_ITEM );
	}

	/**
	 * Key => [ translated label, reader ].
	 *
	 * @return array<string, array{0: string, 1: callable}>
	 */
	private static function readers(): array {
		return array(
			'item_name'         => array( __( 'Item name', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ) => Columns::text( $i->get_name() ) ),
			'item_sku'          => array( __( 'Item SKU', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ) => self::sku( $i ) ),
			'item_quantity'     => array( __( 'Item quantity', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ): int => (int) $i->get_quantity() ),
			'item_price'        => array( __( 'Item price', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ) => self::price( $i ) ),
			'item_subtotal'     => array( __( 'Item subtotal', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ): float => (float) $i->get_subtotal() ),
			'item_total'        => array( __( 'Item total', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ): float => (float) $i->get_total() ),
			'item_tax'          => array( __( 'Item tax', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ): float => (float) $i->get_total_tax() ),
			'item_product_id'   => array( __( 'Product ID', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ) => self::id( $i->get_product_id() ) ),
			'item_variation_id' => array( __( 'Variation ID', 'performant-order-export-for-woocommerce' ), static fn( \WC_Order_Item_Product $i ) => self::id( $i->get_variation_id() ) ),
		);
	}

	/**
	 * The item's product (the variation for a variable product), or null when it was deleted.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 */
	private static function product( \WC_Order_Item_Product $item ): ?\WC_Product {
		$product = $item->get_product();
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * The product's SKU, or null when it has none or was deleted.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 */
	private static function sku( \WC_Order_Item_Product $item ): ?string {
		$product = self::product( $item );
		return null === $product ? null : Columns::text( $product->get_sku() );
	}

	/**
	 * The unit price before discounts: the stored line subtotal over the quantity, null for quantity 0.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 */
	private static function price( \WC_Order_Item_Product $item ): ?float {
		$quantity = (int) $item->get_quantity();
		// Rounded to the store's decimals so float noise (3.3333…) never reaches a cell.
		return 0 === $quantity ? null : round( (float) $item->get_subtotal() / $quantity, wc_get_price_decimals() );
	}

	/**
	 * An id, or null for 0 (no variation).
	 *
	 * @param int $id The id.
	 */
	private static function id( int $id ): ?int {
		return $id > 0 ? $id : null;
	}

	/**
	 * A product attribute. For a variation, the attribute stored on the item when it was bought; else
	 * the product's. `color` and `pa_color` both name the global attribute. Null when the product is gone.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 * @param string                 $name Attribute name.
	 */
	private static function attribute( \WC_Order_Item_Product $item, string $name ): ?string {
		$product = self::product( $item );
		if ( null === $product ) {
			return null;
		}
		if ( $item->get_variation_id() > 0 ) {
			$stored = self::stored_attribute( $item, $name );
			if ( null !== $stored ) {
				return $stored;
			}
		}
		return Columns::text( $product->get_attribute( $name ) );
	}

	/**
	 * The variation attribute stored on the item: a global attribute's term name, or a custom attribute's value.
	 *
	 * @param \WC_Order_Item_Product $item The line item.
	 * @param string                 $name Attribute name.
	 */
	private static function stored_attribute( \WC_Order_Item_Product $item, string $name ): ?string {
		$slug     = sanitize_title( str_starts_with( $name, 'pa_' ) ? substr( $name, 3 ) : $name );
		$taxonomy = 'pa_' . $slug;
		$value    = Columns::text( $item->get_meta( $taxonomy, true ) );
		if ( null !== $value ) {
			$term = get_term_by( 'slug', $value, $taxonomy );
			return $term instanceof \WP_Term ? $term->name : $value;
		}
		return Columns::text( $item->get_meta( $slug, true ) );
	}

	/**
	 * A product meta value: the variation's first, then the parent product's; arrays as JSON. Null when
	 * neither has it or the product is gone.
	 *
	 * @param \WC_Order_Item_Product $item     The line item.
	 * @param string                 $meta_key The meta key.
	 * @return string|int|float|null
	 */
	private static function product_meta( \WC_Order_Item_Product $item, string $meta_key ) {
		$product = self::product( $item );
		if ( null === $product ) {
			return null;
		}
		$value = Columns::meta_value( $product, $meta_key );
		if ( null !== $value || $product->get_parent_id() <= 0 ) {
			return $value;
		}
		$parent = wc_get_product( $product->get_parent_id() );
		return $parent instanceof \WC_Product ? Columns::meta_value( $parent, $meta_key ) : null;
	}
}
