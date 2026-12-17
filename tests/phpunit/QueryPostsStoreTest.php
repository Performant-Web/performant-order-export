<?php
/**
 * Query on the posts order store (HPOS off).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Query;
use WP_UnitTestCase;

/**
 * Covers Query::page() paging through wc_get_orders() offset, with no SQL of ours (SPEC §5.3, §9).
 */
class QueryPostsStoreTest extends WP_UnitTestCase {

	/**
	 * The HPOS option before the test.
	 *
	 * @var mixed
	 */
	private $hpos_before;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->hpos_before = get_option( 'woocommerce_custom_orders_table_enabled' );
		$this->use_store( 'no' );
	}

	public function tear_down() {
		// After the rollback: WooCommerce refuses to switch stores while orders are out of sync.
		parent::tear_down();
		if ( class_exists( 'WooCommerce' ) ) {
			$this->use_store( false === $this->hpos_before ? 'no' : (string) $this->hpos_before );
		}
	}

	/**
	 * Switch the order store the way WooCommerce's HPOSToggleTrait does.
	 *
	 * @param string $enabled 'yes' for HPOS, 'no' for the posts store.
	 */
	private function use_store( string $enabled ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $enabled );
		// The controller picks the order data store from this option each time one is loaded.
		wp_cache_flush();
	}

	/**
	 * Create processing orders.
	 *
	 * @param int $count How many.
	 * @return int[] Ids, ascending.
	 */
	private function make( int $count ): array {
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$order = wc_create_order();
			$order->set_status( 'processing' );
			$order->save();
			$ids[] = $order->get_id();
		}
		return $ids;
	}

	/**
	 * Change orders to a status the filter excludes.
	 *
	 * @param int[]  $ids    Order ids.
	 * @param string $status New status.
	 */
	private function set_status( array $ids, string $status ): void {
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			$order->set_status( $status );
			$order->save();
		}
	}

	/**
	 * Read every page; return the ids seen, in order.
	 *
	 * @param int[]         $order_ids Fixture ids, so other orders on the site do not count.
	 * @param callable|null $between Called with the page number after each page.
	 * @return int[]
	 */
	private function loop( array $order_ids, ?callable $between = null ): array {
		$seen  = array();
		$after = 0;
		$page  = 0;
		do {
			$filters = array(
				'statuses'  => array( 'wc-processing' ),
				'order_ids' => $order_ids,
			);
			$ids     = Query::page( $filters, $after, 2, count( $seen ) );
			$seen    = array_merge( $seen, $ids );
			$after   = $ids ? (int) end( $ids ) : $after;
			if ( $between ) {
				$between( $page );
			}
			++$page;
		} while ( $ids && $page < 20 );
		return $seen;
	}

	public function test_store_is_posts(): void {
		$this->assertFalse( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	public function test_pages_return_every_id_once_in_order(): void {
		$ids = $this->make( 5 );
		$this->assertSame( $ids, $this->loop( $ids ) );
	}

	public function test_orders_leaving_the_set_do_not_cause_a_skip(): void {
		$ids  = $this->make( 5 );
		$seen = $this->loop(
			$ids,
			function ( int $page ) use ( $ids ): void {
				if ( 0 === $page ) {
					$this->set_status( array_slice( $ids, 0, 2 ), 'on-hold' );
				}
			}
		);
		$this->assertSame( $ids, $seen );
	}

	public function test_orders_entering_below_the_bound_are_not_repeated(): void {
		$ids   = $this->make( 8 );
		$older = array_slice( $ids, 0, 3 );
		$this->set_status( $older, 'on-hold' );
		$expected = array_slice( $ids, 3 );
		$seen     = $this->loop(
			$ids,
			function ( int $page ) use ( $older ): void {
				if ( 0 === $page ) {
					$this->set_status( $older, 'processing' );
				}
			}
		);
		$this->assertSame( $seen, array_values( array_unique( $seen ) ) );
		$this->assertSame( $expected, array_slice( $seen, 0, count( $expected ) ) );
	}

	public function test_no_posts_where_filter(): void {
		$ids    = $this->make( 5 );
		$during = array();
		$spy    = static function ( $sql ) use ( &$during ) {
			global $wp_filter;
			$during[] = count( $wp_filter['posts_where']->callbacks, COUNT_RECURSIVE );
			return $sql;
		};
		add_filter( 'posts_where', $spy, 999 );
		$base  = has_filter( 'posts_where' );
		$first = Query::page( array( 'order_ids' => $ids ), 0, 2 );
		Query::page( array( 'order_ids' => $ids ), (int) end( $first ), 2, 2 );
		remove_filter( 'posts_where', $spy, 999 );

		$this->assertNotEmpty( $during );
		$this->assertSame( array( $during[0] ), array_unique( $during ), 'No filter was added during page().' );
		$this->assertSame( $base, has_filter( 'posts_where' ) === false ? false : $base );
		$this->assertFalse( has_filter( 'posts_where', $spy ) );
	}
}
