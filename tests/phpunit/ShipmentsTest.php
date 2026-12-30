<?php
/**
 * Shipments: create, edit, cancel, delete, cap, page (SPEC §8 F1/F4, §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Shipments.
 */
class ShipmentsTest extends WP_UnitTestCase {

	/**
	 * Tables for each test (temporary ones in the suite).
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
	}

	private function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
	}

	private function make( string $expected = '2030-01-01', array $lines = array( array( 1, 5 ) ) ): int {
		$id = Shipments::create( 'Acme', $expected, $lines );
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_create_stores_open_shipment_with_lines(): void {
		$id   = $this->make( '2030-05-06', array( array( 1, 5 ), array( 2, 3 ) ) );
		$ship = Shipments::get( $id );
		$this->assertSame( 'open', $ship['status'] );
		$this->assertSame( 'Acme', $ship['supplier'] );
		$this->assertSame( '2030-05-06', $ship['expected'] );
		$this->assertCount( 2, $ship['lines'] );
		$this->assertSame( array( 0, 0 ), array_column( $ship['lines'], 'received' ) );
	}

	public function test_same_product_twice_is_merged(): void {
		$ship = Shipments::get( $this->make( '2030-01-01', array( array( 7, 4 ), array( 7, 6 ) ) ) );
		$this->assertCount( 1, $ship['lines'] );
		$this->assertSame( 10, $ship['lines'][0]['qty'] );
	}

	/**
	 * Bad input is refused with its code and nothing is stored.
	 *
	 * @dataProvider bad_input
	 * @param string $supplier Supplier.
	 * @param string $date     Date.
	 * @param array  $lines    Lines.
	 * @param string $code     Expected error code.
	 */
	public function test_bad_input_is_refused_and_nothing_stored( string $supplier, string $date, array $lines, string $code ): void {
		$result = Shipments::create( $supplier, $date, $lines );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 0, $this->count_rows( Lifecycle::shipments_table() ) );
		$this->assertSame( 0, $this->count_rows( Lifecycle::lines_table() ) );
	}

	public static function bad_input(): array {
		return array(
			'qty 0'          => array( 'A', '2030-01-01', array( array( 1, 0 ) ), 'perfinc_bad_qty' ),
			'qty -1'         => array( 'A', '2030-01-01', array( array( 1, -1 ) ), 'perfinc_bad_qty' ),
			'qty 1.5'        => array( 'A', '2030-01-01', array( array( 1, 1.5 ) ), 'perfinc_bad_qty' ),
			'qty "1.5"'      => array( 'A', '2030-01-01', array( array( 1, '1.5' ) ), 'perfinc_bad_qty' ),
			'qty over max'   => array( 'A', '2030-01-01', array( array( 1, '4294967296' ) ), 'perfinc_bad_qty' ),
			'lines over max' => array( 'A', '2030-01-01', array( array( 1, '3000000000' ), array( 1, '3000000000' ) ), 'perfinc_bad_qty' ),
			'bad date'       => array( 'A', '2027-02-30', array( array( 1, 1 ) ), 'perfinc_bad_date' ),
			'long supplier'  => array( str_repeat( 'a', 101 ), '2030-01-01', array( array( 1, 1 ) ), 'perfinc_bad_supplier' ),
			'no lines'       => array( 'A', '2030-01-01', array(), 'perfinc_no_lines' ),
		);
	}

	public function test_empty_supplier_is_allowed(): void {
		$this->assertIsInt( Shipments::create( '', '2030-01-01', array( array( 1, 1 ) ) ) );
	}

	public function test_update_changes_fields_and_adds_lines(): void {
		$id = $this->make();
		$this->assertTrue( Shipments::update( $id, 'New', '2031-02-03', array( array( 1, 9 ), array( 2, 2 ) ) ) );
		$ship = Shipments::get( $id );
		$this->assertSame( array( 'New', '2031-02-03' ), array( $ship['supplier'], $ship['expected'] ) );
		$this->assertSame( array( 9, 2 ), array_column( $ship['lines'], 'qty' ) );
	}

	public function test_update_refuses_below_received_and_removing_received_line(): void {
		$id   = $this->make( '2030-01-01', array( array( 1, 10 ), array( 2, 5 ) ) );
		$line = Shipments::get( $id )['lines'][0]['id'];
		$this->assertTrue( Lines::add_received( $line, 0, 4 ) );

		$low = Shipments::update( $id, 'A', '2030-01-01', array( array( 1, 3 ), array( 2, 5 ) ) );
		$this->assertSame( 'perfinc_below_received', $low->get_error_code() );
		$gone = Shipments::update( $id, 'A', '2030-01-01', array( array( 2, 5 ) ) );
		$this->assertSame( 'perfinc_has_receipts', $gone->get_error_code() );
		$this->assertSame( 10, Shipments::get( $id )['lines'][0]['qty'] );
	}

	public function test_update_removes_unreceived_line_and_refuses_closed(): void {
		$id = $this->make( '2030-01-01', array( array( 1, 1 ), array( 2, 1 ) ) );
		$this->assertTrue( Shipments::update( $id, 'A', '2030-01-01', array( array( 1, 1 ) ) ) );
		$this->assertCount( 1, Shipments::get( $id )['lines'] );
		Shipments::cancel( $id );
		$this->assertSame( 'perfinc_not_open', Shipments::update( $id, 'A', '2030-01-01', array( array( 1, 1 ) ) )->get_error_code() );
	}

	public function test_cancel_works_only_on_open(): void {
		$id = $this->make();
		$this->assertTrue( Shipments::cancel( $id ) );
		$this->assertSame( 'cancelled', Shipments::get( $id )['status'] );
		$this->assertSame( 'perfinc_not_open', Shipments::cancel( $id )->get_error_code() );
	}

	public function test_delete_refused_with_receipts_else_removes_both(): void {
		$kept = $this->make();
		Lines::add_received( Shipments::get( $kept )['lines'][0]['id'], 0, 1 );
		$this->assertSame( 'perfinc_has_receipts', Shipments::delete( $kept )->get_error_code() );
		$this->assertNotNull( Shipments::get( $kept ) );

		$free = $this->make();
		$this->assertTrue( Shipments::delete( $free ) );
		$this->assertNull( Shipments::get( $free ) );
		$this->assertSame( 1, $this->count_rows( Lifecycle::lines_table() ) );
	}

	public function test_cap_counts_only_non_cancelled(): void {
		global $wpdb;
		$first = $this->make();
		$table = Lifecycle::shipments_table();
		$wpdb->query( "INSERT INTO {$table} (supplier, expected, status, created) SELECT supplier, expected, status, created FROM {$table} WHERE id = {$first}" ); // phpcs:ignore WordPress.DB
		while ( $this->count_rows( $table ) < Shipments::CAP ) {
			$need = min( $this->count_rows( $table ), Shipments::CAP - $this->count_rows( $table ) );
			$wpdb->query( "INSERT INTO {$table} (supplier, expected, status, created) SELECT supplier, expected, status, created FROM {$table} LIMIT {$need}" ); // phpcs:ignore WordPress.DB
		}
		$this->assertSame( 'perfinc_cap', Shipments::create( 'A', '2030-01-01', array( array( 1, 1 ) ) )->get_error_code() );
		Shipments::cancel( $first );
		$this->assertIsInt( Shipments::create( 'A', '2030-01-01', array( array( 1, 1 ) ) ) );
	}

	public function test_mark_received_if_full(): void {
		$id = $this->make( '2030-01-01', array( array( 1, 2 ), array( 2, 1 ) ) );
		$l  = Shipments::get( $id )['lines'];
		Lines::add_received( $l[0]['id'], 0, 2 );
		$this->assertFalse( Shipments::mark_received_if_full( $id ) );
		Lines::add_received( $l[1]['id'], 0, 1 );
		$this->assertTrue( Shipments::mark_received_if_full( $id ) );
		$this->assertSame( 'received', Shipments::get( $id )['status'] );
	}

	private function seed_45(): array {
		$ids = array();
		for ( $i = 0; $i < 45; $i++ ) {
			$ids[] = $this->make( sprintf( '2030-01-%02d', ( $i % 5 ) + 1 ), array( array( 1, 2 ) ) );
		}
		return $ids;
	}

	public function test_page_sizes_and_totals(): void {
		$this->seed_45();
		$sizes = array();
		foreach ( array( 1, 2, 3 ) as $p ) {
			$page    = Shipments::page( array( 'paged' => $p ) );
			$sizes[] = count( $page['rows'] );
			$this->assertSame( 45, $page['total'] );
		}
		$this->assertSame( array( 20, 20, 5 ), $sizes );
		$row = Shipments::page()['rows'][0];
		$this->assertSame( array( 1, 2, 0 ), array( $row['lines'], $row['units'], $row['units_received'] ) );
	}

	public function test_page_order_and_ties(): void {
		global $wpdb;
		$a = $this->make( '2030-01-02' );
		$b = $this->make( '2030-01-01' );
		$c = $this->make( '2030-01-02' );
		$d = $this->make( '2030-01-01' );
		Shipments::cancel( $b );
		Shipments::cancel( $c );
		$ids = fn( array $args ) => array_column( Shipments::page( $args )['rows'], 'id' );

		$this->assertSame( array( $b, $d, $a, $c ), $ids( array() ) );
		$this->assertSame( array( $a, $c, $b, $d ), $ids( array( 'order' => 'desc' ) ) );
		// Status asc: cancelled (b, c by date then id), then open (d, a).
		$this->assertSame( array( $b, $c, $d, $a ), $ids( array( 'orderby' => 'status' ) ) );
		$desc = array(
			'orderby' => 'status',
			'order'   => 'desc',
		);
		$this->assertSame( array( $d, $a, $b, $c ), $ids( $desc ) );
		$this->assertSame( array( $b, $c ), $ids( array( 'status' => 'cancelled' ) ) );
		$this->assertSame( array( $d, $a ), $ids( array( 'status' => 'open' ) ) );
		$this->assertSame( array(), $ids( array( 'status' => 'received' ) ) );
	}

	public function test_page_runs_two_queries(): void {
		global $wpdb;
		$this->seed_45();
		$before = $wpdb->num_queries;
		Shipments::page( array( 'status' => 'open' ) );
		$this->assertSame( 2, $wpdb->num_queries - $before );
	}

	public function test_missing_table_gives_errors_not_warnings(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'perfinc_db', Shipments::create( 'A', '2030-01-01', array( array( 1, 1 ) ) )->get_error_code() );
		$empty = array(
			'rows'  => array(),
			'total' => 0,
		);
		$this->assertSame( $empty, Shipments::page() );
		$this->assertNull( Shipments::get( 1 ) );
	}

	public function test_get_returns_cost_defaults(): void {
		$ship = Shipments::get( $this->make() );
		$this->assertSame( array( '0.0000', '0.0000', '0.0000', 'value' ), array( $ship['freight'], $ship['duty'], $ship['fees'], $ship['allocation'] ) );
	}

	public function test_set_costs_stores_amounts_and_allocation(): void {
		update_option( 'woocommerce_price_num_decimals', '2' );
		$id = $this->make();
		$this->assertTrue( Shipments::set_costs( $id, '12.50', '0', '3', 'weight' ) );
		$ship = Shipments::get( $id );
		$this->assertSame( array( '12.5000', '0.0000', '3.0000', 'weight' ), array( $ship['freight'], $ship['duty'], $ship['fees'], $ship['allocation'] ) );
		$this->assertTrue( Shipments::set_costs( $id, '12.50', '0', '3', 'weight' ), 'saving the same values again' );
	}

	/**
	 * Bad costs are refused with their code and nothing is stored.
	 *
	 * @dataProvider bad_costs
	 * @param array  $args Freight, duty, fees, allocation.
	 * @param string $code Expected error code.
	 */
	public function test_set_costs_refuses_bad_input( array $args, string $code ): void {
		update_option( 'woocommerce_price_num_decimals', '2' );
		$id     = $this->make();
		$result = Shipments::set_costs( $id, ...$args );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( '0.0000', Shipments::get( $id )['freight'] );
		$this->assertSame( 'value', Shipments::get( $id )['allocation'] );
	}

	public static function bad_costs(): array {
		return array(
			'negative'        => array( array( '-1', '0', '0', 'value' ), 'perfinc_bad_amount' ),
			'not a number'    => array( array( '1', 'abc', '0', 'value' ), 'perfinc_bad_amount' ),
			'too many places' => array( array( '1', '0', '1.23456', 'value' ), 'perfinc_bad_amount' ),
			'3 places of 2'   => array( array( '1.234', '0', '0', 'value' ), 'perfinc_bad_amount' ),
			'empty'           => array( array( '', '0', '0', 'value' ), 'perfinc_bad_amount' ),
			'volume'          => array( array( '1', '0', '0', 'volume' ), 'perfinc_bad_allocation' ),
		);
	}

	public function test_set_costs_refuses_a_cancelled_shipment(): void {
		$id = $this->make();
		Shipments::cancel( $id );
		$result = Shipments::set_costs( $id, '5', '0', '0', 'quantity' );
		$this->assertWPError( $result );
		$this->assertSame( 'perfinc_cancelled', $result->get_error_code() );
		$this->assertSame( '0.0000', Shipments::get( $id )['freight'] );
	}

	public function test_set_costs_allowed_on_a_received_shipment(): void {
		$id = $this->make();
		Lines::add_received( Shipments::get( $id )['lines'][0]['id'], 0, 5 );
		Shipments::mark_received_if_full( $id );
		$this->assertTrue( Shipments::set_costs( $id, '5', '1', '0', 'quantity' ) );
		$this->assertSame( '5.0000', Shipments::get( $id )['freight'] );
	}
}
