<?php
/**
 * The admin screen: menu, list, paging, sorting, budget, missing tables (SPEC §9, §10).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\Screen;
use Performant\IncomingStock\Admin\ShipmentsTable;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use Performant\IncomingStock\Status;
use WP_UnitTestCase;

/**
 * Covers Admin\Screen and Admin\ShipmentsTable.
 */
class ScreenTest extends WP_UnitTestCase {

	/**
	 * Tables and a clean request for each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		set_current_screen( 'dashboard' );
		Status::forget();
	}

	/**
	 * Clean the request.
	 */
	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function seed( int $n ): void {
		global $wpdb;
		$table  = Lifecycle::shipments_table();
		$values = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$status   = array( 'open', 'received', 'cancelled' )[ $i % 3 ];
			$date     = gmdate( 'Y-m-d', strtotime( '2030-01-01' ) + ( $i % 40 ) * 86400 );
			$values[] = $wpdb->prepare( '(%s, %s, %s, NOW())', 'S' . $i, $date, $status );
		}
		$wpdb->query( "INSERT INTO {$table} (supplier, expected, status, created) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
	}

	private function render(): string {
		$table = new ShipmentsTable();
		ob_start();
		$table->prepare_items();
		$table->display();
		return (string) ob_get_clean();
	}

	private function ids( string $html ): array {
		preg_match_all( '/<strong><a href="[^"]*">#(\d+)<\/a>/', $html, $m );
		return array_map( 'intval', $m[1] );
	}

	public function test_menu_for_shop_manager_only(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test.
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		wp_get_current_user()->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		Screen::add_menu();
		$this->assertSame( 'perfinc', $submenu['woocommerce'][0][2] );

		foreach ( array( 'editor', 'customer' ) as $role ) {
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test.
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertFalse( user_can( get_current_user_id(), 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
			Screen::add_menu();
			$this->assertEmpty( $submenu['woocommerce'] ?? array() );
		}
	}

	public function test_empty_state_text(): void {
		$this->assertStringContainsString( 'No shipments recorded. Add one to show shoppers when a product is coming back.', $this->render() );
	}

	public function test_paging(): void {
		$this->seed( 45 );
		$this->assertCount( 20, $this->ids( $this->render() ) );
		$_GET['paged'] = '3';
		$this->assertCount( 5, $this->ids( $this->render() ) );
	}

	public function test_sorting_matches_page_with_2000_and_filter(): void {
		$this->seed( 2000 );
		foreach ( array(
			array( 'expected', 'asc' ),
			array( 'expected', 'desc' ),
			array( 'status', 'asc' ),
			array( 'status', 'desc' ),
		) as $case ) {
			$_GET   = array(
				'orderby' => $case[0],
				'order'   => $case[1],
			);
			$page   = Shipments::page(
				array(
					'orderby' => $case[0],
					'order'   => $case[1],
				)
			);
			$expect = array_column( $page['rows'], 'id' );
			$this->assertSame( $expect, $this->ids( $this->render() ), implode( ' ', $case ) );
		}
		$_GET = array( 'status' => 'open' );
		$html = $this->render();
		$this->assertCount( 20, $this->ids( $html ) );
		$this->assertStringNotContainsString( 'Received</td>', $html );
		$this->assertStringNotContainsString( 'Cancelled</td>', $html );
	}

	public function test_query_budget_with_2000(): void {
		global $wpdb;
		$this->seed_with_lines( 2000 );
		$user = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $user );
		wp_get_current_user()->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		Status::forget();
		$ours  = array();
		$tally = static function ( $sql ) use ( &$ours, $wpdb ) {
			if ( false !== strpos( $sql, $wpdb->prefix . 'perfinc_' ) ) {
				$ours[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $tally );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		remove_filter( 'query', $tally );
		$this->assertLessThanOrEqual(
			6,
			count( $ours ),
			sprintf( "%d queries of ours (SPEC §10 allows 6):\n%s", count( $ours ), implode( "\n", $ours ) )
		);
		$this->assertStringContainsString( 'wp-list-table', $html );
		$this->assertStringContainsString( 'perfinc-status', $html );
		$this->assertStringContainsString( 'Copy diagnostics', $html );
	}

	private function seed_with_lines( int $n ): void {
		global $wpdb;
		$this->seed( $n );
		$lines = Lifecycle::lines_table();
		$ships = Lifecycle::shipments_table();
		$wpdb->query( "UPDATE {$ships} SET expected = '2020-01-01' WHERE id % 5 = 0" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$lines} (shipment_id, product_id, qty, received) SELECT id, 1, 5, 0 FROM {$ships}" ); // phpcs:ignore WordPress.DB
	}

	public function test_missing_tables_show_notice(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'The plugin&#039;s tables are missing.', $html );
		$this->assertStringNotContainsString( 'wp-list-table', $html );
	}
}
