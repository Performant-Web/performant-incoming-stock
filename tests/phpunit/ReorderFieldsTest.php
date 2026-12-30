<?php
/**
 * Reorder point, lead time and target level on products and variations (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ReorderFields;
use WP_UnitTestCase;

/**
 * Covers Admin\ReorderFields.
 */
class ReorderFieldsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			include_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		}
		if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
			include_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		}
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
	}

	public function tear_down(): void {
		$_POST                                 = array();
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		unset( $GLOBALS['product_object'] );
		parent::tear_down();
	}

	private function simple( bool $manage = true ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' );
		$product->set_manage_stock( $manage );
		$product->set_stock_quantity( 3 );
		$product->save();
		return $product;
	}

	/**
	 * A variable product with one variation.
	 *
	 * @param bool $manage The variation's manage stock: true, or false to leave it to the parent.
	 */
	private function variation( bool $manage ): \WC_Product_Variation {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent->set_manage_stock( ! $manage );
		$parent->set_stock_quantity( 5 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( $manage );
		$variation->set_stock_quantity( 2 );
		$variation->save();
		return wc_get_product( $variation->get_id() );
	}

	/**
	 * Set the product WooCommerce's product data box is showing.
	 *
	 * @param \WC_Product $product The product.
	 */
	private function editing( \WC_Product $product ): void {
		$GLOBALS['product_object'] = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce's own global.
	}

	private function post( string $point, string $lead, string $target ): void {
		$_POST = array(
			'_perfinc_reorder_point' => $point,
			'_perfinc_lead_days'     => $lead,
			'_perfinc_target'        => $target,
		);
	}

	private function save( \WC_Product $product ): \WC_Product {
		ReorderFields::save_product( $product );
		$product->save();
		return wc_get_product( $product->get_id() );
	}

	public function test_saves_three_values_on_a_managed_simple_product(): void {
		$this->post( '5', '14', '40' );
		$product = $this->save( $this->simple() );

		$this->assertSame( '5', $product->get_meta( '_perfinc_reorder_point' ) );
		$this->assertSame( '14', $product->get_meta( '_perfinc_lead_days' ) );
		$this->assertSame( '40', $product->get_meta( '_perfinc_target' ) );
		$this->assertSame( array(), \WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	public function test_empty_field_deletes_its_meta(): void {
		$this->post( '5', '14', '40' );
		$product = $this->save( $this->simple() );
		$this->post( '', '14', ' ' );
		$product = $this->save( $product );

		$this->assertFalse( metadata_exists( 'post', $product->get_id(), '_perfinc_reorder_point' ) );
		$this->assertFalse( metadata_exists( 'post', $product->get_id(), '_perfinc_target' ) );
		$this->assertSame( '14', get_post_meta( $product->get_id(), '_perfinc_lead_days', true ) );
	}

	public function test_negative_and_fractional_values_are_not_saved_and_the_error_is_queued(): void {
		$this->post( '5', '14', '40' );
		$product = $this->save( $this->simple() );
		$this->post( '-1', '2.5', 'abc' );
		$product = $this->save( $product );

		$this->assertSame( '5', $product->get_meta( '_perfinc_reorder_point' ) );
		$this->assertSame( '14', $product->get_meta( '_perfinc_lead_days' ) );
		$this->assertSame( '40', $product->get_meta( '_perfinc_target' ) );
		$errors = \WC_Admin_Meta_Boxes::$meta_box_errors;
		$this->assertContains( 'Reorder point must be a whole number of 0 or more.', $errors );
		$this->assertContains( 'Lead time (days) must be a whole number of 0 or more.', $errors );
		$this->assertContains( 'Target stock level must be a whole number of 0 or more.', $errors );
	}

	public function test_product_not_managing_stock_saves_nothing_and_prints_nothing(): void {
		$product = $this->simple( false );
		$this->post( '5', '14', '40' );
		$product = $this->save( $product );
		$this->assertSame( '', $product->get_meta( '_perfinc_reorder_point' ) );

		$this->editing( $product );
		ob_start();
		ReorderFields::render_product();
		$this->assertStringNotContainsString( '_perfinc_', (string) ob_get_clean() );
	}

	public function test_managed_simple_product_prints_three_number_fields_with_values(): void {
		$this->post( '5', '14', '40' );
		$this->editing( $this->save( $this->simple() ) );
		ob_start();
		ReorderFields::render_product();
		$html = (string) ob_get_clean();

		$expected = array(
			'_perfinc_reorder_point' => '5',
			'_perfinc_lead_days'     => '14',
			'_perfinc_target'        => '40',
		);
		foreach ( $expected as $name => $value ) {
			$this->assertMatchesRegularExpression( '/<input[^>]*type="number"[^>]*name="' . $name . '"[^>]*value="' . $value . '"/', $html );
		}
		$this->assertStringContainsString( 'Reorder point', $html );
		$this->assertStringContainsString( 'Lead time (days)', $html );
		$this->assertStringContainsString( 'Target stock level', $html );
		$this->assertStringContainsString( 'min="0"', $html );
		$this->assertStringContainsString( 'step="1"', $html );
	}

	public function test_variation_with_its_own_stock_saves_and_prints_its_own_values(): void {
		$variation = $this->variation( true );
		$_POST     = array(
			'_perfinc_reorder_point' => array( 3 => '2' ),
			'_perfinc_lead_days'     => array( 3 => '7' ),
			'_perfinc_target'        => array( 3 => '12' ),
		);
		ReorderFields::save_variation( $variation, 3 );
		$variation->save();
		$variation = wc_get_product( $variation->get_id() );

		$this->assertSame( '2', $variation->get_meta( '_perfinc_reorder_point' ) );
		$this->assertSame( '7', $variation->get_meta( '_perfinc_lead_days' ) );
		$this->assertSame( '12', $variation->get_meta( '_perfinc_target' ) );
		$this->assertSame( '', wc_get_product( $variation->get_parent_id() )->get_meta( '_perfinc_reorder_point' ) );

		ob_start();
		ReorderFields::render_variation( 3, array(), get_post( $variation->get_id() ) );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="_perfinc_reorder_point\[3\]"[^>]*value="2"/', $html );
		$this->assertMatchesRegularExpression( '/name="_perfinc_target\[3\]"[^>]*value="12"/', $html );
	}

	public function test_parent_managed_variation_prints_and_saves_nothing(): void {
		$variation = $this->variation( false );
		$_POST     = array( '_perfinc_reorder_point' => array( 0 => '2' ) );
		ReorderFields::save_variation( $variation, 0 );
		$variation->save();
		$this->assertFalse( metadata_exists( 'post', $variation->get_id(), '_perfinc_reorder_point' ) );

		ob_start();
		ReorderFields::render_variation( 0, array(), get_post( $variation->get_id() ) );
		$this->assertStringNotContainsString( '_perfinc_', (string) ob_get_clean() );
	}

	public function test_variable_parent_prints_nothing(): void {
		$this->editing( wc_get_product( $this->variation( false )->get_parent_id() ) );
		ob_start();
		ReorderFields::render_product();
		$this->assertStringNotContainsString( '_perfinc_', (string) ob_get_clean() );
	}

	public function test_hooks_are_on_woocommerce_inventory_and_save(): void {
		ReorderFields::register();
		$this->assertNotFalse( has_action( 'woocommerce_product_options_stock_fields', array( ReorderFields::class, 'render_product' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_variation_options_inventory', array( ReorderFields::class, 'render_variation' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_admin_process_product_object', array( ReorderFields::class, 'save_product' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_admin_process_variation_object', array( ReorderFields::class, 'save_variation' ) ) );
	}
}
