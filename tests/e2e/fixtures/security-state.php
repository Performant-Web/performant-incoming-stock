<?php
/**
 * Test-only: a fixture and a state read for tests/e2e/org/security.spec.ts. Run with
 * `wp eval-file <this file> setup|state|cleanup`.
 *
 * - `setup`: makes a subscriber, a product that manages stock and an open shipment of 10 of it; prints their ids.
 * - `state`: prints the shipment count, the fixture shipment's status, its line's received count, how many lines had a cost applied, the stock and the "Keep data" option.
 * - `cleanup`: removes the subscriber, the product and the fixture shipment's rows.
 *
 * @package Performant\IncomingStock
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.NamingConventions.PrefixAllGlobals -- a test-only fixture.

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;

global $wpdb;
$perfinc_mode = isset( $args[0] ) ? (string) $args[0] : '';
$perfinc_ids  = get_option( 'e2e_security_ids', array() );

if ( 'setup' === $perfinc_mode ) {
	$perfinc_user = get_user_by( 'login', 'perfinc_subscriber' );
	$perfinc_uid  = $perfinc_user ? $perfinc_user->ID : wp_insert_user(
		array(
			'user_login' => 'perfinc_subscriber',
			'user_pass'  => 'perfinc-subscriber-pass',
			'user_email' => 'perfinc-subscriber@example.invalid',
			'role'       => 'subscriber',
		)
	);
	$perfinc_product = new WC_Product_Simple();
	$perfinc_product->set_name( 'Security spec product' );
	$perfinc_product->set_manage_stock( true );
	$perfinc_product->set_stock_quantity( 5 );
	$perfinc_pid = $perfinc_product->save();
	$perfinc_sid = Shipments::create( 'Security spec', '2099-06-15', array( array( $perfinc_pid, 10 ) ) );
	$perfinc_ids = array(
		'user'     => (int) $perfinc_uid,
		'product'  => (int) $perfinc_pid,
		'shipment' => (int) $perfinc_sid,
	);
	update_option( 'e2e_security_ids', $perfinc_ids, false );
	$perfinc_lines          = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE shipment_id = %d', Lifecycle::lines_table(), $perfinc_sid ) );
	$perfinc_ids['line']    = (int) $perfinc_lines[0];
	echo wp_json_encode( $perfinc_ids );
} elseif ( 'state' === $perfinc_mode ) {
	$perfinc_status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', Lifecycle::shipments_table(), $perfinc_ids['shipment'] ) );
	echo wp_json_encode(
		array(
			'shipments' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Lifecycle::shipments_table() ) ),
			'status'    => $perfinc_status,
			'lines'     => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE shipment_id = %d', Lifecycle::lines_table(), $perfinc_ids['shipment'] ) ),
			'received'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(received) FROM %i WHERE shipment_id = %d', Lifecycle::lines_table(), $perfinc_ids['shipment'] ) ),
			'costed'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE shipment_id = %d AND cost_applied IS NOT NULL', Lifecycle::lines_table(), $perfinc_ids['shipment'] ) ),
			'stock'     => (int) wc_get_product( $perfinc_ids['product'] )->get_stock_quantity(),
			'keep'      => (string) get_option( Lifecycle::KEEP_OPTION, '' ),
		)
	);
} elseif ( 'cleanup' === $perfinc_mode && $perfinc_ids ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $perfinc_ids['user'] );
	wp_delete_post( $perfinc_ids['product'], true );
	$wpdb->delete( Lifecycle::lines_table(), array( 'shipment_id' => $perfinc_ids['shipment'] ) );
	$wpdb->delete( Lifecycle::shipments_table(), array( 'id' => $perfinc_ids['shipment'] ) );
	delete_option( 'e2e_security_ids' );
}
