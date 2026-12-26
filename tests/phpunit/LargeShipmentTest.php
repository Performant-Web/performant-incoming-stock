<?php
/**
 * One shipment of 1,000 lines: save, purge, receive (SPEC §10, §12 edge case).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\CachePurge;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * 1,000 lines on one shipment.
 */
class LargeShipmentTest extends WP_UnitTestCase {

	private const LINES = 1000;

	/**
	 * Product IDs, in line order.
	 *
	 * @var int[]
	 */
	private array $products = array();

	/**
	 * Shipment ID.
	 *
	 * @var int
	 */
	private int $shipment = 0;

	/**
	 * Tables, 1,000 products and the shipment.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		// $wpdb->queries stays empty unless SAVEQUERIES is set; without it the query budget counts nothing.
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		$lines = array();
		for ( $i = 1; $i <= self::LINES; $i++ ) {
			$product = new \WC_Product_Simple();
			$product->set_name( 'Large ' . $i );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 0 );
			$product->save();
			$this->products[] = $product->get_id();
			$lines[]          = array( $product->get_id(), $i % 7 + 1 );
		}
		$id = Shipments::create( 'Large', '2099-01-01', $lines );
		$this->assertIsInt( $id );
		$this->shipment = $id;
	}

	public function test_saves_all_lines_in_id_order(): void {
		$this->assertSame( $this->products, CachePurge::shipment_products( $this->shipment ) );
	}

	public function test_purges_20_now_and_queues_49_actions_of_20_in_line_order(): void {
		$changed = array();
		add_action(
			'perfinc_product_changed',
			function ( $id ) use ( &$changed ) {
				$changed[] = (int) $id;
			}
		);
		CachePurge::after_change( CachePurge::shipment_products( $this->shipment ) );

		$this->assertSame( array_slice( $this->products, 0, 20 ), $changed );
		$queued = array();
		foreach ( \ActionScheduler::store()->query_actions(
			array(
				'hook'     => CachePurge::ACTION,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 100,
				'orderby'  => 'action_id',
				'order'    => 'ASC',
			)
		) as $action_id ) {
			$queued[] = array_map( 'intval', \ActionScheduler::store()->fetch_action( $action_id )->get_args()[0] );
		}
		$this->assertCount( 49, $queued );
		$this->assertSame( array_chunk( array_slice( $this->products, 20 ), 20 ), $queued );
	}

	public function test_receiving_every_line_raises_each_stock_once_within_8_queries_per_line(): void {
		global $wpdb;
		$lines  = Lines::for_shipment( $this->shipment );
		$before = count( (array) $wpdb->queries );
		foreach ( $lines as $line ) {
			$result = Receiver::receive_line( (int) $line['id'], 0, (int) $line['qty'] );
			$this->assertSame( 'received', $result['code'] );
		}
		$ours = 0;
		foreach ( array_slice( (array) $wpdb->queries, $before ) as $query ) {
			if ( false !== strpos( $query[0], 'perfinc_' ) ) {
				++$ours;
			}
		}
		// A zero count would pass the upper bound without measuring anything, so each line must write at least once.
		$this->assertGreaterThanOrEqual( self::LINES, $ours );
		$this->assertLessThanOrEqual( 8 * self::LINES, $ours );
		foreach ( $lines as $line ) {
			$this->assertSame( (int) $line['qty'], (int) wc_get_product( (int) $line['product_id'] )->get_stock_quantity() );
		}
		$this->assertSame( 'received', Shipments::get( $this->shipment )['status'] );
	}
}
