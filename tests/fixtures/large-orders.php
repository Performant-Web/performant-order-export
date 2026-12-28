<?php
/**
 * The large fixture (QUALITY §4): a deterministic store of 2,000 products and 20,000 HPOS orders.
 *
 * Run by LargeExportTest (PERFEXPORT_LARGE=1), or on a dev site: `bin/dev wp eval-file tests/fixtures/large-orders.php`.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests\Fixtures;

use WC_Order;
use WC_Order_Item_Fee;
use WC_Product_Simple;

/**
 * Builds the large fixture with WooCommerce's CRUD, in batches. A fixed seed makes every run build the same orders.
 */
final class LargeOrders {

	public const PRODUCTS = 2000;
	public const ORDERS   = 20000;
	private const BATCH   = 500;
	private const STATUSES = array( 'completed', 'completed', 'processing', 'on-hold', 'pending', 'cancelled', 'refunded' );

	/**
	 * Build the products and orders.
	 *
	 * @param int $orders   How many orders (PERFEXPORT_LARGE_ORDERS overrides it, to try the builder small).
	 * @param int $products How many products.
	 * @return int The orders built.
	 */
	public static function build( int $orders = self::ORDERS, int $products = self::PRODUCTS ): int {
		mt_srand( 20260101 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- A fixed seed: the same orders every run.
		$product_ids = self::products( $products );
		for ( $i = 0; $i < $orders; $i++ ) {
			self::order( $i, $product_ids );
			if ( 0 === ( $i + 1 ) % self::BATCH ) {
				wp_cache_flush(); // Keeps the builder's own memory flat.
			}
		}
		wp_cache_flush();
		return $orders;
	}

	/**
	 * @param int $count How many.
	 * @return int[] Product ids.
	 */
	private static function products( int $count ): array {
		$ids = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Product ' . $i );
			$product->set_sku( 'LARGE-' . $i );
			$product->set_regular_price( (string) mt_rand( 5, 200 ) );
			$product->save();
			$ids[] = $product->get_id();
			if ( 0 === $i % self::BATCH ) {
				wp_cache_flush();
			}
		}
		return $ids;
	}

	/**
	 * One order: one to three lines, every tenth with a fee, every seventh refunded in part.
	 *
	 * @param int   $i           The order's index.
	 * @param int[] $product_ids The products.
	 */
	private static function order( int $i, array $product_ids ): void {
		$order = new WC_Order();
		$order->set_billing_first_name( 'Customer' );
		$order->set_billing_last_name( (string) $i );
		$order->set_billing_email( 'customer' . $i . '@example.com' );
		$order->set_billing_country( 0 === $i % 3 ? 'GB' : 'US' );
		$order->set_payment_method( 0 === $i % 2 ? 'bacs' : 'cod' );
		$order->set_date_created( gmdate( 'Y-m-d H:i:s', 1700000000 + $i * 600 ) );
		for ( $line = mt_rand( 1, 3 ); $line > 0; $line-- ) {
			$product = wc_get_product( $product_ids[ mt_rand( 0, count( $product_ids ) - 1 ) ] );
			if ( $product ) {
				$order->add_product( $product, mt_rand( 1, 4 ) );
			}
		}
		if ( 0 === $i % 10 ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Gift wrap' );
			$fee->set_total( '3' );
			$order->add_item( $fee );
		}
		$order->calculate_totals( false );
		$order->set_status( self::STATUSES[ $i % count( self::STATUSES ) ] );
		$order->save();
		if ( 0 === $i % 7 && 'completed' === $order->get_status() ) {
			wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => '1',
					'refund_payment' => false,
					'restock_items'  => false,
				)
			);
		}
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'PHPUnit\Framework\TestCase', false ) ) {
	\WP_CLI::success( LargeOrders::build() . ' orders built.' );
}
