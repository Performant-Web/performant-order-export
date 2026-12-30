<?php
/**
 * The private folder export files are written to.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use WP_Error;

/**
 * Where export files live, what they are called, how the folder refuses direct requests, and deleting
 * expired files (SPEC Must never 4, §7, Decision 4).
 *
 * Files are named `export-<Y-m-d>-<32 hex>.csv.php` and start with an exit stub. On a server that
 * ignores `.htaccess` (nginx), a direct request runs the stub and gets an empty body: that is SPEC §7's
 * fallback PHP-served path. The download handler skips the stub's line.
 */
final class Files {

	/**
	 * The folder's name under uploads.
	 */
	public const FOLDER = 'performant-order-export';

	/**
	 * The daily WP-Cron event that deletes expired files.
	 */
	public const PRUNE_HOOK = 'perfexport_prune_files';

	/**
	 * The first line of every file. The download handler skips it.
	 */
	public const STUB = "<?php exit; ?>\n";

	/**
	 * How long a file is kept, in seconds (Decision 4).
	 */
	public const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * The only names the folder holds.
	 */
	private const NAME_PATTERN = '/^export-\d{4}-\d{2}-\d{2}-[0-9a-f]{32}(?:\.csv|\.xlsx|\.totals|\.rows)\.php\z/';

	private const HTACCESS = "# Export files are served only through the plugin's authenticated download.\n"
		. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
		. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	private const INDEX = "<?php // Silence is golden.\n";

	/**
	 * The folder's path, without a trailing slash. Read uploads without creating its month folder.
	 */
	public static function dir(): string {
		return untrailingslashit( wp_upload_dir( null, false )['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * A new random file id (its name).
	 *
	 * @param string $format `csv` or `xlsx`; anything else is `csv`.
	 */
	public static function new_id( string $format = 'csv' ): string {
		$ext = 'xlsx' === $format ? 'xlsx' : 'csv';
		return 'export-' . gmdate( 'Y-m-d' ) . '-' . bin2hex( random_bytes( 16 ) ) . '.' . $ext . '.php';
	}

	/**
	 * The name of an Excel export's working file, which holds its sheet rows until the workbook is packaged.
	 *
	 * @param string $id An export file's id from new_id( 'xlsx' ).
	 * @return string|null Null for a CSV id or a name that is not ours.
	 */
	public static function rows_id( string $id ): ?string {
		if ( null === self::path_for( $id ) || ! str_ends_with( $id, '.xlsx.php' ) ) {
			return null;
		}
		return substr( $id, 0, -strlen( '.xlsx.php' ) ) . '.rows.php';
	}

	/**
	 * The name of the working file that holds an export's running totals (F10).
	 *
	 * @param string $id An export file's id from new_id().
	 * @return string|null Null when the id is not one of our names.
	 */
	public static function totals_id( string $id ): ?string {
		if ( null === self::path_for( $id ) || 1 !== preg_match( '/\.(?:csv|xlsx)\.php\z/', $id ) ) {
			return null;
		}
		return preg_replace( '/\.(?:csv|xlsx)\.php\z/', '.totals.php', $id );
	}

	/**
	 * Create the folder with its deny rules, when missing.
	 *
	 * @return WP_Error|null An error when the folder cannot be created or written.
	 */
	public static function ensure_dir(): ?WP_Error {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return self::unwritable( $dir );
		}
		$files = array(
			'.htaccess' => self::HTACCESS,
			'index.php' => self::INDEX,
		);
		foreach ( $files as $name => $contents ) {
			$path = $dir . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A small file in our own uploads folder; WP_Filesystem may need credentials the cron or an export doesn't have.
			if ( ! is_file( $path ) && false === file_put_contents( $path, $contents ) ) {
				return self::unwritable( $dir );
			}
		}
		return null;
	}

	/**
	 * Open a new file for writing, starting with the exit stub. This is the start of an export, so it
	 * also deletes expired files and makes sure the daily clean-up is scheduled.
	 *
	 * @param string $id A name from new_id().
	 * @return resource|WP_Error
	 */
	public static function open( string $id ) {
		$error = self::ensure_dir();
		if ( null !== $error ) {
			return $error;
		}
		self::schedule();
		self::prune();

		$path = self::path_for( $id );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exports are streamed in batches (SPEC §5.1); WP_Filesystem has no stream API.
		$handle = null === $path ? false : fopen( $path, 'xb' );
		if ( false === $handle ) {
			return self::unwritable( self::dir() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See fopen above.
		if ( false === fwrite( $handle, self::STUB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See fopen above.
			return self::unwritable( self::dir() );
		}
		return $handle;
	}

	/**
	 * The path of a file in the folder, or null when the id is not one of our names.
	 *
	 * @param string $id A file name.
	 */
	public static function path_for( string $id ): ?string {
		if ( 1 !== preg_match( self::NAME_PATTERN, $id ) ) {
			return null;
		}
		return self::dir() . '/' . $id;
	}

	/**
	 * Delete our files older than MAX_AGE. Leaves anything not matching our names alone.
	 *
	 * @param int|null $now The current Unix time; tests pass one.
	 * @return int How many files were deleted.
	 */
	public static function prune( ?int $now = null ): int {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$cutoff  = ( $now ?? time() ) - self::MAX_AGE;
		$deleted = 0;
		foreach ( (array) scandir( $dir ) as $name ) {
			$path = self::path_for( (string) $name );
			if ( null === $path || ! is_file( $path ) ) {
				continue;
			}
			$mtime = filemtime( $path );
			if ( false !== $mtime && $mtime < $cutoff ) {
				wp_delete_file( $path );
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * The daily WP-Cron event's callback.
	 */
	public static function prune_expired(): void {
		self::prune();
	}

	/**
	 * Whether the folder has its deny rules: the `.htaccess` and `index.php` exist, the `.htaccess`
	 * denies, and the folder is a real folder (not a link to somewhere else). Requests nothing over HTTP.
	 */
	public static function is_protected(): bool {
		$dir = self::dir();
		if ( ! is_dir( $dir ) || is_link( $dir ) || ! is_file( $dir . '/index.php' ) ) {
			return false;
		}
		$htaccess = $dir . '/.htaccess';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of ours.
		$rules = is_file( $htaccess ) ? (string) file_get_contents( $htaccess ) : '';
		return str_contains( $rules, 'Require all denied' ) && str_contains( $rules, 'Deny from all' );
	}

	/**
	 * Schedule the daily clean-up, when it isn't already.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Remove the daily clean-up (on deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::PRUNE_HOOK );
	}

	/**
	 * The error for a folder that cannot be created or written.
	 *
	 * @param string $dir The folder's path.
	 */
	private static function unwritable( string $dir ): WP_Error {
		return new WP_Error(
			'perfexport_files_unwritable',
			sprintf(
				/* translators: %s: a folder's path on the server. */
				__( 'Order Export cannot write to %s. Make wp-content/uploads writable by the web server, then try again.', 'performant-order-export-for-woocommerce' ),
				$dir
			),
			array( 'path' => $dir )
		);
	}
}
