<?php
/**
 * LandedCostRules: freight, duty and fees split over a shipment's lines, and the weighted average (SPEC §7 Landed cost).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use WP_Error;

/**
 * Pure arithmetic: no database, no WooCommerce. Money becomes whole smallest units before any division, so the
 * shares always add up to the charges exactly and no float ever touches money.
 */
final class LandedCostRules {

	/**
	 * Weights are read to this many decimal places, so weight × quantity stays a whole number.
	 */
	const WEIGHT_DECIMALS = 6;

	/**
	 * Longest digit run that still fits a 64-bit integer with room for the arithmetic around it.
	 */
	const MAX_DIGITS = 18;

	/**
	 * Split the charges over the lines.
	 *
	 * @param array<int, array<string, mixed>> $lines    Rows: id, qty, unit_cost (?string), weight (?string).
	 * @param string                           $charges  Freight, duty and fees together, a decimal string.
	 * @param string                           $method   value, quantity or weight (ShipmentRules::ALLOCATIONS).
	 * @param int                              $decimals Store price decimals (wc_get_price_decimals()).
	 * @return array<int, array{id: int, share: string, landed_unit: string}>|WP_Error Rows in id order.
	 */
	public static function allocate( array $lines, string $charges, string $method, int $decimals ) {
		if ( ! in_array( $method, ShipmentRules::ALLOCATIONS, true ) ) {
			return new WP_Error( 'perfinc_bad_method', __( 'Choose value, quantity or weight to split the charges.', 'performant-incoming-stock' ) );
		}
		$charges_minor = self::to_minor( $charges, $decimals );
		if ( null === $charges_minor ) {
			return self::bad_amount();
		}

		$lines = self::sorted_by_id( $lines );
		$keys  = self::keys( $lines, $method, $decimals );
		if ( $keys instanceof WP_Error ) {
			return $keys;
		}
		$total = self::sum( $keys );
		if ( null === $total ) {
			return self::too_large();
		}
		if ( 0 === $total ) {
			return new WP_Error( 'perfinc_zero_value', __( 'The lines have no value to split the charges by.', 'performant-incoming-stock' ) );
		}
		$shares = self::shares( $charges_minor, $keys, $total );
		if ( null === $shares ) {
			return self::too_large();
		}

		$rows = array();
		foreach ( $lines as $i => $line ) {
			$unit   = self::to_minor( (string) $line['unit_cost'], $decimals );
			$landed = $unit + self::div_half_up( $shares[ $i ], (int) $line['qty'] );
			$rows[] = array(
				'id'          => (int) $line['id'],
				'share'       => self::from_minor( $shares[ $i ], $decimals ),
				'landed_unit' => self::from_minor( $landed, $decimals ),
			);
		}
		return $rows;
	}

	/**
	 * The average cost after a receive: old units keep their cost, received units come in at the landed cost.
	 *
	 * @param string $old_cost   Cost per unit before this receive, '' when none is set.
	 * @param int    $stock_now  Stock after the receive (it already includes the received units, F3).
	 * @param int    $received   Units received in this step.
	 * @param string $landed_unit Landed cost per unit of the received units.
	 * @param int    $decimals   Store price decimals.
	 * @return string|WP_Error The new cost per unit, rounded half up.
	 */
	public static function weighted( string $old_cost, int $stock_now, int $received, string $landed_unit, int $decimals ) {
		$landed = self::to_minor( $landed_unit, $decimals );
		$old    = '' === trim( $old_cost ) ? 0 : self::to_minor( $old_cost, $decimals );
		if ( null === $landed || null === $old ) {
			return self::bad_amount();
		}

		$remaining   = max( 0, $stock_now - $received );
		$denominator = $remaining + $received;
		if ( 0 === $old || 0 === $denominator ) {
			return self::from_minor( $landed, $decimals );
		}
		$old_part    = self::multiply( $old, $remaining );
		$landed_part = self::multiply( $landed, $received );
		$numerator   = null === $old_part || null === $landed_part ? null : self::add( $old_part, $landed_part );
		if ( null === $numerator ) {
			return self::too_large();
		}
		return self::from_minor( self::div_half_up( $numerator, $denominator ), $decimals );
	}

	/**
	 * Convert a decimal string to whole smallest units. Digits past $decimals are rounded half up.
	 *
	 * @param string $amount   A non-negative decimal, e.g. "10.05".
	 * @param int    $decimals Decimal places of the smallest unit.
	 * @return int|null Null when the amount is malformed or too large.
	 */
	public static function to_minor( string $amount, int $decimals ): ?int {
		if ( ! preg_match( '/^(\d+)(?:\.(\d*))?$/', trim( $amount ), $parts ) ) {
			return null;
		}
		$fraction = $parts[2] ?? '';
		$kept     = substr( $fraction . str_repeat( '0', $decimals ), 0, $decimals );
		$round    = strlen( $fraction ) > $decimals && (int) substr( $fraction, $decimals, 1 ) >= 5 ? 1 : 0;
		$digits   = ltrim( $parts[1] . $kept, '0' );
		if ( strlen( $digits ) > self::MAX_DIGITS ) {
			return null;
		}
		return (int) ( '' === $digits ? 0 : $digits ) + $round;
	}

	/**
	 * Convert whole smallest units back to a decimal string with exactly $decimals places.
	 *
	 * @param int $minor    Smallest units, zero or more.
	 * @param int $decimals Decimal places.
	 * @return string
	 */
	public static function from_minor( int $minor, int $decimals ): string {
		if ( 0 === $decimals ) {
			return (string) $minor;
		}
		$scale = 10 ** $decimals;
		return intdiv( $minor, $scale ) . '.' . str_pad( (string) ( $minor % $scale ), $decimals, '0', STR_PAD_LEFT );
	}

	/**
	 * The key each line is split by, in smallest units, for the chosen method. Refuses what it cannot split.
	 *
	 * @param array<int, array<string, mixed>> $lines    Lines in id order.
	 * @param string                           $method   value, quantity or weight.
	 * @param int                              $decimals Store price decimals.
	 * @return array<int, int>|WP_Error One key per line, in the same order.
	 */
	private static function keys( array $lines, string $method, int $decimals ) {
		$no_cost   = array();
		$no_weight = array();
		$keys      = array();
		foreach ( $lines as $line ) {
			$qty = (int) $line['qty'];
			$id  = (int) $line['id'];
			if ( $qty < 1 ) {
				return new WP_Error( 'perfinc_bad_qty', __( 'Each line needs a quantity of at least 1.', 'performant-incoming-stock' ) );
			}
			$unit = null === $line['unit_cost'] ? null : self::to_minor( (string) $line['unit_cost'], $decimals );
			if ( null === $unit ) {
				$no_cost[] = $id;
				continue;
			}
			if ( 'weight' === $method ) {
				$weight = null === $line['weight'] ? null : self::to_minor( (string) $line['weight'], self::WEIGHT_DECIMALS );
				if ( null === $weight || 0 === $weight ) {
					$no_weight[] = $id;
					continue;
				}
				$key = self::multiply( $weight, $qty );
			} elseif ( 'value' === $method ) {
				$key = self::multiply( $unit, $qty );
			} else {
				$key = $qty;
			}
			if ( null === $key ) {
				return self::too_large();
			}
			$keys[] = $key;
		}
		if ( array() !== $no_cost ) {
			return new WP_Error( 'perfinc_no_unit_cost', __( 'Set the unit cost on every line first.', 'performant-incoming-stock' ), array( 'ids' => $no_cost ) );
		}
		if ( array() !== $no_weight ) {
			return new WP_Error( 'perfinc_no_weight', __( 'Some products have no weight, so the charges cannot be split by weight.', 'performant-incoming-stock' ), array( 'ids' => $no_weight ) );
		}
		return $keys;
	}

	/**
	 * Each line's share of the charges: floor of its part for all but the last line, which takes the remainder.
	 *
	 * @param int            $charges Charges in smallest units.
	 * @param array<int,int> $keys  One key per line, in id order.
	 * @param int            $total   Sum of the keys, above zero.
	 * @return array<int, int>|null Null when the arithmetic would overflow.
	 */
	private static function shares( int $charges, array $keys, int $total ): ?array {
		$shares = array();
		$last   = count( $keys ) - 1;
		$given  = 0;
		for ( $i = 0; $i < $last; $i++ ) {
			$product = self::multiply( $charges, $keys[ $i ] );
			if ( null === $product ) {
				return null;
			}
			$shares[ $i ] = intdiv( $product, $total );
			$given       += $shares[ $i ];
		}
		$shares[ $last ] = $charges - $given;
		return $shares;
	}

	/**
	 * Sort lines by ID, so the remainder always lands on the last line by ID.
	 *
	 * @param array<int, array<string, mixed>> $lines Lines in any order.
	 * @return array<int, array<string, mixed>> Lines re-indexed from 0.
	 */
	private static function sorted_by_id( array $lines ): array {
		usort(
			$lines,
			static function ( $a, $b ) {
				return (int) $a['id'] <=> (int) $b['id'];
			}
		);
		return $lines;
	}

	/**
	 * Multiply two non-negative integers, or return null if the product would overflow.
	 *
	 * @param int $a First factor.
	 * @param int $b Second factor.
	 * @return int|null
	 */
	private static function multiply( int $a, int $b ): ?int {
		if ( 0 === $a || 0 === $b ) {
			return 0;
		}
		return $a > intdiv( PHP_INT_MAX, $b ) ? null : $a * $b;
	}

	/**
	 * Add two non-negative integers, or return null if the sum would overflow.
	 *
	 * @param int $a First addend.
	 * @param int $b Second addend.
	 * @return int|null
	 */
	private static function add( int $a, int $b ): ?int {
		return $a > PHP_INT_MAX - $b ? null : $a + $b;
	}

	/**
	 * Sum non-negative integers, or return null if the sum would overflow.
	 *
	 * @param array<int, int> $values Values to add.
	 * @return int|null
	 */
	private static function sum( array $values ): ?int {
		$total = 0;
		foreach ( $values as $value ) {
			$total = self::add( $total, $value );
			if ( null === $total ) {
				return null;
			}
		}
		return $total;
	}

	/**
	 * Divide non-negative $numerator by a positive $denominator, rounding half up.
	 *
	 * @param int $numerator   Dividend.
	 * @param int $denominator Divisor, above zero.
	 * @return int
	 */
	private static function div_half_up( int $numerator, int $denominator ): int {
		$quotient  = intdiv( $numerator, $denominator );
		$remainder = $numerator % $denominator;
		return 2 * $remainder >= $denominator ? $quotient + 1 : $quotient;
	}

	/**
	 * The refusal for a malformed amount.
	 *
	 * @return WP_Error
	 */
	private static function bad_amount(): WP_Error {
		return new WP_Error( 'perfinc_bad_amount', __( 'Enter an amount of zero or more.', 'performant-incoming-stock' ) );
	}

	/**
	 * The refusal for numbers too large to split exactly.
	 *
	 * @return WP_Error
	 */
	private static function too_large(): WP_Error {
		return new WP_Error( 'perfinc_too_large', __( 'These amounts are too large to split exactly.', 'performant-incoming-stock' ) );
	}
}
