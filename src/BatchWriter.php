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

		$path   = Files::path_for( (string) $state['file_id'] );
		$handle = null === $path ? false : fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appends a batch to our export file (SPEC §5.1).
		if ( false === $handle ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		$done = 0;
		try {
			$writer = new CsvWriter( $state['profile']['file'] );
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
		$writer  = new CsvWriter( $state['profile']['file'] );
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
	 * Finish a summary job: append the rows, delete the working file; with no order written, no file at all.
	 *
	 * @param array<string, mixed> $state The job state, updated in place.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	public static function finish_summary( array &$state ): void {
		$file_id = (string) $state['file_id'];
		if ( 0 === (int) $state['written'] ) {
			self::discard( $state );
			return;
		}
		$path   = Files::path_for( $file_id );
		$handle = null === $path ? false : fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appends the rows to our export file.
		if ( false === $handle ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		try {
			self::write_summary_rows( Summary::load( $file_id ), new CsvWriter( $state['profile']['file'] ), $handle, $state );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen above.
		}
		Summary::delete( $file_id );
	}

	/**
	 * Write the summary's rows and count them.
	 *
	 * @param Summary              $summary The totals.
	 * @param CsvWriter            $writer  The writer.
	 * @param resource             $handle  The file.
	 * @param array<string, mixed> $state   The state, whose `rows` is set.
	 */
	public static function write_summary_rows( Summary $summary, CsvWriter $writer, $handle, array &$state ): void {
		$rows = $summary->rows( $state['profile']['layout'] );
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
		Summary::delete( (string) $state['file_id'] );
	}

	/**
	 * Write one order's rows, when it passes the per-order filters, and move the job past it. WP-CLI's
	 * export (Cli) writes with this too, so both give the same rows.
	 *
	 * @param CsvWriter            $writer   The writer.
	 * @param resource|null        $handle   The file; null for the summary layout.
	 * @param int                  $order_id The order id.
	 * @param array<string, mixed> $state    The job state, updated in place.
	 * @param Summary|null         $summary  Given for the summary layout: the order goes to it, not to rows.
	 */
	public static function write_order( CsvWriter $writer, $handle, int $order_id, array &$state, ?Summary $summary = null ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && Query::matches( $order, $state['filters'] ?? array() ) ) {
			if ( $summary ) {
				$summary->add_order( $order );
			} elseif ( is_resource( $handle ) ) {
				ExportColumns::note_rates( $order, $state );
				foreach ( Rows::for_order( $order, ExportColumns::keys( $state ), $state['profile']['layout'] ) as $row ) {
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
