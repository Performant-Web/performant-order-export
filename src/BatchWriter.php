<?php
/**
 * Writes one batch of orders to an export file.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * The per-order and per-batch writing behind ExportJob and Cli. Only one batch's orders are ever in
 * memory (Must never 1).
 */
final class BatchWriter {

	/**
	 * Write up to one batch of orders to the file, advancing the state.
	 *
	 * @param array<string, mixed> $state The job state, updated in place.
	 * @return bool Whether orders may remain.
	 * @throws \RuntimeException When the file cannot be opened or written.
	 */
	public static function write_batch( array &$state ): bool {
		$started = microtime( true );
		/** Filters how many orders one batch reads. */
		$size = max( 1, (int) apply_filters( 'perfexport_batch_size', 200 ) );
		/** Filters how many seconds one batch may run before it stops (after at least one order). */
		$seconds = max( 0, (int) apply_filters( 'perfexport_batch_seconds', 20 ) );

		$ids = Query::page( $state['filters'], (int) $state['last_id'], $size, (int) $state['read'] );
		if ( ! $ids ) {
			return false;
		}

		if ( ! empty( $state['summary'] ) ) {
			return self::add_to_summary( $ids, $state, $started, $seconds ) || count( $ids ) >= $size;
		}

		$path   = self::working_path( $state );
		$handle = null === $path ? false : fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appends a batch to our export file (SPEC §5.1).
		if ( false === $handle ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		$done = 0;
		try {
			$writer = self::writer( $state );
			foreach ( $ids as $order_id ) {
				self::write_order( $writer, $handle, $order_id, $state );
				++$done;
				if ( microtime( true ) - $started >= $seconds ) {
					break;
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen above.
		}
		// A short page read to its end was the last one.
		return $done < count( $ids ) || count( $ids ) >= $size;
	}

	/**
	 * Feed one batch of orders to the summary and save its running totals (SPEC F10). The rows are
	 * written at the end by finish_summary().
	 *
	 * @param array<int, int>      $ids     The page of order ids.
	 * @param array<string, mixed> $state   The job state, updated in place.
	 * @param float                $started When the batch started.
	 * @param int                  $seconds The batch's time limit.
	 * @return bool Whether the batch stopped early, so orders remain.
	 * @throws \RuntimeException When the running totals cannot be saved.
	 */
	private static function add_to_summary( array $ids, array &$state, float $started, int $seconds ): bool {
		$summary = Summary::load( (string) $state['file_id'] );
		$writer  = self::writer( $state );
		$done    = 0;
		foreach ( $ids as $order_id ) {
			self::write_order( $writer, null, $order_id, $state, $summary );
			++$done;
			if ( microtime( true ) - $started >= $seconds ) {
				break;
			}
		}
		$summary->save( (string) $state['file_id'] );
		return $done < count( $ids );
	}

	/**
	 * Create the job's first file: the CSV with its header, or an Excel export's empty working file
	 * (its header is written when the workbook is packaged, so late rate columns need no rewrite).
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return \WP_Error|null An error when the file cannot be made.
	 */
	public static function open( array $state ): ?\WP_Error {
		$xlsx   = 'xlsx' === ( $state['format'] ?? 'csv' );
		$id     = (string) $state['file_id'];
		$handle = Files::open( $xlsx ? (string) Files::rows_id( $id ) : $id );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}
		try {
			if ( ! $xlsx ) {
				( new CsvWriter( $state['profile']['file'] ) )->write_header( $handle, $state['summary'] ? Summary::header() : ExportColumns::labels( $state ) );
			}
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'perfexport_write_failed', $e->getMessage() );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Our stream from Files::open().
		}
		return null;
	}

	/**
	 * The writer for the job's format: Excel rows are appended after the rows already written.
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	public static function writer( array $state ): CsvWriter|XlsxWriter {
		if ( 'xlsx' === ( $state['format'] ?? 'csv' ) ) {
			return new XlsxWriter( (int) $state['rows'] );
		}
		return new CsvWriter( $state['profile']['file'] );
	}

	/**
	 * The file batches are appended to: the export file, or an Excel export's working file.
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	private static function working_path( array $state ): ?string {
		$id = (string) $state['file_id'];
		return Files::path_for( 'xlsx' === ( $state['format'] ?? 'csv' ) ? (string) Files::rows_id( $id ) : $id );
	}

	/**
	 * The end-of-export work for either format: a summary's rows, a CSV's late rate columns, or the
	 * packaging of a workbook. With no order written a summary leaves no file.
	 *
	 * @param array<string, mixed> $state The job state, updated in place.
	 * @throws \Throwable The writing or packaging error, rethrown after an Excel export's files are discarded.
	 */
	public static function finish_file( array &$state ): void {
		$summary = ! empty( $state['summary'] );
		if ( $summary && 0 === (int) $state['written'] ) {
			self::discard( $state );
			return;
		}
		$xlsx = 'xlsx' === ( $state['format'] ?? 'csv' );
		try {
			if ( $summary ) {
				self::append_summary( $state );
			}
			if ( $xlsx ) {
				self::package( $state );
			} elseif ( ! $summary && $state['extra'] ) {
				ExportColumns::rewrite_header( $state );
			}
		} catch ( \Throwable $e ) {
			if ( $xlsx ) {
				self::discard( $state );
			}
			throw $e;
		}
		if ( $summary ) {
			Summary::delete( (string) $state['file_id'] );
		}
		if ( $xlsx ) {
			wp_delete_file( (string) self::working_path( $state ) );
		}
	}

	/**
	 * Append the summary's rows to the working file (the export file for CSV).
	 *
	 * @param array<string, mixed> $state The job state, whose `rows` is set.
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	private static function append_summary( array &$state ): void {
		$path   = self::working_path( $state );
		$handle = null === $path ? false : fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appends the rows to our export file.
		if ( false === $handle ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		try {
			$state['rows'] = 0;
			self::write_summary_rows( Summary::load( (string) $state['file_id'] ), self::writer( $state ), $handle, $state );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen above.
		}
	}

	/**
	 * Package an Excel export's working file into the workbook, with the final header.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @throws \RuntimeException When the workbook cannot be built.
	 */
	private static function package( array $state ): void {
		$id     = (string) $state['file_id'];
		$labels = empty( $state['summary'] ) ? ExportColumns::labels( $state ) : Summary::header();
		( new XlsxWriter( (int) $state['rows'] ) )->package( (string) self::working_path( $state ), true, $labels, (string) Files::path_for( $id ), true );
	}

	/**
	 * The message a failed job shows: the row limit has its own advice.
	 *
	 * @param \Throwable $e What went wrong.
	 */
	public static function failure_message( \Throwable $e ): string {
		if ( $e instanceof \OverflowException ) {
			return __( 'Excel sheets hold at most 1,048,576 rows. Export a shorter date range, or choose CSV.', 'performant-order-export-for-woocommerce' );
		}
		return $e->getMessage();
	}

	/**
	 * An Excel export's rows go to a working file outside the exports folder; the workbook is packaged over the
	 * owner's file at the end. Closes the owner's handle, so the caller takes the returned one.
	 *
	 * @param resource $handle The owner's file, opened by Cli::open().
	 * @return array{0: string, 1: resource} The working file's path and its handle.
	 * @throws \RuntimeException When the working file cannot be opened; it is deleted first.
	 */
	public static function open_work_file( $handle ): array {
		$work = (string) wp_tempnam( 'perfexport-cli' );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened by Cli::open(); the workbook is written over it at the end.
		$work_handle = fopen( $work, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Our own temporary working file.
		if ( false === $work_handle ) {
			wp_delete_file( $work );
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		return array( $work, $work_handle );
	}

	/**
	 * Package an Excel export's working file as the workbook at the path. The caller deletes the working file.
	 *
	 * @param XlsxWriter         $writer The writer.
	 * @param string             $work The working file of rows.
	 * @param array<int, string> $labels The header row's labels.
	 * @param string             $path The owner's file, which becomes the workbook.
	 * @throws \RuntimeException When the workbook cannot be built.
	 */
	public static function package_work_file( XlsxWriter $writer, string $work, array $labels, string $path ): void {
		$writer->package( $work, false, $labels, $path, false );
	}

	/**
	 * Write the summary's rows and count them.
	 *
	 * @param Summary              $summary The totals.
	 * @param CsvWriter|XlsxWriter $writer  The writer.
	 * @param resource             $handle  The file.
	 * @param array<string, mixed> $state   The state, whose `rows` is set.
	 */
	public static function write_summary_rows( Summary $summary, CsvWriter|XlsxWriter $writer, $handle, array &$state ): void {
		$rows = $summary->rows( $state['profile']['layout'], $writer instanceof XlsxWriter );
		foreach ( $rows as $row ) {
			$writer->write_row( $handle, $row );
		}
		$state['rows'] = count( $rows );
	}

	/**
	 * Delete a job's export file and its working file.
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	public static function discard( array $state ): void {
		$path = Files::path_for( (string) $state['file_id'] );
		if ( null !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		$rows = Files::rows_id( (string) $state['file_id'] );
		$rows = null === $rows ? null : Files::path_for( $rows );
		if ( null !== $rows && is_file( $rows ) ) {
			wp_delete_file( $rows );
		}
		Summary::delete( (string) $state['file_id'] );
	}

	/**
	 * Write one order's rows, when it passes the per-order filters, and move the job past it. WP-CLI's
	 * export (Cli) writes with this too, so both give the same rows.
	 *
	 * @param CsvWriter|XlsxWriter $writer   The writer.
	 * @param resource|null        $handle   The file; null for the summary layout.
	 * @param int                  $order_id The order id.
	 * @param array<string, mixed> $state    The job state, updated in place.
	 * @param Summary|null         $summary  Given for the summary layout: the order goes to it, not to rows.
	 */
	public static function write_order( CsvWriter|XlsxWriter $writer, $handle, int $order_id, array &$state, ?Summary $summary = null ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && Query::matches( $order, $state['filters'] ?? array() ) ) {
			if ( $summary ) {
				$summary->add_order( $order );
			} elseif ( is_resource( $handle ) ) {
				ExportColumns::note_rates( $order, $state );
				foreach ( Rows::for_order( $order, ExportColumns::keys( $state ), $state['profile']['layout'], $writer instanceof XlsxWriter ) as $row ) {
					$writer->write_row( $handle, $row );
					++$state['rows'];
				}
			}
			++$state['written'];
		}
		$state['last_id'] = $order_id;
		++$state['read'];
		// Only this order's id is kept: the object goes as soon as its rows are written (Must never 1).
		unset( $order );
		self::release_caches();
	}

	/**
	 * Without a persistent object cache, WordPress's in-memory cache would keep every order read in
	 * this request: drop the order groups so memory stays flat across a batch (SPEC §8).
	 */
	private static function release_caches(): void {
		if ( wp_using_ext_object_cache() || ! wp_cache_supports( 'flush_group' ) ) {
			return;
		}
		foreach ( array( 'orders', 'order-items', 'order_item_meta', 'order_itemmeta', 'posts', 'post_meta', 'wc-order-meta' ) as $group ) {
			wp_cache_flush_group( $group );
		}
	}
}
