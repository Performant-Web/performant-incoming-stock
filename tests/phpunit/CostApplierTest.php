<?php
/**
 * CostApplier: landed cost written to WooCommerce's cost field once per line (SPEC §8 F7).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\CostApplier;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers CostApplier::plan() and apply().
 */
class CostApplierTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		$this->cogs( true );
	}

	protected function cogs( bool $on ): void {
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', $on ? 'yes' : 'no' );
		wp_cache_flush();
	}

	private function product( int $stock = 10, string $cost = '' ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		$product->set_regular_price( '20' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		if ( '' !== $cost ) {
			$product->set_cogs_value( (float) $cost );
		}
		$product->save();
		return $product;
	}

	/**
	 * A shipment with costs set and units received.
	 *
	 * @param array<int, array{0: int, 1: int, 2: string, 3: int}> $lines   Product id, qty, unit cost, received.
	 * @param string                                               $freight Freight amount.
	 * @return array<string, mixed>
	 */
	private function shipment( array $lines, string $freight = '30.00' ): array {
		$id = Shipments::create( 'Acme', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array_map( fn( $l ) => array( $l[0], $l[1] ), $lines ) );
		$this->assertIsInt( $id );
		Shipments::set_costs( $id, $freight, '0.00', '0.00', 'value' );
		foreach ( Lines::for_shipment( $id ) as $i => $line ) {
			Lines::set_unit_cost( $line['id'], $lines[ $i ][2] );
			if ( $lines[ $i ][3] > 0 ) {
				Lines::add_received( $line['id'], 0, $lines[ $i ][3] );
			}
		}
		return Shipments::get( $id );
	}

	private function cost( int $id ): string {
		$was = CostApplier::enabled();
		$this->cogs( true );
		$value = (string) wc_get_product( $id )->get_cogs_value();
		$this->cogs( $was );
		return $value;
	}

	public function test_use_this_cost_writes_landed_cost_and_changes_nothing_else(): void {
		$a = $this->product( 10 );
		$b = $this->product( 5 );
		$s = $this->shipment( array( array( $a->get_id(), 10, '2.00', 10 ), array( $b->get_id(), 5, '8.00', 5 ) ) );

		$result = CostApplier::apply( $s, array() );

		$this->assertSame( 2, $result['applied'] );
		$this->assertEquals( 3.0, (float) $this->cost( $a->get_id() ) );
		$this->assertEquals( 12.0, (float) $this->cost( $b->get_id() ) );
		$this->assertSame( 10, wc_get_product( $a->get_id() )->get_stock_quantity() );
		$this->assertSame( '20', wc_get_product( $a->get_id() )->get_regular_price() );
	}

	public function test_weighted_average_and_variation_choice(): void {
		$a = $this->product( 15, '10.00' );
		$s = $this->shipment( array( array( $a->get_id(), 10, '13.00', 10 ) ), '0.00' );

		$rows = CostApplier::plan( $s, array( $s['lines'][0]['id'] => 'weighted' ) );
		$this->assertTrue( $rows[0]['can_weighted'] );
		CostApplier::apply( $s, array( $s['lines'][0]['id'] => 'weighted' ) );
		$this->assertEquals( 12.0, (float) $this->cost( $a->get_id() ) );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 3 );
		$parent->save();
		$var = new \WC_Product_Variation();
		$var->set_parent_id( $parent->get_id() );
		$var->set_manage_stock( false );
		$var->save();
		$s2   = $this->shipment( array( array( $var->get_id(), 2, '1.00', 2 ) ), '0.00' );
		$rows = CostApplier::plan( $s2 );
		$this->assertFalse( $rows[0]['can_weighted'] );
		$this->assertSame( 0, CostApplier::apply( $s2, array( $s2['lines'][0]['id'] => 'weighted' ) )['applied'] );
	}

	public function test_second_apply_writes_once_and_skips_unreceived_and_missing(): void {
		$a = $this->product( 10 );
		$b = $this->product( 10 );
		$c = $this->product( 10 );
		$s = $this->shipment( array( array( $a->get_id(), 2, '1.00', 2 ), array( $b->get_id(), 2, '1.00', 0 ), array( $c->get_id(), 2, '1.00', 2 ) ), '0.00' );
		$c->delete( true );

		$first = CostApplier::apply( Shipments::get( $s['id'] ), array() );
		$this->assertSame( array( 1, 2, 0 ), array_values( $first ) );

		$a_cost = $this->cost( $a->get_id() );
		wc_get_product( $a->get_id() )->set_cogs_value( 99.0 );
		$second = CostApplier::apply( Shipments::get( $s['id'] ), array() );
		$this->assertSame( 0, $second['applied'] );
		$this->assertSame( $a_cost, $this->cost( $a->get_id() ) );
		$rows = CostApplier::plan( Shipments::get( $s['id'] ) );
		$this->assertSame( 'applied', $rows[0]['state'] );
		$this->assertSame( 'not-received', $rows[1]['state'] );
		$this->assertSame( 'missing', $rows[2]['state'] );
	}

	public function test_feature_off_writes_nothing(): void {
		$a = $this->product( 10 );
		$s = $this->shipment( array( array( $a->get_id(), 2, '1.00', 2 ) ), '0.00' );
		$this->cogs( false );

		$this->assertInstanceOf( \WP_Error::class, CostApplier::apply( $s, array() ) );
		$this->assertNull( Lines::for_shipment( $s['id'] )[0]['cost_applied'] );
		$this->assertSame( '', $this->cost( $a->get_id() ) );
	}

	public function test_feature_off_plan_has_unknown_current_cost_and_no_weighted_figure(): void {
		$a = $this->product( 15, '10.00' );
		$s = $this->shipment( array( array( $a->get_id(), 10, '13.00', 10 ) ), '0.00' );
		$this->cogs( false );

		$rows = CostApplier::plan( $s );

		$this->assertNull( $rows[0]['current'] );
		$this->assertNull( $rows[0]['new_weighted'] );
		$this->assertEquals( 13.0, (float) $rows[0]['new_use'] );
		CostApplier::apply( $s, array() );
		$this->assertEquals( 10.0, (float) $this->cost( $a->get_id() ) );
	}

	public function test_partly_received_line_is_applied_once_and_not_offered_again(): void {
		$a = $this->product( 10 );
		$s = $this->shipment( array( array( $a->get_id(), 10, '2.00', 4 ) ), '0.00' );

		$this->assertSame( 1, CostApplier::apply( Shipments::get( $s['id'] ), array() )['applied'] );
		Lines::add_received( $s['lines'][0]['id'], 0, 6 );
		$again = Shipments::get( $s['id'] );
		$this->assertSame( 'applied', CostApplier::plan( $again )[0]['state'] );
		$this->assertSame( 0, CostApplier::apply( $again, array() )['applied'] );
	}
}
