<?php
/**
 * The WP-CLI command.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use WP_CLI;

/**
 * `wp performant-orders export`: writes an export straight to a path the owner names, in batches, without
 * the job runner, the exports folder or history (SPEC F7, §7, Must never 1 and 3).
 */
final class Cli {

	/**
	 * Exports orders with a profile straight to a CSV file.
	 *
	 * ## OPTIONS
	 *
	 * --profile=<name>
	 * : The profile's id or name (any case).
	 *
	 * [--from=<date>]
	 * : First day, YYYY-MM-DD, by the profile's date type. Leave out for no lower bound.
	 *
	 * [--to=<date>]
	 * : Last day, YYYY-MM-DD. Leave out for no upper bound.
	 *
	 * [--status=<list>]
	 * : Comma-separated order statuses, with or without "wc-". Default: the profile's statuses.
	 *
	 * --output=<path>
	 * : The file to write. It must not exist yet.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-orders export --profile=Bookkeeping --from=2026-01-01 --to=2026-03-31 --output=q1.csv
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args The options above.
	 */
	public static function export( array $args, array $assoc_args ): void {
		unset( $args );
		$profile = self::profile( (string) ( $assoc_args['profile'] ?? '' ) );
		if ( 'xlsx' === $profile->format() && ! XlsxWriter::available() ) {
			WP_CLI::error( __( "Excel export needs PHP's zip extension (ZipArchive).", 'performant-order-export-for-woocommerce' ) );
		}
		$filters = self::filters( $profile, $assoc_args );
		$path    = (string) ( $assoc_args['output'] ?? '' );

		try {
			$total = Query::count( $filters );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( self::plain( $e->getMessage() ) );
		}

		$state = self::write( $profile, $filters, self::open( $path ), $path, $total );
		if ( 0 === (int) $state['written'] ) {
			// An export with no orders is no file: the owner's filters matched nothing (SPEC §12 F9).
			wp_delete_file( $path );
			WP_CLI::error( __( 'No orders match.', 'performant-order-export-for-woocommerce' ) );
		}

		WP_CLI::success(
			sprintf(
				/* translators: 1: orders written, 2: rows written, 3: the file path. */
				__( 'Wrote %1$s orders (%2$s rows) to %3$s.', 'performant-order-export-for-woocommerce' ),
				number_format_i18n( (int) $state['written'] ),
				number_format_i18n( (int) $state['rows'] ),
				$path
			)
		);
	}

	/**
	 * The profile with this id, else this name in any case; an error lists the names.
	 *
	 * @param string $name The --profile value.
	 */
	private static function profile( string $name ): Profile {
		$profiles = Profiles::all();
		foreach ( $profiles as $profile ) {
			if ( $profile->id() === $name ) {
				return $profile;
			}
		}
		foreach ( $profiles as $profile ) {
			if ( 0 === strcasecmp( $profile->name(), $name ) ) {
				return $profile;
			}
		}
		$names = array_map( static fn( Profile $profile ): string => $profile->name(), $profiles );
		WP_CLI::error(
			/* translators: 1: the name given, 2: the profile names, comma-separated. */
			sprintf( __( 'No profile named "%1$s". Profiles: %2$s', 'performant-order-export-for-woocommerce' ), $name, implode( ', ', $names ) )
		);
	}

	/**
	 * The profile's filters with --from, --to and --status on top.
	 *
	 * @param Profile               $profile    The profile.
	 * @param array<string, string> $assoc_args The options.
	 * @return array<string, mixed>
	 */
	private static function filters( Profile $profile, array $assoc_args ): array {
		$filters = $profile->filters();
		foreach ( array( 'from', 'to' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) ) {
				$filters[ $key ] = (string) $assoc_args[ $key ];
			}
		}
		if ( isset( $assoc_args['status'] ) ) {
			$filters['statuses'] = self::statuses( (string) $assoc_args['status'] );
		}
		return $filters;
	}

	/**
	 * The --status list as WooCommerce's "wc-" statuses; an unknown one is an error.
	 *
	 * @param string $given Comma-separated statuses.
	 * @return list<string>
	 */
	private static function statuses( string $given ): array {
		$known    = array_keys( wc_get_order_statuses() );
		$statuses = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $given ) ) ) as $status ) {
			$status = str_starts_with( $status, 'wc-' ) ? $status : 'wc-' . $status;
			if ( ! in_array( $status, $known, true ) ) {
				$names = array_map( static fn( string $key ): string => substr( $key, 3 ), $known );
				WP_CLI::error(
					/* translators: 1: the status given, 2: the known statuses, comma-separated. */
					sprintf( __( 'Unknown order status "%1$s". Use: %2$s', 'performant-order-export-for-woocommerce' ), substr( $status, 3 ), implode( ', ', $names ) )
				);
			}
			$statuses[] = $status;
		}
		if ( ! $statuses ) {
			WP_CLI::error( __( 'Give at least one status in --status.', 'performant-order-export-for-woocommerce' ) );
		}
		return array_values( array_unique( $statuses ) );
	}

	/**
	 * Create the file. "x" never overwrites: a file the owner did not name for deletion is never lost.
	 *
	 * @param string $path The --output value.
	 * @return resource
	 */
	private static function open( string $path ) {
		if ( '' === $path ) {
			WP_CLI::error( __( 'Give the file to write in --output.', 'performant-order-export-for-woocommerce' ) );
		}
		if ( file_exists( $path ) ) {
			WP_CLI::error(
				/* translators: %s: the file path. */
				sprintf( __( '%s already exists. Choose another path: an export never overwrites a file.', 'performant-order-export-for-woocommerce' ), $path )
			);
		}
		$handle = @fopen( $path, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The owner's own path (SPEC F7); the failure is reported below.
		if ( false === $handle ) {
			WP_CLI::error(
				/* translators: %s: the file path. */
				sprintf( __( '%s could not be created. Check that the folder exists and can be written.', 'performant-order-export-for-woocommerce' ), $path )
			);
		}
		return $handle;
	}

	/**
	 * Write the header and every page of orders; on failure delete the partial file and end in an error.
	 *
	 * @param Profile              $profile The profile.
	 * @param array<string, mixed> $filters The filters.
	 * @param resource             $handle  The new file.
	 * @param string               $path    Its path.
	 * @param int                  $total   Orders the filters select, for the progress bar.
	 * @return array<string, mixed> The final state: written, rows.
	 * @throws \RuntimeException Never out of here: a failure is caught and ends in WP_CLI::error().
	 */
	private static function write( Profile $profile, array $filters, $handle, string $path, int $total ): array {
		$summary = 'summary' === Rows::layout( $profile->layout() )['per'] ? new Summary() : null;
		$state   = ExportColumns::columns_state( $profile ) + array(
			'filters' => $filters,
			'written' => 0,
			'rows'    => 0,
			'read'    => 0,
			'last_id' => 0,
		);
		$xlsx    = 'xlsx' === $profile->format();
		$work    = null;
		try {
			if ( $xlsx ) {
				// Rows go to a working file outside the exports folder; the workbook is packaged over $path.
				$work = (string) wp_tempnam( 'perfexport-cli' );
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened in open(); the workbook is written over it at the end.
				$handle = fopen( $work, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Our own temporary working file.
				if ( false === $handle ) {
					throw new \RuntimeException( __( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
				}
			}
			$writer = $xlsx ? new XlsxWriter() : new CsvWriter( $profile->file() );
			if ( ! $xlsx ) {
				$writer->write_header( $handle, $summary ? Summary::header() : ExportColumns::labels( $state ) );
			}
			self::write_pages( $writer, $handle, $state, $total, $summary );
			if ( $summary ) {
				// Held in memory: one process, so no working file (SPEC F7). Memory is products x currencies.
				BatchWriter::write_summary_rows( $summary, $writer, $handle, $state );
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened above.
			$handle = null;
			if ( $writer instanceof XlsxWriter && $state['written'] > 0 ) {
				$writer->package( (string) $work, false, $summary ? Summary::header() : ExportColumns::labels( $state ), $path, false );
			} elseif ( ! $xlsx && $state['extra'] ) {
				ExportColumns::rewrite_file( $path, $state, false );
			}
		} catch ( \Throwable $e ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened in open().
			}
			wp_delete_file( $path );
			WP_CLI::error( self::plain( BatchWriter::failure_message( $e ) ) );
		} finally {
			if ( null !== $work ) {
				wp_delete_file( $work );
			}
		}
		return $state;
	}

	/**
	 * Every page of ids, one batch of orders in memory at a time (Must never 1).
	 *
	 * @param CsvWriter|XlsxWriter $writer The writer.
	 * @param resource             $handle The file.
	 * @param array<string, mixed> $state  The export state, updated in place.
	 * @param int                  $total  Orders the filters select.
	 * @param Summary|null         $summary The summary's totals, for the summary layout.
	 */
	private static function write_pages( CsvWriter|XlsxWriter $writer, $handle, array &$state, int $total, ?Summary $summary ): void {
		/** This filter is documented in src/BatchWriter.php. */
		$size     = max( 1, (int) apply_filters( 'perfexport_batch_size', 200 ) );
		$progress = stream_isatty( STDOUT ) ? \WP_CLI\Utils\make_progress_bar( __( 'Exporting orders', 'performant-order-export-for-woocommerce' ), $total ) : null;
		do {
			$ids = Query::page( $state['filters'], (int) $state['last_id'], $size, (int) $state['read'] );
			foreach ( $ids as $order_id ) {
				BatchWriter::write_order( $writer, $handle, $order_id, $state, $summary );
				if ( $progress ) {
					$progress->tick();
				}
			}
			// The page's orders are gone; drop what WordPress cached for them so memory stays flat.
			wp_cache_flush_runtime();
			$count = count( $ids );
		} while ( $count >= $size );
		if ( $progress ) {
			$progress->finish();
		}
	}

	/**
	 * A message escaped for the admin screen, as text for the terminal.
	 *
	 * @param string $message The message.
	 */
	private static function plain( string $message ): string {
		return html_entity_decode( $message, ENT_QUOTES, 'UTF-8' );
	}
}
