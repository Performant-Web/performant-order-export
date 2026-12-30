<?php
/**
 * Appends worksheet rows (SpreadsheetML) to an open stream, one batch at a time (SPEC §7, Decision 10).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

/**
 * Knows nothing of orders: the caller hands it cells. Text, numbers and dates only; no shared-strings
 * table (it would grow with the orders) and no formulas, so a string is never evaluated (Must never 5).
 * Row 1 is the header, written when the workbook is packaged, so data rows start at row 2.
 */
final class XlsxWriter {

	private const MAX_ROW      = 1048576;
	private const MAX_COLUMNS  = 16384;
	private const MAX_TEXT     = 32767;
	private const FIRST_DATA   = 2;
	private const DATE_STYLE   = 1;
	private const SECONDS_DAY  = 86400;
	private const FAILED       = 'Could not build the Excel file.';
	private const SHEET_HEAD   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
		. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
	private const NOT_XML_CHAR = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

	/**
	 * Data rows written so far.
	 *
	 * @var int
	 */
	private int $rows;

	/**
	 * The zip class; a test points it at a missing class to simulate a server without the extension.
	 *
	 * @var string
	 */
	private static string $zip_class = 'ZipArchive';

	/**
	 * Continue numbering after the rows an earlier batch wrote.
	 *
	 * @param int $rows_written Data rows already written.
	 */
	public function __construct( int $rows_written = 0 ) {
		$this->rows = max( 0, $rows_written );
	}

	/**
	 * Data rows written so far.
	 *
	 * @return int
	 */
	public function rows(): int {
		return $this->rows;
	}

	/**
	 * Whether this server can build workbooks (PHP's zip extension).
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return class_exists( self::$zip_class );
	}

	/**
	 * Package the header and the working file's rows into an .xlsx at $target, in constant memory.
	 * The zip is built outside the exports folder, then streamed into the target.
	 *
	 * @param string             $rows_path   Working file of <row> elements.
	 * @param bool               $rows_stub   Whether its first line is Files::STUB, to skip.
	 * @param array<int, string> $labels      The header, written as row 1.
	 * @param string             $target      Where the workbook goes.
	 * @param bool               $target_stub Whether to write Files::STUB first.
	 * @throws RuntimeException When the zip extension is missing or the workbook cannot be built.
	 * @throws \Throwable Never: others are wrapped in a RuntimeException.
	 */
	public function package( string $rows_path, bool $rows_stub, array $labels, string $target, bool $target_stub ): void {
		if ( ! self::available() ) {
			throw new RuntimeException( "Excel export needs PHP's zip extension (ZipArchive)." );
		}
		$sheet = (string) wp_tempnam( 'perfexport-sheet' );
		$zip   = (string) wp_tempnam( 'perfexport-zip' );
		try {
			$this->build_sheet( $sheet, $rows_path, $rows_stub, $labels );
			$this->build_zip( $zip, $sheet );
			$this->copy_out( $zip, $target, $target_stub );
		} catch ( \Throwable $e ) {
			wp_delete_file( $target );
			throw $e instanceof RuntimeException ? $e : new RuntimeException( esc_html( self::FAILED ), 0, $e );
		} finally {
			wp_delete_file( $sheet );
			wp_delete_file( $zip );
		}
	}

	/**
	 * Write sheet1.xml: head, header row, the working rows, tail.
	 *
	 * @param string             $sheet     Temporary file to write.
	 * @param string             $rows_path Working file.
	 * @param bool               $rows_stub Whether to skip its first line.
	 * @param array<int, string> $labels    The header.
	 * @throws RuntimeException On any failed read or write.
	 */
	private function build_sheet( string $sheet, string $rows_path, bool $rows_stub, array $labels ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Streams a large working file; WP_Filesystem cannot stream.
		$out = @fopen( $sheet, 'wb' );
		$in  = @fopen( $rows_path, 'rb' );
		try {
			if ( ! $out || ! $in || ( $rows_stub && false === fgets( $in ) ) ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
			$header = '';
			foreach ( array_values( $labels ) as $index => $label ) {
				$header .= $this->cell( self::column( $index + 1 ) . '1', (string) $label );
			}
			$this->put( $out, self::SHEET_HEAD . '<row r="1">' . $header . '</row>' );
			$copied = stream_copy_to_stream( $in, $out );
			if ( false === $copied ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
			$this->put( $out, '</sheetData></worksheet>' );
			if ( ! fflush( $out ) ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
		} finally {
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
			}
		}
		// phpcs:enable
	}

	/**
	 * Build the zip of the six parts.
	 *
	 * @param string $zip   Temporary zip path.
	 * @param string $sheet Finished sheet1.xml.
	 * @throws RuntimeException When ZipArchive refuses a step.
	 */
	private function build_zip( string $zip, string $sheet ): void {
		$class = self::$zip_class;
		/**
		 * The archive (a ZipArchive unless a test swaps the class).
		 *
		 * @var \ZipArchive $archive
		 */
		$archive = new $class();
		if ( true !== $archive->open( $zip, \ZipArchive::OVERWRITE | \ZipArchive::CREATE ) ) {
			throw new RuntimeException( esc_html( self::FAILED ) );
		}
		$ok = true;
		foreach ( self::parts() as $name => $xml ) {
			$ok = $ok && $archive->addFromString( $name, $xml );
		}
		$ok = $ok && $archive->addFile( $sheet, 'xl/worksheets/sheet1.xml' );
		if ( ! $archive->close() || ! $ok ) {
			throw new RuntimeException( esc_html( self::FAILED ) );
		}
	}

	/**
	 * Stream the zip into the target, after the stub when asked.
	 *
	 * @param string $zip         Finished zip.
	 * @param string $target      Destination.
	 * @param bool   $target_stub Whether to write the stub first.
	 * @throws RuntimeException On any failed read or write.
	 */
	private function copy_out( string $zip, string $target, bool $target_stub ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Streams a large file; WP_Filesystem cannot stream.
		$in  = @fopen( $zip, 'rb' );
		$out = @fopen( $target, 'wb' );
		try {
			if ( ! $in || ! $out ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
			if ( $target_stub ) {
				$this->put( $out, Files::STUB );
			}
			$size = filesize( $zip );
			if ( stream_copy_to_stream( $in, $out ) !== $size || ! fflush( $out ) ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
		} finally {
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
			}
		}
		// phpcs:enable
	}

	/**
	 * The fixed parts of the package.
	 *
	 * @return array<string, string>
	 */
	private static function parts(): array {
		$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
		$rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
		$pkg  = 'http://schemas.openxmlformats.org/package/2006/relationships';
		return array(
			'[Content_Types].xml'        => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
				. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
				. '<Default Extension="xml" ContentType="application/xml"/>'
				. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
				. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
				. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
				. '</Types>',
			'_rels/.rels'                => $head . '<Relationships xmlns="' . $pkg . '">'
				. '<Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
			'xl/workbook.xml'            => $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . $rel . '">'
				. '<sheets><sheet name="Orders" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="' . $pkg . '">'
				. '<Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/>'
				. '<Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
			'xl/styles.xml'              => $head . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
				. '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
				. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
				. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
				. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
				. '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
				. '<xf numFmtId="22" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
				. '</styleSheet>',
		);
	}

	/**
	 * Append one row. A stream that cannot take the write throws a RuntimeException.
	 *
	 * @param resource          $handle An open, writable stream.
	 * @param array<int, mixed> $cells  Cells: string, int, float, bool, DateTimeInterface or null.
	 * @throws InvalidArgumentException When a cell has an unsupported type or there are too many cells.
	 * @throws OverflowException        When the sheet is full.
	 */
	public function write_row( $handle, array $cells ): void {
		$cells = array_values( $cells );
		if ( count( $cells ) > self::MAX_COLUMNS ) {
			throw new InvalidArgumentException( 'Excel sheets hold at most 16,384 columns.' );
		}
		$number = self::FIRST_DATA + $this->rows;
		if ( $number > self::MAX_ROW ) {
			throw new OverflowException( 'Excel sheets hold at most 1,048,576 rows.' );
		}
		$xml = '';
		foreach ( $cells as $index => $cell ) {
			$xml .= $this->cell( self::column( $index + 1 ) . $number, $cell );
		}
		$this->put( $handle, '<row r="' . $number . '">' . $xml . '</row>' );
		++$this->rows;
	}

	/**
	 * The column letters for a 1-based column number: 1 is A, 27 is AA, 16384 is XFD.
	 *
	 * @param int $number Column number.
	 * @return string
	 */
	private static function column( int $number ): string {
		$letters = '';
		while ( $number > 0 ) {
			$remainder = ( $number - 1 ) % 26;
			$letters   = chr( 65 + $remainder ) . $letters;
			$number    = intdiv( $number - 1, 26 );
		}
		return $letters;
	}

	/**
	 * One cell's XML, or '' when it is empty.
	 *
	 * @param string $ref  Cell reference such as B2.
	 * @param mixed  $cell The value.
	 * @return string
	 * @throws InvalidArgumentException When the value's type is not supported.
	 */
	private function cell( string $ref, mixed $cell ): string {
		if ( null === $cell ) {
			return '';
		}
		if ( is_bool( $cell ) ) {
			return '<c r="' . $ref . '"><v>' . ( $cell ? '1' : '0' ) . '</v></c>';
		}
		if ( is_int( $cell ) ) {
			return '<c r="' . $ref . '"><v>' . $cell . '</v></c>';
		}
		if ( is_float( $cell ) ) {
			return is_finite( $cell ) ? '<c r="' . $ref . '"><v>' . self::decimal( $cell ) . '</v></c>' : '';
		}
		if ( $cell instanceof DateTimeInterface ) {
			return '<c r="' . $ref . '" s="' . self::DATE_STYLE . '"><v>' . self::decimal( self::serial( $cell ) ) . '</v></c>';
		}
		if ( is_string( $cell ) ) {
			return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::text( $cell ) . '</t></is></c>';
		}
		throw new InvalidArgumentException( 'An Excel cell must be a scalar, a date or null.' );
	}

	/**
	 * A float in plain decimal notation: no exponent, '.' as the separator.
	 *
	 * @param float $value A finite number.
	 * @return string
	 */
	private static function decimal( float $value ): string {
		$text = (string) wp_json_encode( $value ); // The shortest text that reads back as the same float.
		if ( false !== stripos( $text, 'e' ) ) {
			$text = rtrim( rtrim( sprintf( '%.20F', $value ), '0' ), '.' );
		}
		return '-0' === $text ? '0' : $text;
	}

	/**
	 * The Excel serial date for the wall-clock fields the date holds (no timezone conversion).
	 *
	 * @param DateTimeInterface $date The date.
	 * @return float
	 */
	private static function serial( DateTimeInterface $date ): float {
		$utc   = new DateTimeZone( 'UTC' );
		$wall  = new DateTimeImmutable( $date->format( 'Y-m-d H:i:s' ), $utc );
		$epoch = new DateTimeImmutable( '1899-12-30 00:00:00', $utc );
		return ( $wall->getTimestamp() - $epoch->getTimestamp() ) / self::SECONDS_DAY;
	}

	/**
	 * Cell text made safe for XML: valid UTF-8, no forbidden characters, at most 32,767 characters, escaped.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function text( string $text ): string {
		$text = (string) preg_replace( self::NOT_XML_CHAR, '', mb_scrub( $text, 'UTF-8' ) );
		$text = mb_substr( $text, 0, self::MAX_TEXT, 'UTF-8' );
		return htmlspecialchars( $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Write the whole string or fail: a short or refused write means the file is incomplete.
	 *
	 * @param resource $handle The stream.
	 * @param string   $data   What to write.
	 * @throws RuntimeException When the stream refuses or takes only part of the data.
	 */
	private function put( $handle, string $data ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Streams rows into the export handle (WP_Filesystem cannot append to an open stream); a refused write is reported by the exception below.
		$written = @fwrite( $handle, $data );
		if ( false === $written || $written < strlen( $data ) ) {
			throw new RuntimeException( 'Could not write the export file' );
		}
	}
}
