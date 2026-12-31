<?php
/**
 * The reorder report table (part of Admin\Screen, SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ReorderReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists the products at or below their threshold: stock ascending, then ID, 20 per page. No other sort.
 */
final class ReorderTable extends \WP_List_Table {

	/**
	 * Whether WooCommerce's lookup table is missing.
	 *
	 * @var bool
	 */
	private bool $missing = false;

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'product',
				'plural'   => 'products',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Whether the lookup table is missing (after prepare_items()).
	 */
	public function lookup_missing(): bool {
		return $this->missing;
	}

	/**
	 * Load the current page.
	 */
	public function prepare_items(): void {
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification -- Paging changes nothing.
		$result = ReorderReport::page( $paged );

		$this->missing         = $result['missing_lookup'];
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = self::with_products( $result['rows'] );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => ReorderReport::PER_PAGE,
			)
		);
	}

	/**
	 * Prime the page's products and their parents in one go, then load each product once onto its row.
	 *
	 * @param array<int, array<string, mixed>> $rows Report rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_products( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row['id'];
			if ( $row['parent_id'] ) {
				$ids[] = (int) $row['parent_id'];
			}
		}
		if ( $ids ) {
			_prime_post_caches( array_unique( $ids ), true, true );
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['product'] = wc_get_product( (int) $row['id'] );
		}
		return $rows;
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'product'   => __( 'Product', 'performant-incoming-stock' ),
			'sku'       => __( 'SKU', 'performant-incoming-stock' ),
			'stock'     => __( 'Stock', 'performant-incoming-stock' ),
			'threshold' => __( 'Threshold', 'performant-incoming-stock' ),
			'lead'      => __( 'Lead time', 'performant-incoming-stock' ),
			'target'    => __( 'Target', 'performant-incoming-stock' ),
			'incoming'  => __( 'Incoming', 'performant-incoming-stock' ),
			'suggested' => __( 'Suggested', 'performant-incoming-stock' ),
		);
	}

	/**
	 * Print the table, or only the notice when WooCommerce's lookup table is missing.
	 */
	public function display(): void {
		if ( $this->missing ) {
			echo '<p>';
			$this->no_items();
			echo '</p>';
			return;
		}
		parent::display();
	}

	/**
	 * Empty state, or the missing lookup table notice.
	 */
	public function no_items(): void {
		if ( $this->missing ) {
			esc_html_e( "WooCommerce's product lookup table is missing. Regenerate it under WooCommerce → Status → Tools.", 'performant-incoming-stock' );
			return;
		}
		esc_html_e( "No products are at or below their reorder point. Set a reorder point on a product's Inventory tab, or the store's low stock threshold applies.", 'performant-incoming-stock' );
	}

	/**
	 * The edit link of the product, or of the parent for a variation.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private static function edit_url( array $item ): string {
		$edit_id = $item['parent_id'] ? (int) $item['parent_id'] : (int) $item['id'];
		return (string) get_edit_post_link( $edit_id, 'raw' );
	}

	/**
	 * Product column: the name (a variation shows its parent and attributes), linked to its edit screen.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_product( $item ): string {
		$product = $item['product'] ?? null;
		$name    = $product ? $product->get_name() : '#' . (int) $item['id'];
		return sprintf( '<strong><a href="%s">%s</a></strong>', esc_url( self::edit_url( $item ) ), esc_html( $name ) );
	}

	/**
	 * SKU column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_sku( $item ): string {
		$product = $item['product'] ?? null;
		$sku     = $product ? $product->get_sku() : '';
		return '' === $sku ? '—' : esc_html( $sku );
	}

	/**
	 * Stock column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_stock( $item ): string {
		return (string) (int) $item['stock'];
	}

	/**
	 * Threshold column, with a note when it fell back to the store's threshold.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_threshold( $item ): string {
		$text = (string) (int) $item['threshold'];
		if ( $item['from_store'] ) {
			$text .= ' ' . esc_html__( '(low stock threshold)', 'performant-incoming-stock' );
		}
		return $text;
	}

	/**
	 * Lead time column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_lead( $item ): string {
		return null === $item['lead_days'] ? '—' : (string) (int) $item['lead_days'];
	}

	/**
	 * Target column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_target( $item ): string {
		return null === $item['target'] ? '—' : (string) (int) $item['target'];
	}

	/**
	 * Incoming column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_incoming( $item ): string {
		return (string) (int) $item['incoming'];
	}

	/**
	 * Suggested column: the quantity, or a link to where a target is set.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_suggested( $item ): string {
		if ( null === $item['suggested'] ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( self::edit_url( $item ) ), esc_html__( 'Set a target', 'performant-incoming-stock' ) );
		}
		return '<strong>' . (int) $item['suggested'] . '</strong>';
	}

	/**
	 * Fallback for any column without a method.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		return '';
	}
}
