<?php
/**
 * The WP-CLI export, run through the WP_CLI test double.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Cli;
use Performant\OrderExport\CsvWriter;
use Performant\OrderExport\ExportColumns;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use Performant\OrderExport\Query;
use Performant\OrderExport\Files;
use Performant\OrderExport\Rows;
use Performant\OrderExport\Summary;
use Performant\OrderExport\ExportJob;
use Performant\OrderExport\XlsxWriter;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WC_DateTime;
use WC_Order;
use WP_CLI;
use WP_CLI_Test_Error;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers Cli (SPEC F7, Must never 1 and 3).
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * The bytes of the "Money" profile over the SPEC §9 fixture orders: the header, then one row per order.
	 */
	private const MONEY_BYTES = "Currency,Subtotal,Total,Refunded\r\nUSD,20.00,31.25,0.00\r\nUSD,20.00,30.00,5.00\r\nUSD,20.00,30.00,30.00\r\nEUR,20.00,30.00,0.00\r\n";

	/**
	 * The bytes of the "Lines" profile (one row per item) over the same orders.
	 */
	private const LINES_BYTES = "Currency,Total\r\nUSD,31.25\r\nUSD,30.00\r\nUSD,30.00\r\nEUR,30.00\r\n";

	/**
	 * The bytes of a per-item profile with refunds as columns and a tax rate found late, batch size 1: the
	 * rate was deleted, so its column has the generic "Tax" label and the two earlier rows end in an empty cell.
	 */
	private const LATE_RATE_BYTES = "Currency,Total,Tax\r\nUSD,10.00,\r\nUSD,10.00,\r\nUSD,10.00,0.70\r\n";

	/**
	 * The output path of the test.
	 *
	 * @var string
	 */
	private string $path = '';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		WP_CLI::reset();
		$this->path = get_temp_dir() . 'perfexport-cli-' . wp_generate_password( 8, false ) . '.csv';
	}

	public function tear_down() {
		if ( '' !== $this->path && file_exists( $this->path ) ) {
			wp_delete_file( $this->path );
		}
		delete_option( Profiles::OPTION );
		remove_all_filters( 'perfexport_batch_size' );
		remove_all_filters( 'woocommerce_order_query_args' );
		parent::tear_down();
	}

	/**
	 * Run the command with these options and --output set to the test's path.
	 *
	 * @param array<string, string> $options The options.
	 */
	private function export( array $options ): void {
		Cli::export( array(), $options + array( 'output' => $this->path ) );
	}

	/**
	 * Run the command, expecting it to end in an error.
	 *
	 * @param array<string, string> $options The options.
	 * @return string The error message.
	 */
	private function export_error( array $options ): string {
		try {
			$this->export( $options );
		} catch ( WP_CLI_Test_Error $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected an error.' );
	}

	/**
	 * The output file's exact bytes.
	 */
	private function file_bytes(): string {
		return (string) file_get_contents( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The test's own output path.
	}

	/**
	 * The file's CSV records, header first.
	 *
	 * @return list<list<string|null>>
	 */
	private function records(): array {
		$records = array();
		$handle  = fopen( $this->path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( false !== ( $record = fgetcsv( $handle, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$records[] = $record;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $records;
	}

	/**
	 * The records the profile gives for these orders, through the same writer, header first.
	 *
	 * @param Profile    $profile The profile.
	 * @param WC_Order[] $orders  The orders.
	 * @return list<list<string|null>>
	 */
	private function expected( Profile $profile, array $orders ): array {
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$writer = new CsvWriter( $profile->file() );
		$writer->write_header( $handle, ExportColumns::header( $profile ) );
		foreach ( $orders as $order ) {
			foreach ( Rows::for_order( wc_get_order( $order->get_id() ), ExportColumns::column_keys( $profile ), $profile->layout() ) as $row ) {
				$writer->write_row( $handle, $row );
			}
		}
		rewind( $handle );
		$records = array();
		while ( false !== ( $record = fgetcsv( $handle, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$records[] = $record;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $records;
	}

	/**
	 * Completed orders with one line each.
	 *
	 * @param int $count How many.
	 * @return list<int> Their ids, ascending.
	 */
	private function make_orders( int $count ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '10' );
		$product->save();
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$order = wc_create_order();
			$order->add_product( $product, 1 );
			$order->calculate_totals( false );
			$order->set_status( 'completed' );
			$order->save();
			$ids[] = $order->get_id();
		}
		return $ids;
	}

	public function test_bookkeeping_writes_the_header_and_each_order_in_id_order(): void {
		$orders   = Orders::create();
		$statuses = Query::default_statuses();
		$selected = array_values( array_filter( $orders, static fn( WC_Order $order ): bool => in_array( 'wc-' . $order->get_status(), $statuses, true ) ) );
		usort( $selected, static fn( WC_Order $a, WC_Order $b ): int => $a->get_id() <=> $b->get_id() );
		$this->assertNotEmpty( $selected );

		$this->export( array( 'profile' => 'bookkeeping' ) );

		$this->assertSame( $this->expected( Profile::starter(), $selected ), $this->records() );
		$this->assertSame( array(), WP_CLI::$errors );
		$this->assertCount( 1, WP_CLI::$successes );
		$this->assertStringContainsString( sprintf( 'Wrote %d orders', count( $selected ) ), WP_CLI::$successes[0] );
		$this->assertStringContainsString( $this->path, WP_CLI::$successes[0] );
	}

	public function test_bookkeeping_csv_is_byte_for_byte_the_expected_file(): void {
		$orders = Orders::create();
		// The fixture leaves date_paid at the run time; pin it so the expected bytes are stable.
		foreach ( array( 'taxed', 'partial_refund', 'full_refund', 'second_currency' ) as $key ) {
			$orders[ $key ]->set_date_paid( '2026-02-03 10:00:00' );
			$orders[ $key ]->save();
		}

		$this->export( array( 'profile' => 'Bookkeeping' ) );

		// The starter profile: UTF-8 BOM, CRLF, the order number is the order id (ascending).
		$expected = "\xEF\xBB\xBFOrder number,Date paid,Status,Currency,Subtotal,Discount,Shipping,Tax,Total,Refunded,Payment method\r\n"
			. sprintf( "%d,2026-02-03T10:00:00+00:00,Completed,USD,20.00,2.00,4.00,6.25,31.25,0.00,Direct bank transfer\r\n", $orders['taxed']->get_id() )
			. sprintf( "%d,2026-02-03T10:00:00+00:00,Processing,USD,20.00,0.00,4.00,6.00,30.00,5.00,Direct bank transfer\r\n", $orders['partial_refund']->get_id() )
			. sprintf( "%d,2026-02-03T10:00:00+00:00,Refunded,USD,20.00,0.00,4.00,6.00,30.00,30.00,Direct bank transfer\r\n", $orders['full_refund']->get_id() )
			. sprintf( "%d,2026-02-03T10:00:00+00:00,Processing,EUR,20.00,0.00,4.00,6.00,30.00,0.00,Direct bank transfer\r\n", $orders['second_currency']->get_id() );

		$this->assertSame( $expected, $this->file_bytes() );
	}

	/**
	 * Two orders without tax lines, then one whose only tax line is on a rate deleted since: the rate is
	 * found only after the first two rows are written.
	 *
	 * @return int[] The order ids, ascending.
	 */
	private function orders_with_a_late_tax_rate(): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '10' );
		$product->save();
		$ids  = array();
		$rate = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => '',
				'tax_rate'         => '7.0000',
				'tax_rate_name'    => 'Gone',
				'tax_rate_class'   => '',
			)
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$order = wc_create_order();
			$order->add_product( $product, 1 );
			if ( 2 === $i ) {
				$tax = new \WC_Order_Item_Tax();
				$tax->set_rate_id( $rate );
				$tax->set_label( 'Gone' );
				$tax->set_tax_total( '0.70' );
				$order->add_item( $tax );
			}
			$order->calculate_totals( false );
			$order->set_status( 'completed' );
			$order->save();
			$ids[] = $order->get_id();
		}
		\WC_Tax::_delete_tax_rate( $rate );
		return $ids;
	}

	public function test_a_per_item_csv_with_a_late_tax_rate_is_byte_for_byte_the_expected_file(): void {
		$this->orders_with_a_late_tax_rate();
		$this->save_csv_profile(
			'Late',
			array( 'currency', 'total', 'tax_rate:all' ),
			array(
				'per'     => 'item',
				'refunds' => 'columns',
			)
		);
		add_filter( 'perfexport_batch_size', static fn(): int => 1 );

		$this->export( array( 'profile' => 'Late' ) );

		$this->assertSame( self::LATE_RATE_BYTES, $this->file_bytes() );
	}

	/**
	 * Save a CSV profile with these columns and layout, and no BOM.
	 *
	 * @param string               $name    Profile name.
	 * @param string[]             $columns Column keys.
	 * @param array<string, mixed> $layout  Rows layout.
	 */
	private function save_csv_profile( string $name, array $columns, array $layout ): Profile {
		$profile = Profile::from_array(
			array(
				'name'    => $name,
				'columns' => $columns,
				'layout'  => $layout,
				'file'    => array( 'bom' => false ),
			)
		);
		$this->assertNotWPError( Profiles::save( $profile ) );
		return $profile;
	}

	public function test_csv_profiles_write_exactly_the_expected_bytes(): void {
		Orders::create();
		$this->save_csv_profile(
			'Money',
			array( 'currency', 'subtotal', 'total', 'total_refunded' ),
			array(
				'per'     => 'order',
				'refunds' => 'columns',
			)
		);
		$this->save_csv_profile(
			'Lines',
			array( 'currency', 'total' ),
			array(
				'per'     => 'item',
				'refunds' => 'columns',
			)
		);

		$this->export( array( 'profile' => 'Money' ) );
		$this->assertSame( self::MONEY_BYTES, $this->file_bytes() );
		wp_delete_file( $this->path );

		$this->export( array( 'profile' => 'Lines' ) );
		$this->assertSame( self::LINES_BYTES, $this->file_bytes() );
	}

	public function test_status_writes_only_those_orders(): void {
		$orders = Orders::create();
		$orders['second_currency']->update_status( 'processing' );
		$completed = array_values( array_filter( $orders, static fn( WC_Order $order ): bool => 'completed' === wc_get_order( $order->get_id() )->get_status() ) );
		$this->assertNotEmpty( $completed );

		$this->export(
			array(
				'profile' => 'Bookkeeping',
				'status'  => 'completed',
			)
		);

		$this->assertCount( count( $completed ) + 1, $this->records() );
		$this->assertSame( $this->expected( Profile::starter(), $completed ), $this->records() );
	}

	public function test_from_and_to_bound_by_the_profiles_date_type(): void {
		$ids = $this->make_orders( 3 );
		foreach ( array( '2026-02-28 12:00:00', '2026-03-05 12:00:00', '2026-03-11 12:00:00' ) as $i => $local ) {
			$order = wc_get_order( $ids[ $i ] );
			$order->set_date_completed( ( new WC_DateTime( $local, wp_timezone() ) )->getTimestamp() );
			// Created dates all inside the range, so only the completed date can exclude.
			$order->set_date_created( ( new WC_DateTime( '2026-03-05 12:00:00', wp_timezone() ) )->getTimestamp() );
			$order->save();
		}
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'By completion',
					'columns' => array( 'order_number' ),
					'filters' => array( 'date_type' => 'completed' ),
					'file'    => array( 'bom' => false ),
				)
			)
		);

		$this->export(
			array(
				'profile' => 'by completion',
				'from'    => '2026-03-01',
				'to'      => '2026-03-10',
			)
		);

		$records = $this->records();
		$this->assertCount( 2, $records );
		$this->assertSame( wc_get_order( $ids[1] )->get_order_number(), $records[1][0] );
	}

	/**
	 * Each bad input, and the message it gives.
	 *
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function bad_inputs(): array {
		return array(
			'unknown profile' => array( array( 'profile' => 'Nope' ), 'No profile named "Nope". Profiles: Bookkeeping' ),
			'invalid date'    => array(
				array(
					'profile' => 'Bookkeeping',
					'from'    => '2026-13-01',
				),
				'"2026-13-01" is not a date',
			),
			'from after to'   => array(
				array(
					'profile' => 'Bookkeeping',
					'from'    => '2026-03-02',
					'to'      => '2026-03-01',
				),
				'The "from" date is after the "to" date.',
			),
			'unknown status'  => array(
				array(
					'profile' => 'Bookkeeping',
					'status'  => 'completed,shipped',
				),
				'Unknown order status "shipped"',
			),
		);
	}

	/**
	 * Bad input ends in an error before any file is created.
	 *
	 * @dataProvider bad_inputs
	 *
	 * @param array<string, string> $options The options.
	 * @param string                $message Part of the error.
	 */
	public function test_bad_input_is_an_error_and_writes_no_file( array $options, string $message ): void {
		$this->make_orders( 1 );

		$this->assertStringContainsString( $message, $this->export_error( $options ) );
		$this->assertFileDoesNotExist( $this->path );
		$this->assertSame( array(), WP_CLI::$successes );
	}

	public function test_an_existing_file_is_an_error_and_is_left_as_it_was(): void {
		$this->make_orders( 1 );
		file_put_contents( $this->path, 'mine' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->assertStringContainsString( 'already exists', $this->export_error( array( 'profile' => 'Bookkeeping' ) ) );
		$this->assertSame( 'mine', file_get_contents( $this->path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_an_unwritable_path_is_an_error(): void {
		$this->path = get_temp_dir() . 'perfexport-no-such-folder/out.csv';

		$this->assertStringContainsString( 'could not be created', $this->export_error( array( 'profile' => 'Bookkeeping' ) ) );
		$this->assertFileDoesNotExist( $this->path );
	}

	public function test_a_failure_mid_way_deletes_the_partial_file(): void {
		$this->make_orders( 3 );
		add_filter( 'perfexport_batch_size', static fn(): int => 1 );
		add_filter(
			'perfexport_row',
			static function ( array $row ) {
				static $calls = 0;
				if ( ++$calls > 1 ) {
					throw new \RuntimeException( 'Disk full' );
				}
				return $row;
			}
		);

		try {
			$this->assertSame( 'Disk full', $this->export_error( array( 'profile' => 'Bookkeeping' ) ) );
		} finally {
			remove_all_filters( 'perfexport_row' );
		}
		$this->assertFileDoesNotExist( $this->path );
	}

	/**
	 * One completed order with this product, a shipping line per method id and a coupon per code.
	 *
	 * @param string[] $coupons Coupon codes.
	 * @param string[] $methods Shipping method ids.
	 * @return int The order id.
	 */
	private function order_with( array $coupons, array $methods ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '10' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		foreach ( $methods as $method ) {
			$line = new \WC_Order_Item_Shipping();
			$line->set_method_id( $method );
			$line->set_total( '1' );
			$order->add_item( $line );
		}
		foreach ( $coupons as $code ) {
			$coupon = new \WC_Order_Item_Coupon();
			$coupon->set_code( $code );
			$order->add_item( $coupon );
		}
		$order->calculate_totals( false );
		$order->set_status( 'completed' );
		$order->save();
		return $order->get_id();
	}

	/**
	 * Save a profile with these filters; its columns are the order number only.
	 *
	 * @param string               $name    The profile name.
	 * @param array<string, mixed> $filters The filters.
	 */
	private function save_profile( string $name, array $filters ): void {
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => $name,
					'columns' => array( 'order_number' ),
					'filters' => $filters,
					'file'    => array( 'bom' => false ),
				)
			)
		);
	}

	/**
	 * The order numbers of these ids, in the order given.
	 *
	 * @param int[] $ids The order ids.
	 * @return string[]
	 */
	private function numbers( array $ids ): array {
		return array_map( static fn( int $id ): string => wc_get_order( $id )->get_order_number(), $ids );
	}

	/**
	 * The order number written for each order, header skipped.
	 *
	 * @return string[]
	 */
	private function written_numbers(): array {
		return array_column( array_slice( $this->records(), 1 ), 0 );
	}

	public function test_the_profiles_coupon_filter_writes_only_those_orders(): void {
		$spring = $this->order_with( array( 'spring' ), array() );
		$this->order_with( array( 'vip' ), array() );
		$both = $this->order_with( array( 'vip', 'spring' ), array() );
		$this->order_with( array(), array() );
		$this->save_profile( 'Spring', array( 'coupons' => 'spring' ) );

		$this->export( array( 'profile' => 'spring' ) );

		$this->assertSame( $this->numbers( array( $spring, $both ) ), $this->written_numbers() );
		$this->assertStringContainsString( 'Wrote 2 orders', WP_CLI::$successes[0] );
	}

	public function test_the_profiles_shipping_method_filter_writes_only_those_orders(): void {
		$flat   = $this->order_with( array(), array( 'flat_rate' ) );
		$pickup = $this->order_with( array(), array( 'local_pickup' ) );
		$both   = $this->order_with( array(), array( 'local_pickup', 'flat_rate' ) );
		$this->save_profile( 'Flat', array( 'shipping_methods' => array( 'flat_rate' ) ) );

		$this->export( array( 'profile' => 'flat' ) );

		$this->assertSame( $this->numbers( array( $flat, $both ) ), $this->written_numbers() );
		$this->assertNotContains( wc_get_order( $pickup )->get_order_number(), $this->written_numbers() );
	}

	public function test_a_coupon_and_a_shipping_method_in_the_profile_both_apply(): void {
		$match = $this->order_with( array( 'spring' ), array( 'flat_rate' ) );
		$this->order_with( array( 'spring' ), array( 'local_pickup' ) );
		$this->order_with( array( 'vip' ), array( 'flat_rate' ) );
		$this->save_profile(
			'Spring flat',
			array(
				'coupons'          => 'spring',
				'shipping_methods' => array( 'flat_rate' ),
			)
		);

		$this->export( array( 'profile' => 'Spring flat' ) );

		$this->assertSame( $this->numbers( array( $match ) ), $this->written_numbers() );
	}

	public function test_status_on_the_command_line_combines_with_the_profiles_coupon_by_and(): void {
		$completed  = $this->order_with( array( 'spring' ), array() );
		$processing = wc_get_order( $this->order_with( array( 'spring' ), array() ) );
		$processing->set_status( 'processing' );
		$processing->save();
		$this->order_with( array( 'vip' ), array() );
		$this->save_profile( 'Spring', array( 'coupons' => 'spring' ) );

		$this->export(
			array(
				'profile' => 'spring',
				'status'  => 'completed',
			)
		);

		$this->assertSame( $this->numbers( array( $completed ) ), $this->written_numbers() );
	}

	public function test_a_profile_that_matches_no_order_is_an_error_and_writes_no_file(): void {
		$this->order_with( array( 'spring' ), array() );
		$this->save_profile( 'Nobody', array( 'coupons' => 'nobody-used-this' ) );

		$this->assertStringContainsString( 'No orders match.', $this->export_error( array( 'profile' => 'nobody' ) ) );
		$this->assertFileDoesNotExist( $this->path );
		$this->assertSame( array(), WP_CLI::$successes );
	}

	public function test_zero_orders_is_an_error_and_writes_no_file(): void {
		$this->assertStringContainsString( 'No orders match.', $this->export_error( array( 'profile' => 'Bookkeeping' ) ) );
		$this->assertFileDoesNotExist( $this->path );
		$this->assertSame( array(), WP_CLI::$successes );
	}

	public function test_pages_of_the_batch_size_write_each_order_once(): void {
		$ids = $this->make_orders( 5 );
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$pages = 0;
		add_filter(
			'woocommerce_order_query_args',
			static function ( array $args ) use ( &$pages ) {
				if ( 2 === (int) ( $args['limit'] ?? 0 ) ) {
					++$pages;
				}
				return $args;
			}
		);

		$this->export(
			array(
				'profile' => 'Bookkeeping',
				'status'  => 'completed',
			)
		);

		$this->assertSame( 3, $pages );
		$numbers = array_column( array_slice( $this->records(), 1 ), 0 );
		$this->assertSame( array_map( static fn( int $id ): string => wc_get_order( $id )->get_order_number(), $ids ), $numbers );
	}

	/**
	 * Save a summary-layout profile named "Totals".
	 */
	private function save_summary_profile(): Profile {
		$profile = Profile::from_array(
			array(
				'name'    => 'Totals',
				'columns' => array( 'order_number' ),
				'layout'  => array( 'per' => 'summary' ),
				'file'    => array( 'bom' => false ),
			)
		);
		$saved   = Profiles::save( $profile );
		$this->assertNotWPError( $saved );
		return $profile;
	}

	public function test_a_summary_profile_writes_the_summary_rows_and_no_file_in_the_exports_folder(): void {
		$orders = Orders::create();
		$this->save_summary_profile();
		$before = (array) glob( Files::dir() . '/*' );
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );

		$this->export(
			array(
				'profile' => 'Totals',
				'status'  => 'completed,processing,on-hold,refunded',
			)
		);

		$summary = new Summary();
		foreach ( $orders as $order ) {
			if ( in_array( $order->get_status(), array( 'completed', 'processing', 'on-hold', 'refunded' ), true ) ) {
				$summary->add_order( wc_get_order( $order->get_id() ) );
			}
		}
		$expected = array_merge( array( Summary::header() ), $summary->rows( array() ) );
		$this->assertSame( $expected, $this->records() );
		$this->assertSame( $before, (array) glob( Files::dir() . '/*' ) );
	}

	public function test_a_summary_with_no_matching_order_is_an_error_and_no_file(): void {
		$this->save_summary_profile();

		$this->assertSame( 'No orders match.', $this->export_error( array( 'profile' => 'Totals' ) ) );
		$this->assertFileDoesNotExist( $this->path );
	}

	public function test_a_summary_to_an_unwritable_path_is_an_error_and_no_file(): void {
		Orders::create();
		$this->save_summary_profile();
		$this->path = get_temp_dir() . 'perfexport-no-such-folder/out.csv';

		$this->assertStringContainsString( 'could not be created', $this->export_error( array( 'profile' => 'Totals' ) ) );
		$this->assertFileDoesNotExist( $this->path );
	}

	/**
	 * Save an Excel profile named "Sheet".
	 *
	 * @param array<string, mixed> $layout Rows layout.
	 */
	private function save_excel_profile( array $layout = array() ): Profile {
		$profile = Profile::from_array(
			array(
				'name'    => 'Sheet',
				'columns' => array( 'order_number', 'date_created', 'total' ),
				'layout'  => $layout,
				'file'    => array( 'format' => 'xlsx' ),
			)
		);
		$this->assertNotWPError( Profiles::save( $profile ) );
		return $profile;
	}

	/**
	 * The sheet XML of the workbook at the output path.
	 */
	private function cli_sheet(): string {
		$this->assertSame( 'PK', (string) file_get_contents( $this->path, false, null, 0, 2 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $this->path ) );
		$xml = (string) $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		$zip->close();
		return $xml;
	}

	/**
	 * The sheet XML the export job gives for the profile.
	 *
	 * @param Profile $profile The profile.
	 */
	private function job_sheet( Profile $profile ): string {
		$id = ExportJob::start( $profile, array(), 1 );
		$this->assertIsString( $id );
		while ( 'running' === ExportJob::status( $id )['status'] ) {
			as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
			ExportJob::run_batch( $id );
		}
		$file = (string) Files::path_for( ExportJob::status( $id )['file_id'] );
		$temp = (string) wp_tempnam( 'perfexport-test' );
		file_put_contents( $temp, substr( (string) file_get_contents( $file ), strlen( Files::STUB ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $temp ) );
		$xml = (string) $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		$zip->close();
		wp_delete_file( $temp );
		wp_delete_file( $file );
		return $xml;
	}

	/**
	 * Temporary files a run leaves behind.
	 *
	 * @return string[]
	 */
	private function temp_files(): array {
		return (array) glob( get_temp_dir() . 'perfexport-*' );
	}

	public function test_an_excel_profile_writes_a_workbook_with_the_jobs_rows_and_no_temp_file(): void {
		if ( ! XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		Orders::create();
		$profile = $this->save_excel_profile();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$before = array_diff( $this->temp_files(), array( $this->path ) );

		$this->export( array( 'profile' => 'Sheet' ) );

		$this->assertSame( $this->job_sheet( $profile ), $this->cli_sheet() );
		$this->assertStringContainsString( 'Wrote', WP_CLI::$successes[0] );
		$this->assertSame( $before, array_values( array_diff( $this->temp_files(), array( $this->path ) ) ) );
	}

	public function test_a_summary_excel_profile_gives_the_summary_rows(): void {
		if ( ! XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		Orders::create();
		$profile = $this->save_excel_profile( array( 'per' => 'summary' ) );

		$this->export( array( 'profile' => 'Sheet' ) );

		$this->assertSame( $this->job_sheet( $profile ), $this->cli_sheet() );
	}

	public function test_excel_without_zip_is_an_error_and_creates_no_file(): void {
		$this->save_excel_profile();
		$before   = array_diff( $this->temp_files(), array( $this->path ) );
		$property = perfexport_accessible( new \ReflectionProperty( XlsxWriter::class, 'zip_class' ) );
		$property->setValue( null, 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );
		try {
			$this->assertSame( "Excel export needs PHP's zip extension (ZipArchive).", $this->export_error( array( 'profile' => 'Sheet' ) ) );
		} finally {
			$property->setValue( null, 'ZipArchive' );
		}
		$this->assertFileDoesNotExist( $this->path );
		$this->assertSame( $before, array_values( array_diff( $this->temp_files(), array( $this->path ) ) ) );
	}

	public function test_an_excel_failure_mid_way_leaves_neither_output_nor_temp_file(): void {
		if ( ! XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		$this->make_orders( 3 );
		$this->save_excel_profile();
		add_filter( 'perfexport_batch_size', static fn(): int => 1 );
		add_filter(
			'perfexport_row',
			static function ( array $row ) {
				static $calls = 0;
				if ( ++$calls > 1 ) {
					throw new \RuntimeException( 'Disk full' );
				}
				return $row;
			}
		);
		$before = array_diff( $this->temp_files(), array( $this->path ) );

		try {
			$this->assertSame( 'Disk full', $this->export_error( array( 'profile' => 'Sheet' ) ) );
		} finally {
			remove_all_filters( 'perfexport_row' );
		}
		$this->assertFileDoesNotExist( $this->path );
		$this->assertSame( $before, array_values( array_diff( $this->temp_files(), array( $this->path ) ) ) );
	}
}
