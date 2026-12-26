<?php
/**
 * Status facts, states, Site Health and diagnostics (SPEC §8 F6).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use Performant\IncomingStock\Status;
use WP_UnitTestCase;

/**
 * Covers Status and Admin\StatusHeader.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		delete_option( 'perfinc_state' );
		delete_option( 'perfinc_log' );
		Status::forget();
	}

	private function make( string $supplier, string $date ): int {
		$id = Shipments::create( $supplier, '2030-01-01', array( array( 1, 5 ) ) );
		$this->assertIsInt( $id );
		global $wpdb;
		$wpdb->update( Lifecycle::shipments_table(), array( 'expected' => $date ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		return $id;
	}

	private function state( int $last, string $error = '' ): array {
		update_option(
			'perfinc_state',
			array(
				'last_rollover' => $last,
				'last_error'    => $error,
			)
		);
		Status::forget();
		return Status::state();
	}

	public function test_facts_count_open_shipments_and_past_lines(): void {
		global $wpdb;
		$this->make( 'A', gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) );
		$this->make( 'B', '2030-01-01' );
		$done = $this->make( 'C', gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) );
		$wpdb->update( Lifecycle::shipments_table(), array( 'status' => 'received' ), array( 'id' => $done ) ); // phpcs:ignore WordPress.DB
		Status::forget();
		$facts = Status::facts();
		$this->assertSame( 2, $facts['open'] );
		$this->assertSame( 1, $facts['past'] );
	}

	public function test_states(): void {
		$this->assertSame( 'green', $this->state( time() - DAY_IN_SECONDS )['color'] );
		$amber = $this->state( time() - 3 * DAY_IN_SECONDS );
		$this->assertSame( 'amber', $amber['color'] );
		$this->assertStringContainsString( 'has not run since', $amber['cause'] );
		$this->assertStringContainsString( 'Scheduled Actions', $amber['fix'] );
		$this->assertSame( 'amber', $this->state( time(), 'Boom' )['color'] );
	}

	public function test_red_when_tables_missing(): void {
		global $wpdb;
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::lines_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB
		Status::forget();
		$this->assertSame( 'red', Status::state()['color'] );
		$this->assertSame( 'critical', Status::site_health_test()['status'] );
	}

	public function test_site_health_statuses_and_info_section(): void {
		$this->state( time() );
		$this->assertSame( 'good', Status::site_health_test()['status'] );
		$this->state( time() - 3 * DAY_IN_SECONDS );
		$this->assertSame( 'recommended', Status::site_health_test()['status'] );
		$this->assertArrayHasKey( 'performant-incoming-stock', Status::add_debug_information( array() ) );
		$this->assertArrayHasKey( 'perfinc_rollover', Status::add_test( array() )['direct'] );
	}

	public function test_diagnostics_has_facts_and_no_names_or_path(): void {
		$this->make( 'Secret Supplier Ltd', '2030-01-01' );
		Events::record( 'rollover', 'purged', 'ok', array( 'qty' => 3 ) );
		Status::forget();
		$text = Status::diagnostics_text();
		$this->assertStringContainsString( PERFINC_VERSION, $text );
		$this->assertStringContainsString( 'perfinc_db_version: ' . Lifecycle::DB_VERSION, $text );
		$this->assertStringContainsString( 'rollover purged ok', $text );
		$this->assertStringNotContainsString( 'Secret Supplier', $text );
		$path = (string) wp_parse_url( home_url( '/some/path' ), PHP_URL_PATH );
		$this->assertStringNotContainsString( $path, $text );
	}

	public function test_counts_match_the_fixture_per_status(): void {
		global $wpdb;
		$ships = Lifecycle::shipments_table();
		$lines = Lifecycle::lines_table();
		$vals  = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$date   = 0 === $i % 5 ? '2020-01-01' : '2030-01-01';
			$vals[] = $wpdb->prepare( '(%s, %s, %s, NOW())', 'S' . $i, $date, array( 'open', 'received', 'cancelled' )[ $i % 3 ] );
		}
		$wpdb->query( "INSERT INTO {$ships} (supplier, expected, status, created) VALUES " . implode( ',', $vals ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$lines} (shipment_id, product_id, qty, received) SELECT id, 1, 5, 0 FROM {$ships}" ); // phpcs:ignore WordPress.DB
		Status::forget();
		$expect_open = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ships} WHERE status = 'open'" ); // phpcs:ignore WordPress.DB
		$expect_past = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ships} WHERE status = 'open' AND expected < CURDATE()" ); // phpcs:ignore WordPress.DB
		$this->assertGreaterThan( 0, $expect_past );
		$facts = Status::facts();
		$this->assertSame( $expect_open, $facts['open'] );
		$this->assertSame( $expect_past, $facts['past'] );
		$counts = Status::status_counts();
		foreach ( array( 'open', 'received', 'cancelled' ) as $status ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $ships, $status ) ); // phpcs:ignore WordPress.DB
			$this->assertSame( $n, $counts[ $status ] );
			$this->assertStringContainsString( $status . ' ' . $n, Status::diagnostics_text() );
		}
	}

	public function test_event_lines_carry_ids_and_counts_only(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Secret Widget' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->save();
		$id   = Shipments::create( 'Jane Example Supplies', '2030-01-01', array( array( $product->get_id(), 5 ) ) );
		$line = Lines::for_shipment( (int) $id )[0]['id'];
		$this->assertSame( 'received', Receiver::receive_line( (int) $line, 0, 2 )['code'] );
		Status::forget();
		$text = Status::diagnostics_text();
		$this->assertStringNotContainsString( 'Jane Example Supplies', $text );
		$this->assertStringNotContainsString( 'Secret Widget', $text );
		$events = Events::lines( 20 );
		$this->assertNotEmpty( $events );
		foreach ( $events as $e ) {
			foreach ( (array) ( $e['data'] ?? array() ) as $value ) {
				foreach ( (array) $value as $v ) {
					$this->assertIsInt( $v );
				}
			}
		}
	}
}
