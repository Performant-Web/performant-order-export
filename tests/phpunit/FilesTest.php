<?php
/**
 * Files against the test site's uploads folder.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Files;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The tests read and write our own test files directly.

/**
 * Covers Files (SPEC Must never 4, §7, Decision 4).
 */
class FilesTest extends WP_UnitTestCase {

	private const NAME_PATTERN = '/^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}\.csv\.php$/';

	public function set_up(): void {
		parent::set_up();
		$this->remove_dir();
	}

	public function tear_down(): void {
		$this->remove_dir();
		wp_clear_scheduled_hook( Files::PRUNE_HOOK );
		parent::tear_down();
	}

	private function remove_dir(): void {
		$dir = Files::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( is_file( $dir . '/' . $name ) ) {
				unlink( $dir . '/' . $name );
			}
		}
		rmdir( $dir );
	}

	/**
	 * Write a file in the folder with the given modification time.
	 *
	 * @param string $name  File name.
	 * @param int    $mtime Modification time.
	 */
	private function touch_file( string $name, int $mtime ): string {
		Files::ensure_dir();
		$path = Files::dir() . '/' . $name;
		file_put_contents( $path, 'x' );
		touch( $path, $mtime );
		clearstatcache();
		return $path;
	}

	public function test_the_folder_is_created_with_its_deny_rules() {
		$this->assertNull( Files::ensure_dir() );
		$dir = Files::dir();
		$this->assertStringEndsWith( '/uploads/performant-order-export', $dir );
		$this->assertSame( "<?php // Silence is golden.\n", file_get_contents( $dir . '/index.php' ) );
		$htaccess = (string) file_get_contents( $dir . '/.htaccess' );
		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
		$this->assertStringContainsString( '<IfModule mod_authz_core.c>', $htaccess );
		$this->assertTrue( Files::is_protected() );
	}

	public function test_is_protected_is_false_without_the_htaccess() {
		Files::ensure_dir();
		unlink( Files::dir() . '/.htaccess' );
		$this->assertFalse( Files::is_protected() );
	}

	public function test_the_totals_working_file_is_named_after_the_export_file_and_pruned() {
		$id     = Files::new_id();
		$totals = Files::totals_id( $id );
		$this->assertMatchesRegularExpression( '/^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}\.totals\.php$/', (string) $totals );
		$this->assertNotNull( Files::path_for( (string) $totals ) );
		$this->assertNull( Files::totals_id( 'nope.csv.php' ) );
		$path = $this->touch_file( (string) $totals, time() - 2 * DAY_IN_SECONDS );
		$this->assertSame( 1, Files::prune() );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_names_are_random_and_match_the_pattern() {
		$first  = Files::new_id();
		$second = Files::new_id();
		$this->assertNotSame( $first, $second );
		$this->assertMatchesRegularExpression( self::NAME_PATTERN, $first );
		$this->assertMatchesRegularExpression( self::NAME_PATTERN, $second );
	}

	public function test_a_file_starts_with_the_exit_stub_and_schedules_the_clean_up() {
		$id     = Files::new_id();
		$handle = Files::open( $id );
		$this->assertIsResource( $handle );
		fwrite( $handle, "a,b\n" );
		fclose( $handle );
		$this->assertSame( "<?php exit; ?>\na,b\n", file_get_contents( Files::path_for( $id ) ) );
		$this->assertNotFalse( wp_next_scheduled( Files::PRUNE_HOOK ) );
	}

	public function test_path_for_refuses_names_that_are_not_ours() {
		$id = Files::new_id();
		$this->assertSame( Files::dir() . '/' . $id, Files::path_for( $id ) );
		$this->assertNull( Files::path_for( '../wp-config.php' ) );
		$this->assertNull( Files::path_for( '../' . $id ) );
		$this->assertNull( Files::path_for( '/tmp/' . $id ) );
		$this->assertNull( Files::path_for( 'other/' . $id ) );
		$this->assertNull( Files::path_for( 'export-2026-01-01-abc.csv.php' ) );
		$this->assertNull( Files::path_for( $id . "\n" ) );
		$this->assertNull( Files::path_for( 'index.php' ) );
	}

	public function test_prune_deletes_only_our_expired_files() {
		$now   = time();
		$old   = $this->touch_file( 'export-2026-01-01-' . str_repeat( 'a', 32 ) . '.csv.php', $now - 25 * HOUR_IN_SECONDS );
		$fresh = $this->touch_file( 'export-2026-01-02-' . str_repeat( 'b', 32 ) . '.csv.php', $now - 23 * HOUR_IN_SECONDS );
		$other = $this->touch_file( 'notes.txt', $now - 25 * HOUR_IN_SECONDS );

		$this->assertSame( 1, Files::prune( $now ) );
		clearstatcache();
		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $fresh );
		$this->assertFileExists( $other );
		$this->assertFileExists( Files::dir() . '/.htaccess' );
		$this->assertFileExists( Files::dir() . '/index.php' );
	}

	public function test_the_cron_event_runs_prune() {
		$this->assertNotFalse( has_action( Files::PRUNE_HOOK, array( Files::class, 'prune_expired' ) ) );
	}

	public function test_an_unwritable_folder_returns_an_error() {
		// Point uploads below a regular file: no one, not even root, can create a folder there.
		$blocker = get_temp_dir() . 'perfexport-blocker-' . wp_generate_password( 8, false );
		file_put_contents( $blocker, '' );
		$filter = static function ( array $uploads ) use ( $blocker ): array {
			$uploads['basedir'] = $blocker . '/uploads';
			return $uploads;
		};
		add_filter( 'upload_dir', $filter );

		$result = Files::open( Files::new_id() );

		remove_filter( 'upload_dir', $filter );
		unlink( $blocker );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfexport_files_unwritable', $result->get_error_code() );
		$this->assertStringContainsString( $blocker . '/uploads/performant-order-export', $result->get_error_message() );
		$this->assertStringContainsString( 'Make wp-content/uploads writable by the web server', $result->get_error_message() );
	}

	public function test_xlsx_ids_and_their_working_files() {
		$xlsx = Files::new_id( 'xlsx' );
		$this->assertMatchesRegularExpression( '/^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}\.xlsx\.php$/', $xlsx );
		$base = substr( $xlsx, 0, -strlen( '.xlsx.php' ) );
		$this->assertSame( $base . '.rows.php', Files::rows_id( $xlsx ) );
		$this->assertSame( $base . '.totals.php', Files::totals_id( $xlsx ) );

		$csv = Files::new_id();
		$this->assertNull( Files::rows_id( $csv ) );
		$this->assertNotNull( Files::totals_id( $csv ) );
		$this->assertNull( Files::rows_id( 'nope.xlsx.php' ) );
		$this->assertNull( Files::totals_id( 'nope.xlsx.php' ) );
	}

	public function test_path_for_refuses_xlsx_without_php_and_zip() {
		$hex = str_repeat( 'a', 32 );
		$this->assertNull( Files::path_for( "export-2026-01-01-$hex.xlsx" ) );
		$this->assertNull( Files::path_for( "export-2026-01-01-$hex.zip.php" ) );
		$this->assertNotNull( Files::path_for( "export-2026-01-01-$hex.xlsx.php" ) );
	}

	public function test_prune_deletes_old_xlsx_and_rows_files_and_keeps_recent_ones() {
		$now  = time();
		$old  = array(
			$this->touch_file( 'export-2026-01-01-' . str_repeat( 'a', 32 ) . '.xlsx.php', $now - 25 * HOUR_IN_SECONDS ),
			$this->touch_file( 'export-2026-01-01-' . str_repeat( 'a', 32 ) . '.rows.php', $now - 25 * HOUR_IN_SECONDS ),
		);
		$kept = array(
			$this->touch_file( 'export-2026-01-02-' . str_repeat( 'b', 32 ) . '.xlsx.php', $now - HOUR_IN_SECONDS ),
			$this->touch_file( 'export-2026-01-02-' . str_repeat( 'b', 32 ) . '.rows.php', $now - HOUR_IN_SECONDS ),
		);

		$this->assertSame( 2, Files::prune( $now ) );
		clearstatcache();
		foreach ( $old as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		foreach ( $kept as $path ) {
			$this->assertFileExists( $path );
		}
	}
}
