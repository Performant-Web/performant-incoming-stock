<?php
/**
 * Pure rules for a shipment's fields and for what an edit may change (SPEC §8 F1, F4).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use WP_Error;

/**
 * Validates and plans; touches no database.
 */
final class ShipmentRules {

	/**
	 * Largest quantity a line can hold: the INT UNSIGNED column's maximum (SPEC §9). Above it the database refuses the write.
	 */
	public const MAX_QTY = 4294967295;

	/**
	 * How freight, duty and fees may be spread over a shipment's lines (SPEC §7 Landed cost).
	 */
	public const ALLOCATIONS = array( 'value', 'quantity', 'weight' );

	/**
	 * Check the fields and merge repeated products.
	 *
	 * @param string                        $supplier Supplier.
	 * @param string                        $expected Date.
	 * @param array<int, array<int, mixed>> $lines    List of [ product_id, qty ].
	 * @return array{supplier: string, lines: array<int, int>}|WP_Error Lines keyed by product ID.
	 */
	public static function validate( string $supplier, string $expected, array $lines ) {
		$supplier = trim( $supplier );
		if ( mb_strlen( $supplier ) > 100 ) {
			return new WP_Error( 'perfinc_bad_supplier', __( 'The supplier name can be at most 100 characters.', 'performant-incoming-stock' ) );
		}
		if ( ! self::is_date( $expected ) ) {
			return new WP_Error( 'perfinc_bad_date', __( 'Enter the expected date as a real calendar date.', 'performant-incoming-stock' ) );
		}
		if ( ! $lines ) {
			return new WP_Error( 'perfinc_no_lines', __( 'Add at least one product.', 'performant-incoming-stock' ) );
		}
		$merged = array();
		foreach ( $lines as $line ) {
			$product = self::whole( $line[0] ?? null );
			$qty     = self::whole( $line[1] ?? null );
			if ( null === $product || $product < 1 ) {
				return new WP_Error( 'perfinc_bad_product', __( 'Choose a product for every line.', 'performant-incoming-stock' ) );
			}
			if ( null === $qty || $qty < 1 ) {
				return new WP_Error( 'perfinc_bad_qty', __( 'Each quantity must be a whole number, at least 1.', 'performant-incoming-stock' ) );
			}
			$merged[ $product ] = ( $merged[ $product ] ?? 0 ) + $qty;
			if ( $merged[ $product ] > self::MAX_QTY ) {
				return new WP_Error( 'perfinc_bad_qty', __( 'Each quantity must be a whole number, at least 1.', 'performant-incoming-stock' ) );
			}
		}
		return array(
			'supplier' => $supplier,
			'lines'    => $merged,
		);
	}


	/**
	 * Check a shipment's freight, duty, fees and allocation method.
	 *
	 * @param string[] $amounts    Amounts in the store's currency.
	 * @param string   $allocation One of ALLOCATIONS.
	 * @return true|WP_Error
	 */
	public static function validate_costs( array $amounts, string $allocation ) {
		foreach ( $amounts as $amount ) {
			if ( ! self::is_amount( $amount ) ) {
				return new WP_Error( 'perfinc_bad_amount', __( 'Each amount must be a number, 0 or more, with no more decimals than your store\'s prices.', 'performant-incoming-stock' ) );
			}
		}
		if ( ! in_array( $allocation, self::ALLOCATIONS, true ) ) {
			return new WP_Error( 'perfinc_bad_allocation', __( 'Choose how to share the costs: by value, by quantity or by weight.', 'performant-incoming-stock' ) );
		}
		return true;
	}

	/**
	 * Whether the text is a money amount the DECIMAL(19,4) columns hold: digits, 0 or more, with at most
	 * the store's price decimals (and never more than 4).
	 *
	 * @param string $amount Input, a dot as the decimal separator.
	 */
	public static function is_amount( string $amount ): bool {
		$places = min( 4, max( 0, (int) wc_get_price_decimals() ) );
		$tail   = $places > 0 ? '(\.\d{1,' . $places . '})?' : '';
		return 1 === preg_match( '/^\d{1,15}' . $tail . '$/', $amount );
	}


	/**
	 * A whole number from an int or a string of digits (with an optional minus sign); null for anything else.
	 *
	 * @param mixed $value Input.
	 */
	private static function whole( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^-?\d{1,10}$/', trim( $value ) ) ) {
			return (int) $value;
		}
		return null;
	}


	/**
	 * Whether the text is a real calendar date in Y-m-d.
	 *
	 * @param string $date Input.
	 */
	private static function is_date( string $date ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}


	/**
	 * Work out what an edit changes, refusing what F4 forbids. Writes nothing.
	 *
	 * @param array<int, array<string, int|string>> $existing Current lines.
	 * @param array<int, int>                       $wanted   New quantities keyed by product ID.
	 * @return array{set: array<int, int>, delete: int[], add: array<int, int>}|WP_Error
	 */
	public static function plan_lines( array $existing, array $wanted ) {
		$plan = array(
			'set'    => array(),
			'delete' => array(),
			'add'    => $wanted,
		);
		foreach ( $existing as $line ) {
			$product = (int) $line['product_id'];
			unset( $plan['add'][ $product ] );
			if ( ! isset( $wanted[ $product ] ) ) {
				if ( (int) $line['received'] > 0 ) {
					return new WP_Error( 'perfinc_has_receipts', __( 'Some of this shipment was already received. Cancel it instead.', 'performant-incoming-stock' ) );
				}
				$plan['delete'][] = (int) $line['id'];
			} elseif ( $wanted[ $product ] < (int) $line['received'] ) {
				return new WP_Error( 'perfinc_below_received', __( 'A quantity cannot be lower than what was already received.', 'performant-incoming-stock' ) );
			} elseif ( $wanted[ $product ] !== (int) $line['qty'] ) {
				$plan['set'][ (int) $line['id'] ] = $wanted[ $product ];
			}
		}
		return $plan;
	}
}
