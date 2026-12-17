<?php
/**
 * The past exports list.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Files;
use Performant\OrderExport\History;
use WP_UnitTestCase;

/**
 * Covers History (SPEC F6, §7).
 */
class HistoryTest extends WP_UnitTestCase {

	/**
	 * Files made by a test, deleted at tear-down.
	 *
	 * @var string[]
	 */
	private array $files = array();

	public function tear_down() {
		foreach ( $this->files as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
		delete_option( History::OPTION );
		parent::tear_down();
	}

	/**
	 * A file in the exports folder, and an entry for it finished at $finished.
	 *
	 * @param int $finished When it finished.
	 * @return array<string, mixed>
	 */
	private function entry( int $finished ): array {
		$this->assertNull( Files::ensure_dir() );
		$id   = Files::new_id();
		$path = (string) Files::path_for( $id );
		file_put_contents( $path, Files::STUB . "a,b\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $path;
		return array(
			'file_id'      => $id,
			'profile_id'   => 'bookkeeping',
			'profile_name' => 'Bookkeeping',
			'started'      => $finished - 5,
			'finished'     => $finished,
			'orders'       => 3,
			'rows'         => 4,
			'bytes'        => 4,
			'user_id'      => 1,
		);
	}

	public function test_eleven_entries_keep_the_ten_newest_and_delete_the_oldest_file(): void {
		$entries = array();
		// Recorded out of order: the list is sorted by finished, not by when record() ran.
		foreach ( array( 5, 1, 9, 3, 7, 2, 11, 4, 8, 6, 10 ) as $minute ) {
			$entries[ $minute ] = $this->entry( 1000000 + $minute * 60 );
			History::record( $entries[ $minute ] );
		}
		$kept = History::all();

		$this->assertCount( 10, $kept );
		$this->assertSame( range( 11, 2 ), array_map( static fn( array $e ): int => (int) ( ( $e['finished'] - 1000000 ) / 60 ), $kept ), 'Newest first.' );
		$this->assertFileDoesNotExist( (string) Files::path_for( $entries[1]['file_id'] ), 'The file that fell off is deleted.' );
		$this->assertFileExists( (string) Files::path_for( $entries[2]['file_id'] ) );
	}

	public function test_the_option_is_not_autoloaded(): void {
		History::record( $this->entry( time() ) );
		$autoload = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", History::OPTION ) );

		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_delete_removes_the_entry_and_its_file_and_refuses_an_unknown_id(): void {
		$first  = $this->entry( 100 );
		$second = $this->entry( 200 );
		History::record( $first );
		History::record( $second );

		$this->assertTrue( History::delete( $first['file_id'] ) );
		$this->assertSame( array( $second['file_id'] ), array_column( History::all(), 'file_id' ) );
		$this->assertFileDoesNotExist( (string) Files::path_for( $first['file_id'] ) );
		$this->assertFalse( History::delete( $first['file_id'] ), 'Already deleted.' );
		$this->assertFalse( History::delete( 'nope' ) );
	}
}
