<?php
/**
 * Status facts, states, Site Health and diagnostics (SPEC §8 F6).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\StatusHeader;
use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Lifecycle;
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

	public function test_header_query_budget_with_2000_shipments(): void {
		global $wpdb;
		$table = Lifecycle::shipments_table();
		$vals  = array();
		for ( $i = 0; $i < 2000; $i++ ) {
			$vals[] = $wpdb->prepare( '(%s, %s, %s, NOW())', 'S' . $i, '2030-01-01', array( 'open', 'received', 'cancelled' )[ $i % 3 ] );
		}
		$wpdb->query( "INSERT INTO {$table} (supplier, expected, status, created) VALUES " . implode( ',', $vals ) ); // phpcs:ignore WordPress.DB
		Status::forget();
		$ours  = 0;
		$tally = static function ( $sql ) use ( &$ours, $wpdb ) {
			if ( false !== strpos( $sql, $wpdb->prefix . 'perfinc_' ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $tally );
		ob_start();
		StatusHeader::render();
		StatusHeader::render_diagnostics();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		remove_filter( 'query', $tally );
		$this->assertLessThanOrEqual( 6, $ours );
	}
}
