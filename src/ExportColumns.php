<?php
/**
 * The columns of an export job.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use Performant\OrderExport\Columns\TaxColumns;

/**
 * The job's columns: the profile's keys with tax by rate expanded, rates found later added at the end,
 * and the final header, rewritten when the job finishes (SPEC §7, F2).
 */
final class ExportColumns {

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
	public static function columns_state( Profile $profile ): array {
		return array(
			'profile'   => $profile->to_array(),
			'tax_rates' => in_array( TaxColumns::ALL, $profile->column_keys(), true ) ? TaxColumns::store_rate_ids() : array(),
			'extra'     => array(),
		);
	}

	/**
	 * Add, as trailing columns, rates on the order that the store no longer lists (deleted since).
	 *
	 * @param \WC_Order            $order The order.
	 * @param array<string, mixed> $state The job state, updated in place.
	 */
	public static function note_rates( \WC_Order $order, array &$state ): void {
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
	 * Copy the file with the full header, streaming record by record (SPEC §5.1), so the trailing rate
	 * columns have their labels and records written before a rate was found get empty cells for it.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @throws \RuntimeException When the file cannot be read or written.
	 */
	public static function rewrite_header( array $state ): void {
		self::rewrite_file( (string) Files::path_for( (string) $state['file_id'] ), $state, true );
	}

	/**
	 * Rewrite_header() for any file: ours, which starts with the exit stub, or one WP-CLI wrote to the
	 * owner's own path, which does not.
	 *
	 * @param string               $path  The file.
	 * @param array<string, mixed> $state The job state.
	 * @param bool                 $stub  Whether the file starts with Files::STUB.
	 * @throws \RuntimeException When the file cannot be read or written.
	 */
	public static function rewrite_file( string $path, array $state, bool $stub ): void {
		$temp = $path . '.tmp';
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams our own export file (SPEC §5.1).
		$in  = fopen( $path, 'rb' );
		$out = fopen( $temp, 'wb' );
		if ( false === $in || false === $out ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be opened.', 'performant-order-export-for-woocommerce' ) );
		}
		try {
			if ( $stub ) {
				fgets( $in ); // The exit stub.
				fwrite( $out, Files::STUB );
			}
			fgets( $in ); // The old header: labels never hold a line break.
			$labels = self::labels( $state );
			( new CsvWriter( $state['profile']['file'] ) )->write_header( $out, $labels );
			self::copy_padded( $in, $out, count( $labels ), CsvWriter::options( $state['profile']['file'] ) );
		} finally {
			fclose( $in );
			fclose( $out );
		}
		rename( $temp, $path );
		// phpcs:enable
	}

	/**
	 * Copy each record's bytes unchanged, adding empty cells before its line ending when it is shorter
	 * than the header. fgetcsv() only finds where a record ends, so a quoted line break stays inside it,
	 * and nothing is quoted or guarded a second time.
	 *
	 * @param resource                                         $in      The file, after the header.
	 * @param resource                                         $out     The copy.
	 * @param int                                              $width   The header's cell count.
	 * @param array{delimiter: string, bom: bool, eol: string} $options The file options.
	 * @throws \RuntimeException When the copy cannot be written.
	 */
	private static function copy_padded( $in, $out, int $width, array $options ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams our own export file (SPEC §5.1).
		$start = (int) ftell( $in );
		while ( false !== ( $record = fgetcsv( $in, null, $options['delimiter'], '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reads to the end.
			$end = (int) ftell( $in );
			fseek( $in, $start );
			$raw = (string) fread( $in, max( 1, $end - $start ) );
			fseek( $in, $end );
			$start   = $end;
			$missing = $width - count( $record );
			if ( $missing > 0 ) {
				$body = str_ends_with( $raw, $options['eol'] ) ? substr( $raw, 0, -strlen( $options['eol'] ) ) : $raw;
				$raw  = $body . str_repeat( $options['delimiter'], $missing ) . $options['eol'];
			}
			if ( fwrite( $out, $raw ) !== strlen( $raw ) ) {
				throw new \RuntimeException( esc_html__( 'The export file could not be written.', 'performant-order-export-for-woocommerce' ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * The column keys Rows writes: the tax-by-rate marker replaced, in its place, by one key per store
	 * rate, and rates found later appended.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return list<string>
	 */
	public static function keys( array $state ): array {
		return array_column( self::columns( $state ), 'key' );
	}

	/**
	 * The header labels: the profile's renamed label, else the registry's.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return list<string>
	 */
	public static function labels( array $state ): array {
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
}
