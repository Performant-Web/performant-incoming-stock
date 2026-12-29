<?php
/**
 * Accuracy: what the screens claim equals their source of truth (QUALITY §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ShipmentsTable;
use Performant\IncomingStock\Admin\StatusHeader;
use Performant\IncomingStock\Core\Jobs;
use Performant\IncomingStock\Display\ExpectedLine;
use Performant\IncomingStock\Jobs\RolloverJob;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use Performant\IncomingStock\Status;
use WP_UnitTestCase;

/**
 * One known state, each screen claim compared with literal expectations taken from the fixture.
 */
class AccuracyTest extends WP_UnitTestCase {

	/**
	 * Fixture.
	 *
	 * @var int
	 */
	private int $past_id;
	/**
	 * Fixture.
	 *
	 * @var int
	 */
	private int $future_id;
	/**
	 * Fixture.
	 *
	 * @var int
	 */
	private int $cancelled_id;
	/**
	 * Fixture.
	 *
	 * @var string
	 */
	private string $past_date;
	/**
	 * Fixture.
	 *
	 * @var string
	 */
	private string $future_date;
	/**
	 * Fixture.
	 *
	 * @var \WC_Product_Simple
	 */
	private \WC_Product_Simple $product;

	/**
	 * Sold-out product, a past and a future open shipment (the later one part received), and a cancelled one.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		delete_option( 'perfinc_state' );
		RolloverJob::unschedule();
		Status::forget();
		ExpectedLine::reset();
		remove_filter( 'woocommerce_get_stock_html', array( ExpectedLine::class, 'filter_stock_html' ), 10 );
		ExpectedLine::register();

		$this->product = $this->product( 'outofstock' );
		$other         = $this->product( 'outofstock' );
		$today         = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp -- Site-local day.

		$this->past_date   = gmdate( 'Y-m-d', $today - 3 * DAY_IN_SECONDS );
		$this->future_date = gmdate( 'Y-m-d', $today + 9 * DAY_IN_SECONDS );

		$this->past_id      = (int) Shipments::create( 'Early', $this->past_date, array( array( $this->product->get_id(), 4 ) ) );
		$this->future_id    = (int) Shipments::create( 'Late', $this->future_date, array( array( $this->product->get_id(), 10 ) ) );
		$this->cancelled_id = (int) Shipments::create( 'Gone', $this->future_date, array( array( $other->get_id(), 6 ) ) );
		Shipments::cancel( $this->cancelled_id );

		$line = Shipments::get( $this->future_id )['lines'][0]['id'];
		$this->assertTrue( Lines::add_received( (int) $line, 0, 3 ) );
	}

	/**
	 * Remove what the tests scheduled or cached, so nothing leaks into later tests.
	 */
	public function tear_down(): void {
		RolloverJob::unschedule();
		Status::forget();
		parent::tear_down();
	}

	private function product( string $status ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'A' . wp_generate_password( 5, false ) );
		$product->set_stock_status( $status );
		$product->save();
		return $product;
	}

	/**
	 * Rendered cells of one list row, by column.
	 *
	 * @return array<int, array<string, string>> Keyed by shipment ID.
	 */
	private function rendered_rows(): array {
		$table = new ShipmentsTable();
		$table->prepare_items();
		ob_start();
		$table->display_rows();
		$html = (string) ob_get_clean();

		$rows = array();
		foreach ( $table->items as $item ) {
			$rows[ (int) $item['id'] ] = array();
		}
		preg_match_all( '#<tr>(.*?)</tr>#s', $html, $trs );
		foreach ( $trs[1] as $tr ) {
			preg_match_all( '#<t[dh] class=[\'"][^\'"]*?column-(\w+)[^\'"]*[\'"][^>]*>(.*?)</t[dh]>#s', $tr, $cells, PREG_SET_ORDER );
			$cols = array();
			foreach ( $cells as $cell ) {
				$cols[ $cell[1] ] = trim( wp_strip_all_tags( preg_replace( '#<div class="row-actions">.*?</div>#s', '', $cell[2] ) ) );
			}
			preg_match( '/#(\d+)/', $cols['shipment'] ?? '', $m );
			$rows[ (int) ( $m[1] ?? 0 ) ] = $cols;
		}
		return $rows;
	}

	private function formatted( string $date ): string {
		return wp_date( get_option( 'date_format' ), strtotime( $date . ' 12:00 ' . wp_timezone_string() ) );
	}

	/**
	 * The next rollover time from the scheduler the plugin uses, or false when none is pending.
	 *
	 * @return int|false
	 */
	private function next_rollover() {
		return Jobs::uses_action_scheduler()
			? as_next_scheduled_action( RolloverJob::HOOK, null, Jobs::GROUP )
			: wp_next_scheduled( RolloverJob::HOOK );
	}

	public function test_list_rows_match_the_records(): void {
		$rows = $this->rendered_rows();

		// Literal expectations from the fixture, not computed from the records under test.
		$expected_rows = array(
			$this->past_id      => array(
				'expected' => $this->formatted( $this->past_date ) . ' (passed)',
				'units'    => '0 of 4',
				'status'   => 'Open',
				'lines'    => '1',
			),
			$this->future_id    => array(
				'expected' => $this->formatted( $this->future_date ),
				'units'    => '3 of 10',
				'status'   => 'Open',
				'lines'    => '1',
			),
			$this->cancelled_id => array(
				'expected' => $this->formatted( $this->future_date ),
				'units'    => '0 of 6',
				'status'   => 'Cancelled',
				'lines'    => '1',
			),
		);
		foreach ( $expected_rows as $id => $want ) {
			$this->assertArrayHasKey( $id, $rows );
			$this->assertSame( $want['expected'], $rows[ $id ]['expected'], "Expected column of #$id" );
			$this->assertSame( $want['units'], $rows[ $id ]['units'], "Units column of #$id" );
			$this->assertSame( $want['status'], $rows[ $id ]['status'], "Status column of #$id" );
			$this->assertSame( $want['lines'], $rows[ $id ]['lines'], "Lines column of #$id" );
		}

		// Sanity check only: the records are what the literals above assume.
		$this->assertSame( 'open', Shipments::get( $this->past_id )['status'] );
		$this->assertSame( $this->past_date, Shipments::get( $this->past_id )['expected'] );
		$this->assertSame( 'cancelled', Shipments::get( $this->cancelled_id )['status'] );
		$this->assertCount( 1, Lines::for_shipment( $this->future_id ) );
	}

	public function test_shopper_line_is_the_earliest_open_date_not_passed_and_stock_is_untouched(): void {
		ExpectedLine::reset();
		$html = wc_get_stock_html( $this->product );
		$this->assertStringContainsString( esc_html( 'Expected on ' . $this->formatted( $this->future_date ) ), $html );
		$this->assertStringNotContainsString( $this->formatted( $this->past_date ), $html );
		$this->assertSame( $this->future_date, ExpectedLine::date_for_product( $this->product->get_id() ) );

		$fresh = wc_get_product( $this->product->get_id() );
		$this->assertSame( 'outofstock', $fresh->get_stock_status() );
		$this->assertNull( $fresh->get_stock_quantity() );
	}

	public function test_status_header_facts_match_a_direct_count(): void {
		global $wpdb;
		$open = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open'", Lifecycle::shipments_table() ) ); // phpcs:ignore WordPress.DB
		$past = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i l JOIN %i s ON s.id = l.shipment_id WHERE s.status = 'open' AND l.received < l.qty AND s.expected < %s", Lifecycle::lines_table(), Lifecycle::shipments_table(), current_time( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 2, $open );
		$this->assertSame( 1, $past );

		Status::forget();
		ob_start();
		StatusHeader::render();
		$html = wp_strip_all_tags( (string) ob_get_clean() );
		$this->assertStringContainsString( '2 open shipments.', $html );
		$this->assertStringContainsString( '1 line is past its expected date', $html );
		$counts = Status::status_counts();
		$this->assertSame( 2, $counts['open'] );
		$this->assertSame( 1, $counts['cancelled'] );
		$this->assertSame( '2', Status::report()['Open shipments'] );
		$this->assertSame( '1', Status::report()['Lines past date'] );
	}

	public function test_site_health_follows_the_scheduled_job(): void {
		RolloverJob::ensure_scheduled();
		Status::forget();
		$this->assertIsInt( $this->next_rollover() );
		$this->assertTrue( Jobs::is_scheduled( RolloverJob::HOOK ) );
		$this->assertSame( 'good', Status::site_health_test()['status'] );
		$this->assertStringNotContainsString( 'not scheduled', Status::report()['Next rollover'] );

		RolloverJob::unschedule();
		Status::forget();
		$this->assertFalse( $this->next_rollover() );
		$this->assertFalse( Jobs::is_scheduled( RolloverJob::HOOK ) );
		$this->assertSame( 'recommended', Status::site_health_test()['status'] );
		$this->assertSame( 'not scheduled', Status::report()['Next rollover'] );
	}
}
