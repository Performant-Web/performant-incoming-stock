<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFINC_VERSION' ) );
		$this->assertTrue( defined( 'PERFINC_FILE' ) );
		$this->assertTrue( defined( 'PERFINC_DIR' ) );
		$this->assertFileExists( PERFINC_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFINC_FILE, false, false );
		$this->assertSame( $data['Version'], PERFINC_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFINC_VERSION . "\n", (string) file_get_contents( PERFINC_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfinc_loaded' ) );
	}

	public function test_boot_registers_nothing_when_woocommerce_is_too_old() {
		$booted = new \ReflectionProperty( Plugin::class, 'booted' );
		$booted->setAccessible( true );
		$booted->setValue( null, false );
		$loaded_before = did_action( 'perfinc_loaded' );
		// An earlier test booted the plugin in this process; clear what that boot registered.
		remove_filter( 'woocommerce_get_stock_html', array( \Performant\IncomingStock\Display\ExpectedLine::class, 'filter_stock_html' ), 10 );
		remove_action( 'admin_menu', array( \Performant\IncomingStock\Admin\Screen::class, 'add_menu' ) );
		add_filter( 'perfinc_woocommerce_version', static fn () => '11.1.0' );

		Plugin::boot();

		$this->assertSame( $loaded_before, did_action( 'perfinc_loaded' ) );
		$this->assertFalse( has_filter( 'woocommerce_get_stock_html', array( \Performant\IncomingStock\Display\ExpectedLine::class, 'filter_stock_html' ) ) );
		$this->assertFalse( has_action( 'admin_menu', array( \Performant\IncomingStock\Admin\Screen::class, 'add_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_notices', array( \Performant\IncomingStock\Requirements::class, 'render_notice' ) ) );

		remove_all_filters( 'perfinc_woocommerce_version' );
		remove_action( 'admin_notices', array( \Performant\IncomingStock\Requirements::class, 'render_notice' ) );
		$booted->setValue( null, true );
	}
}
