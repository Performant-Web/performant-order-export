<?php
/**
 * The export screen's "Past exports" section and its Delete.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport\Admin;

use Performant\OrderExport\Download;
use Performant\OrderExport\Files;
use Performant\OrderExport\History;

/**
 * The last 10 exports under the form, each with when, profile, orders, rows, size, who and when it
 * expires, and Download and Delete while its file lives (SPEC F6). The render reads the history option
 * and, when it has entries, the users in one query (SPEC §8). Delete is the admin-post action
 * `perfexport_delete_export`, with a nonce per file and the `perfexport_capability` capability.
 */
final class PastExports {

	public const DELETE       = 'perfexport_delete_export';
	public const NONCE_PREFIX = 'perfexport_delete_export_';

	/**
	 * Hook the Delete action.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::DELETE, array( self::class, 'handle_delete' ) );
	}

	/**
	 * Delete the export the link names, then go back to the screen saying so.
	 */
	public static function handle_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checks the nonce for this file.
		$file_id = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['file'] ) ) : '';
		self::guard( $file_id );
		$notice = History::delete( $file_id ) ? 'export_deleted' : 'export_gone';
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'              => ExportScreen::SLUG,
					'perfexport_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * The link that deletes one export.
	 *
	 * @param string $file_id The export's file id.
	 */
	public static function delete_url( string $file_id ): string {
		return add_query_arg(
			array(
				'action'   => self::DELETE,
				'file'     => $file_id,
				'_wpnonce' => wp_create_nonce( self::NONCE_PREFIX . $file_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The section.
	 */
	public static function render(): void {
		$entries = History::all();
		echo '<div id="perfexport-history"><h2>' . esc_html__( 'Past exports', 'performant-order-export-for-woocommerce' ) . '</h2>';
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'No exports yet. Finished exports are listed here for 24 hours.', 'performant-order-export-for-woocommerce' ) . '</p></div>';
			return;
		}
		$names = self::user_names( array_column( $entries, 'user_id' ) );
		echo '<div class="perfexport-scroll"><table class="widefat striped"><thead><tr>';
		$headings = array( __( 'When', 'performant-order-export-for-woocommerce' ), __( 'Profile', 'performant-order-export-for-woocommerce' ), __( 'Orders', 'performant-order-export-for-woocommerce' ), __( 'Rows', 'performant-order-export-for-woocommerce' ), __( 'Size', 'performant-order-export-for-woocommerce' ), __( 'Who', 'performant-order-export-for-woocommerce' ), __( 'Expires', 'performant-order-export-for-woocommerce' ), __( 'Actions', 'performant-order-export-for-woocommerce' ) );
		foreach ( $headings as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			self::row( $entry, $names[ $entry['user_id'] ] ?? __( 'Deleted user', 'performant-order-export-for-woocommerce' ) );
		}
		echo '</tbody></table></div></div>';
	}

	/**
	 * One export's row.
	 *
	 * @param array{file_id: string, profile_name: string, finished: int, orders: int, rows: int, bytes: int} $entry The entry.
	 * @param string                                                                                          $who   Who ran it.
	 */
	private static function row( array $entry, string $who ): void {
		$expires = self::expires_at( $entry['file_id'] );
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$cells   = array(
			(string) wp_date( $format, $entry['finished'] ),
			$entry['profile_name'],
			number_format_i18n( $entry['orders'] ),
			number_format_i18n( $entry['rows'] ),
			(string) size_format( $entry['bytes'] ),
			$who,
			null === $expires
				? __( 'Expired', 'performant-order-export-for-woocommerce' )
				/* translators: %s: how long until the file is deleted, e.g. "5 hours". */
				: sprintf( __( 'Expires in %s', 'performant-order-export-for-woocommerce' ), human_time_diff( time(), $expires ) ),
		);
		echo '<tr>';
		foreach ( $cells as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}
		echo '<td>';
		if ( null !== $expires ) {
			echo '<a class="button" href="' . esc_url( Download::url( $entry['file_id'] ) ) . '">' . esc_html__( 'Download', 'performant-order-export-for-woocommerce' ) . '</a> ';
			echo '<a class="button button-link-delete" href="' . esc_url( self::delete_url( $entry['file_id'] ) ) . '">' . esc_html__( 'Delete', 'performant-order-export-for-woocommerce' ) . '</a>';
		}
		echo '</td></tr>';
	}

	/**
	 * When the export's file expires, or null when it is gone or past its 24 hours.
	 *
	 * @param string $file_id The file id.
	 */
	private static function expires_at( string $file_id ): ?int {
		$path  = Files::path_for( $file_id );
		$mtime = null !== $path && is_file( $path ) ? filemtime( $path ) : false;
		if ( false === $mtime ) {
			return null;
		}
		$expires = $mtime + Files::MAX_AGE;
		return $expires > time() ? $expires : null;
	}

	/**
	 * The display names of these users, by id, in one query.
	 *
	 * @param int[] $ids User ids.
	 * @return array<int, string>
	 */
	private static function user_names( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$names = array();
		$users = get_users(
			array(
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name' ),
			)
		);
		foreach ( $users as $user ) {
			$names[ (int) $user->ID ] = (string) $user->display_name;
		}
		return $names;
	}

	/**
	 * 403 unless the nonce is this file's and the user may export.
	 *
	 * @param string $file_id The file id from the link.
	 */
	private static function guard( string $file_id ): void {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_PREFIX . $file_id ) || ! current_user_can( ExportScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to delete this export.', 'performant-order-export-for-woocommerce' ), 403 );
		}
	}
}
