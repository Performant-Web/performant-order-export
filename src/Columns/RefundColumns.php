<?php
/**
 * The refund columns.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Columns;

use Performant\OrderExport\Column;
use Performant\OrderExport\Columns;

/**
 * An order's refunds summed into one row (SPEC F2). One row per refund is the layout's job, not this one.
 */
final class RefundColumns {

	/**
	 * Count, dates, reasons and amount.
	 *
	 * @return list<Column>
	 */
	public static function all(): array {
		return array(
			new Column( 'refund_count', __( 'Refund count', 'performant-order-export-for-woocommerce' ), 'refunds', false, static fn( \WC_Order $o ): int => count( $o->get_refunds() ) ),
			new Column( 'refund_dates', __( 'Refund dates', 'performant-order-export-for-woocommerce' ), 'refunds', false, static fn( \WC_Order $o ) => self::dates( $o ) ),
			new Column( 'refund_reasons', __( 'Refund reasons', 'performant-order-export-for-woocommerce' ), 'refunds', false, static fn( \WC_Order $o ) => self::reasons( $o ) ),
			new Column( 'refund_amount', __( 'Refund amount', 'performant-order-export-for-woocommerce' ), 'refunds', false, static fn( \WC_Order $o ): float => (float) $o->get_total_refunded() ),
		);
	}

	/**
	 * Each refund's date in the site's timezone, joined with ", ", or null when there are none.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function dates( \WC_Order $order ): ?string {
		$dates = array();
		foreach ( $order->get_refunds() as $refund ) {
			$date = $refund->get_date_created();
			if ( $date instanceof \WC_DateTime ) {
				$dates[] = $date->date( 'Y-m-d H:i:s' );
			}
		}
		return Columns::joined( $dates );
	}

	/**
	 * Each refund's reason joined with " | " (reasons are free text and may hold commas), or null.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function reasons( \WC_Order $order ): ?string {
		$reasons = array();
		foreach ( $order->get_refunds() as $refund ) {
			$reasons[] = $refund->get_reason();
		}
		return Columns::joined( $reasons, ' | ' );
	}
}
