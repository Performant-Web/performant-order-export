<?php
/**
 * The summary's running totals (SPEC F10).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\CsvWriter;
use Performant\OrderExport\Files;
use Performant\OrderExport\Summary;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_Order;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The tests read and write our own test files directly.

/**
 * Covers Summary against the fixture orders (SPEC §9).
 */
class SummaryTest extends WP_UnitTestCase {

	/**
	 * Fixture orders.
	 *
	 * @var array<string, WC_Order>
	 */
	private array $orders;

	public function set_up(): void {
		parent::set_up();
		$this->orders = Orders::create();
	}

	public function tear_down(): void {
		$dir = Files::dir();
		foreach ( (array) glob( $dir . '/*.totals.php' ) as $file ) {
			unlink( $file );
		}
		parent::tear_down();
	}

	/**
	 * The summary's rows for the orders.
	 *
	 * @param WC_Order[] $orders Orders.
	 */
	private function rows( array $orders ): array {
		$summary = new Summary();
		foreach ( $orders as $order ) {
			$summary->add_order( $order );
		}
		return $summary->rows( array() );
	}

	private function simple( string $name ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( '10' );
		$product->save();
		return $product;
	}

	private function order_of( $product, int $qty = 1, string $currency = 'USD' ): WC_Order {
		$order = wc_create_order();
		$order->set_currency( $currency );
		$order->add_product( $product, $qty );
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	public function test_two_orders_of_one_product_give_one_summed_row(): void {
		$rows = $this->rows( array( $this->orders['taxed'], $this->orders['guest'] ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'Notebook', 'USD', '4', '38.00' ), array( $rows[0][1], $rows[0][2], $rows[0][3], $rows[0][4] ) );
		// Line tax is the stored item tax of both orders (20% + 5% on 38.00).
		$this->assertSame( '9.50', $rows[0][5] );
	}

	public function test_a_variation_counts_under_its_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_variation( true );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();
		$orders = array();
		foreach ( array( 'S', 'M' ) as $size ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_regular_price( '20' );
			$variation->save();
			$orders[] = $this->order_of( wc_get_product( $variation->get_id() ) );
		}
		$rows = $this->rows( $orders );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $parent->get_id(), $rows[0][0] );
		$this->assertSame( '2', $rows[0][3] );
	}

	public function test_currencies_are_never_summed(): void {
		$rows = $this->rows( array( $this->orders['taxed'], $this->orders['second_currency'] ) );
		$this->assertSame( array( 'EUR', 'USD' ), array( $rows[0][2], $rows[1][2] ) );
		$this->assertSame( '2', $rows[0][3] );
		$this->assertSame( '2', $rows[1][3] );
	}

	public function test_refunds_give_negative_quantity_and_amount_and_amount_only_adds_nothing(): void {
		$product = $this->simple( 'Mug' );
		$order   = $this->order_of( $product, 2 );
		wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '5',
				'refund_payment' => false,
			)
		);
		$rows = $this->rows( array( wc_get_order( $order->get_id() ) ) );
		$this->assertSame( array( '0', '0.00' ), array( $rows[0][6], $rows[0][7] ) );

		$item = array_values( $order->get_items() )[0];
		wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '10',
				'refund_payment' => false,
				'line_items'     => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$rows = $this->rows( array( wc_get_order( $order->get_id() ) ) );
		$this->assertSame( array( '-1', '-10.00' ), array( $rows[0][6], $rows[0][7] ) );

		// A full refund made with line items counts every unit.
		$all = wc_get_order( $order->get_id() );
		$this->assertSame( '0', $this->rows( array( $this->orders['full_refund'] ) )[0][6], 'The fixture refunds are amount-only.' );
		$this->assertSame( '-1', $this->rows( array( $all ) )[0][6] );
	}

	public function test_no_line_items_and_empty_summary_give_no_rows(): void {
		$this->assertSame( array(), ( new Summary() )->rows( array() ) );
		$this->assertSame( array(), $this->rows( array( wc_create_order() ) ) );
	}

	public function test_saving_loading_and_resuming_equals_one_summary(): void {
		$orders   = array_values( $this->orders );
		$orders[] = $this->order_of( $this->simple( 'Pen' ), 3 );
		$id       = Files::new_id();
		$first    = new Summary();
		foreach ( array_slice( $orders, 0, 3 ) as $order ) {
			$first->add_order( $order );
		}
		$first->save( $id );
		$this->assertStringStartsWith( Files::STUB, (string) file_get_contents( (string) Files::path_for( (string) Files::totals_id( $id ) ) ) );
		$resumed = Summary::load( $id );
		foreach ( array_slice( $orders, 3 ) as $order ) {
			$resumed->add_order( $order );
		}
		$this->assertSame( $this->rows( $orders ), $resumed->rows( array() ) );

		Summary::delete( $id );
		$this->assertFileDoesNotExist( (string) Files::path_for( (string) Files::totals_id( $id ) ) );
		$this->assertSame( array(), Summary::load( $id )->rows( array() ) );
	}

	public function test_rows_are_in_name_then_id_then_currency_order(): void {
		$b    = $this->simple( 'item 10' );
		$a    = $this->simple( 'Item 2' );
		$twin = $this->simple( 'Item 2' );
		$rows = $this->rows(
			array(
				$this->order_of( $b ),
				$this->order_of( $twin, 1, 'EUR' ),
				$this->order_of( $a, 1, 'USD' ),
				$this->order_of( $a, 1, 'EUR' ),
			)
		);
		$this->assertSame(
			array( array( $a->get_id(), 'EUR' ), array( $a->get_id(), 'USD' ), array( $twin->get_id(), 'EUR' ), array( $b->get_id(), 'USD' ) ),
			array_map( static fn( $r ) => array( (int) $r[0], $r[2] ), $rows )
		);
	}

	public function test_decimal_separator_follows_the_layout(): void {
		$summary = new Summary();
		$summary->add_order( $this->order_of( $this->simple( 'Pad' ) ) );
		$this->assertSame( '10,00', $summary->rows( array( 'decimal' => ',' ) )[0][4] );
	}

	public function test_a_formula_named_product_is_neutralised_when_written(): void {
		$rows = $this->rows( array( $this->order_of( $this->simple( '=SUM(A1)' ) ) ) );
		$out  = fopen( 'php://memory', 'w+' );
		( new CsvWriter( array( 'bom' => false ) ) )->write_row( $out, $rows[0] );
		rewind( $out );
		$this->assertStringContainsString( "'=SUM(A1)", (string) stream_get_contents( $out ) );
	}

	public function test_the_header_has_no_personal_column(): void {
		$header = strtolower( implode( '|', Summary::header() ) );
		$this->assertCount( 8, Summary::header() );
		foreach ( array( 'email', 'name', 'phone', 'address', 'customer', 'billing', 'shipping' ) as $word ) {
			$this->assertStringNotContainsString( $word, str_replace( 'product', '', $header ) );
		}
	}

	public function test_save_throws_when_the_folder_is_unwritable(): void {
		$dir = Files::dir();
		if ( is_dir( $dir ) ) {
			foreach ( (array) scandir( $dir ) as $name ) {
				is_file( $dir . '/' . $name ) && unlink( $dir . '/' . $name );
			}
			rmdir( $dir );
		}
		file_put_contents( $dir, 'in the way' );
		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Could not save the running totals; nothing was exported.' );
			( new Summary() )->save( Files::new_id() );
		} finally {
			unlink( $dir );
		}
	}

	public function test_peak_memory_of_200_orders_is_within_10_percent_of_20(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		$products = array( $this->simple( 'A' ), $this->simple( 'B' ), $this->simple( 'C' ) );
		$ids      = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$ids[] = $this->order_of( $products[ $i % 3 ] )->get_id();
		}
		$peak = array();
		foreach ( array( 20, 200 ) as $count ) {
			$summary = new Summary();
			memory_reset_peak_usage();
			foreach ( array_slice( $ids, 0, $count ) as $id ) {
				$summary->add_order( wc_get_order( $id ) );
				wp_cache_flush_runtime();
			}
			$peak[ $count ] = memory_get_peak_usage();
		}
		$this->assertLessThanOrEqual( 1.1 * $peak[20], $peak[200], sprintf( '20: %d, 200: %d', $peak[20], $peak[200] ) );
	}

	public function test_typed_rows_give_floats_for_money_and_ints_for_quantities(): void {
		$summary = new Summary();
		$summary->add_order( $this->orders['taxed'] );

		$typed = $summary->rows( array(), true )[0];
		$this->assertSame( 2, $typed[3] );
		$lines = array_values( $this->orders['taxed']->get_items() );
		$this->assertSame( (float) $lines[0]->get_total(), $typed[4] );
		$this->assertSame( (float) $lines[0]->get_total_tax(), $typed[5] );
		$this->assertGreaterThan( 0.0, $typed[5] );
		$this->assertSame( 0, $typed[6] );
		$this->assertSame( 0.0, $typed[7] );

		$text = $summary->rows( array() )[0];
		$this->assertSame( '2', $text[3] );
	}

	public function test_typed_refunded_quantity_and_amount_are_negative_numbers(): void {
		$product = $this->simple( 'Mug' );
		$order   = $this->order_of( $product, 2 );
		$item    = array_values( $order->get_items() )[0];
		wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '10',
				'refund_payment' => false,
				'line_items'     => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$summary = new Summary();
		$summary->add_order( wc_get_order( $order->get_id() ) );

		$typed = $summary->rows( array(), true )[0];
		$this->assertSame( -1, $typed[6] );
		$this->assertSame( -10.0, $typed[7] );
	}

	public function test_typed_summary_rows_for_each_fixture_order_hold_the_line_values(): void {
		foreach ( array( 'taxed', 'second_currency', 'partial_refund' ) as $name ) {
			$order   = $this->orders[ $name ];
			$summary = new Summary();
			$summary->add_order( $order );
			$line = array_values( $order->get_items() )[0];

			$row = $summary->rows( array( 'per' => 'summary' ), true )[0];

			$this->assertSame( $order->get_currency(), $row[2], $name );
			$this->assertSame( 2, $row[3], $name );
			$this->assertSame( (float) $line->get_total(), $row[4], $name );
			$this->assertSame( (float) $line->get_total_tax(), $row[5], $name );
		}
	}
}
