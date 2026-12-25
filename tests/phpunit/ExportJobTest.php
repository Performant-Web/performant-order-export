<?php
/**
 * The background export, run by calling the batch action's callback.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\History;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Summary;
use Performant\OrderExport\Tests\Fixtures\Orders;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/Orders.php';

/**
 * Covers ExportJob (SPEC §7, F1, §8, Must never 1).
 */
class ExportJobTest extends WP_UnitTestCase {

	/**
	 * Job ids started by a test, cancelled at tear-down so their files go.
	 *
	 * @var string[]
	 */
	private array $jobs = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	public function tear_down() {
		foreach ( $this->jobs as $id ) {
			ExportJob::cancel( $id );
			$status = ExportJob::status( $id );
			if ( $status && isset( $status['file_id'] ) ) {
				wp_delete_file( (string) Files::path_for( $status['file_id'] ) );
			}
		}
		delete_option( 'perfexport_job_running' );
		delete_option( History::OPTION );
		remove_all_filters( 'perfexport_batch_size' );
		remove_all_filters( 'perfexport_batch_seconds' );
		remove_all_filters( 'perfexport_row' );
		parent::tear_down();
	}

	/**
	 * Completed orders with one line each.
	 *
	 * @param int $count How many.
	 * @return int[] Their ids, ascending.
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

	/**
	 * A profile with the given column keys.
	 *
	 * @param string[] $keys Column keys.
	 */
	private function profile( array $keys = array( 'order_number', 'total' ) ): Profile {
		return Profile::from_array(
			array(
				'name'    => 'Test',
				'columns' => $keys,
				'file'    => array(
					'bom' => false,
					'eol' => "\n",
				),
			)
		);
	}

	/**
	 * Start a job, failing the test on an error.
	 *
	 * @param Profile $profile The profile.
	 */
	private function start( Profile $profile ): string {
		$id = ExportJob::start( $profile, array(), 1 );
		$this->assertIsString( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$this->jobs[] = $id;
		return $id;
	}

	/**
	 * Run batches until the job stops, at most $max.
	 *
	 * @param string $id  The job id.
	 * @param int    $max The most batches to run.
	 * @return int How many batches ran.
	 */
	private function run_batches( string $id, int $max = 50 ): int {
		$batches = 0;
		while ( $batches < $max && 'running' === ExportJob::status( $id )['status'] ) {
			$this->batch( $id );
			++$batches;
		}
		return $batches;
	}

	/**
	 * Run the queued batch as Action Scheduler would: the pending action is taken, then its callback runs.
	 *
	 * @param string $id The job id.
	 */
	private function batch( string $id ): void {
		$this->assertNotFalse( as_next_scheduled_action( ExportJob::HOOK, array( $id ), ExportJob::GROUP ), 'A batch is queued while running.' );
		as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
		ExportJob::run_batch( $id );
	}

	/**
	 * The file's lines after the exit stub.
	 *
	 * @param string $id The job id.
	 * @return string[]
	 */
	private function lines( string $id ): array {
		$path = (string) Files::path_for( ExportJob::status( $id )['file_id'] );
		$body = substr( (string) file_get_contents( $path ), strlen( Files::STUB ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return explode( "\n", rtrim( $body, "\n" ) );
	}

	public function test_batches_write_every_order_once_in_id_order(): void {
		$ids = $this->make_orders( 5 );
		add_filter( 'perfexport_batch_size', static fn() => 2 );
		$id = $this->start( $this->profile() );

		$this->assertSame( 3, $this->run_batches( $id ) );
		$status = ExportJob::status( $id );
		$this->assertSame( 'done', $status['status'] );
		$this->assertSame( 5, $status['written'] );
		$this->assertSame( 100, $status['percent'] );
		$this->assertFalse( as_next_scheduled_action( ExportJob::HOOK, array( $id ), ExportJob::GROUP ) );

		$lines = $this->lines( $id );
		$this->assertSame( 'Order number,Total', $lines[0] );
		$numbers = array_map( static fn( string $line ): int => (int) explode( ',', $line )[0], array_slice( $lines, 1 ) );
		$this->assertSame( $ids, $numbers );
	}

	public function test_a_job_run_to_done_records_one_past_export(): void {
		$this->make_orders( 3 );
		add_filter( 'perfexport_batch_size', static fn() => 2 );
		$id = $this->start( $this->profile() );
		$this->run_batches( $id );

		$history = History::all();
		$this->assertCount( 1, $history );
		$entry = $history[0];
		$path  = (string) Files::path_for( ExportJob::status( $id )['file_id'] );
		$this->assertSame( ExportJob::status( $id )['file_id'], $entry['file_id'] );
		$this->assertSame( 'Test', $entry['profile_name'] );
		$this->assertSame( 3, $entry['orders'] );
		$this->assertSame( 3, $entry['rows'] );
		$this->assertSame( filesize( $path ) - strlen( Files::STUB ), $entry['bytes'] );
		$this->assertSame( 1, $entry['user_id'] );
		$this->assertGreaterThan( 0, $entry['finished'] );
	}

	public function test_a_cancelled_job_records_no_past_export(): void {
		$this->make_orders( 2 );
		add_filter( 'perfexport_batch_size', static fn() => 1 );
		$id = $this->start( $this->profile() );
		$this->batch( $id );
		ExportJob::cancel( $id );

		$this->assertSame( array(), History::all() );
	}

	public function test_a_batch_stops_at_the_time_limit_and_resumes_without_duplicates(): void {
		$ids = $this->make_orders( 3 );
		add_filter( 'perfexport_batch_seconds', static fn() => 0 );
		$id = $this->start( $this->profile() );

		$this->batch( $id );
		$this->assertSame( 1, ExportJob::status( $id )['written'], 'One order per batch at a zero time limit.' );

		$this->run_batches( $id );
		$this->assertSame( 'done', ExportJob::status( $id )['status'] );
		$numbers = array_map( static fn( string $line ): int => (int) explode( ',', $line )[0], array_slice( $this->lines( $id ), 1 ) );
		$this->assertSame( $ids, $numbers );
	}

	public function test_cancel_unschedules_and_deletes_the_file_and_a_second_start_is_busy(): void {
		$this->make_orders( 2 );
		add_filter( 'perfexport_batch_size', static fn() => 1 );
		$id   = $this->start( $this->profile() );
		$busy = ExportJob::start( $this->profile(), array(), 1 );
		$this->assertWPError( $busy );
		$this->assertSame( 'perfexport_busy', $busy->get_error_code() );

		$this->batch( $id );
		$path = (string) Files::path_for( get_option( 'perfexport_job_' . $id )['file_id'] );
		$this->assertFileExists( $path );

		$this->assertTrue( ExportJob::cancel( $id ) );
		$this->assertSame( 'cancelled', ExportJob::status( $id )['status'] );
		$this->assertFalse( as_next_scheduled_action( ExportJob::HOOK, array( $id ), ExportJob::GROUP ) );
		$this->assertFileDoesNotExist( $path );
		$this->assertIsString( $this->start( $this->profile() ), 'A new export can start after a cancel.' );
	}

	/**
	 * Make the job's last save look $seconds old.
	 *
	 * @param string $id      The job id.
	 * @param int    $seconds How long ago.
	 */
	private function age( string $id, int $seconds ): void {
		$state            = get_option( 'perfexport_job_' . $id );
		$state['started'] = time() - $seconds;
		$state['updated'] = time() - $seconds;
		update_option( 'perfexport_job_' . $id, $state, false );
	}

	public function test_a_stale_job_whose_action_is_lost_fails_and_frees_the_lock(): void {
		$this->make_orders( 1 );
		$id = $this->start( $this->profile() );
		as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );
		$this->age( $id, 11 * MINUTE_IN_SECONDS );

		$next = ExportJob::start( $this->profile(), array(), 1 );
		$this->assertIsString( $next, is_wp_error( $next ) ? $next->get_error_code() : '' );
		$this->jobs[] = $next;
		$status       = ExportJob::status( $id );
		$this->assertSame( 'failed', $status['status'] );
		$this->assertSame( 'The export stopped because its background task was lost. Start it again.', $status['error'] );
	}

	public function test_a_stale_job_with_a_pending_action_still_holds_the_lock(): void {
		$this->make_orders( 1 );
		$id = $this->start( $this->profile() );
		$this->age( $id, 11 * MINUTE_IN_SECONDS );

		$busy = ExportJob::start( $this->profile(), array(), 1 );
		$this->assertWPError( $busy );
		$this->assertSame( 'perfexport_busy', $busy->get_error_code() );
		$this->assertSame( 'running', ExportJob::status( $id )['status'] );
	}

	public function test_a_fresh_job_without_an_action_still_holds_the_lock(): void {
		$this->make_orders( 1 );
		$id = $this->start( $this->profile() );
		as_unschedule_all_actions( ExportJob::HOOK, array( $id ), ExportJob::GROUP );

		$busy = ExportJob::start( $this->profile(), array(), 1 );
		$this->assertWPError( $busy );
		$this->assertSame( 'perfexport_busy', $busy->get_error_code() );
		$this->assertSame( 'running', ExportJob::status( $id )['status'] );
	}

	public function test_current_on_a_fresh_job_reads_only_its_two_options(): void {
		$this->make_orders( 1 );
		$id = $this->start( $this->profile() );
		wp_cache_delete( 'perfexport_job_running', 'options' );
		wp_cache_delete( 'perfexport_job_' . $id, 'options' );
		$queries = 0;
		$count   = static function ( string $sql ) use ( &$queries ): string {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $count );
		$current = ExportJob::current();
		remove_filter( 'query', $count );

		$this->assertSame( $id, $current );
		$this->assertSame( 2, $queries, 'The lock check reads the two options and asks Action Scheduler nothing.' );
	}

	public function test_an_exception_in_a_row_callback_fails_the_job_with_its_message(): void {
		$this->make_orders( 1 );
		add_filter(
			'perfexport_row',
			static function () {
				throw new \RuntimeException( 'Row callback broke' );
			}
		);
		$id = $this->start( $this->profile() );
		$this->batch( $id );

		$status = ExportJob::status( $id );
		$this->assertSame( 'failed', $status['status'] );
		$this->assertSame( 'Row callback broke', $status['error'] );
		$this->assertFalse( as_next_scheduled_action( ExportJob::HOOK, array( $id ), ExportJob::GROUP ) );
	}

	public function test_tax_by_rate_expands_in_place_to_one_column_per_store_rate(): void {
		Orders::create();
		$profile = $this->profile( array( 'order_number', 'tax_rate:all', 'total' ) );
		$this->assertSame( array( 'order_number', 'tax_rate:all', 'total' ), $profile->column_keys() );

		$id = $this->start( $profile );
		$this->run_batches( $id );
		$header = explode( ',', $this->lines( $id )[0] );

		$rates = \WC_Tax::get_rates_for_tax_class( '' );
		$this->assertCount( 2 + count( $rates ), $header );
		$this->assertSame( 'Order number', $header[0] );
		$this->assertSame( 'Total', end( $header ) );
		foreach ( $rates as $rate ) {
			$label = sprintf( '%s (%s)', \WC_Tax::get_rate_label( $rate ), \WC_Tax::get_rate_code( $rate ) );
			$this->assertContains( $label, array_slice( $header, 1, -1 ) );
		}
	}

	public function test_peak_memory_of_a_batch_of_200_is_within_10_percent_of_a_batch_of_20(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		$this->make_orders( 220 );
		$size = 20;
		add_filter(
			'perfexport_batch_size',
			static function () use ( &$size ) {
				return $size;
			}
		);
		$id = $this->start( $this->profile() );

		$peak   = array();
		$growth = array();
		foreach ( array( 20, 200 ) as $size ) {
			$before = memory_get_usage();
			memory_reset_peak_usage();
			$this->batch( $id );
			$peak[ $size ]   = memory_get_peak_usage();
			$growth[ $size ] = $peak[ $size ] - $before;
		}
		$this->assertSame( 220, ExportJob::status( $id )['written'] );
		$report = sprintf( 'Peak: 20 orders %d bytes (+%d), 200 orders %d bytes (+%d).', $peak[20], $growth[20], $peak[200], $growth[200] );
		$this->assertLessThanOrEqual( 1.1 * $peak[20], $peak[200], $report );
		// Stricter: the 180 extra orders add under 2 KB each, far less than one order object; only the
		// page of ids grows with the batch. Before the caches were released this was about 17 KB.
		$this->assertLessThan( 180 * 2048, $growth[200] - $growth[20], $report );
	}

	/**
	 * A summary-layout profile.
	 */
	private function summary_profile(): Profile {
		return Profile::from_array(
			array(
				'name'    => 'Summary',
				'columns' => array( 'order_number' ),
				'layout'  => array( 'per' => 'summary' ),
				'file'    => array(
					'bom' => false,
					'eol' => "\n",
				),
			)
		);
	}

	/**
	 * Working files left in the exports folder.
	 *
	 * @return string[]
	 */
	private function totals_files(): array {
		return (array) glob( Files::dir() . '/*.totals.php' );
	}

	public function test_a_summary_job_in_several_batches_equals_one_summary_and_leaves_no_working_file(): void {
		$orders = Orders::create();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$id = $this->start( $this->summary_profile() );

		$this->assertGreaterThan( 1, $this->run_batches( $id ) );
		$this->assertSame( 'done', ExportJob::status( $id )['status'] );

		$summary = new Summary();
		foreach ( $orders as $order ) {
			if ( in_array( 'wc-' . $order->get_status(), \Performant\OrderExport\Query::default_statuses(), true ) ) {
				$summary->add_order( wc_get_order( $order->get_id() ) );
			}
		}
		$expected = array( implode( ',', Summary::header() ) );
		foreach ( $summary->rows( array() ) as $row ) {
			$expected[] = implode( ',', $row );
		}
		$lines = array_map( static fn( $l ) => str_replace( '"', '', $l ), $this->lines( $id ) );
		$this->assertSame( $expected, $lines );
		$this->assertSame( array(), $this->totals_files() );
	}

	public function test_cancelling_a_summary_job_leaves_no_file(): void {
		Orders::create();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$id   = $this->start( $this->summary_profile() );
		$file = (string) Files::path_for( (string) ExportJob::latest()['file_id'] );
		$this->batch( $id );
		$this->assertNotSame( array(), $this->totals_files() );

		ExportJob::cancel( $id );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( array(), $this->totals_files() );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions -- The test swaps our folder for a file.
	public function test_a_summary_job_that_cannot_save_its_totals_fails_and_leaves_no_file(): void {
		Orders::create();
		$id   = $this->start( $this->summary_profile() );
		$file = (string) Files::path_for( (string) ExportJob::latest()['file_id'] );
		$dir  = Files::dir();
		// The folder becomes a file, so the working file cannot be written.
		unlink( $file );
		foreach ( (array) scandir( $dir ) as $name ) {
			is_file( $dir . '/' . $name ) && unlink( $dir . '/' . $name );
		}
		rmdir( $dir );
		file_put_contents( $dir, 'in the way' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		try {
			$this->batch( $id );
		} finally {
			unlink( $dir );
			// Later tests need the folder back.
			Files::ensure_dir();
		}
		$status = ExportJob::status( $id );
		$this->assertSame( 'failed', $status['status'] );
		$this->assertSame( 'Could not save the running totals; nothing was exported.', $status['error'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertDirectoryExists( Files::dir() );
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions

	public function test_a_summary_job_matching_no_order_is_done_with_no_file_and_no_history(): void {
		$id   = $this->start( $this->summary_profile() );
		$file = (string) Files::path_for( (string) ExportJob::latest()['file_id'] );
		$this->run_batches( $id );

		$status = ExportJob::status( $id );
		$this->assertSame( 'done', $status['status'] );
		$this->assertSame( 0, $status['written'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( array(), $this->totals_files() );
		$this->assertSame( array(), History::all() );
	}

	public function test_a_finished_summary_is_in_history(): void {
		Orders::create();
		$id = $this->start( $this->summary_profile() );
		$this->run_batches( $id );

		$all = History::all();
		$this->assertCount( 1, $all );
		$this->assertSame( ExportJob::status( $id )['file_id'], $all[0]['file_id'] );
		$this->assertGreaterThan( 0, $all[0]['rows'] );
		$this->assertGreaterThan( 0, $all[0]['bytes'] );
	}

	public function test_peak_memory_of_a_summary_batch_of_200_is_within_10_percent_of_20(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		$this->make_orders( 220 );
		$size = 20;
		add_filter(
			'perfexport_batch_size',
			static function () use ( &$size ) {
				return $size;
			}
		);
		$id   = $this->start( $this->summary_profile() );
		$peak = array();
		foreach ( array( 20, 200 ) as $size ) {
			memory_reset_peak_usage();
			$this->batch( $id );
			$peak[ $size ] = memory_get_peak_usage();
		}
		$this->assertSame( 220, ExportJob::status( $id )['written'] );
		$this->assertLessThanOrEqual( 1.1 * $peak[20], $peak[200], sprintf( 'Peak: %d vs %d bytes.', $peak[20], $peak[200] ) );
	}
}
