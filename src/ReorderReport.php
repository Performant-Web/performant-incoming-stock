<?php
/**
 * The queries behind the reorder report: one page of listed products and their numbers (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use Performant\IncomingStock\Admin\ReorderFields;

/**
 * Reads only. The page of rows and the total come from WooCommerce's lookup table in SQL, so paging is stable
 * and cheap on a large catalogue; incoming, lead time and target are read for the page's products only.
 */
final class ReorderReport {

	/**
	 * Rows per page.
	 */
	public const PER_PAGE = 20;

	/**
	 * One page of the report.
	 *
	 * @param int $paged    Page number, from 1.
	 * @param int $per_page Rows per page (the CSV download reads in larger batches).
	 * @return array{rows: array<int, array<string, mixed>>, total: int, missing_lookup: bool}
	 */
	public static function page( int $paged, int $per_page = self::PER_PAGE ): array {
		global $wpdb;
		$empty     = array(
			'rows'           => array(),
			'total'          => 0,
			'missing_lookup' => false,
		);
		$store_low = (int) get_option( 'woocommerce_notify_low_stock_amount', 2 );
		$from      = self::from_where( $store_low );
		$count     = Lines::quietly( fn() => $wpdb->get_var( "SELECT COUNT(*) {$from}" ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Built by from_where() with prepare().
		$total     = (int) $count;
		if ( 0 === $total ) {
			// A COUNT always returns a row, so null means the query failed: check the lookup table only then.
			$empty['missing_lookup'] = null === $count && ! self::lookup_exists();
			return $empty;
		}
		$offset = ( max( 1, $paged ) - 1 ) * $per_page;
		$sql    = $wpdb->prepare( "SELECT l.product_id, l.stock_quantity, p.post_parent, rp.meta_value AS point, lw.meta_value AS low {$from} ORDER BY l.stock_quantity ASC, l.product_id ASC LIMIT %d OFFSET %d", $per_page, $offset ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $from is prepared.
		$found  = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$found  = is_array( $found ) ? $found : array();
		$ids    = array_map( fn( $row ) => (int) $row['product_id'], $found );

		$incoming = self::incoming( $ids );
		update_meta_cache( 'post', $ids );
		$rows = array();
		foreach ( $found as $row ) {
			$rows[] = self::build_row( $row, $store_low, $incoming );
		}
		return array(
			'rows'           => $rows,
			'total'          => $total,
			'missing_lookup' => false,
		);
	}

	/**
	 * One row of the report from the page query's row.
	 *
	 * @param array<string, mixed> $row      The page query's row.
	 * @param int                  $store_low The store's low stock threshold.
	 * @param array<int, int>      $incoming  Incoming quantity by product ID.
	 * @return array<string, mixed>
	 */
	private static function build_row( array $row, int $store_low, array $incoming ): array {
		$id       = (int) $row['product_id'];
		$point    = self::whole( $row['point'] );
		$product  = self::whole( $row['low'] );
		$stock    = (int) round( (float) $row['stock_quantity'] );
		$target   = self::whole( get_post_meta( $id, ReorderFields::TARGET, true ) );
		$lead     = self::whole( get_post_meta( $id, ReorderFields::LEAD_DAYS, true ) );
		$incoming = $incoming[ $id ] ?? 0;
		return array(
			'id'         => $id,
			'parent_id'  => (int) $row['post_parent'],
			'stock'      => $stock,
			'threshold'  => ReorderRules::threshold( $point, $product, $store_low ),
			'from_store' => null === $point && null === $product,
			'lead_days'  => $lead,
			'target'     => $target,
			'incoming'   => $incoming,
			'suggested'  => ReorderRules::suggest( $target, $stock, $incoming ),
		);
	}

	/**
	 * A stored number as an int, or null when it is empty.
	 *
	 * @param mixed $value Meta value.
	 */
	private static function whole( $value ): ?int {
		return ( is_scalar( $value ) && '' !== (string) $value ) ? (int) $value : null;
	}

	/**
	 * Whether WooCommerce's product lookup table exists.
	 */
	private static function lookup_exists(): bool {
		global $wpdb;
		$table = $wpdb->wc_product_meta_lookup ?? '';
		if ( '' === $table ) {
			return false;
		}
		$found = Lines::quietly( fn() => $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB
		return $table === $found;
	}

	/**
	 * The FROM and WHERE of the report, shared by the count and the page. Listed: published or private
	 * simple products and variations (with a published or private parent) that manage their own stock and are
	 * at or below their threshold.
	 *
	 * @param int $store_low The store's low stock threshold.
	 */
	private static function from_where( int $store_low ): string {
		global $wpdb;
		return $wpdb->prepare(
			"FROM {$wpdb->wc_product_meta_lookup} l
			INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id
			LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent
			INNER JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = '_manage_stock' AND ms.meta_value = 'yes'
			LEFT JOIN {$wpdb->postmeta} rp ON rp.post_id = p.ID AND rp.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} lw ON lw.post_id = p.ID AND lw.meta_key = '_low_stock_amount'
			WHERE l.stock_quantity IS NOT NULL
			AND (
				( p.post_type = 'product' AND p.post_status IN ('publish','private') AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->term_relationships} tr
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
					INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN ('variable','grouped','external')
					WHERE tr.object_id = p.ID ) )
				OR ( p.post_type = 'product_variation' AND p.post_status IN ('publish','private') AND pp.post_status IN ('publish','private') )
			)
			AND l.stock_quantity <= CAST( COALESCE( NULLIF( rp.meta_value, '' ), NULLIF( lw.meta_value, '' ), %d ) AS SIGNED )",
			ReorderFields::POINT,
			$store_low
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from $wpdb; the literals are fixed.
	}

	/**
	 * Quantity still owed on open shipments, by product, for the given products. Cancelled and received
	 * shipments are not counted.
	 *
	 * @param array<int, int> $ids Product IDs.
	 * @return array<int, int>
	 */
	private static function incoming( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql   = $wpdb->prepare( "SELECT l.product_id, SUM( l.qty - l.received ) AS owed FROM %i l INNER JOIN %i s ON s.id = l.shipment_id WHERE s.status = 'open' AND l.product_id IN ({$marks}) GROUP BY l.product_id", array_merge( array( Lifecycle::lines_table(), Lifecycle::shipments_table() ), $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built above.
		$found = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$owed  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$owed[ (int) $row['product_id'] ] = max( 0, (int) $row['owed'] );
		}
		return $owed;
	}
}
