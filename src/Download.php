<?php
/**
 * The authenticated, nonce-checked download of a finished export (SPEC Must never 4, §7).
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * Streams one export file to the browser through admin-post.php. Files are never served any other way:
 * the folder refuses direct requests (Files), and this handler is the only route to a file's body.
 */
final class Download {

	/**
	 * The admin-post action name.
	 */
	public const ACTION = 'perfexport_download';

	/**
	 * The nonce's action prefix; the file's name is appended, so a nonce works for one file only.
	 */
	public const NONCE_PREFIX = 'perfexport_download_';

	private const EXPIRED = 'This export has expired or was deleted. Exports are kept for 24 hours.';

	/**
	 * The admin-post handler: answers the request, then ends it. admin-post.php would otherwise print
	 * its own "0" after the file's body.
	 */
	public static function handle(): void {
		// The nonce is the check, and respond() verifies it before anything is read.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above.
		$file_id = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable
		self::respond( $file_id, $nonce );
		exit;
	}

	/**
	 * The link to a file's download, with a nonce for it. The screen and the history use it.
	 *
	 * @param string $file_id A file's name from Files::new_id().
	 */
	public static function url( string $file_id ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'file'     => $file_id,
				'_wpnonce' => wp_create_nonce( self::NONCE_PREFIX . $file_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Check the user, the nonce and the file, then stream the file without its exit stub. Refusals end
	 * with wp_die(). Memory stays flat: the body is passed through in pieces.
	 *
	 * @param string $file_id The file's name from the link.
	 * @param string $nonce   The nonce from the link.
	 */
	public static function respond( string $file_id, string $nonce ): void {
		$capability = apply_filters( 'perfexport_capability', 'manage_woocommerce' );
		if ( ! is_user_logged_in() || ! current_user_can( $capability ) ) {
			self::refuse( 403, __( 'You are not allowed to download this export.', 'performant-order-export-for-woocommerce' ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE_PREFIX . $file_id ) ) {
			self::refuse( 403, __( 'This download link has expired. Reload the export screen and try again.', 'performant-order-export-for-woocommerce' ) );
		}

		$path = Files::path_for( $file_id );
		if ( null === $path || ! self::is_served( $file_id ) || ! self::is_live( $path ) ) {
			self::refuse( 404, self::EXPIRED );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed in pieces, see above.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			self::refuse( 404, self::EXPIRED );
		}

		nocache_headers();
		foreach ( self::headers( $file_id ) as $line ) {
			if ( ! headers_sent() ) {
				header( $line );
			}
		}
		fgets( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- The exit stub, the first line.
		fpassthru( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru -- Streams the body.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen above.
	}

	/**
	 * The response headers for a download; the file's type comes from its id. The file name carries the
	 * site and the time of the download.
	 *
	 * @param string $file_id The file's name; empty reads as a CSV.
	 * @return string[]
	 */
	public static function headers( string $file_id = '' ): array {
		$xlsx = str_ends_with( $file_id, '.xlsx.php' );
		$site = sanitize_title( get_bloginfo( 'name' ) );
		$name = sprintf( 'orders-%s-%s.%s', '' === $site ? 'store' : $site, current_time( 'Y-m-d-His' ), $xlsx ? 'xlsx' : 'csv' );
		return array(
			$xlsx ? 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'Content-Type: text/csv; charset=utf-8',
			sprintf( 'Content-Disposition: attachment; filename="%s"', $name ),
			'X-Content-Type-Options: nosniff',
			'Cache-Control: private, no-store',
		);
	}

	/**
	 * Whether the id is a finished export; working files (.rows, .totals) are never served.
	 *
	 * @param string $file_id The file's name.
	 */
	private static function is_served( string $file_id ): bool {
		return 1 === preg_match( '/\.(?:csv|xlsx)\.php\z/', $file_id );
	}

	/**
	 * Whether the file exists and is inside the 24 hours, even if the daily clean-up hasn't run yet.
	 *
	 * @param string $path The file's path.
	 */
	private static function is_live( string $path ): bool {
		$mtime = is_file( $path ) ? filemtime( $path ) : false;
		return false !== $mtime && $mtime >= time() - Files::MAX_AGE;
	}

	/**
	 * End the request with an error page. wp_die() does not return.
	 *
	 * @param int    $status  The HTTP status.
	 * @param string $message The message for the visitor.
	 * @return never
	 */
	private static function refuse( int $status, string $message ): void {
		wp_die( esc_html( $message ), '', array( 'response' => absint( $status ) ) );
	}
}
