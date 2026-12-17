<?php
/**
 * The background export.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use Performant\OrderExport\Columns\TaxColumns;
use WP_Error;

/**
 * Runs an export in batches in Action Scheduler: start, one batch per action, progress, cancel, and a
 * file when done (SPEC §7, F1, §8). Only one batch's orders are ever in memory (Must never 1).
 */
final class ExportJob {

	public const HOOK  = 'perfexport_export_batch';
	public const GROUP = 'performant-order-export';

	private const OPTION_PREFIX = 'perfexport_job_';

	/**
	 * The id of the job that is running, so a second one is refused.
	 */
	private const RUNNING_OPTION = 'perfexport_job_running';

	/**
	 * Seconds without a save after which a running job with no queued batch counts as lost. A batch
	 * runs at most 20 seconds, so a live job is never caught.
	 */
	private const LOST_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * Start an export: count, open the file, write the header, store the state and queue batch 1.
	 *
	 * @param Profile              $profile          The profile, copied into the job.
	 * @param array<string, mixed> $filter_overrides Filters on top of the profile's, e.g. order_ids.
	 * @param int                  $user_id          Who started it.
	 * @return string|WP_Error The job id (32 hex).
	 */
	public static function start( Profile $profile, array $filter_overrides, int $user_id ) {
		if ( null !== self::current() ) {
			return new WP_Error( 'perfexport_busy', __( 'An export is already running. Wait for it to finish, or cancel it.', 'performant-order-export-for-woocommerce' ) );
		}

		$filters = array_merge( $profile->filters(), $filter_overrides );
		try {
			$total = Query::count( $filters );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'perfexport_bad_filters', $e->getMessage() );
		}

		$file_id = Files::new_id();
		$handle  = Files::open( $file_id );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}

		$state = self::columns_state( $profile ) + array(
			'status'   => 'running',
			'filters'  => $filters,
			'total'    => $total,
			'written'  => 0,
			'rows'     => 0,
			'read'     => 0,
			'last_id'  => 0,
			'file_id'  => $file_id,
			'user_id'  => $user_id,
			'started'  => time(),
			'finished' => 0,
			'error'    => '',
		);

		try {
			( new CsvWriter( $profile->file() ) )->write_header( $handle, self::labels( $state ) );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'perfexport_write_failed', $e->getMessage() );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Our stream from Files::open().
		}

		$id = bin2hex( random_bytes( 16 ) );
		self::save( $id, $state );
		update_option( self::RUNNING_OPTION, $id, false );
		self::queue( $id );
		return $id;
	}

	/**
	 * The Action Scheduler callback: write one batch, then queue the next or finish.
	 *
	 * @param string $id The job id.
	 */
	public static function run_batch( string $id ): void {
		$state = self::state( $id );
		if ( null === $state || 'running' !== $state['status'] ) {
			return;
		}
		try {
			$more = self::write_batch( $state );
		} catch ( \Throwable $e ) {
			self::fail( $id, $state, $e->getMessage() );
			return;
		}
		if ( $more ) {
			self::save( $id, $state );
			self::queue( $id );
			return;
		}
		self::finish( $id, $state );
	}

	/**
	 * Cancel a job: mark it cancelled, unschedule its batch, delete the partial file.
	 *
	 * @param string $id The job id.
	 */
	public static function cancel( string $id ): bool {
		$state = self::state( $id );
		if ( null === $state || 'running' !== $state['status'] ) {
			return false;
		}
		as_unschedule_all_actions( self::HOOK, array( $id ), self::GROUP );
		$state['status']   = 'cancelled';
		$state['finished'] = time();
		self::save( $id, $state );
		$path = Files::path_for( (string) $state['file_id'] );
		if ( null !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		return true;
	}

	/**
	 * The id of the running job, or null when none runs (the lock that refuses a second start).
	 */
	public static function current(): ?string {
		$id    = (string) get_option( self::RUNNING_OPTION, '' );
		$state = '' === $id ? null : self::state( $id );
		if ( null === $state || 'running' !== $state['status'] ) {
			return null;
		}
		if ( self::is_lost( $id, $state ) ) {
			self::fail( $id, $state, __( 'The export stopped because its background task was lost. Start it again.', 'performant-order-export-for-woocommerce' ) );
			return null;
		}
		return $id;
	}

	/**
	 * Whether a running job's batch action is gone, so it would hold the lock for ever. Action
	 * Scheduler is asked only once the job has gone unsaved for LOST_AFTER, so a normal check adds no query.
	 *
	 * @param string               $id    The job id.
	 * @param array<string, mixed> $state The job state.
	 */
	private static function is_lost( string $id, array $state ): bool {
		$updated = (int) ( $state['updated'] ?? $state['started'] ?? 0 );
		if ( time() - $updated <= self::LOST_AFTER ) {
			return false;
		}
		// Pending or in-progress: a batch that is running now still counts.
		return ! as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP );
	}

	/**
	 * Mark the job failed with a message. The partial file stays until Files::prune(), so the owner
	 * can see what was written.
	 *
	 * @param string               $id      The job id.
	 * @param array<string, mixed> $state   The job state.
	 * @param string               $message Why.
	 */
	private static function fail( string $id, array $state, string $message ): void {
		$state['status']   = 'failed';
		$state['error']    = $message;
		$state['finished'] = time();
		self::save( $id, $state );
	}

	/**
	 * The header a new export of the profile starts with; the preview shows the same.
	 *
	 * @param Profile $profile The profile.
	 * @return list<string>
	 */
	public static function header( Profile $profile ): array {
		return self::labels( self::columns_state( $profile ) );
	}

	/**
	 * The column keys Rows gets for a new export of the profile.
	 *
	 * @param Profile $profile The profile.
	 * @return list<string>
	 */
	public static function column_keys( Profile $profile ): array {
		return self::keys( self::columns_state( $profile ) );
	}

	/**
	 * The part of a job's state that decides its columns, at start.
	 *
	 * @param Profile $profile The profile.
	 * @return array{profile: array<string, mixed>, tax_rates: list<int>, extra: list<int>}
	 */
	private static function columns_state( Profile $profile ): array {
		return array(
			'profile'   => $profile->to_array(),
			'tax_rates' => in_array( TaxColumns::ALL, $profile->column_keys(), true ) ? TaxColumns::store_rate_ids() : array(),
			'extra'     => array(),
		);
	}

	/**
	 * The job's progress, or null for an unknown id.
	 *
	 * @param string $id The job id.
	 * @return array<string, mixed>|null status, total, written, rows, percent, error, and file_id when done.
	 */
	public static function status( string $id ): ?array {
		$state = self::state( $id );
		if ( null === $state ) {
			return null;
		}
		$total  = (int) $state['total'];
		$status = array(
			'status'  => $state['status'],
			'total'   => $total,
			'written' => (int) $state['written'],
			'rows'    => (int) $state['rows'],
			// Read, not written: with a product filter fewer orders are written than are checked.
			'percent' => 'done' === $state['status'] || 0 === $total ? 100 : min( 100, (int) floor( 100 * (int) $state['read'] / $total ) ),
			'error'   => (string) $state['error'],
		);
		if ( 'done' === $state['status'] ) {
			$status['file_id'] = $state['file_id'];
		}
		return $status;
	}

	/**
	 * Write up to one batch of orders to the file, advancing the state.
	 *
	 * @param array<string, mixed> $state The job state, updated in place.
	 * @return bool Whether orders may remain.
	 * @throws \RuntimeException When the file cannot be opened or written.
	 */
	private static function write_batch( array &$state ): bool {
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
	 * Write one order's rows, when it passes the product filter, and move the job past it.
	 *
	 * @param CsvWriter            $writer   The writer.
	 * @param resource             $handle   The file.
	 * @param int                  $order_id The order id.
	 * @param array<string, mixed> $state    The job state, updated in place.
	 */
	private static function write_order( CsvWriter $writer, $handle, int $order_id, array &$state ): void {
		$order      = wc_get_order( $order_id );
		$product_id = (int) ( $state['filters']['product_id'] ?? 0 );
		if ( $order instanceof \WC_Order && ( 0 === $product_id || Query::matches_product( $order, $product_id ) ) ) {
			self::note_rates( $order, $state );
			foreach ( Rows::for_order( $order, self::keys( $state ), $state['profile']['layout'] ) as $row ) {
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

	/**
	 * Add, as trailing columns, rates on the order that the store no longer lists (deleted since).
	 *
	 * @param \WC_Order            $order The order.
	 * @param array<string, mixed> $state The job state, updated in place.
	 */
	private static function note_rates( \WC_Order $order, array &$state ): void {
		if ( ! in_array( TaxColumns::ALL, array_column( $state['profile']['columns'], 'key' ), true ) ) {
			return;
		}
		foreach ( TaxColumns::order_rate_ids( $order ) as $rate_id ) {
			if ( $rate_id > 0 && ! in_array( $rate_id, $state['tax_rates'], true ) ) {
				$state['tax_rates'][] = $rate_id;
				$state['extra'][]     = $rate_id;
			}
		}
	}

	/**
	 * Mark the job done; a header that gained trailing rate columns is rewritten.
	 *
	 * @param string               $id    The job id.
	 * @param array<string, mixed> $state The job state.
	 */
	private static function finish( string $id, array $state ): void {
		try {
			if ( $state['extra'] ) {
				self::rewrite_header( $state );
			}
			$state['status'] = 'done';
		} catch ( \Throwable $e ) {
			$state['status'] = 'failed';
			$state['error']  = $e->getMessage();
		}
		$state['finished'] = time();
		self::save( $id, $state );
	}

	/**
	 * Copy the file with the full header, streaming, so the trailing rate columns have their labels.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @throws \RuntimeException When the file cannot be read or written.
	 */
	private static function rewrite_header( array $state ): void {
		$path = (string) Files::path_for( (string) $state['file_id'] );
		$temp = $path . '.tmp';
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams our own export file (SPEC §5.1).
		$in  = fopen( $path, 'rb' );
		$out = fopen( $temp, 'wb' );
		if ( false === $in || false === $out ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		fgets( $in ); // The exit stub.
		fgets( $in ); // The old header: labels never hold a line break.
		fwrite( $out, Files::STUB );
		( new CsvWriter( $state['profile']['file'] ) )->write_header( $out, self::labels( $state ) );
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		rename( $temp, $path );
		// phpcs:enable
	}

	/**
	 * The column keys Rows writes: the tax-by-rate marker replaced, in its place, by one key per store
	 * rate, and rates found later appended.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return list<string>
	 */
	private static function keys( array $state ): array {
		return array_column( self::columns( $state ), 'key' );
	}

	/**
	 * The header labels: the profile's renamed label, else the registry's.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return list<string>
	 */
	private static function labels( array $state ): array {
		return array_map(
			static function ( array $column ): string {
				if ( '' !== $column['label'] ) {
					return $column['label'];
				}
				$known = Columns::get( $column['key'] );
				return null === $known ? $column['key'] : $known->label();
			},
			self::columns( $state )
		);
	}

	/**
	 * The columns as written, each `{ key, label }`.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return list<array{key: string, label: string}>
	 */
	private static function columns( array $state ): array {
		$known   = array_values( array_diff( $state['tax_rates'], $state['extra'] ) );
		$rate    = static fn( int $id ): array => array(
			'key'   => TaxColumns::PREFIX . $id,
			'label' => '',
		);
		$columns = array();
		foreach ( $state['profile']['columns'] as $column ) {
			if ( TaxColumns::ALL === $column['key'] ) {
				$columns = array_merge( $columns, array_map( $rate, $known ) );
				continue;
			}
			$columns[] = array(
				'key'   => (string) $column['key'],
				'label' => (string) $column['label'],
			);
		}
		return array_values( array_merge( $columns, array_map( $rate, $state['extra'] ) ) );
	}

	/**
	 * Queue the job's next batch.
	 *
	 * @param string $id The job id.
	 */
	private static function queue( string $id ): void {
		as_enqueue_async_action( self::HOOK, array( $id ), self::GROUP );
	}

	/**
	 * The stored state, or null.
	 *
	 * @param string $id The job id.
	 * @return array<string, mixed>|null
	 */
	private static function state( string $id ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}\z/', $id ) ) {
			return null;
		}
		$state = get_option( self::OPTION_PREFIX . $id );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Store the state (autoload off), stamped with when, so a job whose batches stopped can be told apart.
	 *
	 * @param string               $id    The job id.
	 * @param array<string, mixed> $state The state.
	 */
	private static function save( string $id, array $state ): void {
		$state['updated'] = time();
		update_option( self::OPTION_PREFIX . $id, $state, false );
	}
}
