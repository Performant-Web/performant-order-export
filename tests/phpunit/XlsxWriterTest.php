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
use Performant\OrderExport\Files;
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

	/**
	 * Write a stubbed working file of rows and return its path.
	 *
	 * @param int $count Rows.
	 * @return string
	 */
	private function working_file( int $count ): string {
		$path   = wp_tempnam( 'perfexport-test-rows' );
		$writer = new XlsxWriter();
		$handle = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Test fixture.
		fwrite( $handle, Files::STUB ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Test fixture.
		for ( $i = 0; $i < $count; $i++ ) {
			$writer->write_row( $handle, array( 'n' . $i, $i, 1.5 ) );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Test fixture.
		return $path;
	}

	/**
	 * Entries in the temp dir made by wp_tempnam, sorted.
	 *
	 * @return array<int, string>
	 */
	private function temp_entries(): array {
		$found = glob( get_temp_dir() . 'perfexport-*' );
		$found = is_array( $found ) ? $found : array();
		sort( $found );
		return $found;
	}

	public function test_package_with_stub_holds_six_parts_and_rows(): void {
		$rows   = $this->working_file( 3 );
		$target = wp_tempnam( 'perfexport-test-target' );
		( new XlsxWriter() )->package( $rows, true, array( 'ID', '=SUM(A1)' ), $target, true );
		$bytes = (string) file_get_contents( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test.
		$this->assertStringStartsWith( Files::STUB . 'PK', $bytes );
		$zip_path = wp_tempnam( 'perfexport-test-zip' );
		file_put_contents( $zip_path, substr( $bytes, strlen( Files::STUB ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test.
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $zip_path ) );
		$this->assertSame( 6, $zip->count() );
		$sheet  = (string) $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		$styles = (string) $zip->getFromName( 'xl/styles.xml' );
		$zip->close();
		foreach ( array( $sheet, $styles ) as $xml ) {
			$dom = new \DOMDocument();
			$this->assertTrue( $dom->loadXML( $xml ) );
		}
		$this->assertSame( 4, substr_count( $sheet, '<row ' ) );
		$this->assertStringContainsString( '<row r="1"><c r="A1" t="inlineStr"><is><t xml:space="preserve">ID</t></is></c><c r="B1" t="inlineStr"><is><t xml:space="preserve">=SUM(A1)</t></is></c></row><row r="2">', $sheet );
		$this->assertStringContainsString( '<row r="4">', $sheet );
		$this->assertStringNotContainsString( '<?php', $sheet );
		wp_delete_file( $rows );
		wp_delete_file( $target );
		wp_delete_file( $zip_path );
	}

	public function test_package_without_stub_starts_with_pk(): void {
		$rows   = $this->working_file( 1 );
		$target = wp_tempnam( 'perfexport-test-target' );
		( new XlsxWriter() )->package( $rows, true, array( 'A' ), $target, false );
		$this->assertStringStartsWith( 'PK', (string) file_get_contents( $target ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test.
		wp_delete_file( $rows );
		wp_delete_file( $target );
	}

	public function test_package_leaves_no_temporary_files(): void {
		$rows   = $this->working_file( 2 );
		$target = wp_tempnam( 'perfexport-test-target' );
		$before = $this->temp_entries();
		( new XlsxWriter() )->package( $rows, true, array( 'A' ), $target, true );
		$this->assertSame( $before, $this->temp_entries() );
		wp_delete_file( $rows );
		wp_delete_file( $target );
	}

	public function test_unwritable_target_throws_and_leaves_nothing(): void {
		$rows   = $this->working_file( 2 );
		$target = get_temp_dir() . 'perfexport-no-such-dir/out.xlsx';
		$before = $this->temp_entries();
		try {
			( new XlsxWriter() )->package( $rows, true, array( 'A' ), $target, true );
			$this->fail( 'Expected a RuntimeException.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Could not build the Excel file.', $e->getMessage() );
		}
		$this->assertFileDoesNotExist( $target );
		$this->assertSame( $before, $this->temp_entries() );
		wp_delete_file( $rows );
	}

	/**
	 * A failure after the target is opened must delete it: the target is opened in copy_out(), after the zip is built.
	 */
	public function test_a_write_failure_after_the_target_is_opened_deletes_it(): void {
		$rows   = $this->working_file( 2 );
		$target = 'perfexport-fail://out.xlsx';
		$before = $this->temp_entries();
		FailAfterOpenStream::reset();
		stream_wrapper_register( 'perfexport-fail', FailAfterOpenStream::class );
		try {
			( new XlsxWriter() )->package( $rows, true, array( 'A' ), $target, true );
			$this->fail( 'Expected a RuntimeException.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Could not build the Excel file.', $e->getMessage() );
			$this->assertContains( $target, FailAfterOpenStream::$opened, 'The target must have been opened.' );
			$this->assertFalse( file_exists( $target ) );
		} finally {
			stream_wrapper_unregister( 'perfexport-fail' );
		}
		$this->assertSame( $before, $this->temp_entries() );
		wp_delete_file( $rows );
	}

	public function test_missing_zip_class_is_reported(): void {
		$property = new \ReflectionProperty( XlsxWriter::class, 'zip_class' );
		$property->setAccessible( true );
		$property->setValue( null, 'Perfexport_No_Such_Zip' );
		try {
			$this->assertFalse( XlsxWriter::available() );
			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( "Excel export needs PHP's zip extension (ZipArchive)." );
			( new XlsxWriter() )->package( '/none', false, array(), '/none', false );
		} finally {
			$property->setValue( null, 'ZipArchive' );
		}
	}

	public function test_packaging_memory_is_constant(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'memory_reset_peak_usage() needs PHP 8.2.' );
		}
		$peak = array();
		foreach ( array( 200, 20000 ) as $count ) {
			$rows   = $this->working_file( $count );
			$target = wp_tempnam( 'perfexport-test-target' );
			memory_reset_peak_usage();
			( new XlsxWriter() )->package( $rows, true, array( 'A', 'B', 'C' ), $target, true );
			$peak[ $count ] = memory_get_peak_usage( true );
			wp_delete_file( $rows );
			wp_delete_file( $target );
		}
		$this->assertLessThanOrEqual( 1.1 * $peak[200], $peak[20000], sprintf( '200: %d, 20000: %d', $peak[200], $peak[20000] ) );
	}
}
