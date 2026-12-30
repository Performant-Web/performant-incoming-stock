<?php
/**
 * The reorder report: what is listed, in what order, incoming and suggested, paging at scale (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ReorderTable;
use Performant\IncomingStock\Admin\Screen;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\ReorderReport;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers ReorderReport and Admin\ReorderTable.
 */
class ReorderReportTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		Lifecycle::install();
		set_current_screen( 'dashboard' );
		update_option( 'woocommerce_notify_low_stock_amount', 2 );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * A managed simple product.
	 *
	 * @param int      $stock  Stock.
	 * @param int|null $point  Reorder point, or null.
	 * @param int|null $target Target, or null.
	 * @param bool     $manage Whether it manages stock.
	 */
	private function simple( int $stock, ?int $point, ?int $target = null, bool $manage = true ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . $stock );
		$product->set_manage_stock( $manage );
		if ( $manage ) {
			$product->set_stock_quantity( $stock );
		}
		if ( null !== $point ) {
			$product->update_meta_data( '_perfinc_reorder_point', (string) $point );
		}
		if ( null !== $target ) {
			$product->update_meta_data( '_perfinc_target', (string) $target );
		}
		return $product->save();
	}

	private function ids( array $page ): array {
		return array_map( fn( $row ) => $row['id'], $page['rows'] );
	}

	public function test_lists_products_at_or_below_threshold_in_order(): void {
		$a = $this->simple( 2, 5 );
		$b = $this->simple( 5, 5 );
		$this->simple( 6, 5 );
		$d = $this->simple( 1, null );
		$this->simple( 0, null, null, false );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 0 );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_manage_stock( false );
		$variation->save();

		$page = ReorderReport::page( 1 );
		$this->assertSame( array( $d, $a, $b ), $this->ids( $page ) );
		$this->assertSame( 3, $page['total'] );
		$this->assertTrue( $page['rows'][0]['from_store'] );
		$this->assertFalse( $page['rows'][1]['from_store'] );
	}

	public function test_fourth_product_shows_low_stock_threshold_note(): void {
		$this->simple( 1, null );
		$table = new ReorderTable();
		ob_start();
		$table->prepare_items();
		$table->display();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '(low stock threshold)', $html );
	}

	public function test_incoming_counts_open_remainder_and_suggested_quantity(): void {
		$id = $this->simple( 2, 5, 40 );
		Shipments::create( 'Open', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 30 ), array( array( $id, 10 ) ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET received = 3 WHERE product_id = %d', Lifecycle::lines_table(), $id ) ); // phpcs:ignore WordPress.DB
		$cancelled = Shipments::create( 'Gone', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 30 ), array( array( $id, 50 ) ) );
		Shipments::cancel( (int) $cancelled );

		$row = ReorderReport::page( 1 )['rows'][0];
		$this->assertSame( 7, $row['incoming'] );
		$this->assertSame( 31, $row['suggested'] );
	}

	public function test_large_catalogue_pages_in_sql_within_budget(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixture built with raw SQL for speed.
		update_option( 'woocommerce_notify_low_stock_amount', 5 );
		$expected = array();
		$lookup   = array();
		$metas    = array();
		for ( $i = 0; $i < 10000; $i++ ) {
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_type'         => 'product',
					'post_status'       => 'publish',
					'post_title'        => 'Bulk ' . $i,
					'post_date'         => '2030-01-01 00:00:00',
					'post_date_gmt'     => '2030-01-01 00:00:00',
					'post_modified'     => '2030-01-01 00:00:00',
					'post_modified_gmt' => '2030-01-01 00:00:00',
				)
			); // phpcs:ignore WordPress.DB
			$id    = (int) $wpdb->insert_id;
			$stock = $i < 2500 ? $i % 5 : 100;
			if ( $i < 2500 ) {
				$expected[] = array( $stock, $id );
			}
			$lookup[] = $wpdb->prepare( '(%d, %d)', $id, $stock );
			$metas[]  = $wpdb->prepare( "(%d, '_manage_stock', 'yes')", $id );
		}
		$wpdb->query( "INSERT INTO {$wpdb->wc_product_meta_lookup} (product_id, stock_quantity) VALUES " . implode( ',', $lookup ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $metas ) ); // phpcs:ignore WordPress.DB
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		usort( $expected, fn( $x, $y ) => array( $x[0], $x[1] ) <=> array( $y[0], $y[1] ) );
		$ids = array_column( $expected, 1 );

		$first = ReorderReport::page( 1 );
		$this->assertSame( 2500, $first['total'] );
		$this->assertSame( array_slice( $ids, 0, 20 ), $this->ids( $first ) );

		$before = count( (array) $wpdb->queries );
		$last   = ReorderReport::page( 125 );
		$ours   = 0;
		foreach ( array_slice( (array) $wpdb->queries, $before ) as $query ) {
			if ( false !== strpos( $query[0], 'perfinc_' ) ) {
				++$ours;
			}
		}
		$this->assertSame( array_slice( $ids, 2480, 20 ), $this->ids( $last ) );
		$this->assertCount( 20, $last['rows'] );
		$this->assertLessThanOrEqual( 6, $ours );
	}

	public function test_editor_gets_403_and_empty_state_text_shows(): void {
		$_GET['action'] = 'reorder';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			Screen::render();
			$this->fail( 'Expected a 403.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}

		$table = new ReorderTable();
		ob_start();
		$table->prepare_items();
		$table->display();
		$this->assertStringContainsString( 'No products are at or below their reorder point.', (string) ob_get_clean() );
	}
}
