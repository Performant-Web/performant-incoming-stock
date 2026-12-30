<?php
/**
 * ReorderRules: threshold fallback, the at-or-below test and the suggested quantity (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\ReorderRules;
use WP_UnitTestCase;

/**
 * Covers ReorderRules::threshold(), ReorderRules::listed() and ReorderRules::suggest().
 */
class ReorderRulesTest extends WP_UnitTestCase {

	/**
	 * The product's reorder point wins over its WooCommerce low stock amount and the store's threshold.
	 */
	public function test_threshold_prefers_reorder_point() {
		$this->assertSame( 5, ReorderRules::threshold( 5, 3, 2 ) );
	}

	/**
	 * Without a reorder point, the product's own low stock amount is used.
	 */
	public function test_threshold_falls_back_to_product_low_stock_amount() {
		$this->assertSame( 3, ReorderRules::threshold( null, 3, 2 ) );
	}

	/**
	 * Without either product value, the store's low stock threshold is used.
	 */
	public function test_threshold_falls_back_to_store_threshold() {
		$this->assertSame( 2, ReorderRules::threshold( null, null, 2 ) );
	}

	/**
	 * Stock at the threshold is listed; one above is not; negative stock (backorders) is listed.
	 */
	public function test_listed_is_at_or_below() {
		$this->assertTrue( ReorderRules::listed( 5, 5 ) );
		$this->assertFalse( ReorderRules::listed( 6, 5 ) );
		$this->assertTrue( ReorderRules::listed( -2, 5 ) );
	}

	/**
	 * The suggestion is target minus stock minus incoming, never negative, and null without a target.
	 */
	public function test_suggest_is_target_minus_stock_minus_incoming() {
		$this->assertSame( 25, ReorderRules::suggest( 40, 5, 10 ) );
		$this->assertSame( 0, ReorderRules::suggest( 10, 5, 10 ) );
		$this->assertNull( ReorderRules::suggest( null, 5, 10 ) );
	}

	/**
	 * Negative stock is used as it is, so a backorder raises the suggestion.
	 */
	public function test_suggest_counts_negative_stock() {
		$this->assertSame( 12, ReorderRules::suggest( 10, -2, 0 ) );
	}
}
