<?php
/**
 * Two clerks receive the same line at once (SPEC §8 F3).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers the guard in Receiver.
 */
class ReceiveRaceTest extends WP_UnitTestCase {

	public function test_two_clerks_add_stock_once(): void {
		Lifecycle::install();
		$product = new \WC_Product_Simple();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$id   = Shipments::create( 'A', '2030-01-01', array( array( $product->get_id(), 10 ) ) );
		$line = Shipments::get( $id )['lines'][0]['id'];

		$codes = array();
		$ran   = false;
		$hook  = function ( $sql ) use ( &$ran, &$codes, $line ) {
			if ( ! $ran && 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, 'l.received + ' ) ) {
				$ran     = true;
				$codes[] = Receiver::receive_line( $line, 0, 10 )['code'];
			}
			return $sql;
		};
		add_filter( 'query', $hook );
		$codes[] = Receiver::receive_line( $line, 0, 10 )['code'];
		remove_filter( 'query', $hook );

		$this->assertSame( 15, (int) wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 1, count( array_keys( $codes, 'received', true ) ) );
	}
}
