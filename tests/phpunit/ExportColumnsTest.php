<?php
/**
 * The job's columns, and the header rewrite when a rate deleted since turns up part-way through.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\ExportColumns;
use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\Profile;
use WP_UnitTestCase;

/**
 * Covers ExportColumns (SPEC §7, F2: one column per rate, every row the same width).
 */
class ExportColumnsTest extends WP_UnitTestCase {

	/**
	 * The job started by a test, cancelled at tear-down.
	 *
	 * @var string
	 */
	private string $job = '';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function tear_down() {
		if ( '' !== $this->job ) {
			$status = ExportJob::status( $this->job );
			ExportJob::cancel( $this->job );
			if ( $status && isset( $status['file_id'] ) ) {
				wp_delete_file( (string) Files::path_for( $status['file_id'] ) );
			}
		}
		delete_option( 'perfexport_job_running' );
		remove_all_filters( 'perfexport_row' );
		remove_all_filters( 'perfexport_batch_size' );
		parent::tear_down();
	}

	/**
	 * A profile with the given columns and file options.
	 *
	 * @param string[]             $keys Column keys.
	 * @param array<string, mixed> $file File options.
	 */
	private function profile( array $keys, array $file = array() ): Profile {
		return Profile::from_array(
			array(
				'name'    => 'Test',
				'columns' => $keys,
				'file'    => $file + array(
					'bom' => false,
					'eol' => "\n",
				),
			)
		);
	}

	/**
	 * Two orders without tax lines, then one whose only tax line is on a rate deleted since.
	 *
	 * @return int[] The order ids, ascending.
	 */
	private function orders_with_a_late_deleted_rate(): array {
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

	/**
	 * Start a job and run its batches, one order per batch so the late rate comes after rows are written.
	 *
	 * @param Profile $profile The profile.
	 * @return string The finished file's contents after the exit stub.
	 */
	private function export( Profile $profile ): string {
		add_filter( 'perfexport_batch_size', static fn() => 1 );
		$id = ExportJob::start( $profile, array(), 1 );
		$this->assertIsString( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$this->job = $id;
		$batches   = 0;
		while ( $batches++ < 20 && 'running' === ExportJob::status( $id )['status'] ) {
			as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
			ExportJob::run_batch( $id );
		}
		$this->assertSame( 'done', ExportJob::status( $id )['status'] );
		$path = (string) Files::path_for( ExportJob::status( $id )['file_id'] );
		return substr( (string) file_get_contents( $path ), strlen( Files::STUB ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Parse CSV text into records with fgetcsv().
	 *
	 * @param string $csv       The text.
	 * @param string $delimiter The delimiter.
	 * @return list<list<string|null>>
	 */
	private function records( string $csv, string $delimiter = ',' ): array {
		$handle = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $handle );
		$records = array();
		while ( false !== ( $record = fgetcsv( $handle, null, $delimiter, '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$records[] = $record;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $records;
	}

	public function test_rows_written_before_a_late_rate_are_padded_to_the_header_width(): void {
		$ids     = $this->orders_with_a_late_deleted_rate();
		$records = $this->records( $this->export( $this->profile( array( 'order_number', 'tax_rate:all', 'total' ) ) ) );

		$this->assertCount( 4, $records );
		$width = count( $records[0] );
		foreach ( $records as $i => $record ) {
			$this->assertCount( $width, $record, "Record {$i} has the header's cell count." );
		}
		// Store rates first, then the late one: the early records end with one empty cell for it.
		for ( $i = 1; $i <= 2; $i++ ) {
			$this->assertSame( (string) $ids[ $i - 1 ], $records[ $i ][0] );
			$this->assertSame( '', end( $records[ $i ] ) );
		}
		$this->assertSame( '0.70', end( $records[3] ) );
	}

	public function test_a_line_break_and_a_guarded_cell_in_an_early_record_survive_byte_for_byte(): void {
		$this->orders_with_a_late_deleted_rate();
		$first = true;
		add_filter(
			'perfexport_row',
			static function ( array $row ) use ( &$first ): array {
				if ( $first ) {
					$row[0] = "two\nlines";
					$row[1] = '=SUM(A1)';
					$first  = false;
				}
				return $row;
			}
		);
		$body  = $this->export( $this->profile( array( 'order_number', 'tax_rate:all', 'total' ), array( 'delimiter' => ';' ) ) );
		$lines = explode( "\n", $body );

		$this->assertSame( '"two', $lines[1] );
		$this->assertSame( "lines\";'=SUM(A1);", $lines[2], 'Unchanged, the guard not applied twice, one empty cell added.' );
		$records = $this->records( $body, ';' );
		$this->assertCount( 4, $records );
		$this->assertSame( "two\nlines", $records[1][0] );
	}

	public function test_a_job_without_late_rates_leaves_the_file_as_written(): void {
		$this->orders_with_a_late_deleted_rate();
		$body = $this->export( $this->profile( array( 'order_number', 'total' ) ) );
		$this->assertSame( 4, substr_count( $body, "\n" ) );
		$this->assertStringStartsWith( "Order number,Total\n", $body );
	}

	public function test_header_and_keys_expand_tax_by_rate_in_place(): void {
		$profile = $this->profile( array( 'order_number', 'tax_rate:all', 'total' ) );
		$keys    = ExportColumns::column_keys( $profile );
		$this->assertSame( 'order_number', $keys[0] );
		$this->assertSame( 'total', end( $keys ) );
		$this->assertCount( count( $keys ), ExportColumns::header( $profile ) );
		$this->assertNotContains( 'tax_rate:all', $keys );
	}
}
