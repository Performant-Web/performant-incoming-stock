<?php
/**
 * Which products a shipment accepts and the note beside each line (SPEC §8 F5).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ShipmentFormView;
use Performant\IncomingStock\ProductKinds;
use WP_UnitTestCase;

/**
 * Covers ProductKinds and its use in the form.
 */
class ProductKindsTest extends WP_UnitTestCase {

	private function make( string $type, bool $manage = false ): \WC_Product {
		$product = new $type();
		$product->set_name( 'K' . wp_generate_password( 5, false ) );
		$product->set_manage_stock( $manage );
		$product->save();
		return $product;
	}

	public function test_grouped_and_external_are_refused(): void {
		$this->assertNotNull( ProductKinds::refusal( $this->make( 'WC_Product_Grouped' )->get_id() ) );
		$this->assertNotNull( ProductKinds::refusal( $this->make( 'WC_Product_External' )->get_id() ) );
		$this->assertNotNull( ProductKinds::refusal( $this->make( 'WC_Product_Variable' )->get_id() ) );
		$this->assertNotNull( ProductKinds::refusal( 999999 ) );
	}

	public function test_unmanaged_simple_product_is_accepted_with_a_note(): void {
		$id = $this->make( 'WC_Product_Simple' )->get_id();
		$this->assertNull( ProductKinds::refusal( $id ) );
		$this->assertStringContainsString( 'does not manage stock', ProductKinds::note( $id ) );
		$this->assertSame( '', ProductKinds::note( $this->make( 'WC_Product_Simple', true )->get_id() ) );
	}

	public function test_parent_managed_variation_is_accepted_and_the_form_says_so(): void {
		$parent = $this->make( 'WC_Product_Variable', true );
		$parent->set_stock_quantity( 3 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( 'parent' );
		$variation->save();

		$this->assertNull( ProductKinds::refusal( $variation->get_id() ) );
		$this->assertStringContainsString( 'managed by its parent', ProductKinds::note( $variation->get_id() ) );

		$state = array(
			'id'       => 0,
			'supplier' => '',
			'expected' => '',
			'rows'     => array(
				array(
					'product'  => $variation->get_id(),
					'qty'      => '2',
					'received' => 0,
					'error'    => '',
				),
			),
			'errors'   => array(
				'supplier' => '',
				'expected' => '',
				'general'  => '',
			),
		);
		ob_start();
		ShipmentFormView::form( $state );
		$this->assertStringContainsString( "Receiving adds to the parent's stock.", html_entity_decode( (string) ob_get_clean(), ENT_QUOTES ) );
	}
}
