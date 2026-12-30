<?php
/**
 * ShipmentRules::validate(): quantities stay within the INT UNSIGNED column (SPEC §9, §13).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\ShipmentRules;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the quantity bounds of ShipmentRules::validate().
 */
class ShipmentRulesTest extends WP_UnitTestCase {

	/**
	 * Quantities that pass, and the ones refused with perfinc_bad_qty.
	 *
	 * @return array<string, array{0: array, 1: ?string}>
	 */
	public static function qty_cases(): array {
		return array(
			'max INT UNSIGNED passes'       => array( array( array( 1, '4294967295' ) ), null ),
			'one over max is refused'       => array( array( array( 1, '4294967296' ) ), 'perfinc_bad_qty' ),
			'10 digits is refused'          => array( array( array( 1, '9999999999' ) ), 'perfinc_bad_qty' ),
			'two lines summing over max'    => array( array( array( 1, '3000000000' ), array( 1, '3000000000' ) ), 'perfinc_bad_qty' ),
			'two lines summing to max pass' => array( array( array( 1, '2147483647' ), array( 1, '2147483648' ) ), null ),
			'zero is refused'               => array( array( array( 1, 0 ) ), 'perfinc_bad_qty' ),
			'minus one is refused'          => array( array( array( 1, -1 ) ), 'perfinc_bad_qty' ),
			'decimal is refused'            => array( array( array( 1, 1.5 ) ), 'perfinc_bad_qty' ),
		);
	}

	/**
	 * Each case passes, or fails with the expected code.
	 *
	 * @dataProvider qty_cases
	 * @param array   $lines Lines as [ product_id, qty ].
	 * @param ?string $code  Expected error code, or null for a pass.
	 */
	public function test_quantity_bounds( array $lines, ?string $code ): void {
		$result = ShipmentRules::validate( 'Acme', '2030-01-01', $lines );
		if ( null === $code ) {
			$this->assertIsArray( $result );
			return;
		}
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_amount_check(): void {
		foreach ( array( '0', '0.00', '12.5' ) as $ok ) {
			$this->assertTrue( ShipmentRules::is_amount( $ok ), $ok );
		}
		foreach ( array( '-0.01', '1e3', '1.234' ) as $bad ) {
			$this->assertFalse( ShipmentRules::is_amount( $bad ), $bad );
		}
	}
}
