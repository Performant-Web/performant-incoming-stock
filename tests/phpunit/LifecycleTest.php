<?php
/**
 * Lifecycle: tables, schema version, upgrade check (SPEC §9, §14).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\Screen;
use Performant\IncomingStock\Core\Jobs;
use Performant\IncomingStock\Jobs\RolloverJob;
use Performant\IncomingStock\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	private const SHIPMENT = array(
		'supplier' => 'Acme',
		'expected' => '2030-01-01',
		'created'  => '2026-01-01 00:00:00',
	);

	/**
	 * Drop the tables and the option so each test starts clean.
	 */
	private function reset(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::lines_table() . ', ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		delete_option( Lifecycle::VERSION_OPTION );
	}

	private function columns( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$out[ $c['Field'] ] = strtolower( $c['Type'] ) . '|' . $c['Null'] . '|' . $c['Default'] . '|' . $c['Extra'];
		}
		return $out;
	}

	private function indexes( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $i ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$out[ $i['Key_name'] ]['unique'] = ! (int) $i['Non_unique'];
			$out[ $i['Key_name'] ]['cols'][] = $i['Column_name'];
		}
		return $out;
	}

	private function table_exists( string $table ): bool {
		return Lifecycle::table_exists( $table );
	}

	public function test_activate_creates_both_tables_exactly() {
		$this->reset();
		Lifecycle::activate();

		$cols = $this->columns( Lifecycle::shipments_table() );
		$this->assertSame( array( 'id', 'supplier', 'expected', 'status', 'created' ), array_keys( $cols ) );
		$this->assertStringStartsWith( 'bigint', $cols['id'] );
		$this->assertStringContainsString( 'unsigned', $cols['id'] );
		$this->assertStringContainsString( 'auto_increment', $cols['id'] );
		$this->assertStringStartsWith( 'varchar(100)|NO|', $cols['supplier'] );
		$this->assertStringStartsWith( 'date|NO', $cols['expected'] );
		$this->assertStringStartsWith( 'varchar(10)|NO|open', $cols['status'] );
		$this->assertStringStartsWith( 'datetime|NO', $cols['created'] );
		$idx = $this->indexes( Lifecycle::shipments_table() );
		$this->assertSame( array( 'id' ), $idx['PRIMARY']['cols'] );
		$this->assertSame( array( 'status', 'expected' ), $idx['status_expected']['cols'] );
		$this->assertCount( 2, $idx );

		$cols = $this->columns( Lifecycle::lines_table() );
		$this->assertSame( array( 'id', 'shipment_id', 'product_id', 'qty', 'received' ), array_keys( $cols ) );
		foreach ( array( 'shipment_id', 'product_id' ) as $c ) {
			$this->assertStringContainsString( 'bigint', $cols[ $c ] );
			$this->assertStringContainsString( 'unsigned', $cols[ $c ] );
		}
		$this->assertStringContainsString( 'unsigned', $cols['qty'] );
		$this->assertStringContainsString( 'unsigned|NO|0', $cols['received'] );
		$idx = $this->indexes( Lifecycle::lines_table() );
		$this->assertTrue( $idx['shipment_product']['unique'] );
		$this->assertSame( array( 'shipment_id', 'product_id' ), $idx['shipment_product']['cols'] );
		$this->assertFalse( $idx['product_shipment']['unique'] );
		$this->assertSame( array( 'product_id', 'shipment_id' ), $idx['product_shipment']['cols'] );
		$this->assertCount( 3, $idx );
	}

	public function test_version_is_recorded_and_autoloaded() {
		$this->reset();
		Lifecycle::activate();
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayHasKey( Lifecycle::VERSION_OPTION, wp_load_alloptions() );
	}

	public function test_activate_twice_changes_nothing() {
		global $wpdb;
		$this->reset();
		Lifecycle::activate();
		$before = $wpdb->last_error;
		Lifecycle::activate();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( $before, $wpdb->last_error );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_ensure_recreates_a_dropped_table_when_version_is_missing() {
		global $wpdb;
		Lifecycle::activate();
		$wpdb->query( 'DROP TABLE ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertTrue( Lifecycle::ensure() );
		$this->assertTrue( $this->table_exists( Lifecycle::lines_table() ) );
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_ensure_with_current_version_runs_no_queries() {
		global $wpdb;
		Lifecycle::activate();
		get_option( Lifecycle::VERSION_OPTION );
		$before = $wpdb->num_queries;
		$this->assertTrue( Lifecycle::ensure() );
		// Any other admin screen adds no query at all (SPEC §10, the org frontend-zero spec).
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_ensure_on_our_screen_brings_back_a_lost_rollover() {
		Lifecycle::activate();
		RolloverJob::unschedule();
		$this->assertFalse( Jobs::is_scheduled( RolloverJob::HOOK ) );

		Lifecycle::ensure();
		$this->assertFalse( Jobs::is_scheduled( RolloverJob::HOOK ), 'not on another screen' );

		$_GET['page'] = Screen::SLUG;
		Lifecycle::ensure();
		unset( $_GET['page'] );
		$this->assertTrue( Jobs::is_scheduled( RolloverJob::HOOK ) );
	}

	public function test_deactivate_keeps_tables_rows_and_option() {
		global $wpdb;
		Lifecycle::activate();
		$wpdb->insert( Lifecycle::shipments_table(), self::SHIPMENT ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Lifecycle::deactivate();
		$this->assertTrue( $this->table_exists( Lifecycle::shipments_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::lines_table() ) );
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::shipments_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertSame( '1', get_option( Lifecycle::VERSION_OPTION ) );
	}
}
