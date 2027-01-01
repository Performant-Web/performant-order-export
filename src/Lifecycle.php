<?php
/**
 * Deactivation, uninstall and the "Keep data" choice.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

use Performant\OrderExport\Admin\ExportScreen;

/**
 * Deactivation stops our scheduled work and changes nothing else; uninstall removes everything the
 * plugin stores, on every site, unless that site ticked "Keep data"; the export files go either way
 * (SPEC §10, CORE C12).
 */
final class Lifecycle {

	/**
	 * The "Keep data" option ('1' or absent) and its admin-post action and nonce.
	 */
	public const KEEP_OPTION = 'perfexport_keep_data';
	public const KEEP_ACTION = 'perfexport_keep_data';

	private const PREFIX = 'perfexport_';

	/**
	 * Hook the "Keep data" save.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::KEEP_ACTION, array( self::class, 'handle_keep_data' ) );
	}

	/**
	 * The deactivation hook: on every site when network-deactivated, else this one.
	 *
	 * @param bool $network_wide Whether the plugin was network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::each_site( array( self::class, 'deactivate_site' ), is_multisite() && $network_wide );
	}

	/**
	 * Stop this site's scheduled work: the daily clean-up, pending batches, and a running job, which
	 * would never resume so must not read as running. Profiles, history and files stay.
	 */
	public static function deactivate_site(): void {
		Files::unschedule();
		self::unschedule_batches();
		ExportJob::stop_running( __( 'Stopped because the plugin was deactivated.', 'performant-order-export-for-woocommerce' ) );
	}

	/**
	 * The uninstall: every site's data, unless the site keeps it.
	 */
	public static function uninstall(): void {
		self::each_site( array( self::class, 'uninstall_site' ), is_multisite() );
	}

	/**
	 * Remove this site's exports folder, then its options, transients, cron events and pending batches
	 * unless "Keep data" is ticked here. The files go even then: they may hold personal data and,
	 * with the plugin gone, nothing prunes them after 24 hours; a reinstall recreates the folder.
	 */
	public static function uninstall_site(): void {
		self::delete_folder();
		if ( self::keeps_data() ) {
			return;
		}
		self::delete_options( self::PREFIX );
		self::delete_options( '_transient_' . self::PREFIX );
		self::delete_options( '_transient_timeout_' . self::PREFIX );
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::PREFIX ) ) {
					wp_unschedule_hook( (string) $hook );
				}
			}
		}
		// WooCommerce may be inactive by now: its pending actions then stay with Action Scheduler's data.
		self::unschedule_batches();
	}

	/**
	 * Cancel every pending batch, whatever its job, when Action Scheduler is loaded. By group: given a
	 * hook too, Action Scheduler matches only actions whose args are exactly the (empty) args.
	 */
	private static function unschedule_batches(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), ExportJob::GROUP );
		}
	}

	/**
	 * Whether this site keeps its data on uninstall.
	 */
	public static function keeps_data(): bool {
		return '1' === get_option( self::KEEP_OPTION );
	}

	/**
	 * Save or clear "Keep data", then go back to the screen saying so.
	 */
	public static function handle_keep_data(): void {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::KEEP_ACTION ) || ! current_user_can( ExportScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this setting.', 'performant-order-export-for-woocommerce' ), 403 );
		}
		if ( isset( $_POST['keep_data'] ) ) {
			update_option( self::KEEP_OPTION, '1', false );
		} else {
			delete_option( self::KEEP_OPTION );
		}
		$args = array(
			'page'              => ExportScreen::SLUG,
			'perfexport_notice' => 'keep_saved',
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The "Keep data" form at the bottom of the export screen.
	 */
	public static function render_keep_data(): void {
		?>
		<form id="perfexport-keep-data" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::KEEP_ACTION ); ?>" />
			<?php wp_nonce_field( self::KEEP_ACTION ); ?>
			<p>
				<label><input type="checkbox" name="keep_data" value="1" <?php checked( self::keeps_data() ); ?> />
				<?php esc_html_e( 'Keep profiles and past exports when the plugin is deleted', 'performant-order-export-for-woocommerce' ); ?></label>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'performant-order-export-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Run a callback on every site, or on this one.
	 *
	 * @param callable $callback  What to run.
	 * @param bool     $all_sites Whether to run it on every site of the network.
	 */
	private static function each_site( callable $callback, bool $all_sites ): void {
		if ( ! $all_sites ) {
			$callback();
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			$callback();
			restore_current_blog();
		}
	}

	/**
	 * Delete every option whose name starts with $prefix, in one query, and drop them from the cache.
	 *
	 * @param string $prefix The name's start.
	 */
	private static function delete_options( string $prefix ): void {
		global $wpdb;
		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- An uninstall of our own options by prefix; later options are covered too.
		$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		if ( ! $names ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $name ) {
			wp_cache_delete( (string) $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Delete the exports folder and everything in it. A folder that is not there is fine.
	 */
	private static function delete_folder(): void {
		$dir = Files::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		// The direct method, as Files writes the folder: WP_Filesystem() may pick FTP when WP-CLI's user
		// is not the files' owner, and uninstall has no one to ask for credentials.
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		( new \WP_Filesystem_Direct( null ) )->rmdir( $dir, true );
	}
}
