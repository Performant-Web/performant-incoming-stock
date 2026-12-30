<?php
/**
 * The shipments table: create, read, page, update, cancel, delete (SPEC §8 F1/F4, §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use WP_Error;

/**
 * Stores shipments and, through Lines, their lines. No permission checks and no stock changes (callers do those).
 */
final class Shipments {

	/**
	 * Most shipments that are not cancelled (SPEC §9).
	 */
	public const CAP = 5000;

	/**
	 * Rows per page of page().
	 */
	public const PER_PAGE = 20;

	/**
	 * Create a shipment with its lines.
	 *
	 * @param string                        $supplier Supplier name, may be empty.
	 * @param string                        $expected Expected date, Y-m-d.
	 * @param array<int, array<int, mixed>> $lines    List of [ product_id, qty ]; the same product twice is merged.
	 * @return int|WP_Error The new shipment ID.
	 */
	public static function create( string $supplier, string $expected, array $lines ) {
		global $wpdb;
		$clean = ShipmentRules::validate( $supplier, $expected, $lines );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		if ( self::count_active() >= self::CAP ) {
			return new WP_Error( 'perfinc_cap', __( 'You have 5,000 shipments recorded, the most this plugin keeps. Delete or cancel old shipments to add more.', 'performant-incoming-stock' ) );
		}
		$inserted = Lines::quietly(
			fn() => $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				Lifecycle::shipments_table(),
				array(
					'supplier' => $clean['supplier'],
					'expected' => $expected,
					'status'   => 'open',
					'created'  => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%s' )
			)
		);
		if ( 1 !== $inserted ) {
			return self::db_error();
		}
		$id = (int) $wpdb->insert_id;
		foreach ( $clean['lines'] as $product_id => $qty ) {
			if ( ! Lines::insert( $id, $product_id, $qty ) ) {
				Lines::delete_for_shipment( $id );
				self::delete_row( $id );
				return self::db_error();
			}
		}
		return $id;
	}

	/**
	 * One shipment with its lines.
	 *
	 * @param int $id Shipment ID.
	 * @return array<string, mixed>|null The row plus `lines`, or null.
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = Lines::quietly(
			fn() => $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				$wpdb->prepare( 'SELECT id, supplier, expected, status, created, freight, duty, fees, allocation FROM %i WHERE id = %d', Lifecycle::shipments_table(), $id ),
				ARRAY_A
			)
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['id']    = (int) $row['id'];
		$row['lines'] = Lines::for_shipment( $id );
		return $row;
	}

	/**
	 * Change an open shipment (F4). Lines may be added; a quantity may not drop below `received`; a received line stays.
	 *
	 * @param int                           $id       Shipment ID.
	 * @param string                        $supplier Supplier name.
	 * @param string                        $expected Expected date, Y-m-d.
	 * @param array<int, array<int, mixed>> $lines    List of [ product_id, qty ].
	 * @return true|WP_Error
	 */
	public static function update( int $id, string $supplier, string $expected, array $lines ) {
		global $wpdb;
		$current = self::get( $id );
		if ( null === $current || 'open' !== $current['status'] ) {
			return new WP_Error( 'perfinc_not_open', __( 'Only an open shipment can be changed.', 'performant-incoming-stock' ) );
		}
		$clean = ShipmentRules::validate( $supplier, $expected, $lines );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$plan = ShipmentRules::plan_lines( $current['lines'], $clean['lines'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$updated = Lines::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				Lifecycle::shipments_table(),
				array(
					'supplier' => $clean['supplier'],
					'expected' => $expected,
				),
				array( 'id' => $id ),
				array( '%s', '%s' ),
				array( '%d' )
			)
		);
		if ( false === $updated ) {
			return self::db_error();
		}
		return self::apply_plan( $id, $plan ) ? true : self::db_error();
	}

	/**
	 * Store a shipment's freight, duty, fees and allocation method (SPEC §7 Landed cost). Not on a cancelled shipment.
	 *
	 * @param int    $id         Shipment ID.
	 * @param string $freight    Freight in the store's currency.
	 * @param string $duty       Duty in the store's currency.
	 * @param string $fees       Other fees in the store's currency.
	 * @param string $allocation value, quantity or weight.
	 * @return true|WP_Error
	 */
	public static function set_costs( int $id, string $freight, string $duty, string $fees, string $allocation ) {
		global $wpdb;
		$valid = ShipmentRules::validate_costs( array( $freight, $duty, $fees ), $allocation );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$status = Lines::quietly( fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', Lifecycle::shipments_table(), $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		if ( null === $status || 'cancelled' === $status ) {
			return new WP_Error( 'perfinc_cancelled', __( 'Costs can be entered only on a shipment that is not cancelled.', 'performant-incoming-stock' ) );
		}
		// The status is checked again in the update, so a cancel in between wins.
		$sql  = $wpdb->prepare( "UPDATE %i SET freight = %s, duty = %s, fees = %s, allocation = %s WHERE id = %d AND status <> 'cancelled'", Lifecycle::shipments_table(), $freight, $duty, $fees, $allocation, $id );
		$done = Lines::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return false === $done ? self::db_error() : true;
	}

	/**
	 * Cancel an open shipment. A cancelled shipment stays cancelled.
	 *
	 * @param int $id Shipment ID.
	 * @return true|WP_Error
	 */
	public static function cancel( int $id ) {
		global $wpdb;
		$sql  = $wpdb->prepare( "UPDATE %i SET status = 'cancelled' WHERE id = %d AND status = 'open'", Lifecycle::shipments_table(), $id );
		$done = Lines::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		if ( 1 === $done ) {
			return true;
		}
		if ( false === $done ) {
			return self::db_error();
		}
		return new WP_Error( 'perfinc_not_open', __( 'Only an open shipment can be cancelled.', 'performant-incoming-stock' ) );
	}

	/**
	 * Delete a shipment and its lines, unless something was received (F4: cancel only).
	 *
	 * @param int $id Shipment ID.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ) {
		foreach ( Lines::for_shipment( $id ) as $line ) {
			if ( $line['received'] > 0 ) {
				return self::has_receipts();
			}
		}
		if ( ! Lines::delete_for_shipment( $id ) || ! self::delete_row( $id ) ) {
			return self::db_error();
		}
		return true;
	}

	/**
	 * Mark an open shipment received when every line is full.
	 *
	 * @param int $id Shipment ID.
	 * @return bool True when the status changed.
	 */
	public static function mark_received_if_full( int $id ): bool {
		global $wpdb;
		$sql  = $wpdb->prepare(
			"UPDATE %i SET status = 'received' WHERE id = %d AND status = 'open' AND EXISTS (SELECT 1 FROM %i WHERE shipment_id = %d) AND NOT EXISTS (SELECT 1 FROM %i WHERE shipment_id = %d AND received < qty)",
			Lifecycle::shipments_table(),
			$id,
			Lifecycle::lines_table(),
			$id,
			Lifecycle::lines_table(),
			$id
		);
		$done = Lines::quietly( fn() => $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		return 1 === $done;
	}

	/**
	 * One page of shipments for the list screen, with line counts and unit sums. Two queries.
	 *
	 * @param array<string, mixed> $args status, orderby (expected|status), order (asc|desc), paged.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function page( array $args = array() ): array {
		global $wpdb;
		$status = isset( $args['status'] ) && in_array( $args['status'], array( 'open', 'received', 'cancelled' ), true ) ? $args['status'] : '';
		$dir    = isset( $args['order'] ) && 'desc' === strtolower( (string) $args['order'] ) ? 'DESC' : 'ASC';
		$offset = ( max( 1, (int) ( $args['paged'] ?? 1 ) ) - 1 ) * self::PER_PAGE;
		// Each query is one literal: the sort is chosen here, never interpolated into SQL.
		$by_status = isset( $args['orderby'] ) && 'status' === $args['orderby'];
		$desc      = 'DESC' === $dir;
		// An empty status matches every row: the filter is a placeholder pair, so no prepared fragment is interpolated.
		$params = array( Lifecycle::shipments_table(), Lifecycle::lines_table(), $status, $status, self::PER_PAGE, $offset );
		if ( $by_status ) {
			$sql = $desc
				? $wpdb->prepare( 'SELECT s.id, s.supplier, s.expected, s.status, s.created, COUNT(l.id) AS `lines`, COALESCE(SUM(l.qty), 0) AS units, COALESCE(SUM(l.received), 0) AS units_received FROM %i s LEFT JOIN %i l ON l.shipment_id = s.id WHERE ( %s = \'\' OR s.status = %s ) GROUP BY s.id ORDER BY s.status DESC, s.expected ASC, s.id ASC LIMIT %d OFFSET %d', ...$params ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Spread from $params.
				: $wpdb->prepare( 'SELECT s.id, s.supplier, s.expected, s.status, s.created, COUNT(l.id) AS `lines`, COALESCE(SUM(l.qty), 0) AS units, COALESCE(SUM(l.received), 0) AS units_received FROM %i s LEFT JOIN %i l ON l.shipment_id = s.id WHERE ( %s = \'\' OR s.status = %s ) GROUP BY s.id ORDER BY s.status ASC, s.expected ASC, s.id ASC LIMIT %d OFFSET %d', ...$params ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Spread from $params.
		} else {
			$sql = $desc
				? $wpdb->prepare( 'SELECT s.id, s.supplier, s.expected, s.status, s.created, COUNT(l.id) AS `lines`, COALESCE(SUM(l.qty), 0) AS units, COALESCE(SUM(l.received), 0) AS units_received FROM %i s LEFT JOIN %i l ON l.shipment_id = s.id WHERE ( %s = \'\' OR s.status = %s ) GROUP BY s.id ORDER BY s.expected DESC, s.id ASC LIMIT %d OFFSET %d', ...$params ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Spread from $params.
				: $wpdb->prepare( 'SELECT s.id, s.supplier, s.expected, s.status, s.created, COUNT(l.id) AS `lines`, COALESCE(SUM(l.qty), 0) AS units, COALESCE(SUM(l.received), 0) AS units_received FROM %i s LEFT JOIN %i l ON l.shipment_id = s.id WHERE ( %s = \'\' OR s.status = %s ) GROUP BY s.id ORDER BY s.expected ASC, s.id ASC LIMIT %d OFFSET %d', ...$params ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- Spread from $params.
		}
		$total = Lines::quietly( fn() => $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i s WHERE ( %s = '' OR s.status = %s )", Lifecycle::shipments_table(), $status, $status ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared.
		$rows  = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		$rows  = is_array( $rows ) ? $rows : array();
		foreach ( $rows as &$row ) {
			foreach ( array( 'id', 'lines', 'units', 'units_received' ) as $key ) {
				$row[ $key ] = (int) $row[ $key ];
			}
		}
		unset( $row );
		return array(
			'rows'  => $rows,
			'total' => (int) $total,
		);
	}

	/**
	 * Write a plan from plan_lines().
	 *
	 * @param int                                                              $id   Shipment ID.
	 * @param array{set: array<int, int>, delete: int[], add: array<int, int>} $plan Changes.
	 */
	private static function apply_plan( int $id, array $plan ): bool {
		$ok = true;
		foreach ( $plan['set'] as $line_id => $qty ) {
			$ok = Lines::set_qty( $line_id, $qty ) && $ok;
		}
		foreach ( $plan['delete'] as $line_id ) {
			$ok = Lines::delete( $line_id ) && $ok;
		}
		foreach ( $plan['add'] as $product_id => $qty ) {
			$ok = Lines::insert( $id, $product_id, $qty ) && $ok;
		}
		return $ok;
	}

	/**
	 * Shipments that are not cancelled. A missing table counts as none.
	 */
	private static function count_active(): int {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status <> 'cancelled'", Lifecycle::shipments_table() );
		return (int) Lines::quietly( fn() => $wpdb->get_var( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
	}

	/**
	 * Delete the shipment row only.
	 *
	 * @param int $id Shipment ID.
	 */
	private static function delete_row( int $id ): bool {
		global $wpdb;
		$done = Lines::quietly(
			fn() => $wpdb->delete( Lifecycle::shipments_table(), array( 'id' => $id ), array( '%d' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
		);
		return false !== $done;
	}

	/**
	 * The error for a refused change to a shipment that has receipts.
	 */
	private static function has_receipts(): WP_Error {
		return new WP_Error( 'perfinc_has_receipts', __( 'Some of this shipment was already received. Cancel it instead.', 'performant-incoming-stock' ) );
	}

	/**
	 * The error for a database failure.
	 */
	private static function db_error(): WP_Error {
		return new WP_Error( 'perfinc_db', __( 'The database refused the change. Try again, or deactivate and activate the plugin to rebuild its tables.', 'performant-incoming-stock' ) );
	}
}
