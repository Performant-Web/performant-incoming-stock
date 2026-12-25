<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\IncomingStock
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfinc_like  = '%' . $wpdb->esc_like( 'perfinc' ) . '%';
$perfinc_found = array();
$perfinc_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfinc_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfinc_found[] = $where . ':' . $name;
	}
};

$perfinc_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfinc_sites as $perfinc_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfinc_site );
	}
	$perfinc_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfinc_like ) );
	$perfinc_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfinc_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfinc_hooks ) {
		foreach ( array_keys( (array) $perfinc_hooks ) as $perfinc_hook ) {
			if ( false !== strpos( (string) $perfinc_hook, 'perfinc' ) ) {
				$perfinc_found[] = 'cron:' . $perfinc_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfinc_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfinc' ) . '%' ) );
	$perfinc_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfinc_groups ) ) ) ) {
		$perfinc_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfinc_groups} WHERE slug LIKE %s", $perfinc_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfinc_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfinc_like ) );
}
$perfinc_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfinc_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfinc*' ) as $perfinc_path ) {
	$perfinc_found[] = 'uploads:' . basename( (string) $perfinc_path );
}

$perfinc_found = array_values( array_unique( $perfinc_found ) );
sort( $perfinc_found );
echo wp_json_encode( $perfinc_found );
