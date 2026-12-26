<?php
/**
 * SPEC §10 budgets for the product page.
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Display\ExpectedLine;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Counts our queries while the stock HTML renders.
 */
class BudgetTest extends WP_UnitTestCase {

	/**
	 * Tables and the hook.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		remove_filter( 'woocommerce_get_stock_html', array( ExpectedLine::class, 'filter_stock_html' ), 10 );
		ExpectedLine::register();
	}

	/**
	 * Queries that touch our tables while $work runs.
	 *
	 * @param callable $work Work to measure.
	 */
	private function ours( callable $work ): int {
		global $wpdb;
		ExpectedLine::reset();
		$before = count( (array) $wpdb->queries );
		$work();
		$ours = 0;
		foreach ( array_slice( (array) $wpdb->queries, $before ) as $query ) {
			if ( false !== strpos( $query[0], 'perfinc_' ) ) {
				++$ours;
			}
		}
		return $ours;
	}

	public function test_sold_out_product_runs_one_query_and_adds_little_markup(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'B' );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		Shipments::create( 'S', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 30 ), array( array( $product->get_id(), 3 ) ) );
		remove_filter( 'woocommerce_get_stock_html', array( ExpectedLine::class, 'filter_stock_html' ), 10 );
		$plain = wc_get_stock_html( $product );
		ExpectedLine::register();
		$html  = '';
		$count = $this->ours(
			function () use ( $product, &$html ) {
				$html = wc_get_stock_html( $product );
			}
		);
		$this->assertLessThanOrEqual( 1, $count );
		$this->assertLessThan( 200, strlen( $html ) - strlen( $plain ) );
		$this->assertStringContainsString( 'perfinc-expected', $html );
	}

	public function test_in_stock_product_runs_no_query(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'B2' );
		$product->set_stock_status( 'instock' );
		$product->save();
		$this->assertSame( 0, $this->ours( fn() => wc_get_stock_html( $product ) ) );
	}

	public function test_variable_product_with_30_variations_runs_one_query(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent->set_attributes( array( $this->attribute() ) );
		$parent->save();
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$v = new \WC_Product_Variation();
			$v->set_parent_id( $parent->get_id() );
			$v->set_attributes( array( 'size' => 's' . $i ) );
			$v->set_stock_status( 'outofstock' );
			$v->save();
			$ids[] = $v->get_id();
		}
		Shipments::create( 'S', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 9 ), array( array( $ids[3], 2 ) ) );
		\WC_Product_Variable::sync( $parent->get_id() );
		$variations = array_map( 'wc_get_product', $ids );
		$count      = $this->ours(
			function () use ( $variations ) {
				foreach ( $variations as $variation ) {
					wc_get_stock_html( $variation );
				}
			}
		);
		$this->assertLessThanOrEqual( 1, $count );
	}

	private function attribute(): \WC_Product_Attribute {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'size' );
		$attribute->set_options( array_map( fn( $i ) => 's' . $i, range( 0, 29 ) ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		return $attribute;
	}
}
