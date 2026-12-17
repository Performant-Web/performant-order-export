<?php
/**
 * The Orders list's bulk action.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Tests;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The tests fire core's bulk action hooks.

use Performant\OrderExport\Admin\BulkExport;
use Performant\OrderExport\ExportJob;
use Performant\OrderExport\Files;
use Performant\OrderExport\Profile;
use WP_UnitTestCase;

/**
 * Covers Admin\BulkExport (SPEC F1).
 */
class BulkExportTest extends WP_UnitTestCase {

	private const SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		BulkExport::register();
	}

	public function tear_down() {
		BulkExport::forget( get_current_user_id() );
		delete_option( 'perfexport_job_running' );
		parent::tear_down();
	}

	/**
	 * Log in a new user of the role; administrators may manage WooCommerce (its role caps are not
	 * installed in the test site).
	 *
	 * @param string $role The role.
	 */
	private function login( string $role ): int {
		$user = new \WP_User( self::factory()->user->create( array( 'role' => $role ) ) );
		if ( 'administrator' === $role ) {
			$user->add_cap( 'manage_woocommerce' );
		}
		wp_set_current_user( $user->ID );
		return $user->ID;
	}

	public function test_both_lists_offer_the_action_to_an_administrator_and_not_a_subscriber(): void {
		$this->login( 'administrator' );
		foreach ( self::SCREENS as $screen ) {
			$actions = apply_filters( 'bulk_actions-' . $screen, array( 'trash' => 'Move to Trash' ) );
			$this->assertSame( 'Export with Order Export', $actions[ BulkExport::ACTION ] ?? null, $screen );
			$this->assertArrayHasKey( 'trash', $actions );
		}
		$this->login( 'subscriber' );
		foreach ( self::SCREENS as $screen ) {
			$this->assertArrayNotHasKey( BulkExport::ACTION, apply_filters( 'bulk_actions-' . $screen, array() ), $screen );
		}
	}

	public function test_the_handler_remembers_unique_ids_and_redirects_to_the_screen(): void {
		$user_id    = $this->login( 'administrator' );
		$screen_url = admin_url( 'admin.php?page=perfexport&selection=1' );
		foreach ( self::SCREENS as $screen ) {
			BulkExport::forget( $user_id );
			$url = apply_filters( 'handle_bulk_actions-' . $screen, 'http://example.org/orders', BulkExport::ACTION, array( 5, 3, 5 ) );
			$this->assertSame( $screen_url, $url, $screen );
			$this->assertSame( array( 5, 3 ), get_transient( 'perfexport_selection_' . $user_id ), $screen );
		}
	}

	public function test_another_action_passes_the_redirect_through(): void {
		$user_id = $this->login( 'administrator' );
		$this->assertSame( 'http://example.org/orders', apply_filters( 'handle_bulk_actions-edit-shop_order', 'http://example.org/orders', 'mark_completed', array( 5 ) ) );
		$this->assertFalse( get_transient( 'perfexport_selection_' . $user_id ) );
	}

	public function test_a_user_without_the_capability_stores_nothing(): void {
		$user_id = $this->login( 'subscriber' );
		$this->assertSame( 'http://example.org/orders', apply_filters( 'handle_bulk_actions-woocommerce_page_wc-orders', 'http://example.org/orders', BulkExport::ACTION, array( 5 ) ) );
		$this->assertFalse( get_transient( 'perfexport_selection_' . $user_id ) );
	}

	public function test_an_export_of_the_ticked_orders_with_every_status_writes_exactly_those(): void {
		$user_id = $this->login( 'administrator' );
		$ids     = array();
		foreach ( array( 'completed', 'pending', 'processing' ) as $status ) {
			$order = wc_create_order();
			$order->set_status( $status );
			$order->save();
			$ids[ $status ] = $order->get_id();
		}
		BulkExport::remember( $user_id, array( $ids['pending'], $ids['completed'] ) );

		$profile   = Profile::from_array(
			array(
				'name'    => 'Ticked',
				'columns' => array( 'order_number', 'status' ),
				'filters' => array(
					'from' => '2000-01-01',
					'to'   => '2000-01-31',
				),
			)
		);
		$overrides = array(
			'order_ids' => BulkExport::selection( $user_id ),
			'statuses'  => array_keys( wc_get_order_statuses() ),
			'from'      => '',
			'to'        => '',
		);

		$job = ExportJob::start( $profile, $overrides, $user_id );
		$this->assertIsString( $job );
		$batches = 0;
		while ( $batches++ < 10 && 'running' === ExportJob::status( $job )['status'] ) {
			as_unschedule_all_actions( ExportJob::HOOK, array( $job ), ExportJob::GROUP );
			ExportJob::run_batch( $job );
		}
		$status = ExportJob::status( $job );
		$this->assertSame( 'done', $status['status'] );
		$this->assertSame( 2, $status['written'] );

		// The file's first line is the guard that stops PHP from serving it (Files).
		$path  = (string) Files::path_for( $status['file_id'] );
		$lines = array_values( array_filter( array_map( 'trim', file( $path ) ), static fn( string $line ): bool => '' !== $line && ! str_starts_with( $line, '<?php' ) ) );
		wp_delete_file( $path );
		$this->assertCount( 3, $lines, implode( "\n", $lines ) );
		$first  = min( $ids['completed'], $ids['pending'] );
		$second = max( $ids['completed'], $ids['pending'] );
		$this->assertStringStartsWith( (string) $first, $lines[1] );
		$this->assertStringStartsWith( (string) $second, $lines[2] );
		$this->assertStringContainsStringIgnoringCase( 'pending', $lines[ $ids['pending'] === $first ? 1 : 2 ] );
	}
}
