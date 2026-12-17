<?php
/**
 * Appends CSV rows to an open file handle: RFC 4180 quoting, separators, BOM, line endings and the
 * formula guard (SPEC §7, F5, Must never 5).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use InvalidArgumentException;
use RuntimeException;

/**
 * Knows nothing of orders: the caller hands it cells. Quoting is ours rather than fputcsv()'s, whose
 * escape character breaks RFC 4180.
 */
final class CsvWriter {

	private const BOM = "\xEF\xBB\xBF";

	/**
	 * Text that a spreadsheet would run as a formula (OWASP's CSV-injection advice), plus tab and CR,
	 * which some spreadsheets also start a formula on.
	 */
	private const GUARDED_START = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * A whole cell that is a signed decimal, with '.' or ',' as the separator. Nothing else may pass the
	 * guard: no second sign, no exponent, no spaces, no thousands separator.
	 */
	private const PLAIN_DECIMAL = '/\A-?\d+(?:[.,]\d+)?\z/';

	/**
	 * The field separator.
	 *
	 * @var string
	 */
	private string $delimiter;

	/**
	 * Whether the header starts with a UTF-8 byte order mark.
	 *
	 * @var bool
	 */
	private bool $bom;

	/**
	 * The line ending.
	 *
	 * @var string
	 */
	private string $eol;

	/**
	 * Set the separator, BOM and line ending for every row written by this writer.
	 *
	 * @param array<string, mixed> $options delimiter (',' default, ';' or "\t"), bom (bool, default
	 *                                      true), eol ("\r\n" default, or "\n").
	 */
	public function __construct( array $options = array() ) {
		$options         = self::options( $options );
		$this->delimiter = $options['delimiter'];
		$this->bom       = $options['bom'];
		$this->eol       = $options['eol'];
	}

	/**
	 * The file options with unknown or missing values set to their defaults.
	 *
	 * @param array<string, mixed> $options delimiter, bom, eol as given.
	 * @return array{delimiter: string, bom: bool, eol: string}
	 */
	public static function options( array $options ): array {
		$delimiter = $options['delimiter'] ?? ',';
		$eol       = $options['eol'] ?? "\r\n";
		return array(
			'delimiter' => in_array( $delimiter, array( ',', ';', "\t" ), true ) ? $delimiter : ',',
			'bom'       => (bool) ( $options['bom'] ?? true ),
			'eol'       => in_array( $eol, array( "\r\n", "\n" ), true ) ? $eol : "\r\n",
		);
	}

	/**
	 * Write the header line. It must be the file's first write: the BOM goes in front of it.
	 *
	 * @param resource $handle An open, writable stream.
	 * @param string[] $labels Column labels.
	 * @throws RuntimeException When the stream cannot take the write.
	 */
	public function write_header( $handle, array $labels ): void {
		$prefix = $this->bom ? self::BOM : '';
		$this->put( $handle, $prefix . $this->line( $labels ) );
	}

	/**
	 * Write one row.
	 *
	 * @param resource          $handle An open, writable stream.
	 * @param array<int, mixed> $cells  Cells: string, int, float, bool or null.
	 * @throws InvalidArgumentException When a cell is not a scalar or null.
	 * @throws RuntimeException         When the stream cannot take the write.
	 */
	public function write_row( $handle, array $cells ): void {
		$this->put( $handle, $this->line( $cells ) );
	}

	/**
	 * One line, cells joined by the delimiter, ending with the line ending.
	 *
	 * @param array<int, mixed> $cells The cells.
	 * @return string
	 */
	private function line( array $cells ): string {
		$fields = array();
		foreach ( $cells as $cell ) {
			$fields[] = $this->field( $cell );
		}
		return implode( $this->delimiter, $fields ) . $this->eol;
	}

	/**
	 * The text of one cell as it appears in the file.
	 *
	 * @param mixed $cell The cell.
	 * @return string
	 * @throws InvalidArgumentException When the cell is not a scalar or null.
	 */
	private function field( mixed $cell ): string {
		if ( null === $cell ) {
			return '';
		}
		if ( is_bool( $cell ) ) {
			return $cell ? '1' : '0';
		}
		if ( is_int( $cell ) || is_float( $cell ) ) {
			return (string) $cell;
		}
		if ( ! is_string( $cell ) ) {
			throw new InvalidArgumentException( 'A CSV cell must be a scalar or null.' );
		}
		$text = $this->guard( $cell );
		return $this->needs_quotes( $text ) ? '"' . str_replace( '"', '""', $text ) . '"' : $text;
	}

	/**
	 * Prefix a text cell that starts like a formula, so a spreadsheet shows it as text. A cell that is
	 * exactly a signed decimal (-12.50, -12,50) is left alone: a spreadsheet reads it as a number, so a
	 * negative refund stays -12.50. The match is whole-string, so -1-1 or -5+cmd are still guarded.
	 *
	 * @param string $text The cell text.
	 * @return string
	 */
	private function guard( string $text ): string {
		if ( 1 === preg_match( self::PLAIN_DECIMAL, $text ) ) {
			return $text;
		}
		if ( '' !== $text && in_array( $text[0], self::GUARDED_START, true ) ) {
			return "'" . $text;
		}
		return $text;
	}

	/**
	 * RFC 4180: quote when the cell holds the delimiter, a quote, a line break, or leading or trailing
	 * spaces (some readers trim those).
	 *
	 * @param string $text The cell text.
	 * @return bool
	 */
	private function needs_quotes( string $text ): bool {
		if ( false !== strpbrk( $text, $this->delimiter . "\"\r\n" ) ) {
			return true;
		}
		return 1 === preg_match( '/^ | $/', $text );
	}

	/**
	 * Write the whole string or fail: a short or refused write means the file is incomplete.
	 *
	 * @param resource $handle The stream.
	 * @param string   $data   What to write.
	 * @throws RuntimeException When the stream refuses or takes only part of the data.
	 */
	private function put( $handle, string $data ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streams rows into the export handle; WP_Filesystem cannot append to an open stream.
		$written = fwrite( $handle, $data );
		if ( false === $written || $written < strlen( $data ) ) {
			throw new RuntimeException( 'Could not write the export file' );
		}
	}
}
