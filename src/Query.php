<?php
/**
 * Filters to a count and to pages of order ids.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Turns a filter set into a count and into pages of order ids (SPEC §7, F1), only through
 * wc_get_orders() (Must never 3) and never all orders at once (Must never 1).
 *
 * Filters, each optional: date_type (created, paid, completed), from and to (Y-m-d, site time,
 * inclusive whole days), statuses, currency, payment_method, product_id and order_ids. The product
 * filter is not a query argument: the job applies matches_product() to each order it loads.
 */
final class Query {

	private const DATE_ARGS = array(
		'created'   => 'date_created',
		'paid'      => 'date_paid',
		'completed' => 'date_completed',
	);

	/**
	 * Order ids after $after_id, in ascending id order: keyset paging, so an order created during an
	 * export never shifts a later page.
	 *
	 * @param array<string, mixed> $filters  The filters.
	 * @param int                  $after_id Return only ids greater than this.
	 * @param int                  $limit    Page size.
	 * @return int[]
	 * @throws \InvalidArgumentException When the filters are invalid.
	 */
	public static function page( array $filters, int $after_id, int $limit ): array {
		$args = self::args( $filters ) + array(
			'return'  => 'ids',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'limit'   => max( 1, $limit ),
		);

		$ids = self::with_id_after( $after_id, $args );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * How many orders the filters select (before the product filter: "orders checked").
	 * Called when Export is pressed, never on screen load (SPEC §8).
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @throws \InvalidArgumentException When the filters are invalid.
	 */
	public static function count( array $filters ): int {
		$result = wc_get_orders(
			self::args( $filters ) + array(
				'return'   => 'ids',
				'limit'    => 1,
				'paginate' => true,
			)
		);
		return is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
	}

	/**
	 * Whether the order has a line item for the product, or for a variation of it.
	 *
	 * @param WC_Order $order      The order.
	 * @param int      $product_id The filter's product id.
	 */
	public static function matches_product( WC_Order $order, int $product_id ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( $product_id === $item->get_product_id() || $product_id === $item->get_variation_id() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The paid statuses plus refunded: a bookkeeper's default is money taken.
	 *
	 * @return string[]
	 */
	public static function default_statuses(): array {
		$statuses   = array_map( static fn( string $status ): string => 'wc-' . $status, wc_get_is_paid_statuses() );
		$statuses[] = 'wc-refunded';
		return array_values( array_unique( $statuses ) );
	}

	/**
	 * The wc_get_orders() arguments for the filters, without paging.
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When the filters are invalid.
	 */
	private static function args( array $filters ): array {
		$args = array(
			'type'   => 'shop_order',
			'status' => ! empty( $filters['statuses'] ) ? array_map( 'strval', (array) $filters['statuses'] ) : self::default_statuses(),
		);

		$range = self::date_range( $filters );
		if ( null !== $range ) {
			$args[ self::date_arg( $filters ) ] = $range;
		}
		if ( ! empty( $filters['currency'] ) ) {
			$args['currency'] = (string) $filters['currency'];
		}
		if ( ! empty( $filters['payment_method'] ) ) {
			$args['payment_method'] = (string) $filters['payment_method'];
		}
		if ( ! empty( $filters['order_ids'] ) ) {
			$ids = array_values( array_filter( array_map( 'absint', (array) $filters['order_ids'] ) ) );
			// No valid id selects no order, never every order.
			$args['post__in'] = $ids ? $ids : array( 0 );
		}
		return $args;
	}

	/**
	 * The wc_get_orders() date argument for the filter's date type.
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @throws \InvalidArgumentException When the date type is unknown.
	 */
	private static function date_arg( array $filters ): string {
		$type = isset( $filters['date_type'] ) && '' !== $filters['date_type'] ? (string) $filters['date_type'] : 'created';
		if ( ! isset( self::DATE_ARGS[ $type ] ) ) {
			throw new \InvalidArgumentException(
				/* translators: %s: the date type given. */
				sprintf( esc_html__( 'Unknown date type "%s". Use created, paid or completed.', 'performant-order-export-for-woocommerce' ), esc_html( $type ) )
			);
		}
		return self::DATE_ARGS[ $type ];
	}

	/**
	 * The date range in WooCommerce's shorthand: whole days in site time, converted by its date query.
	 *
	 * @param array<string, mixed> $filters The filters.
	 * @throws \InvalidArgumentException When a date is not Y-m-d, or from is after to.
	 */
	private static function date_range( array $filters ): ?string {
		self::date_arg( $filters );
		$from = self::date( $filters['from'] ?? '' );
		$to   = self::date( $filters['to'] ?? '' );

		if ( '' !== $from && '' !== $to && $from > $to ) {
			throw new \InvalidArgumentException( esc_html__( 'The "from" date is after the "to" date.', 'performant-order-export-for-woocommerce' ) );
		}
		if ( '' !== $from && '' !== $to ) {
			return $from . '...' . $to;
		}
		if ( '' !== $from ) {
			return '>=' . $from;
		}
		return '' !== $to ? '<=' . $to : null;
	}

	/**
	 * A Y-m-d date, or '' when none was given.
	 *
	 * @param mixed $value The filter value.
	 * @throws \InvalidArgumentException When the value is not a Y-m-d date.
	 */
	private static function date( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
			throw new \InvalidArgumentException(
				/* translators: %s: the date given. */
				sprintf( esc_html__( '"%s" is not a date in the form YYYY-MM-DD.', 'performant-order-export-for-woocommerce' ), esc_html( $value ) )
			);
		}
		return $value;
	}

	/**
	 * Run wc_get_orders() with only ids greater than $after_id.
	 *
	 * With HPOS this is WooCommerce's field_query. The posts store has no such argument, so its
	 * WP_Query gets the bound through posts_where, for this one query only.
	 *
	 * @param int                  $after_id The keyset bound.
	 * @param array<string, mixed> $args     The wc_get_orders() arguments.
	 * @return mixed
	 */
	private static function with_id_after( int $after_id, array $args ) {
		if ( $after_id <= 0 ) {
			return wc_get_orders( $args );
		}
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['field_query'] = array(
				array(
					'field'   => 'id',
					'value'   => $after_id,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			);
			return wc_get_orders( $args );
		}

		$where = static function ( string $sql ) use ( $after_id ): string {
			global $wpdb;
			return $sql . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after_id );
		};
		add_filter( 'posts_where', $where );
		try {
			return wc_get_orders( $args );
		} finally {
			remove_filter( 'posts_where', $where );
		}
	}
}
