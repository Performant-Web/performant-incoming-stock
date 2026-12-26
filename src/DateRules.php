<?php
/**
 * Which expected date a product shows today (SPEC §8 F2).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Pure rules: no database and no output. Dates are compared as Y-m-d strings, so the store's calendar
 * day decides, not the instant.
 */
final class DateRules {

	/**
	 * The earliest expected date that is today or later, on a line that is still open and has quantity
	 * left to receive. Malformed dates are skipped, never returned.
	 *
	 * @param array<int, array<string, mixed>> $lines Rows shaped like Lines::for_products(): expected, status, qty, received.
	 * @param string                           $today The store's date, Y-m-d.
	 * @return string|null
	 */
	public static function date_for( array $lines, string $today ): ?string {
		$shown = null;
		foreach ( $lines as $line ) {
			if ( ! self::is_showable( $line, $today ) ) {
				continue;
			}
			if ( null === $shown || $line['expected'] < $shown ) {
				$shown = $line['expected'];
			}
		}
		return $shown;
	}

	/**
	 * The store's current date, Y-m-d, in the site's time zone. The only place the date is read.
	 *
	 * @param int|null $now Unix time; null means now. Tests pass a fixed instant.
	 * @return string
	 */
	public static function today( ?int $now = null ): string {
		// wp_date() is typed string|false; a valid format never returns false.
		return (string) wp_date( 'Y-m-d', $now ?? time() );
	}

	/**
	 * Whether one line's expected date may be shown on $today.
	 *
	 * @param array<string, mixed> $line  A line row.
	 * @param string               $today The store's date, Y-m-d.
	 * @return bool
	 */
	private static function is_showable( array $line, string $today ): bool {
		// Quantities come from the database as strings, so they are cast before comparing.
		if ( ( $line['status'] ?? '' ) !== 'open' ) {
			return false;
		}
		if ( (int) ( $line['received'] ?? 0 ) >= (int) ( $line['qty'] ?? 0 ) ) {
			return false;
		}
		$expected = (string) ( $line['expected'] ?? '' );
		return self::is_date( $expected ) && $expected >= $today;
	}

	/**
	 * Whether the value is a real calendar date in Y-m-d form.
	 *
	 * @param string $value The value to check.
	 * @return bool
	 */
	private static function is_date( string $value ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}
}
