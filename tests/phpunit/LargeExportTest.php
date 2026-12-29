<?php
/**
 * The export on the large fixture (QUALITY §4, SPEC §8 and §9). Skipped unless PERFEXPORT_LARGE=1;
 * run it with `bin/check --large`.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Query;
use Performant\OrderExport\Tests\Fixtures\LargeOrders;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';
require_once dirname( __DIR__ ) . '/fixtures/large-orders.php';

/**
 * Exports every order of the large fixture in batches and checks the count, the batch size and the memory.
 */
class LargeExportTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( '1' !== getenv( 'PERFEXPORT_LARGE' ) ) {
			$this->markTestSkipped( 'Set PERFEXPORT_LARGE=1 (bin/check --large).' );
		}
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function test_the_large_export_is_complete_in_batches_and_in_small_memory(): void {
		$small_ids = array_map( static fn( $order ): int => $order->get_id(), array_values( Orders::create() ) );
		$env_count = (int) getenv( 'PERFEXPORT_LARGE_ORDERS' );
		$orders    = $env_count > 0 ? $env_count : LargeOrders::ORDERS;
		LargeOrders::build( $orders );
		$expected = count( $this->exportable_ids() );
		$this->assertGreaterThan( count( $small_ids ), $expected );

		// The small export runs after the build, so both start from the same memory: what building
		// leaves behind in this process is not the export's. Order ids pick the small fixture's orders.
		$small = $this->export( array( 'order_ids' => $small_ids ) );
		$this->assertGreaterThan( 0, $small['written'] );
		$large = $this->export();

		$this->assertSame( $expected, $large['written'], 'The status counts every order.' );
		$this->assertSame( $expected, $large['lines'], 'The CSV has one row per order.' );
		$this->assertLessThanOrEqual( 200, $large['biggest'], 'No batch handled more than 200 orders.' );
		$this->assertGreaterThanOrEqual( (int) ceil( $expected / 200 ), $large['batches'] );
		// The assertion compares peaks as SPEC §8 words them. Each peak includes the memory the build leaves in
		// this process, so the 10% allowance is measured over that baseline; growth_mb in LARGE: shows the export's own part.
		$this->assertLessThanOrEqual( $small['peak'] * 1.10, $large['peak'], 'Peak memory stays within 10% of the small fixture.' );

		fwrite( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The one line bin/check --large looks for.
			STDERR,
			sprintf(
				"\nLARGE: orders=%d batches=%d peak_mb=%.1f small_peak_mb=%.1f seconds=%.1f growth_mb=%.1f small_growth_mb=%.1f\n",
				$expected,
				$large['batches'],
				$large['peak'] / MB_IN_BYTES,
				$small['peak'] / MB_IN_BYTES,
				$large['seconds'],
				( $large['peak'] - $large['start'] ) / MB_IN_BYTES,
				( $small['peak'] - $small['start'] ) / MB_IN_BYTES
			)
		);
	}

	/**
	 * The ids the default profile exports, from WooCommerce's order API.
	 *
	 * @return int[]
	 */
	private function exportable_ids(): array {
		return wc_get_orders(
			array(
				'limit'  => -1,
				'return' => 'ids',
				'type'   => 'shop_order',
				'status' => Query::default_statuses(),
			)
		);
	}

	/**
	 * Export all orders with the default profile, one queued batch at a time.
	 *
	 * @param array<string, mixed> $overrides Filters on top of the profile's.
	 * @return array{written: int, lines: int, batches: int, biggest: int, start: int, peak: int, seconds: float}
	 */
	private function export( array $overrides = array() ): array {
		wp_cache_flush();
		$profile = Profile::from_array(
			array(
				'name'    => 'Large',
				'columns' => array( 'order_number', 'date_paid', 'status', 'currency', 'subtotal', 'total', 'total_refunded', 'payment_method' ),
				'file'    => array(
					'bom' => false,
					'eol' => "\n",
				),
			)
		);
		$id      = ExportJob::start( $profile, $overrides, 1 );
		$this->assertIsString( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		$batches = 0;
		$biggest = 0;
		$last    = 0;
		$started = microtime( true );
		memory_reset_peak_usage();
		$start = memory_get_usage( true );
		while ( 'running' === ExportJob::status( $id )['status'] ) {
			as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
			ExportJob::run_batch( $id );
			// Each batch is its own Action Scheduler request in production, which starts with an empty object cache.
			wp_cache_flush();
			$written = ExportJob::status( $id )['written'];
			$biggest = max( $biggest, $written - $last );
			$last    = $written;
			++$batches;
		}
		$seconds = microtime( true ) - $started;
		$peak    = memory_get_peak_usage( true );

		$status = ExportJob::status( $id );
		$this->assertSame( 'done', $status['status'], $status['error'] );
		$path = (string) Files::path_for( $status['file_id'] );
		$body = substr( (string) file_get_contents( $path ), strlen( Files::STUB ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$rows = count( preg_split( "/\r?\n/", rtrim( $body ) ) ) - 1;
		wp_delete_file( $path );
		delete_option( 'perfexport_job_running' );

		return array(
			'written' => $status['written'],
			'lines'   => $rows,
			'batches' => $batches,
			'biggest' => $biggest,
			'start'   => $start,
			'peak'    => $peak,
			'seconds' => $seconds,
		);
	}
}
