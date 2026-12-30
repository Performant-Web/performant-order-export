<?php
/**
 * XlsxWriter against an in-memory stream.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use OverflowException;
use Performant\OrderExport\XlsxWriter;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers XlsxWriter (SPEC §7, Decision 10, Must never 5).
 */
class XlsxWriterTest extends WP_UnitTestCase {

	/**
	 * Write rows with a writer and return the XML.
	 *
	 * @param array<int, array<int, mixed>> $rows   Rows of cells.
	 * @param int                           $resume Rows already written.
	 * @return string
	 */
	private function write( array $rows, int $resume = 0 ): string {
		$writer = new XlsxWriter( $resume );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		foreach ( $rows as $cells ) {
			$writer->write_row( $handle, $cells );
		}
		rewind( $handle );
		$output = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- An in-memory stream, not a file.
		return (string) $output;
	}

	/**
	 * Numbers, booleans and nulls.
	 */
	public function test_numbers_bools_and_nulls(): void {
		$this->assertSame(
			'<row r="2"><c r="A2"><v>7</v></c><c r="B2"><v>-12.5</v></c><c r="C2"><v>0.1</v></c><c r="D2"><v>1234567.89</v></c><c r="E2"><v>1</v></c><c r="F2"><v>0</v></c><c r="H2"><v>3</v></c></row>',
			$this->write( array( array( 7, -12.5, 0.1, 1234567.89, true, false, null, 3 ) ) )
		);
	}

	/**
	 * Floats never use an exponent; NAN and INF write no cell.
	 */
	public function test_float_notation_and_non_finite(): void {
		$this->assertSame(
			'<row r="2"><c r="A2"><v>0.00000001</v></c><c r="B2"><v>100000000000000000000</v></c></row>',
			$this->write( array( array( 1.0E-8, 1.0E+20, NAN, INF ) ) )
		);
	}

	/**
	 * A date is an Excel serial from its wall-clock fields, with the date style.
	 */
	public function test_date_serial(): void {
		$xml = $this->write( array( array( new DateTimeImmutable( '2026-03-31 14:30:00', new \DateTimeZone( 'America/New_York' ) ) ) ) );
		$this->assertMatchesRegularExpression( '/^<row r="2"><c r="A2" s="1"><v>46112\.604166666\d*<\/v><\/c><\/row>$/', $xml );
	}

	/**
	 * Strings are inline, escaped and cleaned.
	 */
	public function test_string_escaping_and_cleaning(): void {
		$this->assertSame(
			'<row r="2"><c r="A2" t="inlineStr"><is><t xml:space="preserve">&amp; &lt; &gt; &quot; &apos;</t></is></c></row>',
			$this->write( array( array( '& < > " \'' ) ) )
		);
		$this->assertStringContainsString( '>ab<', $this->write( array( array( "a\x01\x08b" ) ) ) );
		$this->assertStringContainsString( ">a\tb\nc<", str_replace( "\r", '', $this->write( array( array( "a\tb\nc" ) ) ) ) );
		$this->assertStringContainsString( '>a?b<', $this->write( array( array( "a\xFFb" ) ) ) );
		$long = $this->write( array( array( str_repeat( 'x', 40000 ) ) ) );
		$this->assertSame( 32767, substr_count( str_replace( 'xml:space', '', $long ), 'x' ) );
	}

	/**
	 * Column letters.
	 */
	public function test_column_letters(): void {
		$cells = array_fill( 0, 16384, 1 );
		$xml   = $this->write( array( $cells ) );
		foreach ( array( 'A2', 'Z2', 'AA2', 'ZZ2', 'AAA2', 'XFD2' ) as $ref ) {
			$this->assertStringContainsString( '<c r="' . $ref . '">', $xml );
		}
		$this->expectException( InvalidArgumentException::class );
		$this->write( array( array_fill( 0, 16385, 1 ) ) );
	}

	/**
	 * The last sheet row.
	 */
	public function test_row_limit(): void {
		$writer = new XlsxWriter( 1048574 );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$writer->write_row( $handle, array( 'a' ) );
		rewind( $handle );
		$this->assertStringContainsString( '<row r="1048576">', (string) stream_get_contents( $handle ) );
		$this->expectException( OverflowException::class );
		$this->expectExceptionMessage( 'Excel sheets hold at most 1,048,576 rows.' );
		$writer->write_row( $handle, array( 'b' ) );
	}

	/**
	 * Formula-looking text stays text.
	 */
	public function test_formula_text_is_inline_string(): void {
		$xml = $this->write( array( array( '=HYPERLINK("x")', '+1', '@a', '-5+cmd' ) ) );
		$this->assertStringContainsString( 'preserve">=HYPERLINK(&quot;x&quot;)</t>', $xml );
		$this->assertStringContainsString( 'preserve">+1</t>', $xml );
		$this->assertStringContainsString( 'preserve">@a</t>', $xml );
		$this->assertStringContainsString( 'preserve">-5+cmd</t>', $xml );
		$this->assertStringNotContainsString( '<f', $xml );
	}

	/**
	 * Resuming, counting, bad cells and bad streams.
	 */
	public function test_resume_count_and_errors(): void {
		$this->assertStringStartsWith( '<row r="5">', $this->write( array( array( 1 ) ), 3 ) );
		$writer = new XlsxWriter( 3 );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$writer->write_row( $handle, array( 1 ) );
		$this->assertSame( 4, $writer->rows() );
		try {
			$writer->write_row( $handle, array( array( 1 ) ) );
			$this->fail( 'An array cell must throw.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertSame( 4, $writer->rows() );
		}
		$read_only = fopen( 'php://memory', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory stream, not a file.
		$this->expectException( RuntimeException::class );
		$writer->write_row( $read_only, array( 'x' ) );
	}
}
