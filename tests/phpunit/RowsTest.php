<?php
/**
 * Rows against the fixture orders.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\CsvWriter;
use Performant\OrderExport\Rows;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_Order;
use WC_Product_Simple;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Rows (SPEC F3, F5's decimal and date format, F8's perfexport_row).
 */
class RowsTest extends WP_UnitTestCase {

	/**
	 * The fixture orders.
	 *
	 * @var array<string, WC_Order>
	 */
	private array $orders = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->orders = Orders::create();
	}

	/**
	 * An order with two different products: 2 × Notebook and 1 × Pen.
	 */
	private function two_item_order(): WC_Order {
		$notebook = wc_get_product_id_by_sku( 'NB-1' );
		$pen      = new WC_Product_Simple();
		$pen->set_name( 'Pen' );
		$pen->set_sku( 'PEN-1' );
		$pen->set_regular_price( '2.5' );
		$pen->save();

		$order = new WC_Order();
		$order->add_product( wc_get_product( $notebook ), 2 );
		$order->add_product( $pen, 1 );
		$order->calculate_totals();
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	public function test_one_row_per_order_joins_the_items() {
		$order = $this->two_item_order();
		$rows  = Rows::for_order( $order, array( 'order_number', 'item_name', 'item_quantity' ), array() );

		$this->assertSame( array( array( $order->get_order_number(), 'Notebook | Pen', '2 | 1' ) ), $rows );
	}

	public function test_one_row_per_item_repeats_the_order_columns() {
		$order = $this->two_item_order();
		$total = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		$rows  = Rows::for_order( $order, array( 'order_number', 'item_name', 'total' ), array( 'per' => 'item' ) );

		$this->assertSame(
			array(
				array( $order->get_order_number(), 'Notebook', $total ),
				array( $order->get_order_number(), 'Pen', $total ),
			),
			$rows
		);
	}

	public function test_order_columns_on_the_first_item_row_only() {
		$order = $this->two_item_order();
		$rows  = Rows::for_order(
			$order,
			array( 'order_number', 'item_name', 'total' ),
			array(
				'per'              => 'item',
				'order_columns_on' => 'first',
			)
		);

		$this->assertCount( 2, $rows );
		$this->assertSame( $order->get_order_number(), $rows[0][0] );
		$this->assertSame( array( null, 'Pen', null ), $rows[1] );
	}

	public function test_an_order_without_product_items_still_gives_one_row() {
		$order = new WC_Order();
		$order->set_total( '3' );
		$order->save();

		$rows = Rows::for_order( $order, array( 'order_number', 'item_name' ), array( 'per' => 'item' ) );

		$this->assertSame( array( array( $order->get_order_number(), null ) ), $rows );
	}

	public function test_a_partial_refund_as_a_row() {
		$order = $this->orders['partial_refund'];
		$keys  = array( 'order_number', 'status', 'currency', 'date_created', 'total' );
		$rows  = Rows::for_order( $order, $keys, array( 'refunds' => 'rows' ) );

		$this->assertCount( 2, $rows );
		$refund = $order->get_refunds()[0];
		$this->assertSame( $order->get_order_number(), $rows[1][0] );
		$this->assertSame( 'refund', $rows[1][1] );
		$this->assertSame( 'USD', $rows[1][2] );
		$this->assertSame( wp_date( 'Y-m-d\TH:i:sP', $refund->get_date_created()->getTimestamp() ), $rows[1][3] );
		$this->assertSame( '-5.00', $rows[1][4] );
		$this->assertEqualsWithDelta( -1 * (float) $refund->get_amount(), (float) $rows[1][4], 0.0001 );

		$sum = (float) $rows[0][4] + (float) $rows[1][4];
		$this->assertEqualsWithDelta( (float) $order->get_total() - (float) $order->get_total_refunded(), $sum, 0.0001 );
	}

	public function test_refunds_as_columns_add_no_rows() {
		$order = $this->orders['partial_refund'];
		$rows  = Rows::for_order( $order, array( 'total', 'refund_amount' ), array() );

		$this->assertSame( array( array( wc_format_decimal( $order->get_total(), 2 ), '5.00' ) ), $rows );
	}

	public function test_a_refund_row_negates_its_refunded_items() {
		$order = $this->orders['taxed'];
		$items = $order->get_items();
		$item  = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '10',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => '10',
						'refund_tax'   => array(),
					),
				),
			)
		);
		$order = wc_get_order( $order->get_id() );

		$rows = Rows::for_order( $order, array( 'status', 'total', 'item_total' ), array( 'refunds' => 'rows' ) );

		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'refund', '-10.00', '-10.00' ), $rows[1] );
	}

	public function test_a_refund_row_written_as_csv_keeps_its_plain_negative_amount() {
		$order = $this->orders['taxed'];
		$items = $order->get_items();
		$item  = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '10',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => '10',
						'refund_tax'   => array(),
					),
				),
			)
		);
		$order = wc_get_order( $order->get_id() );

		$rows   = Rows::for_order( $order, array( 'status', 'total', 'item_total' ), array( 'refunds' => 'rows' ) );
		$writer = new CsvWriter( array( 'bom' => false ) );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$writer->write_row( $handle, $rows[1] );
		rewind( $handle );
		$line = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- An in-memory stream, not a file.

		$this->assertSame( "refund,-10.00,-10.00\r\n", $line );
	}

	public function test_a_refund_row_written_as_csv_with_a_comma_decimal_is_quoted_not_guarded() {
		$order = $this->orders['taxed'];
		$items = $order->get_items();
		$item  = reset( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '10',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => '10',
						'refund_tax'   => array(),
					),
				),
			)
		);
		$order = wc_get_order( $order->get_id() );

		$layout = array(
			'refunds' => 'rows',
			'decimal' => ',',
		);
		$rows   = Rows::for_order( $order, array( 'status', 'total', 'item_total' ), $layout );
		$writer = new CsvWriter( array( 'bom' => false ) );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$writer->write_row( $handle, $rows[1] );
		rewind( $handle );
		$line = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- An in-memory stream, not a file.

		$this->assertSame( "refund,\"-10,00\",\"-10,00\"\r\n", $line );
	}

	public function test_decimal_comma() {
		$order = new WC_Order();
		$order->set_total( '12.5' );
		$order->save();

		$this->assertSame( array( array( '12,50' ) ), Rows::for_order( $order, array( 'total' ), array( 'decimal' => ',' ) ) );
		$this->assertSame( array( array( '12.50' ) ), Rows::for_order( $order, array( 'total' ), array() ) );
	}

	public function test_iso_dates_carry_the_site_timezone_offset() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$order = new WC_Order();
		$order->set_date_created( gmmktime( 10, 0, 0, 1, 15, 2026 ) );
		$order->save();

		$rows = Rows::for_order( $order, array( 'date_created' ), array( 'date_format' => 'iso' ) );

		$this->assertSame( array( array( '2026-01-15T11:00:00+01:00' ) ), $rows );
	}

	public function test_site_date_format() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		update_option( 'date_format', 'd/m/Y' );
		update_option( 'time_format', 'H:i' );
		$order = new WC_Order();
		$order->set_date_created( gmmktime( 10, 0, 0, 1, 15, 2026 ) );
		$order->save();

		$rows = Rows::for_order( $order, array( 'date_created', 'date_paid' ), array( 'date_format' => 'site' ) );

		$this->assertSame( array( array( '15/01/2026 11:00', null ) ), $rows );
	}

	public function test_a_second_currency_order_keeps_its_own_amounts() {
		$order = $this->orders['second_currency'];
		$items = array_values( $order->get_items() );
		$rows  = Rows::for_order( $order, array( 'currency', 'total', 'item_total' ), array() );

		$this->assertSame(
			array( array( 'EUR', wc_format_decimal( $order->get_total(), 2 ), wc_format_decimal( $items[0]->get_total(), 2 ) ) ),
			$rows
		);
	}

	public function test_unknown_keys_give_empty_cells() {
		$order = $this->orders['taxed'];
		$this->assertSame( array( array( null, $order->get_order_number() ) ), Rows::for_order( $order, array( 'no_such_column', 'order_number' ), array() ) );
	}

	public function test_the_row_filter_changes_a_cell() {
		$order = $this->orders['taxed'];
		$seen  = array();
		$cb    = static function ( $row, $filtered_order, $keys ) use ( &$seen ) {
			$seen   = array( $filtered_order, $keys );
			$row[0] = 'changed';
			return $row;
		};
		add_filter( 'perfexport_row', $cb, 10, 3 );

		$rows = Rows::for_order( $order, array( 'order_number' ), array() );

		remove_filter( 'perfexport_row', $cb, 10 );
		$this->assertSame( array( array( 'changed' ) ), $rows );
		$this->assertSame( $order, $seen[0] );
		$this->assertSame( array( 'order_number' ), $seen[1] );
	}

	public function test_a_string_from_the_row_filter_is_ignored_with_a_notice() {
		$this->setExpectedIncorrectUsage( 'Performant\OrderExport\Rows::filtered' );
		$order = $this->orders['taxed'];
		$cb    = static fn() => 'not a row';
		add_filter( 'perfexport_row', $cb );

		$rows = Rows::for_order( $order, array( 'order_number' ), array() );

		remove_filter( 'perfexport_row', $cb );
		$this->assertSame( array( array( $order->get_order_number() ) ), $rows );
	}

	public function test_the_summary_layout_is_kept_and_an_unknown_one_falls_back_to_order(): void {
		$this->assertSame( 'summary', Rows::layout( array( 'per' => 'summary' ) )['per'] );
		$this->assertSame( 'order', Rows::layout( array( 'per' => 'nope' ) )['per'] );
	}

	public function test_typed_money_is_a_float_rounded_to_the_store_decimals() {
		$order = new WC_Order();
		$order->set_total( '12.5' );
		$order->save();

		$rows = Rows::for_order( $order, array( 'total' ), array(), true );

		$this->assertSame( array( array( 12.5 ) ), $rows );
		$this->assertIsFloat( $rows[0][0] );
	}

	public function test_typed_date_is_an_immutable_in_the_site_timezone() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$order = new WC_Order();
		$order->set_date_created( gmmktime( 10, 0, 0, 1, 15, 2026 ) );
		$order->save();

		$cell = Rows::for_order( $order, array( 'date_created' ), array(), true )[0][0];

		$this->assertInstanceOf( \DateTimeImmutable::class, $cell );
		$this->assertSame( gmmktime( 10, 0, 0, 1, 15, 2026 ), $cell->getTimestamp() );
		$this->assertSame( 'Europe/Berlin', $cell->getTimezone()->getName() );
	}

	public function test_typed_cells_ignore_the_csv_decimal_and_date_options() {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$order = new WC_Order();
		$order->set_total( '12.5' );
		$order->set_date_created( gmmktime( 10, 0, 0, 1, 15, 2026 ) );
		$order->save();

		$layout = array(
			'decimal'     => ',',
			'date_format' => 'site',
		);
		$rows   = Rows::for_order( $order, array( 'total', 'date_created' ), $layout, true );

		$this->assertSame( 12.5, $rows[0][0] );
		$this->assertInstanceOf( \DateTimeImmutable::class, $rows[0][1] );
	}

	public function test_typed_partial_refund_row_has_negative_float_and_date() {
		$order = $this->orders['partial_refund'];
		$rows  = Rows::for_order( $order, array( 'status', 'total', 'date_created' ), array( 'refunds' => 'rows' ), true );

		$this->assertCount( 2, $rows );
		$this->assertSame( 'refund', $rows[1][0] );
		$this->assertSame( -5.0, $rows[1][1] );
		$this->assertInstanceOf( \DateTimeImmutable::class, $rows[1][2] );
		$this->assertSame( (float) $order->get_total(), $rows[0][1] );
	}

	public function test_typed_joined_item_cell_stays_text_and_int_stays_int() {
		$order = $this->two_item_order();
		$rows  = Rows::for_order( $order, array( 'item_quantity', 'item_total' ), array(), true );

		$this->assertSame( '2 | 1', $rows[0][0] );
		$this->assertIsString( $rows[0][1] );

		$per_item = Rows::for_order( $order, array( 'item_quantity' ), array( 'per' => 'item' ), true );
		$this->assertSame( array( array( 2 ), array( 1 ) ), $per_item );
	}

	public function test_untyped_rows_are_unchanged_by_the_typed_option() {
		$order = $this->orders['partial_refund'];
		$keys  = array( 'total', 'date_created' );

		$this->assertSame( Rows::for_order( $order, $keys, array() ), Rows::for_order( $order, $keys, array(), false ) );
		$this->assertIsString( Rows::for_order( $order, $keys, array() )[0][0] );
	}

	/**
	 * Fixture order name x layout, for the typed tests.
	 *
	 * @return array<string, array{0: string, 1: array<string, string>}>
	 */
	public static function typed_cases(): array {
		$cases = array();
		foreach ( array( 'taxed', 'second_currency', 'partial_refund' ) as $name ) {
			$cases[ $name . ', per order, refunds as rows' ]    = array( $name, array( 'refunds' => 'rows' ) );
			$cases[ $name . ', per order, refunds as columns' ] = array( $name, array( 'refunds' => 'columns' ) );
			$cases[ $name . ', per item' ]                      = array( $name, array( 'per' => 'item' ) );
		}
		return $cases;
	}

	/**
	 * Typed cells for each fixture order and layout hold the stored values.
	 *
	 * @dataProvider typed_cases
	 *
	 * @param string               $name   Fixture order.
	 * @param array<string, mixed> $layout Layout.
	 */
	public function test_typed_fixture_rows_hold_the_stored_values( string $name, array $layout ) {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$order = $this->orders[ $name ];
		$keys  = array( 'total', 'total_tax', 'date_paid', 'currency' );

		$row = Rows::for_order( $order, $keys, $layout, true )[0];

		$this->assertSame( (float) $order->get_total(), $row[0] );
		$this->assertSame( (float) $order->get_total_tax(), $row[1] );
		$this->assertInstanceOf( \DateTimeImmutable::class, $row[2] );
		$this->assertSame( $order->get_date_paid()->getTimestamp(), $row[2]->getTimestamp() );
		$this->assertSame( 'Europe/Berlin', $row[2]->getTimezone()->getName() );
		$this->assertSame( $order->get_currency(), $row[3] );
	}

	public function test_typed_taxed_order_has_the_real_stored_amounts() {
		$order = $this->orders['taxed'];
		$this->assertGreaterThan( 0.0, (float) $order->get_total_tax() );
		$this->assertCount( 2, $order->get_taxes() );

		$row = Rows::for_order( $order, array( 'total', 'total_tax', 'item_total' ), array(), true )[0];
		$tax = 0.0;
		foreach ( $order->get_taxes() as $line ) {
			$tax += (float) $line->get_tax_total() + (float) $line->get_shipping_tax_total();
		}

		$this->assertSame( (float) $order->get_total(), $row[0] );
		$this->assertEqualsWithDelta( $tax, $row[1], 0.001 );
		$this->assertSame( (float) $order->get_total_tax(), $row[1] );
		$this->assertIsString( $row[2] );
	}

	public function test_typed_second_currency_amounts_stay_in_their_own_currency() {
		$euro = Rows::for_order( $this->orders['second_currency'], array( 'currency', 'total' ), array(), true )[0];
		$base = Rows::for_order( $this->orders['taxed'], array( 'currency' ), array(), true )[0];

		$this->assertSame( 'EUR', $euro[0] );
		$this->assertSame( 'USD', $base[0] );
		$this->assertSame( (float) $this->orders['second_currency']->get_total(), $euro[1] );
	}

	public function test_typed_per_item_rows_have_float_item_money_and_int_quantity() {
		foreach ( array( 'taxed', 'second_currency', 'partial_refund' ) as $name ) {
			$order = $this->orders[ $name ];
			$item  = array_values( $order->get_items() )[0];
			$row   = Rows::for_order( $order, array( 'item_quantity', 'item_total', 'item_name' ), array( 'per' => 'item' ), true )[0];

			$this->assertSame( 2, $row[0] );
			$this->assertSame( (float) $item->get_total(), $row[1] );
			$this->assertSame( $item->get_name(), $row[2] );
		}
	}

	public function test_typed_refund_rows_are_negative_in_every_order_layout() {
		$order   = $this->orders['partial_refund'];
		$layouts = array(
			array( 'refunds' => 'rows' ),
			array(
				'refunds' => 'rows',
				'per'     => 'item',
			),
		);
		foreach ( $layouts as $layout ) {
			$rows = Rows::for_order( $order, array( 'total', 'date_created' ), $layout, true );
			$last = end( $rows );
			$this->assertSame( -5.0, $last[0] );
			$this->assertInstanceOf( \DateTimeImmutable::class, $last[1] );
		}

		$columns = Rows::for_order( $order, array( 'total_refunded' ), array( 'refunds' => 'columns' ), true );
		$this->assertCount( 1, $columns );
		$this->assertSame( 5.0, $columns[0][0] );
	}

	public function test_typed_money_is_rounded_to_the_store_decimals() {
		update_option( 'woocommerce_price_num_decimals', 3 );
		$order = new WC_Order();
		$order->set_total( '12.345' );
		$order->save();

		update_option( 'woocommerce_price_num_decimals', 2 );
		$rows = Rows::for_order( $order, array( 'total' ), array(), true );

		$this->assertSame( 12.35, $rows[0][0] );
	}
}
