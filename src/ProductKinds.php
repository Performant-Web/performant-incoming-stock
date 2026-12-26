<?php
/**
 * Which products a shipment line may hold, and what receiving will do for each (SPEC §8 F5).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Reads WooCommerce products; changes nothing.
 */
final class ProductKinds {

	/**
	 * Why a product can't be a line, or null when it can. Simple products and variations are accepted, and
	 * any type built on the simple product class. A variable parent is refused: stock is received on the variation.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function refusal( int $product_id ): ?string {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return __( 'This product does not exist.', 'performant-incoming-stock' );
		}
		if ( $product->is_type( array( 'simple', 'variation' ) ) || $product instanceof \WC_Product_Simple ) {
			return null;
		}
		return __( "This product type can't be added to a shipment. Add its variations or the products in it instead.", 'performant-incoming-stock' );
	}

	/**
	 * The note shown beside a saved line, or '' when receiving simply adds to this product's stock.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function note( int $product_id ): string {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return __( 'Product missing', 'performant-incoming-stock' );
		}
		if ( $product->get_stock_managed_by_id() !== $product->get_id() ) {
			return __( "Stock for this variation is managed by its parent product. Receiving adds to the parent's stock.", 'performant-incoming-stock' );
		}
		if ( ! $product->managing_stock() ) {
			return __( 'This product does not manage stock. Receiving will mark the line received and will not change stock.', 'performant-incoming-stock' );
		}
		return '';
	}
}
