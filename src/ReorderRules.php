<?php
/**
 * Which products the reorder report lists, the threshold they are judged by and the suggested quantity
 * (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Pure rules: no database and no output. The report reads the numbers and passes them in.
 */
final class ReorderRules {

	/**
	 * The level a product is judged against. Our reorder point comes first, then WooCommerce's own low
	 * stock amount for the product, then the store's "Low stock threshold": WooCommerce's fallback order,
	 * with ours in front.
	 *
	 * @param int|null $reorder_point The product's reorder point, or null when not set.
	 * @param int|null $product_low   The product's WooCommerce low stock amount, or null when not set.
	 * @param int      $store_low     The store's low stock threshold.
	 * @return int
	 */
	public static function threshold( ?int $reorder_point, ?int $product_low, int $store_low ): int {
		if ( null !== $reorder_point ) {
			return $reorder_point;
		}
		if ( null !== $product_low ) {
			return $product_low;
		}
		return $store_low;
	}

	/**
	 * Whether the product is listed: at or below its threshold. Negative stock (a backorder) is used as it is.
	 * Incoming stock does not hide a product from the list; the report shows it in its own column.
	 *
	 * @param int $stock     The stock on hand.
	 * @param int $threshold The level from threshold().
	 * @return bool
	 */
	public static function listed( int $stock, int $threshold ): bool {
		return $stock <= $threshold;
	}

	/**
	 * The quantity to order to reach the target: target minus stock minus incoming, never below zero.
	 * Null when no target is set, so the report asks for one rather than guessing.
	 *
	 * @param int|null $target   The target stock level, or null when not set.
	 * @param int      $stock    The stock on hand.
	 * @param int      $incoming Quantity still owed on open shipment lines.
	 * @return int|null
	 */
	public static function suggest( ?int $target, int $stock, int $incoming ): ?int {
		if ( null === $target ) {
			return null;
		}
		return max( 0, $target - $stock - $incoming );
	}
}
