<?php
/**
 * The lines table, including the guarded receive update (SPEC §9 Data, Receive, exactly).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Reads and writes shipment lines. Every query goes through $wpdb->prepare(); no permission checks (callers do them).
 */
final class Lines {

	/**
	 * Run a database call without wpdb printing errors, so a missing table never becomes a PHP warning.
	 *
	 * @param callable $work The database work.
	 * @return mixed What $work returns.
	 */
	public static function quietly( callable $work ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return $work();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Lines of one shipment, ordered by id.
	 *
	 * @param int $shipment_id Shipment ID.
	 * @return array<int, array<string, int|string>>
	 */
	public static function for_shipment( int $shipment_id ): array {
		global $wpdb;
		$rows = self::quietly(
			fn() => $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				$wpdb->prepare( 'SELECT id, shipment_id, product_id, qty, received, unit_cost, cost_applied FROM %i WHERE shipment_id = %d ORDER BY id ASC', Lifecycle::lines_table(), $shipment_id ),
				ARRAY_A
			)
		);
		return array_map( array( self::class, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One line with its shipment's status, in one query.
	 *
	 * @param int $line_id Line ID.
	 * @return array<string, int|string>|null The line plus `status`, or null.
	 */
	public static function find( int $line_id ): ?array {
		global $wpdb;
		$row = self::quietly(
			fn() => $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				$wpdb->prepare( 'SELECT l.id, l.shipment_id, l.product_id, l.qty, l.received, l.unit_cost, l.cost_applied, s.status FROM %i l INNER JOIN %i s ON s.id = l.shipment_id WHERE l.id = %d', Lifecycle::lines_table(), Lifecycle::shipments_table(), $line_id ),
				ARRAY_A
			)
		);
		return is_array( $row ) ? self::cast( $row ) : null;
	}

	/**
	 * Insert one line.
	 *
	 * @param int $shipment_id Shipment ID.
	 * @param int $product_id  Product or variation ID.
	 * @param int $qty         Quantity, at least 1.
	 */
	public static function insert( int $shipment_id, int $product_id, int $qty ): bool {
		global $wpdb;
		$done = self::quietly(
			fn() => $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				Lifecycle::lines_table(),
				array(
					'shipment_id' => $shipment_id,
					'product_id'  => $product_id,
					'qty'         => $qty,
					'received'    => 0,
				),
				array( '%d', '%d', '%d', '%d' )
			)
		);
		return 1 === $done;
	}

	/**
	 * Set a line's quantity.
	 *
	 * @param int $line_id Line ID.
	 * @param int $qty     New quantity.
	 */
	public static function set_qty( int $line_id, int $qty ): bool {
		global $wpdb;
		$done = self::quietly(
			fn() => $wpdb->update( Lifecycle::lines_table(), array( 'qty' => $qty ), array( 'id' => $line_id ), array( '%d' ), array( '%d' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		);
		return false !== $done;
	}

	/**
	 * Delete one line.
	 *
	 * @param int $line_id Line ID.
	 */
	public static function delete( int $line_id ): bool {
		global $wpdb;
		$done = self::quietly(
			fn() => $wpdb->delete( Lifecycle::lines_table(), array( 'id' => $line_id ), array( '%d' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		);
		return false !== $done;
	}

	/**
	 * Delete every line of a shipment.
	 *
	 * @param int $shipment_id Shipment ID.
	 */
	public static function delete_for_shipment( int $shipment_id ): bool {
		global $wpdb;
		$done = self::quietly(
			fn() => $wpdb->delete( Lifecycle::lines_table(), array( 'shipment_id' => $shipment_id ), array( '%d' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		);
		return false !== $done;
	}

	/**
	 * Open lines with something left to receive, for these products: earliest expected date first, then line id. One query.
	 *
	 * @param int[] $product_ids Product or variation IDs.
	 * @return array<int, array<string, int|string>>
	 */
	public static function for_products( array $product_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- The IN() marks are built from a count.
		$sql = $wpdb->prepare(
			"SELECT l.id, l.shipment_id, l.product_id, l.qty, l.received, s.expected, s.status FROM %i l INNER JOIN %i s ON s.id = l.shipment_id WHERE l.product_id IN ({$marks}) AND s.status = 'open' AND l.received < l.qty ORDER BY s.expected ASC, l.id ASC",
			array_merge( array( Lifecycle::lines_table(), Lifecycle::shipments_table() ), $ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$rows = self::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return array_map( array( self::class, 'cast' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Products that may show a date today: an open line with something left, dated today or later. One query.
	 *
	 * @return int[]
	 */
	public static function showing_products(): array {
		global $wpdb;
		$sql  = $wpdb->prepare(
			"SELECT DISTINCT l.product_id FROM %i l INNER JOIN %i s ON s.id = l.shipment_id WHERE s.status = 'open' AND l.received < l.qty AND s.expected >= %s",
			Lifecycle::lines_table(),
			Lifecycle::shipments_table(),
			DateRules::today()
		);
		$rows = self::quietly( fn() => $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return array_map( 'intval', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The guarded receive update (SPEC §9). True only when exactly one row changed: the line still had `$seen`
	 * received, the new total fits in `qty`, and the shipment is open (Must never 7).
	 *
	 * @param int $line_id Line ID.
	 * @param int $seen    The `received` the caller saw.
	 * @param int $n       Units to add, at least 1.
	 */
	public static function add_received( int $line_id, int $seen, int $n ): bool {
		global $wpdb;
		if ( $n < 1 || $seen < 0 ) {
			return false;
		}
		$sql  = $wpdb->prepare(
			"UPDATE %i l INNER JOIN %i s ON s.id = l.shipment_id SET l.received = l.received + %d WHERE l.id = %d AND l.received = %d AND l.received + %d <= l.qty AND s.status = 'open'",
			Lifecycle::lines_table(),
			Lifecycle::shipments_table(),
			$n,
			$line_id,
			$seen,
			$n
		);
		$done = self::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return 1 === $done;
	}

	/**
	 * Put `received` back to `$from` after a failed stock change. Only if it is still `$from + $n`.
	 *
	 * @param int $line_id Line ID.
	 * @param int $from    The value before the receive.
	 * @param int $n       Units that were added.
	 */
	public static function undo_received( int $line_id, int $from, int $n ): bool {
		global $wpdb;
		$sql  = $wpdb->prepare(
			'UPDATE %i SET received = %d WHERE id = %d AND received = %d',
			Lifecycle::lines_table(),
			$from,
			$line_id,
			$from + $n
		);
		$done = self::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return 1 === $done;
	}

	/**
	 * Set or clear a line's unit cost, the supplier's price per unit before freight and duty (SPEC §7 Landed cost).
	 *
	 * @param int         $line_id   Line ID.
	 * @param string|null $unit_cost An amount in the store's currency, or null to clear it.
	 * @return bool False for a bad amount or a database error.
	 */
	public static function set_unit_cost( int $line_id, ?string $unit_cost ): bool {
		global $wpdb;
		if ( null !== $unit_cost && ! ShipmentRules::is_amount( $unit_cost ) ) {
			return false;
		}
		$done = self::quietly(
			fn() => $wpdb->update( Lifecycle::lines_table(), array( 'unit_cost' => $unit_cost ), array( 'id' => $line_id ), array( '%s' ), array( '%d' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		);
		return false !== $done;
	}

	/**
	 * Record that the line's cost was written to its product. True only when this call set it, so one click
	 * applies a cost once (the same guard as Receive, exactly).
	 *
	 * @param int $line_id Line ID.
	 */
	public static function mark_cost_applied( int $line_id ): bool {
		global $wpdb;
		$sql  = $wpdb->prepare( 'UPDATE %i SET cost_applied = %s WHERE id = %d AND cost_applied IS NULL', Lifecycle::lines_table(), current_time( 'mysql', true ), $line_id );
		$done = self::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return 1 === $done;
	}

	/**
	 * Clear the mark after the product write failed, so the cost can be applied again.
	 *
	 * @param int $line_id Line ID.
	 */
	public static function unmark_cost_applied( int $line_id ): bool {
		global $wpdb;
		$sql  = $wpdb->prepare( 'UPDATE %i SET cost_applied = NULL WHERE id = %d AND cost_applied IS NOT NULL', Lifecycle::lines_table(), $line_id );
		$done = self::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return 1 === $done;
	}

	/**
	 * Turn database strings into integers where the column is a number.
	 *
	 * @param array<string, mixed> $row A row from the database.
	 * @return array<string, int|string>
	 */
	private static function cast( array $row ): array {
		foreach ( array( 'id', 'shipment_id', 'product_id', 'qty', 'received' ) as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}
		return $row;
	}
}
