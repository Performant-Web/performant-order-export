<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder (with the prefix, or the exports folder `performant-order-export`).
 *
 * @package Performant\OrderExport
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfexport_like  = '%' . $wpdb->esc_like( 'perfexport' ) . '%';
$perfexport_found = array();
$perfexport_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfexport_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfexport_found[] = $where . ':' . $name;
	}
};

$perfexport_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfexport_sites as $perfexport_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfexport_site );
	}
	$perfexport_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfexport_like ) );
	$perfexport_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfexport_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfexport_hooks ) {
		foreach ( array_keys( (array) $perfexport_hooks ) as $perfexport_hook ) {
			if ( false !== strpos( (string) $perfexport_hook, 'perfexport' ) ) {
				$perfexport_found[] = 'cron:' . $perfexport_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfexport_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfexport' ) . '%' ) );
	$perfexport_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfexport_groups ) ) ) ) {
		$perfexport_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfexport_groups} WHERE slug LIKE %s", $perfexport_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfexport_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfexport_like ) );
}
$perfexport_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfexport_like ) );
// Our exports folder is named for the plugin, not the prefix: scan for both.
$perfexport_uploads = wp_upload_dir( null, false )['basedir'];
foreach ( array_merge( (array) glob( $perfexport_uploads . '/*perfexport*' ), (array) glob( $perfexport_uploads . '/performant-order-export' ) ) as $perfexport_path ) {
	$perfexport_found[] = 'uploads:' . basename( (string) $perfexport_path );
}

$perfexport_found = array_values( array_unique( $perfexport_found ) );
sort( $perfexport_found );
echo wp_json_encode( $perfexport_found );
