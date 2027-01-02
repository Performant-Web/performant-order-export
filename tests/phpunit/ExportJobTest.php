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

	/**
	 * An Excel profile with the given column keys and layout.
	 *
	 * @param string[]             $keys   Column keys.
	 * @param array<string, mixed> $layout Rows layout.
	 */
	private function xlsx_profile( array $keys = array( 'order_number', 'date_created', 'total' ), array $layout = array() ): Profile {
		return Profile::from_array(
			array(
				'name'    => 'Excel',
				'columns' => $keys,
				'layout'  => $layout,
				'file'    => array( 'format' => 'xlsx' ),
			)
		);
	}

	/**
	 * The sheet XML of a finished Excel job's workbook.
	 *
	 * @param string $id The job id.
	 */
	private function sheet( string $id ): string {
		$path = (string) Files::path_for( ExportJob::status( $id )['file_id'] );
		$temp = (string) wp_tempnam( 'perfexport-test' );
		file_put_contents( $temp, substr( (string) file_get_contents( $path ), strlen( Files::STUB ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $temp ) );
		$xml = (string) $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		$zip->close();
		wp_delete_file( $temp );
		return $xml;
	}

	/**
	 * Working files left in the exports folder.
	 *
	 * @return string[]
	 */
	private function rows_files(): array {
		return (array) glob( Files::dir() . '/*.rows.php' );
	}

	public function test_an_excel_job_in_batches_has_the_csv_header_and_the_typed_rows(): void {
		if ( ! \Performant\OrderExport\XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		Orders::create();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$keys = array( 'order_number', 'tax_rate:all', 'date_created', 'total' );

		$csv = $this->start( $this->profile( $keys ) );
		$this->run_batches( $csv );
		$header = str_getcsv( $this->lines( $csv )[0], ',', '"', '\\' );
		ExportJob::cancel( $csv );

		$profile = $this->xlsx_profile( $keys );
		$id      = $this->start( $profile );
		$this->assertGreaterThan( 1, $this->run_batches( $id ) );
		$status = ExportJob::status( $id );
		$this->assertSame( 'done', $status['status'], $status['error'] );
		$this->assertStringEndsWith( '.xlsx.php', $status['file_id'] );
		$this->assertSame( array(), $this->rows_files() );

		$sheet = $this->sheet( $id );
		$cells = '';
		foreach ( $header as $index => $label ) {
			$cells .= '<c r="' . chr( 65 + $index ) . '1" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars( $label, ENT_QUOTES | ENT_XML1 ) . '</t></is></c>';
		}
		$this->assertStringContainsString( '<row r="1">' . $cells . '</row>', $sheet );

		$writer   = new \Performant\OrderExport\XlsxWriter();
		$handle   = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$state    = \Performant\OrderExport\ExportColumns::columns_state( $profile );
		$expected = '';
		foreach ( \Performant\OrderExport\Query::page( $profile->filters(), 0, 1000, 0 ) as $order_id ) {
			$order = wc_get_order( $order_id );
			\Performant\OrderExport\ExportColumns::note_rates( $order, $state );
			foreach ( \Performant\OrderExport\Rows::for_order( $order, \Performant\OrderExport\ExportColumns::keys( $state ), $profile->layout(), true ) as $row ) {
				$writer->write_row( $handle, $row );
			}
		}
		rewind( $handle );
		$expected = (string) stream_get_contents( $handle );
		$this->assertStringContainsString( '<row r="2">', $expected );
		$this->assertStringContainsString( ' s="1"', $expected );
		$this->assertStringContainsString( $expected . '</sheetData>', $sheet );
	}

	public function test_an_excel_summary_job_has_one_row_per_product_and_currency(): void {
		if ( ! \Performant\OrderExport\XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		$orders = Orders::create();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$id = $this->start( $this->xlsx_profile( array( 'order_number' ), array( 'per' => 'summary' ) ) );
		$this->run_batches( $id );
		$this->assertSame( 'done', ExportJob::status( $id )['status'] );

		$summary = new Summary();
		foreach ( $orders as $order ) {
			if ( in_array( 'wc-' . $order->get_status(), \Performant\OrderExport\Query::default_statuses(), true ) ) {
				$summary->add_order( wc_get_order( $order->get_id() ) );
			}
		}
		$writer = new \Performant\OrderExport\XlsxWriter();
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( $summary->rows( array(), true ) as $row ) {
			$writer->write_row( $handle, $row );
		}
		rewind( $handle );
		$this->assertStringContainsString( (string) stream_get_contents( $handle ) . '</sheetData>', $this->sheet( $id ) );
		$this->assertSame( array(), $this->rows_files() );
		$this->assertSame( array(), $this->totals_files() );
	}

	public function test_cancelling_an_excel_job_leaves_no_file(): void {
		if ( ! \Performant\OrderExport\XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		Orders::create();
		add_filter( 'perfexport_batch_size', static fn(): int => 2 );
		$id   = $this->start( $this->xlsx_profile() );
		$file = (string) Files::path_for( (string) ExportJob::latest()['file_id'] );
		$this->batch( $id );
		$this->assertNotSame( array(), $this->rows_files() );

		ExportJob::cancel( $id );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( array(), $this->rows_files() );
	}

	public function test_excel_start_without_zip_is_refused_and_creates_no_file(): void {
		$property = perfexport_accessible( new \ReflectionProperty( \Performant\OrderExport\XlsxWriter::class, 'zip_class' ) );
		$property->setValue( null, 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );
		try {
			$before = (array) glob( Files::dir() . '/*' );
			$result = ExportJob::start( $this->xlsx_profile(), array(), 1 );
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'perfexport_no_zip', $result->get_error_code() );
			$this->assertSame( $before, (array) glob( Files::dir() . '/*' ) );
			$this->assertNull( ExportJob::current() );
		} finally {
			$property->setValue( null, 'ZipArchive' );
		}
	}

	public function test_an_excel_row_overflow_fails_the_job_and_leaves_no_file(): void {
		if ( ! \Performant\OrderExport\XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		$this->make_orders( 2 );
		$id   = $this->start( $this->xlsx_profile() );
		$file = (string) Files::path_for( (string) ExportJob::latest()['file_id'] );

		$state         = get_option( 'perfexport_job_' . $id );
		$state['rows'] = 1048575;
		update_option( 'perfexport_job_' . $id, $state, false );

		$this->batch( $id );
		$status = ExportJob::status( $id );
		$this->assertSame( 'failed', $status['status'] );
		$this->assertSame( 'Excel sheets hold at most 1,048,576 rows. Export a shorter date range, or choose CSV.', $status['error'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertSame( array(), $this->rows_files() );
	}

	public function test_peak_memory_of_an_excel_export_of_400_orders_is_within_10_percent_of_40(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		if ( ! \Performant\OrderExport\XlsxWriter::available() ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		$this->make_orders( 400 );
		$peak = array();
		foreach ( array( 40, 400 ) as $count ) {
			add_filter( 'perfexport_batch_size', static fn(): int => 200 );
			$id = $this->start( $this->xlsx_profile( array( 'order_number', 'total' ), array() ) );
			$this->limit_to( $id, $count );
			memory_reset_peak_usage();
			$this->run_batches( $id );
			$peak[ $count ] = memory_get_peak_usage();
			$this->assertSame( 'done', ExportJob::status( $id )['status'] );
			remove_all_filters( 'perfexport_batch_size' );
		}
		$this->assertLessThanOrEqual( 1.1 * $peak[40], $peak[400], sprintf( 'Peak: %d vs %d bytes.', $peak[40], $peak[400] ) );
	}

	/**
	 * Make a started job read only its first $count orders.
	 *
	 * @param string $id    The job id.
	 * @param int    $count How many.
	 */
	private function limit_to( string $id, int $count ): void {
		$state = get_option( 'perfexport_job_' . $id );
		$ids   = \Performant\OrderExport\Query::page( $state['filters'], 0, $count, 0 );

		$state['filters']['order_ids'] = $ids;
		update_option( 'perfexport_job_' . $id, $state, false );
	}
}
