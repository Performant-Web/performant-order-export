<?php
/**
 * A stream wrapper whose target opens and accepts writes, then fails to flush.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

/**
 * Lets XlsxWriterTest fail a packaging step after the target file exists (a test seam; no production code).
 */
class FailAfterOpenStream {

	/**
	 * Paths opened for writing.
	 *
	 * @var array<int, string>
	 */
	public static array $opened = array();

	/**
	 * Contents of the paths still present, keyed by path.
	 *
	 * @var array<string, string>
	 */
	public static array $files = array();

	/**
	 * The stream's context, set by PHP when a wrapper is used with a context.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * Path of this stream.
	 *
	 * @var string
	 */
	private string $path = '';

	/**
	 * Clear the recorded state before a test.
	 */
	public static function reset(): void {
		self::$opened = array();
		self::$files  = array();
	}

	/**
	 * Create the entry and remember the path.
	 *
	 * @param string $path    The URL.
	 * @param string $mode    The fopen mode.
	 * @param int    $options Unused.
	 * @param string $opened  Unused.
	 * @return bool
	 */
	public function stream_open( string $path, string $mode, int $options, &$opened ): bool {
		$this->path           = $path;
		self::$opened[]       = $path;
		self::$files[ $path ] = '';
		return true;
	}

	/**
	 * Keep what is written.
	 *
	 * @param string $data The bytes.
	 * @return int
	 */
	public function stream_write( string $data ): int {
		self::$files[ $this->path ] .= $data;
		return strlen( $data );
	}

	/**
	 * Refuse the flush, so the packager's fflush() fails after the target is open.
	 *
	 * @return bool
	 */
	public function stream_flush(): bool {
		return false;
	}

	/**
	 * Report whether the entry exists.
	 *
	 * @param string $path The URL.
	 * @return array<string, int>|false
	 */
	public function url_stat( string $path ) {
		return isset( self::$files[ $path ] ) ? array() : false;
	}

	/**
	 * Remove the entry.
	 *
	 * @param string $path The URL.
	 * @return bool
	 */
	public function unlink( string $path ): bool {
		unset( self::$files[ $path ] );
		return true;
	}
}
