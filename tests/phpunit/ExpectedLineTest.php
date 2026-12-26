<?php
/**
 * ExpectedLine and perfinc_expected_date() (SPEC §8 F2).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Display\ExpectedLine;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers the line, the two filters and the public function.
 */
class ExpectedLineTest extends WP_UnitTestCase {

	/**
	 * Tables, the hook, and a clean memo for each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		ExpectedLine::reset();
		remove_filter( 'woocommerce_get_stock_html', array( ExpectedLine::class, 'filter_stock_html' ), 10 );
		ExpectedLine::register();
	}

	private function product( string $status = 'outofstock' ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'E' . wp_generate_password( 5, false ) );
		$product->set_stock_status( $status );
		$product->save();
		return $product;
	}

	private function ship( int $product_id, int $days, int $qty = 5 ): int {
		$date = gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
		return Shipments::create( 'S', $date, array( array( $product_id, $qty ) ) );
	}

	private function html( \WC_Product $product ): string {
		ExpectedLine::reset();
		return wc_get_stock_html( $product );
	}

	private function words( int $days ): string {
		$date = gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
		return 'Expected on ' . wp_date( get_option( 'date_format' ), strtotime( $date . ' 12:00 ' . wp_timezone_string() ) );
	}

	public function test_line_shows_for_sold_out_with_open_shipment(): void {
		$product = $this->product();
		$this->ship( $product->get_id(), 10 );
		$this->assertStringEndsWith( esc_html( $this->words( 10 ) ) . '</p>', $this->html( $product ) );
	}

	public function test_earlier_of_two_shipments_wins(): void {
		$product = $this->product();
		$this->ship( $product->get_id(), 20 );
		$this->ship( $product->get_id(), 5 );
		$this->assertStringContainsString( esc_html( $this->words( 5 ) ), $this->html( $product ) );
	}

	public function test_no_line_for_past_cancelled_or_received(): void {
		$product = $this->product();
		$this->ship( $product->get_id(), -1 );
		$cancelled = $this->ship( $product->get_id(), 3 );
		Shipments::cancel( $cancelled );
		$this->assertStringNotContainsString( 'perfinc-expected', $this->html( $product ) );
		$full = $this->ship( $product->get_id(), 4, 2 );
		$line = Shipments::get( $full )['lines'][0]['id'];
		\Performant\IncomingStock\Lines::add_received( $line, 0, 2 );
		$this->assertStringNotContainsString( 'perfinc-expected', $this->html( $product ) );
	}

	public function test_today_and_backorder_show_and_in_stock_does_not(): void {
		$product = $this->product( 'onbackorder' );
		$this->ship( $product->get_id(), 0 );
		$this->assertStringContainsString( 'perfinc-expected', $this->html( $product ) );
		$stocked = $this->product( 'instock' );
		$this->ship( $stocked->get_id(), 3 );
		$this->assertStringNotContainsString( 'perfinc-expected', $this->html( $stocked ) );
	}

	public function test_variation_availability_html(): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'size' );
		$attribute->set_options( array( 'a', 'b', 'c' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'VP' );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();
		$kids = array();
		foreach ( array( 'a', 'b', 'c' ) as $size ) {
			$v = new \WC_Product_Variation();
			$v->set_parent_id( $parent->get_id() );
			$v->set_attributes( array( 'size' => $size ) );
			$v->set_regular_price( '5' );
			$v->set_stock_status( 'outofstock' );
			$v->save();
			$kids[] = $v->get_id();
		}
		\WC_Product_Variable::sync( $parent->get_id() );
		$this->ship( $kids[0], 7 );
		ExpectedLine::reset();
		$html = array();
		foreach ( wc_get_product( $parent->get_id() )->get_available_variations() as $variation ) {
			$html[ $variation['variation_id'] ] = $variation['availability_html'];
		}
		$this->assertStringContainsString( 'perfinc-expected', $html[ $kids[0] ] );
		$this->assertStringNotContainsString( 'perfinc-expected', $html[ $kids[1] ] );
	}

	/**
	 * A variation whose parent was deleted shows no date and prints nothing.
	 */
	public function test_variation_whose_parent_is_deleted_shows_nothing(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'DP' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_stock_status( 'outofstock' );
		$variation->save();
		$this->ship( $variation->get_id(), 4 );
		$this->assertSame( gmdate( 'Y-m-d', time() + 4 * DAY_IN_SECONDS ), perfinc_expected_date( $variation->get_id() ) );
		wp_delete_post( $parent->get_id(), true );
		ExpectedLine::reset();
		$this->assertNull( perfinc_expected_date( $variation->get_id() ) );
		$this->assertStringNotContainsString( 'perfinc-expected', $this->html( $variation ) );
	}

	/**
	 * When the earlier of two open shipments is cancelled, the later one's date is the one shown.
	 */
	public function test_cancelling_the_earlier_shipment_shows_the_later_date(): void {
		$product = $this->product();
		$first   = Shipments::create( 'S1', '2099-05-01', array( array( $product->get_id(), 5 ) ) );
		Shipments::create( 'S2', '2099-06-01', array( array( $product->get_id(), 5 ) ) );
		ExpectedLine::reset();
		$this->assertSame( '2099-05-01', perfinc_expected_date( $product->get_id() ) );
		Shipments::cancel( $first );
		ExpectedLine::reset();
		$this->assertSame( '2099-06-01', perfinc_expected_date( $product->get_id() ) );
		$this->assertStringContainsString( esc_html( wp_date( get_option( 'date_format' ), strtotime( '2099-06-01 12:00 ' . wp_timezone_string() ) ) ), $this->html( $product ) );
	}

	public function test_function_and_filters(): void {
		$product = $this->product();
		$this->assertNull( perfinc_expected_date( $product->get_id() ) );
		$this->ship( $product->get_id(), 6 );
		ExpectedLine::reset();
		$this->assertSame( gmdate( 'Y-m-d', time() + 6 * DAY_IN_SECONDS ), perfinc_expected_date( $product->get_id() ) );

		add_filter( 'perfinc_expected_text', fn() => '<script>' );
		$this->assertStringContainsString( '<p class="perfinc-expected">&lt;script&gt;</p>', $this->html( $product ) );
		remove_all_filters( 'perfinc_expected_text' );

		add_filter( 'perfinc_expected_date', '__return_empty_string' );
		$this->assertStringNotContainsString( 'perfinc-expected', $this->html( $product ) );
		$this->assertNull( perfinc_expected_date( $product->get_id() ) );
	}
}
