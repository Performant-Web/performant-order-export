<?php
/**
 * The background export.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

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

		$state = ExportColumns::columns_state( $profile ) + array(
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
			( new CsvWriter( $profile->file() ) )->write_header( $handle, ExportColumns::labels( $state ) );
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
	 * Mark the running job, if any, cancelled with a message (on deactivation: its batches are gone, so
	 * it would never finish). Its partial file stays until Files::prune().
	 *
	 * @param string $message Why it stopped.
	 */
	public static function stop_running( string $message ): void {
		$id    = (string) get_option( self::RUNNING_OPTION, '' );
		$state = self::state( $id );
		if ( null === $state || 'running' !== $state['status'] ) {
			return;
		}
		$state['status']   = 'cancelled';
		$state['error']    = $message;
		$state['finished'] = time();
		self::save( $id, $state );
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
	 * The running or last-started job's state, for Diagnostics, or null when none ever ran.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function latest(): ?array {
		return self::state( (string) get_option( self::RUNNING_OPTION, '' ) );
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

	/**
	 * Mark the job done; a file that gained trailing rate columns gets its header rewritten and rows padded.
	 *
	 * @param string               $id    The job id.
	 * @param array<string, mixed> $state The job state.
	 */
	private static function finish( string $id, array $state ): void {
		try {
			if ( $state['extra'] ) {
				ExportColumns::rewrite_header( $state );
			}
			$state['status'] = 'done';
		} catch ( \Throwable $e ) {
			$state['status'] = 'failed';
			$state['error']  = $e->getMessage();
		}
		$state['finished'] = time();
		self::save( $id, $state );
		if ( 'done' === $state['status'] ) {
			self::record( $state );
		}
	}

	/**
	 * Add a finished job to the past exports (SPEC F6). The size is what the download sends, without the stub.
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	private static function record( array $state ): void {
		$path  = Files::path_for( (string) $state['file_id'] );
		$bytes = null !== $path && is_file( $path ) ? (int) filesize( $path ) - strlen( Files::STUB ) : 0;
		History::record(
			array(
				'file_id'      => $state['file_id'],
				'profile_id'   => $state['profile']['id'] ?? '',
				'profile_name' => $state['profile']['name'] ?? '',
				'started'      => $state['started'],
				'finished'     => $state['finished'],
				'orders'       => $state['written'],
				'rows'         => $state['rows'],
				'bytes'        => max( 0, $bytes ),
				'user_id'      => $state['user_id'],
			)
		);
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
