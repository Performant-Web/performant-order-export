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
	 * Write one order's rows, when it passes the product filter, and move the job past it. WP-CLI's
	 * export (Cli) writes with this too, so both give the same rows.
	 *
	 * @param CsvWriter            $writer   The writer.
	 * @param resource             $handle   The file.
	 * @param int                  $order_id The order id.
	 * @param array<string, mixed> $state    The job state, updated in place.
	 */
	public static function write_order( CsvWriter $writer, $handle, int $order_id, array &$state ): void {
		$order      = wc_get_order( $order_id );
		$product_id = (int) ( $state['filters']['product_id'] ?? 0 );
		if ( $order instanceof \WC_Order && ( 0 === $product_id || Query::matches_product( $order, $product_id ) ) ) {
			ExportColumns::note_rates( $order, $state );
			foreach ( Rows::for_order( $order, ExportColumns::keys( $state ), $state['profile']['layout'] ) as $row ) {
				$writer->write_row( $handle, $row );
				++$state['rows'];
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
