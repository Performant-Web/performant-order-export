<?php
/**
 * Deactivation, uninstall and "Keep data".
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\History;
use Performant\OrderExport\Lifecycle;
use Performant\OrderExport\Profiles;
use RuntimeException;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.EscapeOutput -- The tests throw to stop wp_die() and redirects, never to show anything.

/**
 * Covers Lifecycle (SPEC §10, CORE C12).
 */
class LifecycleTest extends WP_UnitTestCase {

	private const JOB = '0123456789abcdef0123456789abcdef';

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
		add_filter( 'wp_redirect', array( self::class, 'throw_redirect' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
		remove_filter( 'wp_redirect', array( self::class, 'throw_redirect' ) );
		$_POST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Replaces wp_die() with a throw whose code is the HTTP status.
	 *
	 * @param callable $default_handler Unused.
	 */
	public static function throw_die( $default_handler ): callable {
		return static function ( $message, $title = '', $args = array() ): void {
			throw new RuntimeException( (string) $message, (int) ( $args['response'] ?? 500 ) );
		};
	}

	/**
	 * Stops the handler at its redirect, before exit.
	 *
	 * @param string $location The redirect.
	 * @throws RuntimeException Always.
	 */
	public static function throw_redirect( $location ): string {
		throw new RuntimeException( (string) $location, 302 );
	}

	/**
	 * What this site stores: profiles, history, a running job, a transient, the prune event and a file.
	 *
	 * @return string The file's path.
	 */
	private function store_everything(): string {
		update_option( Profiles::OPTION, array( 'x' => array() ), false );
		update_option( History::OPTION, array(), false );
		update_option( 'perfexport_job_running', self::JOB, false );
		update_option(
			'perfexport_job_' . self::JOB,
			array(
				'status'  => 'running',
				'file_id' => '',
				'total'   => 10,
				'read'    => 0,
				'written' => 0,
				'rows'    => 0,
				'error'   => '',
				'updated' => time(),
			),
			false
		);
		set_transient( 'perfexport_selection_1', array( 1, 2 ), HOUR_IN_SECONDS );
		Files::schedule();
		$this->assertNull( Files::ensure_dir() );
		$path = (string) Files::path_for( Files::new_id() );
		file_put_contents( $path, Files::STUB . "a\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	/**
	 * The names of this site's options and transients that start with our prefix.
	 *
	 * @return string[]
	 */
	private function our_options(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%perfexport%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Post the Keep data form and return what stopped the handler: [ status, message or URL ].
	 *
	 * @param array<string, string> $form  The form fields.
	 * @param string|null           $nonce The nonce, or null for a valid one.
	 * @return array{0: int, 1: string}
	 */
	private function post_keep( array $form, ?string $nonce = null ): array {
		$_POST = $form + array( '_wpnonce' => $nonce ?? wp_create_nonce( Lifecycle::KEEP_ACTION ) );
		try {
			Lifecycle::handle_keep_data();
		} catch ( RuntimeException $e ) {
			return array( $e->getCode(), $e->getMessage() );
		}
		return array( 0, '' );
	}

	private function as_admin(): void {
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin->ID );
	}

	public function test_deactivation_stops_scheduled_work_cancels_the_running_job_and_keeps_data(): void {
		$path   = $this->store_everything();
		$has_as = function_exists( 'as_enqueue_async_action' );
		if ( $has_as ) {
			as_enqueue_async_action( ExportJob::HOOK, array( self::JOB ), ExportJob::GROUP );
		}

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( Files::PRUNE_HOOK ) );
		if ( $has_as ) {
			$this->assertFalse( as_has_scheduled_action( ExportJob::HOOK, null, ExportJob::GROUP ), 'No pending batch.' );
		}
		$status = ExportJob::status( self::JOB );
		$this->assertSame( 'cancelled', $status['status'] );
		$this->assertSame( 'Stopped because the plugin was deactivated.', $status['error'] );
		$this->assertNotFalse( get_option( Profiles::OPTION ) );
		$this->assertNotFalse( get_option( History::OPTION ) );
		$this->assertFileExists( $path );
		Lifecycle::uninstall_site();
	}

	public function test_uninstall_removes_every_option_transient_the_folder_and_the_event(): void {
		$this->store_everything();
		update_option( 'perfexport_added_later', 'x' );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->our_options() );
		$this->assertFalse( get_option( Profiles::OPTION ), 'The option cache is cleared too.' );
		$this->assertFalse( get_transient( 'perfexport_selection_1' ) );
		$this->assertDirectoryDoesNotExist( Files::dir() );
		$this->assertFalse( wp_next_scheduled( Files::PRUNE_HOOK ) );
	}

	/**
	 * An Excel export's working file next to the export file, as a running export leaves it.
	 *
	 * @return string The working file's path.
	 */
	private function store_rows_file(): string {
		$path = (string) Files::path_for( (string) Files::rows_id( Files::new_id( 'xlsx' ) ) );
		file_put_contents( $path, Files::STUB . "<row/>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	public function test_uninstall_with_keep_data_keeps_the_data_but_deletes_the_export_files(): void {
		$path = $this->store_everything();
		$rows = $this->store_rows_file();
		update_option( Lifecycle::KEEP_OPTION, '1', false );

		Lifecycle::uninstall();

		$this->assertNotFalse( get_option( Profiles::OPTION ) );
		$this->assertNotFalse( get_option( History::OPTION ) );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );
		$this->assertNotFalse( get_transient( 'perfexport_selection_1' ) );
		$this->assertNotFalse( wp_next_scheduled( Files::PRUNE_HOOK ) );
		$this->assertFileDoesNotExist( $path, 'Export files may hold personal data and nothing prunes them once the plugin is gone.' );
		$this->assertFileDoesNotExist( $rows );
		$this->assertDirectoryDoesNotExist( Files::dir() );
		delete_option( Lifecycle::KEEP_OPTION );
		Lifecycle::uninstall_site();
	}

	public function test_uninstall_on_multisite_follows_each_sites_choice_and_deletes_every_sites_files(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: the multisite PHPUnit run covers it.' );
		}
		$kept  = self::factory()->blog->create();
		$gone  = self::factory()->blog->create();
		$paths = array();
		foreach ( array( $kept, $gone ) as $site ) {
			switch_to_blog( $site );
			$paths[ $site ] = array( $this->store_everything(), $this->store_rows_file() );
			restore_current_blog();
		}
		switch_to_blog( $kept );
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		restore_current_blog();

		Lifecycle::uninstall();

		switch_to_blog( $kept );
		$this->assertNotFalse( get_option( Profiles::OPTION ), 'The site that ticked Keep data keeps its profiles.' );
		$this->assertNotFalse( get_option( History::OPTION ) );
		$this->assertFileDoesNotExist( $paths[ $kept ][0], 'Even the site that keeps its data loses its export files.' );
		$this->assertFileDoesNotExist( $paths[ $kept ][1] );
		delete_option( Lifecycle::KEEP_OPTION );
		Lifecycle::uninstall_site();
		restore_current_blog();
		switch_to_blog( $gone );
		$this->assertSame( array(), $this->our_options() );
		$this->assertFileDoesNotExist( $paths[ $gone ][0] );
		$this->assertFileDoesNotExist( $paths[ $gone ][1] );
		$this->assertDirectoryDoesNotExist( Files::dir() );
		restore_current_blog();
	}

	public function test_the_keep_data_handler_saves_and_clears_the_option(): void {
		$this->as_admin();

		$saved = $this->post_keep( array( 'keep_data' => '1' ) );
		$this->assertSame( 302, $saved[0] );
		$this->assertStringContainsString( 'perfexport_notice=keep_saved', $saved[1] );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );

		$this->post_keep( array() );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}

	public function test_the_keep_data_handler_refuses_a_bad_nonce_and_a_user_without_the_capability(): void {
		$this->as_admin();
		$this->assertSame( 403, $this->post_keep( array( 'keep_data' => '1' ), 'wrong' )[0] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post_keep( array( 'keep_data' => '1' ) )[0] );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}
}
