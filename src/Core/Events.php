<?php
/**
 * The plugin's event log: a short, bounded record of receives and other actions (CORE C6, SPEC §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Core;

/**
 * Stores entries in one option that is never autoloaded. Entries hold ids and counts only, so no
 * supplier name or other text can land in the log (SPEC §13). Reads and writes never throw or print.
 */
final class Events {

	const OPTION      = 'perfinc_log';
	const MAX_AGE     = 7776000; // 90 days, in seconds.
	const MAX_ENTRIES = 1000;

	/**
	 * The only keys kept in an entry's data; anything else is dropped.
	 */
	const DATA_KEYS = array( 'shipment', 'line', 'product', 'qty' );

	/**
	 * Keys every stored entry must have; an entry without them is ignored when read.
	 */
	const ENTRY_KEYS = array( 'time', 'kind', 'code', 'result', 'data' );

	/**
	 * Record one entry, then drop entries older than 90 days and the oldest beyond 1,000.
	 *
	 * @param string               $kind   Entry kind: receive, rollover or purge.
	 * @param string               $code   Short machine code, such as received or stock-failed.
	 * @param string               $result ok, failed or skipped.
	 * @param array<string, mixed> $data   Integer counts and ids only; other values are dropped.
	 */
	public static function record( string $kind, string $code, string $result, array $data = array() ): void {
		$now     = time();
		$entries = self::stored();

		$entries[] = array(
			'time'   => $now,
			'kind'   => $kind,
			'code'   => $code,
			'result' => $result,
			'data'   => self::integers( $data ),
		);

		update_option( self::OPTION, self::kept( $entries, $now ), false );
	}

	/**
	 * The newest entries, newest first.
	 *
	 * @param int $limit Most entries to return.
	 * @return array<int, array<string, mixed>>
	 */
	public static function lines( int $limit = 20 ): array {
		return array_slice( array_reverse( self::stored() ), 0, max( 0, $limit ) );
	}

	/**
	 * The newest entry of one kind.
	 *
	 * @param string $kind Entry kind.
	 * @return array<string, mixed>|null
	 */
	public static function last( string $kind ): ?array {
		foreach ( array_reverse( self::stored() ) as $entry ) {
			if ( $entry['kind'] === $kind ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Entries as stored, oldest first. A corrupt option reads as empty.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return array_values( array_filter( $raw, array( self::class, 'is_entry' ) ) );
	}

	/**
	 * Whether a stored value has every entry key, an integer time and an array of data.
	 *
	 * @param mixed $entry Value read from the option.
	 * @return bool
	 */
	private static function is_entry( $entry ): bool {
		if ( ! is_array( $entry ) || ! is_int( $entry['time'] ?? null ) || ! is_array( $entry['data'] ?? null ) ) {
			return false;
		}
		foreach ( self::ENTRY_KEYS as $key ) {
			if ( ! array_key_exists( $key, $entry ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Keep entries from the last 90 days, the newest 1,000 of them. Ties keep insertion order.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries, oldest first.
	 * @param int                              $now     Current Unix time.
	 * @return array<int, array<string, mixed>>
	 */
	private static function kept( array $entries, int $now ): array {
		$recent = array_filter(
			$entries,
			static function ( array $entry ) use ( $now ): bool {
				return $entry['time'] >= $now - self::MAX_AGE;
			}
		);
		usort(
			$recent,
			static function ( array $a, array $b ): int {
				return $a['time'] <=> $b['time'];
			}
		);
		return array_slice( $recent, -self::MAX_ENTRIES );
	}

	/**
	 * Keep only the allowed keys, and only whole numbers as values.
	 *
	 * @param array<string, mixed> $data Data as passed to record().
	 * @return array<string, int>
	 */
	private static function integers( array $data ): array {
		return array_filter(
			array_intersect_key( $data, array_flip( self::DATA_KEYS ) ),
			'is_int'
		);
	}
}
