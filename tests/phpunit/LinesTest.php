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
}
