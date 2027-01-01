<?php
/**
 * Packages a finished sheet into an .xlsx file with ZipArchive (SPEC §7, Decision 10).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use RuntimeException;

/**
 * Streams the header row, the working file's rows and the fixed parts into a zip, in constant memory.
 */
final class XlsxPackage {

	private const FAILED     = 'Could not build the Excel file.';
	private const SHEET_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
		. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

	/**
	 * The zip class to use (XlsxWriter's, which a test can point at a missing class).
	 *
	 * @var string
	 */
	private string $zip_class;

	/**
	 * Set the zip class.
	 *
	 * @param string $zip_class A ZipArchive-compatible class.
	 */
	public function __construct( string $zip_class = 'ZipArchive' ) {
		$this->zip_class = $zip_class;
	}

	/**
	 * Package the header row and the working file's rows into an .xlsx at $target.
	 * The zip is built outside the exports folder, then streamed into the target.
	 *
	 * @param string $rows_path   Working file of <row> elements.
	 * @param bool   $rows_stub   Whether its first line is Files::STUB, to skip.
	 * @param string $header_row Row 1's XML.
	 * @param string $target      Where the workbook goes.
	 * @param bool   $target_stub Whether to write Files::STUB first.
	 * @throws \Throwable A RuntimeException when the workbook cannot be built; others are wrapped in one.
	 */
	public function package( string $rows_path, bool $rows_stub, string $header_row, string $target, bool $target_stub ): void {
		$sheet = (string) wp_tempnam( 'perfexport-sheet' );
		$zip   = (string) wp_tempnam( 'perfexport-zip' );
		try {
			$this->build_sheet( $sheet, $rows_path, $rows_stub, $header_row );
			$this->build_zip( $zip, $sheet );
			$this->copy_out( $zip, $target, $target_stub );
		} catch ( \Throwable $e ) {
			// $target is always a file this export created (Files::new_id() or the CLI's xb open), so deleting it is safe.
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
	 * @param string $sheet      Temporary file to write.
	 * @param string $rows_path  Working file.
	 * @param bool   $rows_stub  Whether to skip its first line.
	 * @param string $header_row Row 1's XML.
	 * @throws RuntimeException On any failed read or write.
	 */
	private function build_sheet( string $sheet, string $rows_path, bool $rows_stub, string $header_row ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Streams a large working file; WP_Filesystem cannot stream.
		$out = @fopen( $sheet, 'wb' );
		$in  = @fopen( $rows_path, 'rb' );
		try {
			if ( ! $out || ! $in || ( $rows_stub && false === fgets( $in ) ) ) {
				throw new RuntimeException( esc_html( self::FAILED ) );
			}
			$this->put( $out, self::SHEET_HEAD . $header_row );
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
		$class = $this->zip_class;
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
	 * Write the whole string or fail: a short or refused write means the file is incomplete.
	 *
	 * @param resource $handle The stream.
	 * @param string   $data   What to write.
	 * @throws RuntimeException When the stream refuses or takes only part of the data.
	 */
	private function put( $handle, string $data ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Streams into an open handle (WP_Filesystem cannot); a refused write is reported by the exception below.
		$written = @fwrite( $handle, $data );
		if ( false === $written || $written < strlen( $data ) ) {
			throw new RuntimeException( 'Could not write the export file' );
		}
	}
}
