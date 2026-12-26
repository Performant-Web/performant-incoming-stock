<?php
/**
 * Receiver: the guarded receive and WooCommerce's increase (SPEC §8 F3/F5, §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Receiver.
 */
class ReceiverTest extends WP_UnitTestCase {

	/**
	 * Tables for each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
	}

	/**
	 * A simple product.
	 *
	 * @param bool $manage Whether it manages stock.
	 * @param int  $stock  Starting stock.
	 */
	private function product( bool $manage = true, int $stock = 5 ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_manage_stock( $manage );
		if ( $manage ) {
			$product->set_stock_quantity( $stock );
		}
		$product->save();
		return $product;
	}

	/**
	 * A shipment with one line; returns [ shipment, line ].
	 *
	 * @param int $product_id Product ID.
	 * @param int $qty        Line quantity.
	 * @return int[]
	 */
	private function line( int $product_id, int $qty = 10 ): array {
		$id = Shipments::create( 'A', '2030-01-01', array( array( $product_id, $qty ) ) );
		return array( $id, Shipments::get( $id )['lines'][0]['id'] );
	}

	private function stock( int $id ): int {
		return (int) wc_get_product( $id )->get_stock_quantity();
	}

	private function received( int $shipment ): int {
		return Shipments::get( $shipment )['lines'][0]['received'];
	}

	public function test_full_receive(): void {
		$p                   = $this->product();
		list( $ship, $line ) = $this->line( $p->get_id() );
		$fired               = array();
		add_action(
			'perfinc_received',
			function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			},
			10,
			3
		);
		$r = Receiver::receive_line( $line, 0, 10 );
		$this->assertSame( 'received', $r['code'] );
		$this->assertSame( 15, $this->stock( $p->get_id() ) );
		$this->assertSame( 10, $this->received( $ship ) );
		$this->assertSame( 'received', Shipments::get( $ship )['status'] );
		$this->assertSame( array( array( $ship, $p->get_id(), 10 ) ), $fired );
	}

	public function test_sale_in_between_is_kept(): void {
		$p              = $this->product();
		list( , $line ) = $this->line( $p->get_id() );
		wc_update_product_stock( wc_get_product( $p->get_id() ), 2, 'decrease' );
		Receiver::receive_line( $line, 0, 10 );
		$this->assertSame( 13, $this->stock( $p->get_id() ) );
	}

	public function test_partial_double_click_too_many_and_cancelled(): void {
		$p                   = $this->product();
		list( $ship, $line ) = $this->line( $p->get_id() );
		$this->assertSame( 'received', Receiver::receive_line( $line, 0, 4 )['code'] );
		$this->assertSame( 9, $this->stock( $p->get_id() ) );
		$this->assertSame( 'open', Shipments::get( $ship )['status'] );
		$this->assertSame( 'already-received', Receiver::receive_line( $line, 0, 4 )['code'] );
		$this->assertSame( 9, $this->stock( $p->get_id() ) );
		$this->assertSame( 'too-many', Receiver::receive_line( $line, 4, 7 )['code'] );
		$this->assertSame( 4, $this->received( $ship ) );
		Shipments::cancel( $ship );
		$this->assertSame( 'not-open', Receiver::receive_line( $line, 4, 1 )['code'] );
		$this->assertSame( 9, $this->stock( $p->get_id() ) );
	}

	public function test_unmanaged_product_gets_no_stock_call(): void {
		$p                   = $this->product( false );
		list( $ship, $line ) = $this->line( $p->get_id() );
		$calls               = 0;
		add_action(
			'woocommerce_product_set_stock',
			function () use ( &$calls ) {
				++$calls;
			}
		);
		$this->assertSame( 'received', Receiver::receive_line( $line, 0, 10 )['code'] );
		$this->assertSame( 0, $calls );
		$this->assertSame( 10, $this->received( $ship ) );
	}

	public function test_variation_stock_managed_by_parent(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 5 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( false );
		$variation->save();
		list( , $line ) = $this->line( $variation->get_id() );
		$this->assertSame( 'received', Receiver::receive_line( $line, 0, 10 )['code'] );
		$this->assertSame( 15, $this->stock( $parent->get_id() ) );
	}

	public function test_deleted_product(): void {
		$p                   = $this->product();
		list( $ship, $line ) = $this->line( $p->get_id() );
		wp_delete_post( $p->get_id(), true );
		$this->assertSame( 'product-missing', Receiver::receive_line( $line, 0, 10 )['code'] );
		$this->assertSame( 0, $this->received( $ship ) );
	}

	/**
	 * F3: a variation whose parent is deleted is "product missing"; the other line on the shipment still receives.
	 */
	public function test_variation_whose_parent_is_deleted(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 5 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( false );
		$variation->save();
		$other = $this->product( true, 2 );
		$ship  = Shipments::create(
			'A',
			'2030-01-01',
			array(
				array( $variation->get_id(), 10 ),
				array( $other->get_id(), 10 ),
			)
		);
		$lines = Shipments::get( $ship )['lines'];
		wp_delete_post( $parent->get_id(), true );
		$this->assertSame( 'product-missing', Receiver::receive_line( $lines[0]['id'], 0, 10 )['code'] );
		$this->assertSame( 0, $this->received( $ship ) );
		$this->assertSame( 'received', Receiver::receive_line( $lines[1]['id'], 0, 10 )['code'] );
		$this->assertSame( 12, $this->stock( $other->get_id() ) );
		$this->assertSame( 'open', Shipments::get( $ship )['status'] );
	}

	/**
	 * A trashed parent is not "no longer exists": the variation still receives (F3 means deleted, not trashed).
	 */
	public function test_variation_whose_parent_is_trashed_still_receives(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 5 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( false );
		$variation->save();
		list( $ship, $line ) = $this->line( $variation->get_id() );
		wp_trash_post( $parent->get_id() );
		$this->assertSame( 'received', Receiver::receive_line( $line, 0, 10 )['code'] );
		$this->assertSame( 10, $this->received( $ship ) );
	}

	public function test_stock_failure_sets_line_back(): void {
		$p                   = $this->product();
		list( $ship, $line ) = $this->line( $p->get_id() );
		$thrower             = static function () {
			throw new \RuntimeException( 'no' );
		};
		add_filter( 'woocommerce_update_product_stock_query', $thrower );
		$r = Receiver::receive_line( $line, 0, 10 );
		remove_filter( 'woocommerce_update_product_stock_query', $thrower );
		$this->assertSame( 'stock-failed', $r['code'] );
		$this->assertSame( 0, $this->received( $ship ) );
		$this->assertSame( 'open', Shipments::get( $ship )['status'] );
		$this->assertSame( 'stock-failed', Events::last( 'receive' )['code'] );
	}

	public function test_out_of_stock_becomes_instock(): void {
		$p = $this->product( true, 0 );
		$p->set_stock_status( 'outofstock' );
		$p->save();
		list( , $line ) = $this->line( $p->get_id() );
		Receiver::receive_line( $line, 0, 10 );
		$this->assertSame( 'instock', wc_get_product( $p->get_id() )->get_stock_status() );
	}

	public function test_budget(): void {
		$p              = $this->product();
		list( , $line ) = $this->line( $p->get_id() );
		$http           = 0;
		$mail           = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		add_filter(
			'pre_wp_mail',
			function ( $pre ) use ( &$mail ) {
				++$mail;
				return $pre;
			}
		);
		$ours = 0;
		$tag  = Lifecycle::lines_table();
		$sh   = Lifecycle::shipments_table();
		$cb   = function ( $sql ) use ( &$ours, $tag, $sh ) {
			if ( false !== strpos( $sql, $tag ) || false !== strpos( $sql, $sh ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $cb );
		Receiver::receive_line( $line, 0, 10 );
		remove_filter( 'query', $cb );
		$this->assertLessThanOrEqual( 8, $ours );
		$this->assertSame( 0, $http );
		$this->assertSame( 0, $mail );
	}
}
