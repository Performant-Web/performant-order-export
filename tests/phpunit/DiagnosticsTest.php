<?php
/**
 * The Copy diagnostics block.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Admin\ExportScreen;
use Performant\OrderExport\Diagnostics;
use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\Profile;
use Performant\OrderExport\Profiles;
use WP_UnitTestCase;

/**
 * Covers Diagnostics and Admin\SupportView (SPEC F8, CORE C8).
 */
class DiagnosticsTest extends WP_UnitTestCase {

	private const JOB_ID = '0123456789abcdef0123456789abcdef';

	/**
	 * A temporary uploads folder, when a test uses one.
	 *
	 * @var string
	 */
	private string $uploads = '';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Files::ensure_dir();
	}

	public function tear_down() {
		delete_option( Profiles::OPTION );
		delete_option( 'perfexport_job_running' );
		delete_option( 'perfexport_job_' . self::JOB_ID );
		as_unschedule_all_actions( ExportJob::HOOK );
		remove_all_filters( 'upload_dir' );
		if ( '' !== $this->uploads ) {
			wp_delete_file( $this->uploads . '/' . Files::FOLDER );
			rmdir( $this->uploads ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Our temp folder.
		}
		Files::ensure_dir();
		$this->zip_class( 'ZipArchive' );
		unset( $_GET['view'] );
		parent::tear_down();
	}

	public function test_the_block_has_its_four_sections_and_the_main_facts(): void {
		$text = Diagnostics::text();

		foreach ( array( '### WordPress', '### Performant Order Export', '### Plugins', '### Problems' ) as $heading ) {
			$this->assertStringContainsString( $heading, $text );
		}
		$this->assertMatchesRegularExpression( '/^HPOS: (on|off)$/m', $text );
		$this->assertMatchesRegularExpression( '/^Profiles: 1$/m', $text );
		$this->assertMatchesRegularExpression( '/^Exports folder writable: yes$/m', $text );
		$this->assertMatchesRegularExpression( '/^Exports folder protected: yes$/m', $text );
		$this->assertStringContainsString( 'None found.', $text );
	}

	public function test_nothing_personal_appears(): void {
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => 'Secret Ledger',
					'columns' => array( 'order_number', 'billing_email', 'meta:_secret_meta_key' ),
				)
			)
		);
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();
		self::factory()->user->create( array( 'user_email' => 'jane@example.com' ) );

		$text = Diagnostics::text();

		$this->assertMatchesRegularExpression( '/^Profiles: 2$/m', $text );
		$this->assertStringContainsString( '3 columns, one row per order, CSV, personal columns: yes', $text );
		foreach ( array( 'buyer@example.com', 'jane@example.com', 'Secret Ledger', '_secret_meta_key', 'Bookkeeping' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
	}

	public function test_an_unwritable_folder_is_a_problem(): void {
		// A file where the folder should be: it can never be created.
		$this->uploads = get_temp_dir() . 'perfexport-diag-' . wp_generate_password( 8, false );
		mkdir( $this->uploads ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- A temp folder.
		touch( $this->uploads . '/' . Files::FOLDER ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- A temp file.
		$base = $this->uploads;
		add_filter( 'upload_dir', static fn( array $dirs ): array => array( 'basedir' => $base ) + $dirs );

		$this->assertProblem( 'cannot be written', 'order-export-folder-not-writable' );
	}

	public function test_a_folder_without_htaccess_is_a_problem(): void {
		wp_delete_file( Files::dir() . '/.htaccess' );

		$this->assertProblem( 'missing its .htaccess', 'order-export-folder-protection' );
	}

	public function test_an_overdue_batch_is_a_problem(): void {
		as_schedule_single_action( time() - 11 * MINUTE_IN_SECONDS, ExportJob::HOOK, array( self::JOB_ID ), ExportJob::GROUP );

		$this->assertProblem( 'Action Scheduler is not running', 'order-export-stuck' );
		$this->assertMatchesRegularExpression( '/^Pending batch actions: 1$/m', Diagnostics::text() );
	}

	public function test_a_pending_batch_due_now_is_no_problem(): void {
		as_schedule_single_action( time() - 60, ExportJob::HOOK, array( self::JOB_ID ), ExportJob::GROUP );

		$this->assertStringContainsString( 'None found.', Diagnostics::text() );
	}

	public function test_a_failed_job_is_a_problem_with_its_message(): void {
		update_option( 'perfexport_job_running', self::JOB_ID, false );
		$state = array(
			'status'   => 'failed',
			'total'    => 5,
			'written'  => 2,
			'rows'     => 2,
			'started'  => 1700000000,
			'finished' => 1700000060,
			'error'    => 'The export file could not be opened.',
			'user_id'  => 1,
		);
		update_option( 'perfexport_job_' . self::JOB_ID, $state, false );

		$this->assertProblem( 'The last export failed: The export file could not be opened.', 'order-export-failed' );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Last export orders: 2 written of 5', $text );
		$this->assertStringContainsString( 'Last export started: 2023-11-14 22:13:20 UTC', $text );
	}

	public function test_the_zip_extension_is_reported_as_present(): void {
		$this->assertMatchesRegularExpression( '/^PHP zip extension \(Excel export\): yes$/m', Diagnostics::text() );
	}

	public function test_a_missing_zip_extension_is_reported(): void {
		$this->zip_class( 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );

		$this->assertMatchesRegularExpression( '/^PHP zip extension \(Excel export\): no$/m', Diagnostics::text() );
	}

	public function test_each_profile_shows_its_format(): void {
		$this->save_profile( 'Ledger', 'xlsx' );
		$this->save_profile( 'Plain' );

		$text = Diagnostics::text();

		$this->assertMatchesRegularExpression( '/^Profile \d+: 1 columns, one row per order, Excel, personal columns: no$/m', $text );
		$this->assertMatchesRegularExpression( '/^Profile \d+: 1 columns, one row per order, CSV, personal columns: no$/m', $text );
	}

	public function test_an_excel_profile_without_zip_is_a_problem(): void {
		$this->save_profile( 'Ledger', 'xlsx' );
		$this->zip_class( 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );

		$this->assertProblem( 'A saved profile exports Excel, but PHP\'s zip extension (ZipArchive) is not installed', 'order-export-excel-zip-missing' );
		$this->assertStringContainsString( 'Fix: Ask your host to enable PHP\'s zip extension, or change the profile\'s format to CSV.', Diagnostics::text() );
	}

	public function test_a_csv_profile_without_zip_is_no_problem(): void {
		$this->save_profile( 'Plain' );
		$this->zip_class( 'Performant\\OrderExport\\Tests\\NoSuchZipArchive' );

		$text = Diagnostics::text();
		$this->assertStringContainsString( 'None found.', $text );
		$this->assertStringNotContainsString( 'exports Excel', $text );
	}

	/**
	 * Saves a one-column profile in the given file format.
	 *
	 * @param string $name   The profile's name.
	 * @param string $format `csv` or `xlsx`.
	 */
	private function save_profile( string $name, string $format = 'csv' ): void {
		Profiles::save(
			Profile::from_array(
				array(
					'name'    => $name,
					'columns' => array( 'order_number' ),
					'file'    => array( 'format' => $format ),
				)
			)
		);
	}

	/**
	 * Points the zip check at a class name, so a test can stand in for a missing extension.
	 *
	 * @param string $name The class name the check reads.
	 */
	private function zip_class( string $name ): void {
		$property = new \ReflectionProperty( Diagnostics::class, 'zip_class' );
		$property->setAccessible( true );
		$property->setValue( null, $name );
	}

	public function test_the_support_view_renders_the_block_for_an_administrator(): void {
		$admin = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin->ID );
		$_GET['view'] = 'support';

		ob_start();
		ExportScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<label for="perfexport-diagnostics">', $html );
		$this->assertStringContainsString( '<textarea id="perfexport-diagnostics"', $html );
		$this->assertStringContainsString( '### Problems', $html );
		$this->assertStringContainsString( 'id="perfexport-copy-diagnostics" hidden', $html );
	}

	public function test_the_support_view_refuses_a_subscriber(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_GET['view'] = 'support';

		$this->expectException( \WPDieException::class );
		ExportScreen::render();
	}

	/**
	 * The block names the problem with its fix and guide.
	 *
	 * @param string $cause Part of the cause.
	 * @param string $slug  The guide's slug.
	 */
	private function assertProblem( string $cause, string $slug ): void {
		$text = Diagnostics::text();
		$this->assertStringContainsString( $cause, $text );
		$this->assertMatchesRegularExpression( '/^Problem: .+ Fix: .+ Learn more: ' . preg_quote( Diagnostics::GUIDES . $slug, '/' ) . '$/m', $text );
		$this->assertStringNotContainsString( 'None found.', $text );
	}
}
