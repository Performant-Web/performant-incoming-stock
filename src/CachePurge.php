<?php
/**
 * Purges the product pages a shipment change can alter (SPEC §8 "The hard part: page caches", §9 CachePurge).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Clears WooCommerce's product transients and the post cache, then tells other code the product changed.
 * No permission checks (callers do them).
 */
final class CachePurge {

	/**
	 * Products purged in the request that made the change; the rest are queued (SPEC §10).
	 */
	public const PER_BATCH = 20;

	/**
	 * Action Scheduler hook and group for the queued rest.
	 */
	public const ACTION = 'perfinc_purge';
	public const GROUP  = 'performant-incoming-stock';

	/**
	 * Hook up the queued purge. Called from Plugin::boot().
	 */
	public static function register(): void {
		add_action( self::ACTION, array( self::class, 'products' ) );
	}

	/**
	 * Purge now: each product, and its parent when it is a variation, once.
	 *
	 * @param array<int, int|string> $ids Product or variation IDs.
	 */
	public static function products( array $ids ): void {
		$todo = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id < 1 ) {
				continue;
			}
			$todo[ $id ] = true;
			$parent      = (int) wp_get_post_parent_id( $id );
			if ( $parent > 0 && 'product_variation' === get_post_type( $id ) ) {
				$todo[ $parent ] = true;
			}
		}
		foreach ( array_keys( $todo ) as $id ) {
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $id );
			}
			clean_post_cache( $id );
			/**
			 * Fires after a product page's caches were cleared, for page-cache plugins that need their own purge.
			 *
			 * @param int $id Product or variation ID.
			 */
			do_action( 'perfinc_product_changed', $id );
		}
	}

	/**
	 * Purge for a change in this request: the first 20 now, the rest in queued actions of 20.
	 *
	 * @param array<int, int|string> $ids Product IDs, in the shipment's line order.
	 */
	public static function after_change( array $ids ): void {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		self::products( array_slice( $ids, 0, self::PER_BATCH ) );
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		foreach ( array_chunk( array_slice( $ids, self::PER_BATCH ), self::PER_BATCH ) as $chunk ) {
			as_enqueue_async_action( self::ACTION, array( $chunk ), self::GROUP );
		}
	}

	/**
	 * Product IDs of a shipment's lines, in line id order.
	 *
	 * @param int $shipment_id Shipment ID.
	 * @return int[]
	 */
	public static function shipment_products( int $shipment_id ): array {
		return array_map( 'intval', array_column( Lines::for_shipment( $shipment_id ), 'product_id' ) );
	}
}
