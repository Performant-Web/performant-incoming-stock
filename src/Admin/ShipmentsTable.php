<?php
/**
 * The shipments list table (part of Admin\Screen, SPEC §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists shipments: status views with counts, sort by expected date or status, 20 per page.
 */
final class ShipmentsTable extends \WP_List_Table {

	private const STATUSES = array( 'open', 'received', 'cancelled' );

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'shipment',
				'plural'   => 'shipments',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Labels of the statuses.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'open'      => __( 'Open', 'performant-incoming-stock' ),
			'received'  => __( 'Received', 'performant-incoming-stock' ),
			'cancelled' => __( 'Cancelled', 'performant-incoming-stock' ),
		);
	}

	/**
	 * The status filter from the request, or ''.
	 */
	private function current_status(): string {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- A filter, changes nothing.
		return in_array( $status, self::STATUSES, true ) ? $status : '';
	}

	/**
	 * Load the current page.
	 */
	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Sorting and paging change nothing.
		$status  = $this->current_status();
		$orderby = isset( $_GET['orderby'] ) && 'status' === $_GET['orderby'] ? 'status' : 'expected';
		$order   = isset( $_GET['order'] ) && 'desc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ? 'desc' : 'asc';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$result = Shipments::page( compact( 'status', 'orderby', 'order', 'paged' ) );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->items           = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => Shipments::PER_PAGE,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'shipment' => __( 'Shipment', 'performant-incoming-stock' ),
			'supplier' => __( 'Supplier', 'performant-incoming-stock' ),
			'expected' => __( 'Expected', 'performant-incoming-stock' ),
			'status'   => __( 'Status', 'performant-incoming-stock' ),
			'units'    => __( 'Units', 'performant-incoming-stock' ),
			'lines'    => __( 'Lines', 'performant-incoming-stock' ),
		);
	}

	/**
	 * Sortable columns; Expected is the default, ascending.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'expected' => array( 'expected', true ),
			'status'   => array( 'status', false ),
		);
	}

	/**
	 * Status views with counts, from one grouped query.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		global $wpdb;
		$sql    = $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', Lifecycle::shipments_table() );
		$rows   = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		$counts = array_column( is_array( $rows ) ? $rows : array(), 'n', 'status' );
		$views  = array();
		$all    = array( '' => __( 'All', 'performant-incoming-stock' ) ) + self::labels();
		foreach ( $all as $status => $label ) {
			$n     = '' === $status ? array_sum( array_map( 'intval', $counts ) ) : (int) ( $counts[ $status ] ?? 0 );
			$url   = Screen::url( '' === $status ? array() : array( 'status' => $status ) );
			$class = $this->current_status() === $status ? ' class="current" aria-current="page"' : '';
			/* translators: 1: status name, 2: number of shipments. */
			$text = sprintf( _x( '%1$s <span class="count">(%2$d)</span>', 'status view', 'performant-incoming-stock' ), esc_html( $label ), $n );

			$views[ '' === $status ? 'all' : $status ] = sprintf( '<a href="%s"%s>%s</a>', esc_url( $url ), $class, $text );
		}
		return $views;
	}

	/**
	 * Empty state. A filter with no match gets WordPress's own text.
	 */
	public function no_items(): void {
		if ( '' !== $this->current_status() ) {
			esc_html_e( 'No items found.', 'performant-incoming-stock' );
			return;
		}
		esc_html_e( 'No shipments recorded. Add one to show shoppers when a product is coming back.', 'performant-incoming-stock' );
	}

	/**
	 * Shipment column: #id, linked to edit (open) or view (others), with the row action.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_shipment( $item ): string {
		$id      = (int) $item['id'];
		$open    = 'open' === $item['status'];
		$action  = $open ? 'edit' : 'view';
		$args    = array(
			'action' => $action,
			'id'     => $id,
		);
		$url     = esc_url( Screen::url( $args ) );
		$label   = $open ? __( 'Edit', 'performant-incoming-stock' ) : __( 'View', 'performant-incoming-stock' );
		$link    = sprintf( '<strong><a href="%s">#%d</a></strong>', $url, $id );
		$actions = array( $action => sprintf( '<a href="%s">%s</a>', $url, esc_html( $label ) ) );
		if ( $open ) {
			$actions['receive'] = self::receive_link( $id );
			$cancel             = wp_nonce_url( admin_url( 'admin-post.php?action=perfinc_cancel&id=' . $id ), 'perfinc_cancel_' . $id );
			$actions['cancel']  = sprintf( '<a href="%s">%s</a>', esc_url( $cancel ), esc_html__( 'Cancel', 'performant-incoming-stock' ) );
		}
		if ( 0 === (int) $item['units_received'] ) {
			$delete_args       = array(
				'action' => 'delete',
				'id'     => $id,
			);
			$actions['delete'] = sprintf( '<a href="%s">%s</a>', esc_url( Screen::url( $delete_args ) ), esc_html__( 'Delete', 'performant-incoming-stock' ) );
		}
		return $link . $this->row_actions( $actions );
	}

	/**
	 * The Receive row action.
	 *
	 * @param int $id Shipment ID.
	 */
	private static function receive_link( int $id ): string {
		$url = Screen::url(
			array(
				'action' => 'receive',
				'id'     => $id,
			)
		);
		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Receive', 'performant-incoming-stock' ) );
	}

	/**
	 * Supplier column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_supplier( $item ): string {
		return '' === (string) $item['supplier'] ? '—' : esc_html( (string) $item['supplier'] );
	}

	/**
	 * Expected column: the site's date format; "(passed)" on an open shipment whose date has gone.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_expected( $item ): string {
		$text = esc_html( (string) mysql2date( (string) get_option( 'date_format' ), $item['expected'] . ' 00:00:00' ) );
		if ( 'open' === $item['status'] && $item['expected'] < current_time( 'Y-m-d' ) ) {
			$text .= ' ' . esc_html__( '(passed)', 'performant-incoming-stock' );
		}
		return $text;
	}

	/**
	 * Status column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( $item ): string {
		return esc_html( self::labels()[ $item['status'] ] ?? (string) $item['status'] );
	}

	/**
	 * Units column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_units( $item ): string {
		/* translators: 1: units received, 2: units on the shipment. */
		return esc_html( sprintf( __( '%1$d of %2$d', 'performant-incoming-stock' ), $item['units_received'], $item['units'] ) );
	}

	/**
	 * Lines column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_lines( $item ): string {
		return (string) (int) $item['lines'];
	}
}
