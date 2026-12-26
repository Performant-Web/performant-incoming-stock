<?php
/**
 * DateRules: which expected date a product shows today (SPEC §8 F2, Must never 2).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\DateRules;
use WP_UnitTestCase;

/**
 * Covers DateRules::date_for() and DateRules::today().
 */
class DateRulesTest extends WP_UnitTestCase {

	const TODAY = '2027-01-15';

	/**
	 * Build one line shaped like Lines::for_products() rows.
	 *
	 * @param string $expected Expected date, Y-m-d.
	 * @param string $status   Shipment status.
	 * @param int    $qty      Quantity on the line.
	 * @param int    $received Quantity received so far.
	 * @return array
	 */
	private function line( $expected, $status = 'open', $qty = 10, $received = 0 ) {
		return array(
			'expected' => $expected,
			'status'   => $status,
			'qty'      => $qty,
			'received' => $received,
		);
	}

	/**
	 * Cases for date_for(): each expected result is the date shown, or null.
	 *
	 * @return array<string, array{0: array, 1: ?string}>
	 */
	public function date_cases() {
		return array(
			'yesterday is not shown'       => array( array( $this->line( '2027-01-14' ) ), null ),
			'today is shown'               => array( array( $this->line( '2027-01-15' ) ), '2027-01-15' ),
			'tomorrow is shown'            => array( array( $this->line( '2027-01-16' ) ), '2027-01-16' ),
			'earliest open date wins'      => array( array( $this->line( '2027-03-10' ), $this->line( '2027-03-02' ) ), '2027-03-02' ),
			'cancelled earlier is skipped' => array( array( $this->line( '2027-03-02', 'cancelled' ), $this->line( '2027-03-10' ) ), '2027-03-10' ),
			'full earlier line is skipped' => array( array( $this->line( '2027-03-02', 'open', 10, 10 ), $this->line( '2027-03-10' ) ), '2027-03-10' ),
			'received shipment is null'    => array( array( $this->line( '2027-03-02', 'received' ) ), null ),
			'no lines is null'             => array( array(), null ),
			'zero date is null'            => array( array( $this->line( '0000-00-00' ) ), null ),
		);
	}

	/**
	 * Each case shows the date date_for() should return.
	 *
	 * @dataProvider date_cases
	 *
	 * @param array   $lines    Lines to choose from.
	 * @param ?string $expected Date that should show, or null.
	 */
	public function test_date_for_picks_the_date_to_show( array $lines, $expected ) {
		$this->assertSame( $expected, DateRules::date_for( $lines, self::TODAY ) );
	}

	public function test_date_for_does_not_touch_the_database() {
		global $wpdb;
		$before = $wpdb->num_queries;
		DateRules::date_for( array( $this->line( '2027-01-16' ) ), self::TODAY );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_today_uses_the_site_time_zone_in_auckland() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		// 2027-01-15 11:30 UTC is 2027-01-16 00:30 in Auckland (UTC+13).
		$this->assertSame( '2027-01-16', DateRules::today( gmmktime( 11, 30, 0, 1, 15, 2027 ) ) );
	}

	public function test_today_uses_the_site_time_zone_in_pago_pago() {
		update_option( 'timezone_string', 'Pacific/Pago_Pago' );
		// The same instant is 2027-01-15 01:30 in Pago Pago (UTC-11).
		$this->assertSame( '2027-01-15', DateRules::today( gmmktime( 11, 30, 0, 1, 15, 2027 ) ) );
	}

	/**
	 * 2027-03-14 is a daylight-saving day in Toronto (EDT, UTC-4 from 02:00). 23:59 local is 03:59 UTC on the 15th,
	 * and 00:01 local on the 15th is 04:01 UTC, so a UTC clock would move the day at the wrong minute.
	 */
	public function test_the_date_changes_at_local_midnight_not_utc() {
		update_option( 'timezone_string', 'America/Toronto' );
		$line = $this->line( '2027-03-14' );

		$at_2359 = DateRules::today( gmmktime( 3, 59, 0, 3, 15, 2027 ) );
		$this->assertSame( '2027-03-14', $at_2359 );
		$this->assertSame( '2027-03-14', DateRules::date_for( array( $line ), $at_2359 ) );

		$at_0001 = DateRules::today( gmmktime( 4, 1, 0, 3, 15, 2027 ) );
		$this->assertSame( '2027-03-15', $at_0001 );
		$this->assertNull( DateRules::date_for( array( $line ), $at_0001 ) );
	}

	public function test_a_line_for_the_local_day_is_shown_in_each_zone() {
		$now   = gmmktime( 11, 30, 0, 1, 15, 2027 );
		$lines = array( $this->line( '2027-01-16' ), $this->line( '2027-01-15' ) );

		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->assertSame( '2027-01-16', DateRules::date_for( $lines, DateRules::today( $now ) ) );

		update_option( 'timezone_string', 'Pacific/Pago_Pago' );
		$this->assertSame( '2027-01-15', DateRules::date_for( $lines, DateRules::today( $now ) ) );
	}
}
