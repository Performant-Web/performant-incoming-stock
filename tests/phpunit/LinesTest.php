<?php
/**
 * Lines: the guarded receive update and the open-lines read (SPEC §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Lines.
 */
class LinesTest extends WP_UnitTestCase {

	/**
	 * Tables for each test (temporary ones in the suite).
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
	}

	private function line( string $date = '2030-01-01', int $product = 1, int $qty = 10 ): array {
		$id = Shipments::create( 'A', $date, array( array( $product, $qty ) ) );
		return array( $id, Shipments::get( $id )['lines'][0]['id'] );
	}

	private function received( int $shipment ): int {
		return Shipments::get( $shipment )['lines'][0]['received'];
	}

	public function test_add_received_is_guarded(): void {
		list( $ship, $line ) = $this->line();
		$this->assertTrue( Lines::add_received( $line, 0, 4 ) );
		$this->assertSame( 4, $this->received( $ship ) );
		$this->assertFalse( Lines::add_received( $line, 0, 4 ), 'stale seen' );
		$this->assertSame( 4, $this->received( $ship ) );
		$this->assertFalse( Lines::add_received( $line, 4, 7 ), 'over qty' );
		$this->assertSame( 4, $this->received( $ship ) );
		$this->assertFalse( Lines::add_received( $line, 4, 0 ) );
	}

	public function test_add_received_refused_on_cancelled(): void {
		list( $ship, $line ) = $this->line();
		Shipments::cancel( $ship );
		$this->assertFalse( Lines::add_received( $line, 0, 1 ) );
		$this->assertSame( 0, $this->received( $ship ) );
	}

	public function test_undo_received(): void {
		list( $ship, $line ) = $this->line();
		Lines::add_received( $line, 0, 4 );
		$this->assertFalse( Lines::undo_received( $line, 0, 3 ) );
		$this->assertTrue( Lines::undo_received( $line, 0, 4 ) );
		$this->assertSame( 0, $this->received( $ship ) );
	}

	public function test_for_products_returns_open_not_full_earliest_first_in_one_query(): void {
		global $wpdb;
		list( , $late )    = $this->line( '2030-03-01', 5 );
		list( , $early )   = $this->line( '2030-01-01', 5 );
		list( $cancelled ) = $this->line( '2029-01-01', 5 );
		list( , $full )    = $this->line( '2029-02-01', 5, 2 );
		list( , $other )   = $this->line( '2029-03-01', 6 );
		Shipments::cancel( $cancelled );
		Lines::add_received( $full, 0, 2 );

		$before = $wpdb->num_queries;
		$rows   = Lines::for_products( array( 5 ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( array( $early, $late ), array_column( $rows, 'id' ) );
		$this->assertSame( 'open', $rows[0]['status'] );
		$this->assertSame( '2030-01-01', $rows[0]['expected'] );
		$this->assertContains( $other, array_column( Lines::for_products( array( 5, 6 ) ), 'id' ) );
		$this->assertSame( array(), Lines::for_products( array() ) );
	}

	public function test_set_unit_cost_stores_and_clears(): void {
		update_option( 'woocommerce_price_num_decimals', '2' );
		list( , $line ) = $this->line();
		$this->assertNull( Lines::find( $line )['unit_cost'] );
		$this->assertTrue( Lines::set_unit_cost( $line, '4.25' ) );
		$this->assertSame( '4.2500', Lines::find( $line )['unit_cost'] );
		$this->assertFalse( Lines::set_unit_cost( $line, '-1' ) );
		$this->assertFalse( Lines::set_unit_cost( $line, '1.234' ) );
		$this->assertSame( '4.2500', Lines::find( $line )['unit_cost'] );
		$this->assertTrue( Lines::set_unit_cost( $line, null ) );
		$this->assertNull( Lines::for_shipment( Lines::find( $line )['shipment_id'] )[0]['unit_cost'] );
	}

	public function test_mark_cost_applied_once_and_unmark(): void {
		list( , $line ) = $this->line();
		$this->assertNull( Lines::find( $line )['cost_applied'] );
		$this->assertTrue( Lines::mark_cost_applied( $line ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', Lines::find( $line )['cost_applied'] );
		$this->assertFalse( Lines::mark_cost_applied( $line ), 'second click' );
		$this->assertTrue( Lines::unmark_cost_applied( $line ) );
		$this->assertNull( Lines::find( $line )['cost_applied'] );
		$this->assertFalse( Lines::unmark_cost_applied( $line ) );
		$this->assertTrue( Lines::mark_cost_applied( $line ) );
		$this->assertFalse( Lines::mark_cost_applied( 999999 ) );
	}
}
