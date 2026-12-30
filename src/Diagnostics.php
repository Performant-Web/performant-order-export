<?php
/**
 * The Copy diagnostics facts.
 *
 * @package Performant\OrderExport
 */

namespace Performant\OrderExport;

/**
 * The plain-text block an owner pastes into a support request, and the facts Site Health shows (SPEC F8,
 * CORE C8). In English, so support can read it whatever the site's language. Nothing personal: no user,
 * order, profile name, meta key or file name. It is only shown to the owner; nothing is sent anywhere.
 */
final class Diagnostics {

	/**
	 * Where each problem's "Learn more" points.
	 */
	public const GUIDES = 'https://performantweb.com/guides/';

	/**
	 * A pending batch this many seconds overdue means Action Scheduler is not running.
	 */
	public const STUCK_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * The class that shows PHP's zip extension is loaded: Excel export needs it (SPEC §11 Decision 10).
	 *
	 * @var string
	 */
	private static string $zip_class = 'ZipArchive';

	/**
	 * The facts by section, each a list of `[label, value]`.
	 *
	 * @return array<string, list<array{0: string, 1: string}>>
	 */
	public static function facts(): array {
		$folder = self::folder();
		$job    = ExportJob::latest();
		$queue  = self::queue();
		return array(
			'WordPress'               => self::wordpress(),
			'Performant Order Export' => array_merge( self::plugin(), $folder['facts'], self::job( $job ), $queue['facts'] ),
			'Plugins'                 => self::plugins(),
			'Problems'                => self::problems( $folder, $job, $queue ),
		);
	}

	/**
	 * The block: `### Section` then `Label: value` lines.
	 */
	public static function text(): string {
		$out = array();
		foreach ( self::facts() as $section => $facts ) {
			$out[] = '### ' . $section;
			foreach ( $facts as $fact ) {
				$out[] = $fact[0] . ': ' . $fact[1];
			}
			$out[] = '';
		}
		return implode( "\n", $out );
	}

	/**
	 * WordPress, the server and WooCommerce.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private static function wordpress(): array {
		global $wpdb;
		$home   = (array) wp_parse_url( home_url() );
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$hpos   = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return array(
			array( 'WordPress', (string) get_bloginfo( 'version' ) ),
			array( 'PHP', PHP_VERSION ),
			array( 'Database', (string) $wpdb->db_server_info() ),
			array( 'Web server', '' !== $server ? $server : 'unknown' ),
			array( 'Multisite', self::yes( is_multisite() ) ),
			array( 'Object cache drop-in', self::yes( wp_using_ext_object_cache() ) ),
			array( 'Home URL', ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ) ),
			array( 'WooCommerce', defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'not active' ),
			array( 'HPOS', $hpos ? 'on' : 'off' ),
			array( 'HPOS sync', 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ? 'on' : 'off' ),
		);
	}

	/**
	 * The version, the profiles' shapes and the filters in effect.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private static function plugin(): array {
		$profiles = Profiles::all();
		$facts    = array(
			array( 'Version', PERFEXPORT_VERSION ),
			array( 'PHP zip extension (Excel export)', self::yes( self::zip_available() ) ),
			array( 'Profiles', (string) count( $profiles ) ),
		);
		foreach ( $profiles as $i => $profile ) {
			$facts[] = array( 'Profile ' . ( $i + 1 ), self::profile( $profile ) );
		}
		/** This filter is documented in src/BatchWriter.php */
		$facts[] = array( 'perfexport_batch_size', (string) max( 1, (int) apply_filters( 'perfexport_batch_size', 200 ) ) );
		/** This filter is documented in src/BatchWriter.php */
		$facts[] = array( 'perfexport_batch_seconds', (string) max( 0, (int) apply_filters( 'perfexport_batch_seconds', 20 ) ) );
		/** This filter is documented in src/Admin/ExportScreen.php */
		$facts[] = array( 'perfexport_capability', (string) apply_filters( 'perfexport_capability', 'manage_woocommerce' ) );
		$facts[] = array( 'perfexport_columns callbacks', self::yes( has_filter( 'perfexport_columns' ) ) );
		$facts[] = array( 'perfexport_row callbacks', self::yes( has_filter( 'perfexport_row' ) ) );
		return $facts;
	}

	/**
	 * A profile's shape, without its name or column keys (meta keys can be anything).
	 *
	 * @param Profile $profile The profile.
	 */
	private static function profile( Profile $profile ): string {
		$personal = false;
		foreach ( $profile->column_keys() as $key ) {
			$column   = Columns::get( $key );
			$personal = $personal || ( null !== $column && $column->is_personal() );
		}
		$layout = $profile->layout();
		$format = 'xlsx' === $profile->format() ? 'Excel' : 'CSV';
		return sprintf( '%d columns, one row per %s, %s, personal columns: %s', count( $profile->column_keys() ), $layout['per'] ?? 'order', $format, self::yes( $personal ) );
	}

	/**
	 * The exports folder's facts, and whether it exists, is writable and is protected.
	 *
	 * @return array{facts: list<array{0: string, 1: string}>, exists: bool, writable: bool, protected: bool}
	 */
	private static function folder(): array {
		$dir    = Files::dir();
		$exists = is_dir( $dir );
		// A missing folder is created at the first export: it can be when its parent is writable.
		$writable  = $exists ? wp_is_writable( $dir ) : ! file_exists( $dir ) && wp_is_writable( dirname( $dir ) );
		$protected = $exists && Files::is_protected();
		$count     = 0;
		foreach ( $exists ? (array) scandir( $dir ) : array() as $name ) {
			$count += null !== Files::path_for( (string) $name ) ? 1 : 0;
		}
		return array(
			'facts'     => array(
				array( 'Exports folder writable', self::yes( $writable ) ),
				array( 'Exports folder protected', $exists ? self::yes( $protected ) : 'not created yet' ),
				array( 'Export files', (string) $count ),
			),
			'exists'    => $exists,
			'writable'  => $writable,
			'protected' => $protected,
		);
	}

	/**
	 * The running or last job, without its filters or who ran it.
	 *
	 * @param array<string, mixed>|null $job The job's state.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function job( ?array $job ): array {
		if ( null === $job ) {
			return array( array( 'Last export', 'none' ) );
		}
		return array(
			array( 'Last export status', (string) $job['status'] ),
			array( 'Last export orders', sprintf( '%d written of %d', (int) $job['written'], (int) $job['total'] ) ),
			array( 'Last export rows', (string) (int) $job['rows'] ),
			array( 'Last export started', self::utc( (int) $job['started'] ) ),
			array( 'Last export finished', self::utc( (int) $job['finished'] ) ),
			array( 'Last export error (ours, or a perfexport_row callback\'s exception)', '' !== (string) $job['error'] ? (string) $job['error'] : 'none' ),
		);
	}

	/**
	 * The batch actions in Action Scheduler and the daily clean-up.
	 *
	 * @return array{facts: list<array{0: string, 1: string}>, oldest: int}
	 */
	private static function queue(): array {
		$pending = 0;
		$failed  = 0;
		$oldest  = 0;
		if ( class_exists( \ActionScheduler::class ) && \ActionScheduler::is_initialized() ) {
			$store   = \ActionScheduler::store();
			$where   = array(
				'hook'   => ExportJob::HOOK,
				'status' => 'pending',
			);
			$failed  = (int) $store->query_actions( array( 'status' => 'failed' ) + $where, 'count' );
			$first   = $store->query_actions(
				$where + array(
					'orderby'  => 'date',
					'order'    => 'ASC',
					'per_page' => 1,
				)
			);
			$pending = (int) $store->query_actions( $where, 'count' );
			$date    = $first ? $store->get_date( (int) reset( $first ) ) : null;
			$oldest  = $date ? $date->getTimestamp() : 0;
		}
		$prune = wp_next_scheduled( Files::PRUNE_HOOK );
		return array(
			'facts'  => array(
				array( 'Pending batch actions', (string) $pending ),
				array( 'Failed batch actions', (string) $failed ),
				array( 'Oldest pending batch due', $oldest ? self::utc( $oldest ) : 'none' ),
				array( 'Next file clean-up', $prune ? self::utc( (int) $prune ) : 'not scheduled' ),
			),
			'oldest' => $oldest,
		);
	}

	/**
	 * The theme and active plugins, names and versions only.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$theme  = wp_get_theme();
		$facts  = array( array( 'Theme', $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) ) );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$all = get_plugins();
		foreach ( array_unique( $active ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$facts[] = array( (string) $all[ $file ]['Name'], (string) $all[ $file ]['Version'] );
			}
		}
		return $facts;
	}

	/**
	 * Each detected problem with its cause, fix and guide (design-guidance 14).
	 *
	 * @param array{exists: bool, writable: bool, protected: bool} $folder The folder.
	 * @param array<string, mixed>|null                            $job    The last job.
	 * @param array{oldest: int}                                   $queue  The batch actions.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function problems( array $folder, ?array $job, array $queue ): array {
		$found = array();
		if ( ! $folder['writable'] ) {
			$found[] = self::problem( 'The exports folder (uploads/performant-order-export) cannot be written by the web server.', 'Make wp-content/uploads writable by the web server.', 'order-export-folder-not-writable' );
		}
		if ( $folder['exists'] && ! $folder['protected'] ) {
			$found[] = self::problem( 'The exports folder is missing its .htaccess or index.php, so it may not refuse direct requests.', 'Start an export to restore them, or let the web server write to the folder.', 'order-export-folder-protection' );
		}
		if ( $queue['oldest'] && time() - $queue['oldest'] > self::STUCK_AFTER ) {
			$found[] = self::problem( 'An export batch has been waiting for more than 10 minutes, so Action Scheduler is not running.', 'Check that WP-Cron runs (or a real cron calls wp-cron.php), and see WooCommerce > Status > Scheduled Actions.', 'order-export-stuck' );
		}
		if ( ! self::zip_available() && self::uses_excel() ) {
			$found[] = self::problem( 'A saved profile exports Excel, but PHP\'s zip extension (ZipArchive) is not installed, so Excel exports cannot run.', 'Ask your host to enable PHP\'s zip extension, or change the profile\'s format to CSV.', 'order-export-excel-zip-missing' );
		}
		if ( null !== $job && 'failed' === $job['status'] ) {
			$found[] = self::problem( 'The last export failed: ' . $job['error'], 'Fix the cause the message names, then start the export again.', 'order-export-failed' );
		}
		return $found ? $found : array( array( 'Problems', 'None found.' ) );
	}

	/**
	 * Whether PHP's zip extension is loaded.
	 */
	private static function zip_available(): bool {
		return class_exists( self::$zip_class );
	}

	/**
	 * Whether any saved profile exports Excel.
	 */
	private static function uses_excel(): bool {
		foreach ( Profiles::all() as $profile ) {
			if ( 'xlsx' === $profile->format() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One problem.
	 *
	 * @param string $cause What is wrong.
	 * @param string $fix   What to do.
	 * @param string $slug  The guide's slug.
	 * @return array{0: string, 1: string}
	 */
	private static function problem( string $cause, string $fix, string $slug ): array {
		return array( 'Problem', $cause . ' Fix: ' . $fix . ' Learn more: ' . self::GUIDES . $slug );
	}

	/**
	 * A Unix time as UTC, or "never" for 0.
	 *
	 * @param int $time The time.
	 */
	private static function utc( int $time ): string {
		return $time > 0 ? gmdate( 'Y-m-d H:i:s', $time ) . ' UTC' : 'never';
	}

	/**
	 * Yes or no.
	 *
	 * @param mixed $value Truthy or not.
	 */
	private static function yes( $value ): string {
		return $value ? 'yes' : 'no';
	}
}
