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
		$this->assertSame( array( 'id', 'supplier', 'expected', 'status', 'created', 'freight', 'duty', 'fees', 'allocation' ), array_keys( $cols ) );
		foreach ( array( 'freight', 'duty', 'fees' ) as $c ) {
			$this->assertStringStartsWith( 'decimal(19,4)|NO|0', $cols[ $c ] );
		}
		$this->assertStringStartsWith( 'varchar(10)|NO|value', $cols['allocation'] );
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
		$this->assertSame( array( 'id', 'shipment_id', 'product_id', 'qty', 'received', 'unit_cost', 'cost_applied' ), array_keys( $cols ) );
		$this->assertSame( 'decimal(19,4)|YES||', $cols['unit_cost'] );
		$this->assertSame( 'datetime|YES||', $cols['cost_applied'] );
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
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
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
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_ensure_recreates_a_dropped_table_when_version_is_missing() {
		global $wpdb;
		Lifecycle::activate();
		$wpdb->query( 'DROP TABLE ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertTrue( Lifecycle::ensure() );
		$this->assertTrue( $this->table_exists( Lifecycle::lines_table() ) );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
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
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
	}

	/**
	 * Create the tables with the v1 statements, as a site on version 1 has them.
	 */
	private function install_v1(): void {
		global $wpdb;
		$this->reset();
		$charset = $wpdb->get_charset_collate();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( 'CREATE TABLE ' . Lifecycle::shipments_table() . " ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, supplier VARCHAR(100) NOT NULL DEFAULT '', expected DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'open', created DATETIME NOT NULL, PRIMARY KEY  (id), KEY status_expected (status,expected) ) {$charset}" );
		$wpdb->query( 'CREATE TABLE ' . Lifecycle::lines_table() . " ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, shipment_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL, qty INT UNSIGNED NOT NULL, received INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY  (id), UNIQUE KEY shipment_product (shipment_id,product_id), KEY product_shipment (product_id,shipment_id) ) {$charset}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		update_option( Lifecycle::VERSION_OPTION, '1', true );
	}

	private function row( string $table ): array {
		global $wpdb;
		return $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	public function test_ensure_migrates_a_v1_site_to_v2_keeping_every_value() {
		global $wpdb;
		$this->install_v1();
		$wpdb->insert( Lifecycle::shipments_table(), self::SHIPMENT + array( 'status' => 'received' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ship = (int) $wpdb->insert_id;
		$line = array(
			'shipment_id' => $ship,
			'product_id'  => 42,
			'qty'         => 7,
			'received'    => 3,
		);
		$wpdb->insert( Lifecycle::lines_table(), $line ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertTrue( Lifecycle::ensure() );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );

		$this->assertSame(
			array(
				'id'         => (string) $ship,
				'supplier'   => 'Acme',
				'expected'   => '2030-01-01',
				'status'     => 'received',
				'created'    => '2026-01-01 00:00:00',
				'freight'    => '0.0000',
				'duty'       => '0.0000',
				'fees'       => '0.0000',
				'allocation' => 'value',
			),
			$this->row( Lifecycle::shipments_table() )
		);
		$after = $this->row( Lifecycle::lines_table() );
		$this->assertSame( array_map( 'strval', $line ), array_intersect_key( $after, $line ) );
		$this->assertNull( $after['unit_cost'] );
		$this->assertNull( $after['cost_applied'] );

		$columns = array( $this->columns( Lifecycle::shipments_table() ), $this->columns( Lifecycle::lines_table() ) );
		$rows    = array( $this->row( Lifecycle::shipments_table() ), $after );
		$this->assertTrue( Lifecycle::install() );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( $columns, array( $this->columns( Lifecycle::shipments_table() ), $this->columns( Lifecycle::lines_table() ) ) );
		$this->assertSame( $rows, array( $this->row( Lifecycle::shipments_table() ), $this->row( Lifecycle::lines_table() ) ) );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_has_column_is_false_for_a_missing_table_or_column() {
		$this->install_v1();
		$this->assertTrue( Lifecycle::has_column( Lifecycle::lines_table(), 'received' ) );
		$this->assertFalse( Lifecycle::has_column( Lifecycle::lines_table(), 'cost_applied' ) );
		$this->reset();
		$this->assertFalse( Lifecycle::has_column( Lifecycle::lines_table(), 'received' ) );
	}
}
