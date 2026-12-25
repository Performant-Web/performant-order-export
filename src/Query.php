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
 * filter is not a query argument: the job applies matches() (product, coupons, shipping_methods) to each order it loads.
 */
final class Query {

	private const DATE_ARGS = array(
		'created'   => 'date_created',
		'paid'      => 'date_paid',
		'completed' => 'date_completed',
	);

	/**
	 * Order ids after $after_id, in ascending id order, so an order created during an export never
	 * shifts a later page.
	 *
	 * @param array<string, mixed> $filters  The filters.
	 * @param int                  $after_id Return only ids greater than this.
	 * @param int                  $limit    Page size.
	 * @param int                  $read     Ids earlier calls of this export returned (before the product
	 *                                       filter). Used only on the posts store (HPOS off).
	 * @return int[]
	 * @throws \InvalidArgumentException When the filters are invalid.
	 * @throws \RuntimeException When orders change too fast for the posts store to keep its place.
	 */
	public static function page( array $filters, int $after_id, int $limit, int $read = 0 ): array {
		$args = self::args( $filters ) + array(
			'return'  => 'ids',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'limit'   => max( 1, $limit ),
		);

		return self::with_id_after( $after_id, $args, $read );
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
	 * Whether the order passes every per-order filter: product, coupon codes and shipping methods.
	 * The job, the CLI and the preview all call this, so they give the same orders.
	 *
	 * @param WC_Order             $order   The order.
	 * @param array<string, mixed> $filters The filters.
	 */
	public static function matches( WC_Order $order, array $filters ): bool {
		$product_id = (int) ( $filters['product_id'] ?? 0 );
		if ( $product_id > 0 && ! self::matches_product( $order, $product_id ) ) {
			return false;
		}
		$coupons = self::coupon_codes( $filters['coupons'] ?? array() );
		if ( $coupons && ! array_intersect( array_map( 'wc_strtolower', $order->get_coupon_codes() ), $coupons ) ) {
			return false;
		}
		$methods = self::shipping_method_ids( $filters['shipping_methods'] ?? array() );
		return ! $methods || self::has_shipping_method( $order, $methods );
	}

	/**
	 * Coupon codes from a list or a comma-separated string: trimmed, lower case, unique, no empties.
	 *
	 * @param mixed $value The filter value.
	 * @return string[]
	 */
	public static function coupon_codes( $value ): array {
		$codes = array();
		foreach ( self::split_list( $value ) as $code ) {
			$codes[] = wc_strtolower( $code );
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Shipping method ids from a list or a comma-separated string, sanitised, unique, no empties.
	 *
	 * @param mixed $value The filter value.
	 * @return string[]
	 */
	public static function shipping_method_ids( $value ): array {
		$ids = array_filter( array_map( 'sanitize_key', self::split_list( $value ) ), static fn( string $id ): bool => '' !== $id );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Trimmed non-empty strings from a list or a comma-separated string.
	 *
	 * @param mixed $value The filter value.
	 * @return string[]
	 */
	private static function split_list( $value ): array {
		$parts = array();
		foreach ( (array) $value as $entry ) {
			if ( is_scalar( $entry ) ) {
				array_push( $parts, ...explode( ',', (string) $entry ) );
			}
		}
		return array_values( array_filter( array_map( 'trim', $parts ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * Whether a shipping line of the order uses one of the method ids.
	 *
	 * @param WC_Order $order   The order.
	 * @param string[] $methods Method ids.
	 */
	private static function has_shipping_method( WC_Order $order, array $methods ): bool {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Shipping && in_array( sanitize_key( $item->get_method_id() ), $methods, true ) ) {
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
	 * One page of ids greater than $after_id, from WooCommerce's own query arguments only.
	 *
	 * With HPOS this is WooCommerce's field_query. The posts store has no id bound argument for its
	 * WP_Query and our own SQL is ruled out (Must never 3), so see posts_store_page().
	 *
	 * @param int                  $after_id The keyset bound.
	 * @param array<string, mixed> $args     The wc_get_orders() arguments, with limit.
	 * @param int                  $read     Ids earlier pages of this export returned.
	 * @return int[]
	 * @throws \RuntimeException When the orders change too fast to find the place.
	 */
	private static function with_id_after( int $after_id, array $args, int $read ): array {
		if ( $after_id <= 0 ) {
			return self::ids_of( $args );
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
			return self::ids_of( $args );
		}
		return self::posts_store_page( $after_id, $args, $read );
	}

	/**
	 * Posts store: find the first id greater than $after_id with offset paging, made exact by a search.
	 *
	 * Start where the earlier pages left off ($read minus one page). If orders left the set, that is
	 * too late: step back until a window reaches $after_id. If orders entered the set below it, the
	 * window holds nothing new: step forward. Each step is one wc_get_orders() call.
	 *
	 * @param int                  $after_id The keyset bound.
	 * @param array<string, mixed> $args     The wc_get_orders() arguments, with limit.
	 * @param int                  $read     Ids earlier pages of this export returned.
	 * @return int[]
	 * @throws \RuntimeException After 20 queries.
	 */
	private static function posts_store_page( int $after_id, array $args, int $read ): array {
		$limit   = (int) $args['limit'];
		$window  = 2 * $limit;
		$offset  = max( 0, $read - $limit );
		$forward = false;

		for ( $queries = 0; $queries < 20; $queries++ ) {
			$paged = array_merge(
				$args,
				array(
					'limit'  => $window,
					'offset' => $offset,
				)
			);
			$ids   = self::ids_of( $paged );

			if ( ! $forward && $offset > 0 && ( ! $ids || $ids[0] > $after_id ) ) {
				$offset = max( 0, $offset - $window );
				continue;
			}
			$forward = true;

			$kept = array_values( array_filter( $ids, static fn( int $id ): bool => $id > $after_id ) );
			if ( $kept ) {
				return array_slice( $kept, 0, $limit );
			}
			if ( count( $ids ) < $window ) {
				return array();
			}
			$offset += $window;
		}

		throw new \RuntimeException( esc_html__( 'Orders changed too fast during the export. Start it again.', 'performant-order-export-for-woocommerce' ) );
	}

	/**
	 * The ids wc_get_orders() returns for the arguments.
	 *
	 * @param array<string, mixed> $args The wc_get_orders() arguments.
	 * @return int[]
	 */
	private static function ids_of( array $args ): array {
		/**
		 * With 'return' => 'ids', wc_get_orders() returns ids, not WC_Order objects.
		 *
		 * @var mixed $ids
		 */
		$ids = wc_get_orders( $args );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}
}
