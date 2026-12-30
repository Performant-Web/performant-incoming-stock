<?php
/**
 * LandedCostRules: freight, duty and fees split over lines, and the weighted average (SPEC §7 Landed cost).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\LandedCostRules;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers LandedCostRules::allocate(), LandedCostRules::weighted() and the amount helpers.
 */
class LandedCostRulesTest extends WP_UnitTestCase {

	/**
	 * Build one line shaped like the input of LandedCostRules::allocate().
	 *
	 * @param int         $id   Line ID.
	 * @param int         $qty  Quantity.
	 * @param string|null $unit Unit cost before freight and duty.
	 * @param string|null $kg   Weight of one unit.
	 * @return array
	 */
	private function line( $id, $qty, $unit = '5.00', $kg = null ) {
		return array(
			'id'        => $id,
			'qty'       => $qty,
			'unit_cost' => $unit,
			'weight'    => $kg,
		);
	}

	/**
	 * Pull one field out of the allocation result, in line order.
	 *
	 * @param array  $rows  Result of allocate().
	 * @param string $field share or landed_unit.
	 * @return array
	 */
	private function column( $rows, $field ) {
		return array_column( $rows, $field );
	}

	/**
	 * Quantity split: the remainder goes to the last line by ID so the shares add up exactly.
	 */
	public function test_split_by_quantity_gives_remainder_to_last_line() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 1 ), $this->line( 2, 1 ), $this->line( 3, 1 ) ),
			'10.00',
			'quantity',
			2
		);

		$this->assertSame( array( '3.33', '3.33', '3.34' ), $this->column( $rows, 'share' ) );
		$this->assertSame( array( '8.33', '8.33', '8.34' ), $this->column( $rows, 'landed_unit' ) );
	}

	/**
	 * Value split: each share follows unit cost times quantity.
	 */
	public function test_split_by_value_follows_unit_cost_times_quantity() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 10, '2.00' ), $this->line( 2, 5, '8.00' ) ),
			'30.00',
			'value',
			2
		);

		$this->assertSame( array( '10.00', '20.00' ), $this->column( $rows, 'share' ) );
		$this->assertSame( array( '3.00', '12.00' ), $this->column( $rows, 'landed_unit' ) );
	}

	/**
	 * Weight split: each share follows weight times quantity.
	 */
	public function test_split_by_weight_follows_weight_times_quantity() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 2, '5.00', '1' ), $this->line( 2, 2, '5.00', '3' ) ),
			'8.00',
			'weight',
			2
		);

		$this->assertSame( array( '2.00', '6.00' ), $this->column( $rows, 'share' ) );
	}

	/**
	 * Weight split with fractional weights stays exact.
	 */
	public function test_split_by_weight_accepts_fractional_weights() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 1, '5.00', '0.5' ), $this->line( 2, 1, '5.00', '1.5' ) ),
			'4.00',
			'weight',
			2
		);

		$this->assertSame( array( '1.00', '3.00' ), $this->column( $rows, 'share' ) );
	}

	/**
	 * A line without a weight is refused and named, never guessed.
	 */
	public function test_weight_split_refuses_a_line_without_weight() {
		$result = LandedCostRules::allocate(
			array( $this->line( 1, 1, '5.00', '1' ), $this->line( 7, 1, '5.00', null ) ),
			'8.00',
			'weight',
			2
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfinc_no_weight', $result->get_error_code() );
		$this->assertSame( array( 7 ), $result->get_error_data()['ids'] );
	}

	/**
	 * A weight of zero counts as no weight.
	 */
	public function test_weight_split_refuses_zero_weight() {
		$result = LandedCostRules::allocate(
			array( $this->line( 1, 1, '5.00', '0' ) ),
			'8.00',
			'weight',
			2
		);

		$this->assertSame( 'perfinc_no_weight', $result->get_error_code() );
	}

	/**
	 * A line without a unit cost is refused for every method, and the IDs are listed.
	 */
	public function test_refuses_a_line_without_unit_cost() {
		$result = LandedCostRules::allocate(
			array( $this->line( 1, 1 ), $this->line( 4, 1, null ) ),
			'10.00',
			'quantity',
			2
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfinc_no_unit_cost', $result->get_error_code() );
		$this->assertSame( array( 4 ), $result->get_error_data()['ids'] );
	}

	/**
	 * Splitting by value with every unit cost at zero has nothing to split by.
	 */
	public function test_value_split_refuses_zero_total_value() {
		$result = LandedCostRules::allocate(
			array( $this->line( 1, 3, '0.00' ), $this->line( 2, 3, '0' ) ),
			'10.00',
			'value',
			2
		);

		$this->assertSame( 'perfinc_zero_value', $result->get_error_code() );
	}

	/**
	 * A currency without cents: 100 over three equal lines is 33, 33, 34.
	 */
	public function test_zero_decimal_currency_splits_in_whole_units() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 1, '5' ), $this->line( 2, 1, '5' ), $this->line( 3, 1, '5' ) ),
			'100',
			'quantity',
			0
		);

		$this->assertSame( array( '33', '33', '34' ), $this->column( $rows, 'share' ) );
	}

	/**
	 * No charges: every share is zero and the landed unit cost is the unit cost.
	 */
	public function test_zero_charges_leave_unit_cost_unchanged() {
		$rows = LandedCostRules::allocate(
			array( $this->line( 1, 2, '4.25' ), $this->line( 2, 1, '9.10' ) ),
			'0.00',
			'quantity',
			2
		);

		$this->assertSame( array( '0.00', '0.00' ), $this->column( $rows, 'share' ) );
		$this->assertSame( array( '4.25', '9.10' ), $this->column( $rows, 'landed_unit' ) );
	}

	/**
	 * Across 50 fixed random seeds and all three methods, the shares add up to the charges exactly.
	 */
	public function test_shares_always_add_up_to_the_charges() {
		$methods = array( 'value', 'quantity', 'weight' );
		for ( $seed = 1; $seed <= 50; $seed++ ) {
			$state = $seed;
			$lines = array();
			for ( $id = 1; $id <= 40; $id++ ) {
				$lines[] = $this->line( $id, $this->next_random( $state, 1, 500 ), sprintf( '%d.%02d', $this->next_random( $state, 1, 999 ), $this->next_random( $state, 0, 99 ) ), sprintf( '%d.%03d', $this->next_random( $state, 1, 50 ), $this->next_random( $state, 0, 999 ) ) );
			}
			$charges = sprintf( '%d.%02d', $this->next_random( $state, 0, 99999 ), $this->next_random( $state, 0, 99 ) );
			$method  = $methods[ $seed % 3 ];

			$rows = LandedCostRules::allocate( $lines, $charges, $method, 2 );

			$this->assertIsArray( $rows, "seed $seed" );
			$total = array_sum( array_map( 'intval', str_replace( '.', '', $this->column( $rows, 'share' ) ) ) );
			$this->assertSame( (int) str_replace( '.', '', $charges ), $total, "seed $seed, $method" );
		}
	}

	/**
	 * A 1,000-line shipment splits exactly, with the remainder on the last line.
	 */
	public function test_thousand_line_shipment_is_exact() {
		$lines = array();
		for ( $id = 1; $id <= 1000; $id++ ) {
			$lines[] = $this->line( $id, 1, '1.00' );
		}

		$rows = LandedCostRules::allocate( $lines, '1000.01', 'quantity', 2 );

		$this->assertCount( 1000, $rows );
		$this->assertSame( '1.00', $rows[0]['share'] );
		$this->assertSame( '1.01', $rows[999]['share'] );
		$this->assertSame( '1000.01', $this->sum_shares( $rows ) );
	}

	/**
	 * Malformed charges are refused, not read as zero.
	 */
	public function test_refuses_malformed_charges() {
		$result = LandedCostRules::allocate( array( $this->line( 1, 1 ) ), 'abc', 'quantity', 2 );

		$this->assertSame( 'perfinc_bad_amount', $result->get_error_code() );
	}

	/**
	 * An unknown method is refused.
	 */
	public function test_refuses_unknown_method() {
		$result = LandedCostRules::allocate( array( $this->line( 1, 1 ) ), '1.00', 'random', 2 );

		$this->assertSame( 'perfinc_bad_method', $result->get_error_code() );
	}

	/**
	 * Weighted average: old 10.00, 15 in stock after receiving 10 at 13.00 → 12.00.
	 */
	public function test_weighted_average_with_units_in_stock() {
		$this->assertSame( '12.00', LandedCostRules::weighted( '10.00', 15, 10, '13.00', 2 ) );
	}

	/**
	 * No old cost: the landed unit cost is used as it is.
	 */
	public function test_weighted_average_without_old_cost_uses_landed() {
		$this->assertSame( '13.00', LandedCostRules::weighted( '', 15, 10, '13.00', 2 ) );
		$this->assertSame( '13.00', LandedCostRules::weighted( '0', 15, 10, '13.00', 2 ) );
	}

	/**
	 * Stock sold below the received quantity never gives negative units in the average.
	 */
	public function test_weighted_average_never_uses_negative_units() {
		$this->assertSame( '13.00', LandedCostRules::weighted( '10.00', 4, 10, '13.00', 2 ) );
	}

	/**
	 * Amounts convert to smallest units with half-up rounding of extra digits.
	 */
	public function test_amount_conversion() {
		$this->assertSame( 1005, LandedCostRules::to_minor( '10.05', 2 ) );
		$this->assertSame( 1001, LandedCostRules::to_minor( '10.005', 2 ) );
		$this->assertSame( 1000, LandedCostRules::to_minor( '10.0049', 2 ) );
		$this->assertSame( 10, LandedCostRules::to_minor( '10', 0 ) );
		$this->assertNull( LandedCostRules::to_minor( '-1.00', 2 ) );
		$this->assertNull( LandedCostRules::to_minor( '', 2 ) );
		$this->assertSame( '10.05', LandedCostRules::from_minor( 1005, 2 ) );
		$this->assertSame( '0.05', LandedCostRules::from_minor( 5, 2 ) );
	}

	/**
	 * Deterministic pseudo-random integer in [$min, $max], so every seed gives the same shipment on every run.
	 *
	 * @param int $state Generator state, advanced in place.
	 * @param int $min   Lowest value.
	 * @param int $max   Highest value.
	 * @return int
	 */
	private function next_random( &$state, $min, $max ) {
		$state = ( $state * 1103515245 + 12345 ) & 0x7fffffff;
		return $min + ( $state % ( $max - $min + 1 ) );
	}

	/**
	 * Sum the share strings of a result as an exact decimal.
	 *
	 * @param array $rows Result of allocate().
	 * @return string
	 */
	private function sum_shares( $rows ) {
		$total = 0;
		foreach ( $rows as $row ) {
			$total += LandedCostRules::to_minor( $row['share'], 2 );
		}
		return LandedCostRules::from_minor( $total, 2 );
	}
}
