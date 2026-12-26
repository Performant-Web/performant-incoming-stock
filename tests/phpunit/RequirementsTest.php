<?php
/**
 * Requirement checks: PHP 8.0+ and WordPress 6.8+ (DECISIONS.md row 29).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Requirements;
use WP_UnitTestCase;

/**
 * Covers Requirements::unmet().
 */
class RequirementsTest extends WP_UnitTestCase {

	public function test_minimums_match_the_spec() {
		$this->assertSame( '8.0', Requirements::MIN_PHP );
		$this->assertSame( '6.8', Requirements::MIN_WP );
	}

	public function test_supported_versions_have_no_unmet_requirements() {
		$this->assertSame( array(), Requirements::unmet( '8.0.0', '6.8' ) );
		$this->assertSame( array(), Requirements::unmet( '8.5.1', '7.2-alpha-61000' ) );
	}

	public function test_old_php_is_reported() {
		$unmet = Requirements::unmet( '7.4.33', '6.8' );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '8.0', $unmet[0] );
	}

	public function test_old_wordpress_is_reported() {
		$unmet = Requirements::unmet( '8.3.0', '6.7.2' );
		$this->assertCount( 1, $unmet );
		$this->assertStringContainsString( '6.8', $unmet[0] );
	}

	public function test_both_old_are_both_reported() {
		$this->assertCount( 2, Requirements::unmet( '7.4.0', '6.5' ) );
	}

	public function test_are_met_agrees_with_unmet() {
		$this->assertTrue( Requirements::are_met( '8.0.0', '6.8-RC1' ) );
		$this->assertFalse( Requirements::are_met( '7.4.33', '6.8' ) );
		$this->assertFalse( Requirements::are_met( '8.3.0', '6.7.2' ) );
	}

	public function test_plugin_header_matches_the_minimums() {
		$data = get_plugin_data( PERFINC_FILE, false, false );
		$this->assertSame( Requirements::MIN_PHP, $data['RequiresPHP'] );
		$this->assertSame( Requirements::MIN_WP, $data['RequiresWP'] );
	}

	public function test_woocommerce_minimum_matches_the_header() {
		$data = get_file_data( PERFINC_FILE, array( 'WC' => 'WC requires at least' ) );
		$this->assertSame( Requirements::MIN_WC, $data['WC'] );
	}

	public function test_missing_woocommerce_is_a_problem() {
		$this->assertSame( 'missing', Requirements::woocommerce_problem( null ) );
	}

	public function test_old_woocommerce_is_a_problem() {
		$this->assertSame( 'old', Requirements::woocommerce_problem( '11.1.0' ) );
	}

	public function test_supported_woocommerce_is_no_problem() {
		$this->assertSame( '', Requirements::woocommerce_problem( '11.2.0' ) );
		$this->assertSame( '', Requirements::woocommerce_problem( '11.3.0' ) );
		$this->assertSame( '', Requirements::woocommerce_problem( '11.2-beta1' ) );
	}

	public function test_notice_shows_woocommerce_problem_on_the_plugins_screen_only() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin ); // Network-activated sites: only super admins can activate plugins.
		}
		wp_set_current_user( $admin );
		add_filter( 'perfinc_woocommerce_version', '__return_null' );

		set_current_screen( 'dashboard' );
		ob_start();
		Requirements::render_notice();
		$this->assertSame( '', ob_get_clean() );

		set_current_screen( 'plugins' );
		ob_start();
		Requirements::render_notice();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'data-perfinc-notice', $html );
		$this->assertStringContainsString( 'needs WooCommerce', $html );

		remove_filter( 'perfinc_woocommerce_version', '__return_null' );
		set_current_screen( 'front' );
	}
}
