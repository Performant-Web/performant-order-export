<?php
/**
 * The authenticated download handler against the test site.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

use Performant\OrderExport\Download;
use Performant\OrderExport\Files;
use RuntimeException;
use WP_User;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput -- The tests write our own files and read the handler's output back.

/**
 * Covers Download (SPEC Must never 4, §7, §9: the download handler refuses a wrong nonce, a wrong user
 * and a guessed name).
 */
class DownloadTest extends WP_UnitTestCase {

	private const BODY = "a,b\n1,2\n";

	public function set_up(): void {
		parent::set_up();
		add_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
	}

	public function tear_down(): void {
		remove_filter( 'wp_die_handler', array( self::class, 'throw_die' ) );
		// Every export file is older than this, so the clean-up removes them all.
		Files::prune( time() + 10 * DAY_IN_SECONDS );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The wp_die_handler filter: replaces wp_die() with one that throws, so the test can read the refusal.
	 * The exception's code is the HTTP status.
	 *
	 * @param callable $default_handler WordPress's own handler, unused.
	 */
	public static function throw_die( $default_handler ): callable {
		return static function ( $message, $title = '', $args = array() ): void {
			throw new RuntimeException( (string) $message, (int) ( $args['response'] ?? 500 ) );
		};
	}

	/**
	 * An administrator who may manage WooCommerce.
	 */
	private function capable_user(): WP_User {
		$id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user = new WP_User( $id );
		$user->add_cap( 'manage_woocommerce' );
		return $user;
	}

	/**
	 * Write an export file the way the export does: the stub, then the body.
	 *
	 * @param string $body The CSV text.
	 */
	private function make_export( string $body = self::BODY ): string {
		$id     = Files::new_id();
		$handle = Files::open( $id );
		$this->assertIsResource( $handle );
		fwrite( $handle, $body );
		fclose( $handle );
		return $id;
	}

	/**
	 * Run the handler as a user and report what it did: the status and the body, or the refusal.
	 *
	 * @param string $file_id The file's name.
	 * @param string $nonce   The nonce to send.
	 * @return array{0: int, 1: string} The status code and the body.
	 */
	private function request( string $file_id, string $nonce ): array {
		ob_start();
		try {
			Download::respond( $file_id, $nonce );
			return array( 200, (string) ob_get_clean() );
		} catch ( RuntimeException $refusal ) {
			ob_end_clean();
			return array( $refusal->getCode(), $refusal->getMessage() );
		}
	}

	public function test_capable_user_gets_the_body_without_the_stub(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$id = $this->make_export();

		[ $status, $body ] = $this->request( $id, wp_create_nonce( 'perfexport_download_' . $id ) );

		$this->assertSame( 200, $status );
		$this->assertSame( self::BODY, $body );
	}

	public function test_headers_describe_a_csv_attachment(): void {
		$headers = Download::headers();

		$this->assertContains( 'Content-Type: text/csv; charset=utf-8', $headers );
		$this->assertContains( 'X-Content-Type-Options: nosniff', $headers );
		$this->assertContains( 'Cache-Control: private, no-store', $headers );
		$disposition = implode( '', preg_grep( '/^Content-Disposition: /', $headers ) );
		$this->assertMatchesRegularExpression(
			'/^Content-Disposition: attachment; filename="orders-[a-z0-9-]+-\d{4}-\d{2}-\d{2}-\d{6}\.csv"$/',
			$disposition
		);
	}

	public function test_url_carries_the_action_the_file_and_a_nonce_that_works(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$id  = $this->make_export();
		$url = Download::url( $id );

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertStringEndsWith( 'admin-post.php', (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$this->assertSame( 'perfexport_download', $query['action'] );
		$this->assertSame( $id, $query['file'] );
		[ $status ] = $this->request( $id, $query['_wpnonce'] );
		$this->assertSame( 200, $status );
	}

	public function test_handler_is_hooked_to_admin_post(): void {
		$this->assertNotFalse( has_action( 'admin_post_perfexport_download', array( Download::class, 'handle' ) ) );
	}

	public function test_wrong_nonce_is_refused_with_403(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$id = $this->make_export();

		[ $status ] = $this->request( $id, 'not-a-nonce' );

		$this->assertSame( 403, $status );
	}

	public function test_nonce_made_for_another_file_is_refused_with_403(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$id    = $this->make_export();
		$other = $this->make_export();

		[ $status ] = $this->request( $id, wp_create_nonce( 'perfexport_download_' . $other ) );

		$this->assertSame( 403, $status );
	}

	public function test_another_users_nonce_is_refused_with_403(): void {
		$owner = $this->capable_user();
		$other = $this->capable_user();
		$id    = $this->make_export();
		wp_set_current_user( $owner->ID );
		$nonce = wp_create_nonce( 'perfexport_download_' . $id );

		wp_set_current_user( $other->ID );
		[ $status ] = $this->request( $id, $nonce );

		$this->assertSame( 403, $status );
	}

	public function test_subscriber_is_refused_with_403(): void {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $id );
		$file = $this->make_export();

		[ $status ] = $this->request( $file, wp_create_nonce( 'perfexport_download_' . $file ) );

		$this->assertSame( 403, $status );
	}

	public function test_logged_out_visitor_is_refused_with_403(): void {
		wp_set_current_user( 0 );
		$file = $this->make_export();

		[ $status ] = $this->request( $file, wp_create_nonce( 'perfexport_download_' . $file ) );

		$this->assertSame( 403, $status );
	}

	public function test_guessed_name_is_refused_with_404(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$guess = 'export-2026-12-17-' . str_repeat( 'a', 32 ) . '.csv.php';

		[ $status, $message ] = $this->request( $guess, wp_create_nonce( 'perfexport_download_' . $guess ) );

		$this->assertSame( 404, $status );
		$this->assertStringContainsString( 'Exports are kept for 24 hours.', $message );
	}

	public function test_malformed_name_is_refused_with_404(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$bad = '../wp-config.php';

		[ $status ] = $this->request( $bad, wp_create_nonce( 'perfexport_download_' . $bad ) );

		$this->assertSame( 404, $status );
	}

	public function test_expired_file_is_refused_with_404_and_the_expiry_message(): void {
		$user = $this->capable_user();
		wp_set_current_user( $user->ID );
		$id   = $this->make_export();
		$path = Files::path_for( $id );
		touch( $path, time() - 2 * DAY_IN_SECONDS );
		clearstatcache();

		[ $status, $message ] = $this->request( $id, wp_create_nonce( 'perfexport_download_' . $id ) );

		$this->assertSame( 404, $status );
		$this->assertSame(
			'This export has expired or was deleted. Exports are kept for 24 hours.',
			$message
		);
	}

	public function test_headers_for_an_excel_file(): void {
		$headers = Download::headers( Files::new_id( 'xlsx' ) );

		$this->assertContains( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $headers );
		$this->assertMatchesRegularExpression(
			'/filename="orders-[a-z0-9-]+-\d{4}-\d{2}-\d{2}-\d{6}\.xlsx"/',
			implode( '', preg_grep( '/^Content-Disposition: /', $headers ) )
		);
	}

	public function test_an_excel_file_is_streamed_after_the_stub(): void {
		wp_set_current_user( $this->capable_user()->ID );
		$id     = Files::new_id( 'xlsx' );
		$handle = Files::open( $id );
		$this->assertIsResource( $handle );
		fwrite( $handle, "PK\x03\x04zipbytes" );
		fclose( $handle );

		[ $status, $body ] = $this->request( $id, wp_create_nonce( 'perfexport_download_' . $id ) );

		$this->assertSame( 200, $status );
		$this->assertSame( "PK\x03\x04zipbytes", $body );
	}

	public function test_a_rows_working_file_is_never_served(): void {
		wp_set_current_user( $this->capable_user()->ID );
		$xlsx = Files::new_id( 'xlsx' );
		$rows = (string) Files::rows_id( $xlsx );
		$this->assertIsResource( Files::open( $rows ) );

		[ $status, $message ] = $this->request( $rows, wp_create_nonce( 'perfexport_download_' . $rows ) );

		$this->assertSame( 404, $status );
		$this->assertSame( 'This export has expired or was deleted. Exports are kept for 24 hours.', $message );
	}
}
