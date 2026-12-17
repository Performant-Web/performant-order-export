<?php
/**
 * The Orders list's bulk action: "Export with Order Export".
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

/**
 * Adds the bulk action to WooCommerce's Orders list (both order stores) and hands the ticked ids to the
 * export screen (SPEC F1). The ids go in a per-user transient, not the URL, because a full page of ticked
 * orders can exceed URL limits. Nothing is exported by the bulk action itself.
 */
final class BulkExport {

	public const ACTION = 'perfexport_export';

	/**
	 * The Orders list screens: HPOS, then the posts store.
	 */
	private const SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order' );

	/**
	 * How long the ticked orders are remembered.
	 */
	private const TTL = HOUR_IN_SECONDS;

	/**
	 * Hook the action into both Orders list screens, in the admin only.
	 */
	public static function register(): void {
		foreach ( self::SCREENS as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( self::class, 'add_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( self::class, 'handle' ), 10, 3 );
		}
	}

	/**
	 * Add "Export with Order Export" for users who may export.
	 *
	 * @param mixed $actions The list's bulk actions (another plugin's filter may hand anything).
	 * @return array<string, mixed>
	 */
	public static function add_action( $actions ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( current_user_can( ExportScreen::capability() ) ) {
			$actions[ self::ACTION ] = __( 'Export with Order Export', 'performant-order-export-for-woocommerce' );
		}
		return $actions;
	}

	/**
	 * Remember the ticked ids and send the user to the export screen. WordPress and WooCommerce have
	 * checked the list's bulk nonce before this runs; the capability is checked again here.
	 *
	 * @param string|mixed $redirect The URL the list would go back to.
	 * @param string|mixed $action   The chosen bulk action.
	 * @param mixed        $ids      The ticked order ids.
	 * @return string|mixed
	 */
	public static function handle( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action || ! current_user_can( ExportScreen::capability() ) ) {
			return $redirect;
		}
		self::remember( get_current_user_id(), is_array( $ids ) ? $ids : array() );
		return add_query_arg(
			array(
				'page'      => ExportScreen::SLUG,
				'selection' => '1',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Store the user's ticked ids: positive integers, each once, in the order given.
	 *
	 * @param int          $user_id The user.
	 * @param array<mixed> $ids     The ids.
	 */
	public static function remember( int $user_id, array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		set_transient( self::key( $user_id ), $ids, self::TTL );
	}

	/**
	 * The user's remembered ids, or an empty array when none or expired.
	 *
	 * @param int $user_id The user.
	 * @return int[]
	 */
	public static function selection( int $user_id ): array {
		$ids = get_transient( self::key( $user_id ) );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
	}

	/**
	 * Forget the user's ticked ids (an export started, or they chose filters instead).
	 *
	 * @param int $user_id The user.
	 */
	public static function forget( int $user_id ): void {
		delete_transient( self::key( $user_id ) );
	}

	/**
	 * The transient's name for a user.
	 *
	 * @param int $user_id The user.
	 */
	private static function key( int $user_id ): string {
		return 'perfexport_selection_' . $user_id;
	}
}
