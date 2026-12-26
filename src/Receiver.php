<?php
/**
 * Receives units on one shipment line (SPEC §8 F3/F5, §9 Receive, exactly).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use Performant\IncomingStock\Core\Events;

/**
 * Adds what arrived to stock with WooCommerce's increase, once per click. No permission checks (the handler does them).
 */
final class Receiver {

	/**
	 * Receive `$n` units on a line.
	 *
	 * @param int $line_id Line ID.
	 * @param int $seen    The `received` the confirm page showed.
	 * @param int $n       Units that arrived.
	 * @return array{code: string, shipment: int, product: int, qty: int} Code: received, already-received, too-many, not-open, product-missing or stock-failed.
	 */
	public static function receive_line( int $line_id, int $seen, int $n ): array {
		$line = Lines::find( $line_id );
		if ( null === $line ) {
			return self::result( 'not-open', 0, 0, $n );
		}
		$ids = array( (int) $line['shipment_id'], (int) $line['product_id'] );
		if ( 'open' !== $line['status'] ) {
			return self::skip( 'not-open', $line_id, $ids, $n );
		}
		if ( $n < 1 || $n > (int) $line['qty'] - $seen ) {
			return self::skip( 'too-many', $line_id, $ids, $n );
		}
		$product = wc_get_product( $ids[1] );
		if ( ! $product ) {
			return self::skip( 'product-missing', $line_id, $ids, $n );
		}
		if ( ! Lines::add_received( $line_id, $seen, $n ) ) {
			return self::skip( 'already-received', $line_id, $ids, $n );
		}
		if ( $product->managing_stock() && ! self::increase( $product, $n ) ) {
			Lines::undo_received( $line_id, $seen, $n );
			Events::record( 'receive', 'stock-failed', 'failed', self::data( $line_id, $ids, $n ) );
			return self::result( 'stock-failed', $ids[0], $ids[1], $n );
		}
		Shipments::mark_received_if_full( $ids[0] );
		Events::record( 'receive', 'received', 'ok', self::data( $line_id, $ids, $n ) );
		CachePurge::after_change( array( $ids[1] ) );
		do_action( 'perfinc_received', $ids[0], $ids[1], $n );
		return self::result( 'received', $ids[0], $ids[1], $n );
	}

	/**
	 * Raise stock by `$n` (never set it, Must never 1). WooCommerce has no error return, so a throw or a non-number is a failure.
	 *
	 * @param object $product A WC_Product (product or variation).
	 * @param int    $n       Units to add.
	 */
	private static function increase( object $product, int $n ): bool {
		try {
			$new = wc_update_product_stock( $product, $n, 'increase' );
		} catch ( \Throwable $e ) {
			return false;
		}
		return is_numeric( $new );
	}

	/**
	 * Log a refusal and build its result.
	 *
	 * @param string          $code    Result code.
	 * @param int             $line_id Line ID.
	 * @param array<int, int> $ids     Shipment and product IDs.
	 * @param int             $n       Units asked for.
	 * @return array{code: string, shipment: int, product: int, qty: int}
	 */
	private static function skip( string $code, int $line_id, array $ids, int $n ): array {
		Events::record( 'receive', $code, 'skipped', self::data( $line_id, $ids, $n ) );
		return self::result( $code, $ids[0], $ids[1], $n );
	}

	/**
	 * Event data: ids and counts only.
	 *
	 * @param int             $line_id Line ID.
	 * @param array<int, int> $ids     Shipment and product IDs.
	 * @param int             $n       Units.
	 * @return array<string, int>
	 */
	private static function data( int $line_id, array $ids, int $n ): array {
		return array(
			'shipment' => $ids[0],
			'line'     => $line_id,
			'product'  => $ids[1],
			'qty'      => $n,
		);
	}

	/**
	 * The result array.
	 *
	 * @param string $code     Result code.
	 * @param int    $shipment Shipment ID.
	 * @param int    $product  Product ID.
	 * @param int    $qty      Units.
	 * @return array{code: string, shipment: int, product: int, qty: int}
	 */
	private static function result( string $code, int $shipment, int $product, int $qty ): array {
		return array(
			'code'     => $code,
			'shipment' => $shipment,
			'product'  => $product,
			'qty'      => $qty,
		);
	}
}
