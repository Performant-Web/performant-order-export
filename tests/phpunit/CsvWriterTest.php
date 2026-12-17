<?php
/**
 * CsvWriter against an in-memory stream.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use InvalidArgumentException;
use Performant\OrderExport\CsvWriter;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers CsvWriter (SPEC §7, F5, Must never 5).
 */
class CsvWriterTest extends WP_UnitTestCase {

	private const BOM = "\xEF\xBB\xBF";

	/**
	 * Write a header (when given) and rows to a memory stream and return what was written.
	 *
	 * @param array<string, mixed>          $options Writer options.
	 * @param array<int, array<int, mixed>> $rows    Rows of cells.
	 * @param string[]|null                 $labels  Header labels, or null for no header.
	 * @return string
	 */
	private function write( array $options, array $rows, ?array $labels = null ): string {
		$writer = new CsvWriter( $options );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		if ( null !== $labels ) {
			$writer->write_header( $handle, $labels );
		}
		foreach ( $rows as $cells ) {
			$writer->write_row( $handle, $cells );
		}
		rewind( $handle );
		$output = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- An in-memory stream, not a file.
		return $output;
	}

	/**
	 * Parse one written line back with PHP's parser, RFC 4180 style (no escape character).
	 *
	 * @param string $line      The written line, without its line ending.
	 * @param string $delimiter The delimiter it was written with.
	 * @return array<int, string|null>
	 */
	private function parse( string $line, string $delimiter ): array {
		return str_getcsv( $line, $delimiter, '"', '' );
	}

	public function test_cells_round_trip_through_a_csv_parser_with_each_delimiter() {
		$cells = array( 'a,b', 'say "hi"', "line1\nline2", "cr\rhere", 'semi;colon', ' padded ', 'plain' );
		foreach ( array( ',', ';', "\t" ) as $delimiter ) {
			$output = $this->write(
				array(
					'delimiter' => $delimiter,
					'bom'       => false,
				),
				array( $cells )
			);
			$line   = substr( $output, 0, -2 );
			$this->assertSame( $cells, $this->parse( $line, $delimiter ), 'delimiter ' . bin2hex( $delimiter ) );
		}
	}

	public function test_quotes_only_the_cells_that_need_it() {
		$output = $this->write( array( 'bom' => false ), array( array( 'plain', 'a,b' ) ) );
		$this->assertSame( "plain,\"a,b\"\r\n", $output );
	}

	public function test_doubles_embedded_quotes() {
		$output = $this->write( array( 'bom' => false ), array( array( 'say "hi"' ) ) );
		$this->assertSame( "\"say \"\"hi\"\"\"\r\n", $output );
	}

	public function test_header_labels_follow_the_same_quoting() {
		$output = $this->write( array( 'bom' => false ), array(), array( 'Order, no', 'Total' ) );
		$this->assertSame( "\"Order, no\",Total\r\n", $output );
	}

	public function test_text_starting_with_a_formula_trigger_is_neutralised() {
		$cells  = array( '=1+1', '+1', '-cmd', '@SUM(A1)', "\tTAB", "\rCR" );
		$output = $this->write( array( 'bom' => false ), array( $cells ) );
		$this->assertSame(
			array( "'=1+1", "'+1", "'-cmd", "'@SUM(A1)", "'\tTAB", "'\rCR" ),
			$this->parse( substr( $output, 0, -2 ), ',' )
		);
	}

	public function test_numbers_are_never_guarded() {
		$output = $this->write( array( 'bom' => false ), array( array( -12.5, 12.5, 0, -3 ) ) );
		$this->assertSame( "-12.5,12.5,0,-3\r\n", $output );
	}

	public function test_null_is_empty_and_booleans_are_one_or_zero() {
		$output = $this->write( array( 'bom' => false ), array( array( null, true, false ) ) );
		$this->assertSame( ",1,0\r\n", $output );
	}

	public function test_bom_is_written_once_at_the_start_when_on() {
		$output = $this->write( array( 'bom' => true ), array( array( 'a' ), array( 'b' ) ), array( 'h' ) );
		$this->assertSame( self::BOM . "h\r\na\r\nb\r\n", $output );
		$this->assertSame( 1, substr_count( $output, self::BOM ) );
	}

	public function test_no_bom_when_off() {
		$output = $this->write( array( 'bom' => false ), array( array( 'a' ) ), array( 'h' ) );
		$this->assertSame( "h\r\na\r\n", $output );
	}

	public function test_bom_is_on_by_default() {
		$output = $this->write( array(), array( array( 'a' ) ), array( 'h' ) );
		$this->assertStringStartsWith( self::BOM, $output );
	}

	public function test_line_ending_can_be_lf() {
		$output = $this->write(
			array(
				'bom' => false,
				'eol' => "\n",
			),
			array( array( 'a', 'b' ) )
		);
		$this->assertSame( "a,b\n", $output );
	}

	public function test_non_scalar_cell_throws() {
		$this->expectException( InvalidArgumentException::class );
		$this->write( array( 'bom' => false ), array( array( array( 1 ) ) ) );
	}

	public function test_a_stream_that_cannot_take_the_write_throws() {
		$writer = new CsvWriter( array( 'bom' => false ) );
		$handle = fopen( 'php://memory', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$this->expectException( RuntimeException::class );
		try {
			$writer->write_row( $handle, array( 'a' ) );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- An in-memory stream, not a file.
		}
	}
}
