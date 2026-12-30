<?php
/**
 * One order to one or many rows of cells.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * Turns one order, the chosen columns and the layout into rows of cells for CsvWriter (SPEC F3, F5's
 * decimal separator and date format, F8's `perfexport_row`). Amounts stay in the order's own currency
 * and are never converted or summed across orders (Must never 5).
 */
final class Rows {

	/**
	 * Joins an item column's values in one-row-per-order layout. A pipe is never a CSV delimiter option (F5).
	 */
	private const ITEM_SEPARATOR = ' | ';

	/**
	 * The default layout.
	 */
	private const DEFAULTS = array(
		'per'              => 'order',
		'order_columns_on' => 'every',
		'refunds'          => 'columns',
		'decimal'          => '.',
		'date_format'      => 'iso',
	);

	/**
	 * Item columns that hold an amount, negative on a refund row.
	 */
	private const ITEM_AMOUNTS = array( 'item_price', 'item_subtotal', 'item_total', 'item_tax' );

	/**
	 * Order columns that take the refund's date on a refund row.
	 */
	private const DATE_KEYS = array( 'date_created', 'date_paid', 'date_completed' );

	/**
	 * The rows for one order: its own rows, then one per refund when refunds are rows.
	 *
	 * @param \WC_Order            $order       The order.
	 * @param array<int, string>   $column_keys Column keys, in column order. Unknown keys give empty cells.
	 * @param array<string, mixed> $layout      per (`order`|`item`|`summary`), order_columns_on (`every`|`first`),
	 *                                          refunds (`columns`|`rows`), decimal (`.`|`,`), date_format (`iso`|`site`).
	 * @param bool                 $typed      Excel cells: money as float, dates as DateTimeImmutable, ignoring decimal and date_format.
	 * @return list<array<int, mixed>> Each row is a list of cells in column order (after perfexport_row).
	 */
	public static function for_order( \WC_Order $order, array $column_keys, array $layout, bool $typed = false ): array {
		$layout  = array_merge( self::layout( $layout ), array( 'typed' => $typed ) );
		$columns = array_map( static fn( $key ) => Columns::get( (string) $key ), $column_keys );

		$rows = self::order_rows( $order, $columns, $layout );
		if ( 'rows' === $layout['refunds'] ) {
			foreach ( $order->get_refunds() as $refund ) {
				$rows = array_merge( $rows, self::refund_rows( $order, $refund, $columns, $layout ) );
			}
		}

		return array_map( static fn( array $row ): array => self::filtered( $row, $order, $column_keys ), $rows );
	}

	/**
	 * The layout with unknown or missing options set to their defaults.
	 *
	 * @param array<string, mixed> $layout The layout as given.
	 * @return array<string, string>
	 */
	public static function layout( array $layout ): array {
		$allowed = array(
			'per'              => array( 'order', 'item', 'summary' ),
			'order_columns_on' => array( 'every', 'first' ),
			'refunds'          => array( 'columns', 'rows' ),
			'decimal'          => array( '.', ',' ),
			'date_format'      => array( 'iso', 'site' ),
		);
		$clean   = self::DEFAULTS;
		foreach ( $allowed as $option => $values ) {
			if ( isset( $layout[ $option ] ) && in_array( $layout[ $option ], $values, true ) ) {
				$clean[ $option ] = $layout[ $option ];
			}
		}
		return $clean;
	}

	/**
	 * The order's own rows: one, or one per product item.
	 *
	 * @param \WC_Order                  $order   The order.
	 * @param array<int, Column|null>    $columns The columns, null for an unknown key.
	 * @param array<string, string|bool> $layout  The layout.
	 * @return list<list<string|int|float|\DateTimeImmutable|null>>
	 */
	private static function order_rows( \WC_Order $order, array $columns, array $layout ): array {
		$items = self::product_items( $order );
		$read  = static fn( Column $column, ?\WC_Order_Item_Product $item ) => $column->read( $order, $item );

		if ( 'order' === $layout['per'] ) {
			return array( self::joined_row( $columns, $items, $read, $layout ) );
		}

		$rows = array();
		foreach ( ( $items ? $items : array( null ) ) as $index => $item ) {
			$skip_order = 'first' === $layout['order_columns_on'] && $index > 0;
			$rows[]     = self::item_row( $columns, $item, $read, $layout, $skip_order );
		}
		return $rows;
	}

	/**
	 * A refund's rows, laid out like the order's: its refunded items, its date, status `refund`, and its
	 * amounts negative. Other order columns stay empty, except order number and currency.
	 *
	 * @param \WC_Order                  $order   The refunded order.
	 * @param \WC_Order_Refund           $refund  The refund.
	 * @param array<int, Column|null>    $columns The columns.
	 * @param array<string, string|bool> $layout  The layout.
	 * @return list<list<string|int|float|\DateTimeImmutable|null>>
	 */
	private static function refund_rows( \WC_Order $order, \WC_Order_Refund $refund, array $columns, array $layout ): array {
		$items = self::product_items( $refund );
		$read  = static fn( Column $column, ?\WC_Order_Item_Product $item ) => self::refund_value( $order, $refund, $column, $item );

		if ( 'order' === $layout['per'] ) {
			return array( self::joined_row( $columns, $items, $read, $layout ) );
		}

		$rows = array();
		foreach ( ( $items ? $items : array( null ) ) as $item ) {
			$rows[] = self::item_row( $columns, $item, $read, $layout, false );
		}
		return $rows;
	}

	/**
	 * One cell's raw value on a refund row.
	 *
	 * @param \WC_Order                   $order  The refunded order.
	 * @param \WC_Order_Refund            $refund The refund.
	 * @param Column                      $column The column.
	 * @param \WC_Order_Item_Product|null $item   A refunded item, for an item column.
	 * @return string|int|float|\WC_DateTime|null
	 */
	private static function refund_value( \WC_Order $order, \WC_Order_Refund $refund, Column $column, ?\WC_Order_Item_Product $item ) {
		$key = $column->key();
		if ( Column::SCOPE_ITEM === $column->scope() ) {
			$value = $column->read( $order, $item );
			return in_array( $key, self::ITEM_AMOUNTS, true ) && is_numeric( $value ) ? -abs( (float) $value ) : $value;
		}
		$amount = match ( $key ) {
			'total'                           => $refund->get_total(),
			'total_tax'                       => $refund->get_total_tax(),
			'shipping_total', 'shipping_cost' => $refund->get_shipping_total(),
			default                           => null,
		};
		if ( null !== $amount ) {
			// A refund's own totals are stored negative already; -abs() holds whatever sign a store wrote.
			return -abs( (float) $amount );
		}
		if ( in_array( $key, self::DATE_KEYS, true ) ) {
			return $refund->get_date_created();
		}
		if ( 'order_number' === $key || 'currency' === $key ) {
			return $column->read( $order );
		}
		return 'status' === $key ? 'refund' : null;
	}

	/**
	 * One row with each item column's values joined across the items. A joined cell is text even when typed.
	 *
	 * @param array<int, Column|null>                          $columns The columns.
	 * @param \WC_Order_Item_Product[]                         $items   The product items.
	 * @param callable(Column, ?\WC_Order_Item_Product): mixed $read    Reads a raw value.
	 * @param array<string, string|bool>                       $layout  The layout.
	 * @return list<string|int|float|\DateTimeImmutable|null>
	 */
	private static function joined_row( array $columns, array $items, callable $read, array $layout ): array {
		$text = array_replace( $layout, array( 'typed' => false ) );
		$row  = array();
		foreach ( $columns as $column ) {
			if ( null === $column ) {
				$row[] = null;
			} elseif ( Column::SCOPE_ITEM === $column->scope() ) {
				$values = array_map( static fn( $item ) => Columns::text( self::format( $read( $column, $item ), $text ) ) ?? '', $items );
				// Empty values keep their place, so the nth value lines up across item columns.
				$row[] = Columns::text( implode( self::ITEM_SEPARATOR, $values ) );
			} else {
				$row[] = self::format( $read( $column, null ), $layout );
			}
		}
		return $row;
	}

	/**
	 * One row for one item (or none), with the order cells empty when $skip_order.
	 *
	 * @param array<int, Column|null>                          $columns    The columns.
	 * @param \WC_Order_Item_Product|null                      $item       The item.
	 * @param callable(Column, ?\WC_Order_Item_Product): mixed $read       Reads a raw value.
	 * @param array<string, string|bool>                       $layout     The layout.
	 * @param bool                                             $skip_order Leave order columns empty.
	 * @return list<string|int|float|\DateTimeImmutable|null>
	 */
	private static function item_row( array $columns, ?\WC_Order_Item_Product $item, callable $read, array $layout, bool $skip_order ): array {
		$row = array();
		foreach ( $columns as $column ) {
			$is_item = null !== $column && Column::SCOPE_ITEM === $column->scope();
			$row[]   = null === $column || ( $skip_order && ! $is_item ) ? null : self::format( $read( $column, $is_item ? $item : null ), $layout );
		}
		return $row;
	}

	/**
	 * The product line items of an order or refund, in order.
	 *
	 * @param \WC_Abstract_Order $order The order or refund.
	 * @return list<\WC_Order_Item_Product>
	 */
	private static function product_items( \WC_Abstract_Order $order ): array {
		return array_values( array_filter( $order->get_items(), static fn( $item ) => $item instanceof \WC_Order_Item_Product ) );
	}

	/**
	 * A raw value as a cell. Text: money with the store's decimals and the chosen separator, no thousands
	 * separator; dates in the site's timezone. Typed (Excel): money as a float rounded to the store's
	 * decimals, dates as a DateTimeImmutable in the site's timezone. Empty strings are null.
	 *
	 * @param mixed                      $value  The raw value.
	 * @param array<string, string|bool> $layout The layout.
	 * @return string|int|float|\DateTimeImmutable|null
	 */
	private static function format( $value, array $layout ) {
		$typed = true === ( $layout['typed'] ?? false );
		if ( is_float( $value ) ) {
			if ( $typed ) {
				return round( $value, wc_get_price_decimals() );
			}
			$money = (string) wc_format_decimal( $value, wc_get_price_decimals() );
			return '.' === $layout['decimal'] ? $money : str_replace( '.', (string) $layout['decimal'], $money );
		}
		if ( $value instanceof \WC_DateTime ) {
			if ( $typed ) {
				return ( new \DateTimeImmutable( '@' . $value->getTimestamp() ) )->setTimezone( wp_timezone() );
			}
			$format = 'site' === $layout['date_format'] ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : 'Y-m-d\TH:i:sP';
			$date   = wp_date( $format, $value->getTimestamp() );
			return false === $date ? null : $date;
		}
		if ( is_int( $value ) ) {
			return $value;
		}
		return Columns::text( $value );
	}

	/**
	 * The row after the `perfexport_row` filter; a result that is not an array is ignored.
	 *
	 * @param list<string|int|float|\DateTimeImmutable|null> $row         The row.
	 * @param \WC_Order                                      $order       The order.
	 * @param array<int, string>                             $column_keys The column keys.
	 * @return array<int, mixed>
	 */
	private static function filtered( array $row, \WC_Order $order, array $column_keys ): array {
		/**
		 * Filters one export row before it is written.
		 *
		 * @param mixed     $row         Cells in column order (typed cells are floats and DateTimeImmutable). Return an array; anything else is ignored.
		 * @param \WC_Order $order       The order the row comes from (the parent order on a refund row).
		 * @param string[]  $column_keys The column keys, in column order.
		 */
		$filtered = apply_filters( 'perfexport_row', $row, $order, $column_keys );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}
		_doing_it_wrong(
			__METHOD__,
			esc_html__( 'perfexport_row must return an array of cells; the row was written unchanged.', 'performant-order-export-for-woocommerce' ),
			'0.1.0'
		);
		return $row;
	}
}
