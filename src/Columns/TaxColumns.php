<?php
/**
 * The tax-by-rate columns.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Columns;

use Performant\OrderExport\Column;

/**
 * One column per tax rate (SPEC F2). Which rates are "in the range" is the export job's to find from
 * the orders it writes; this class takes the ids. Values are the order's own tax lines, never
 * recomputed (SPEC §7).
 */
final class TaxColumns {

	public const PREFIX = 'tax_rate:';

	/**
	 * One column per distinct, positive rate id, in the order given.
	 *
	 * @param array<int|string, mixed> $rate_ids Tax rate ids.
	 * @return list<Column>
	 */
	public static function for_rates( array $rate_ids ): array {
		$columns = array();
		foreach ( $rate_ids as $rate_id ) {
			$id = is_numeric( $rate_id ) ? (int) $rate_id : 0;
			if ( $id > 0 && ! isset( $columns[ $id ] ) ) {
				$columns[ $id ] = self::column( $id );
			}
		}
		return array_values( $columns );
	}

	/**
	 * The column for a `tax_rate:<id>` key, or null when the key has no valid id.
	 *
	 * @param string $key Column key.
	 */
	public static function from_key( string $key ): ?Column {
		$id = substr( $key, strlen( self::PREFIX ) );
		return ctype_digit( $id ) && (int) $id > 0 ? self::column( (int) $id ) : null;
	}

	/**
	 * The column for one rate: label `<rate label> (<rate code>)`.
	 *
	 * @param int $rate_id Tax rate id.
	 */
	private static function column( int $rate_id ): Column {
		$label = \WC_Tax::get_rate_label( $rate_id );
		$code  = \WC_Tax::get_rate_code( $rate_id );
		return new Column(
			self::PREFIX . $rate_id,
			'' === $code ? $label : sprintf( '%s (%s)', $label, $code ),
			'taxes',
			false,
			static fn( \WC_Order $o ): float => self::rate_total( $o, $rate_id )
		);
	}

	/**
	 * The order's tax for one rate: item tax plus shipping tax on its tax lines with that rate, 0 when none.
	 *
	 * @param \WC_Order $order   The order.
	 * @param int       $rate_id Tax rate id.
	 */
	private static function rate_total( \WC_Order $order, int $rate_id ): float {
		$total = 0.0;
		foreach ( $order->get_taxes() as $tax ) {
			if ( (int) $tax->get_rate_id() === $rate_id ) {
				$total += (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
			}
		}
		// Rounded to the store's decimals so float noise never reaches a cell.
		return round( $total, wc_get_price_decimals() );
	}
}
