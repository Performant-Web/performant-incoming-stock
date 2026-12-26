<?php
/**
 * Lifecycle on multisite (SPEC §11).
 *
 * @group ms-required
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers network activation and new sites.
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

	private const SHIPMENT = array(
		'supplier' => 'Acme',
		'expected' => '2030-01-01',
		'created'  => '2026-01-01 00:00:00',
	);

	protected function setUp(): void {
		parent::setUp();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	private function exists_on( int $site_id ): bool {
		switch_to_blog( $site_id );
		$ok = Lifecycle::table_exists( Lifecycle::shipments_table() ) && Lifecycle::table_exists( Lifecycle::lines_table() );
		restore_current_blog();
		return $ok;
	}

	public function test_network_activation_creates_tables_on_every_site() {
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Lifecycle::activate( true );
		$this->assertTrue( $this->exists_on( $one ) );
		$this->assertTrue( $this->exists_on( $two ) );
	}

	public function test_a_site_created_later_gets_tables() {
		$plugin = plugin_basename( PERFINC_FILE );
		update_site_option( 'active_sitewide_plugins', array( $plugin => time() ) );
		Lifecycle::register();
		$id = self::factory()->blog->create();
		$this->assertTrue( $this->exists_on( $id ) );
	}

	public function test_each_sites_tables_are_its_own() {
		global $wpdb;
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Lifecycle::activate( true );

		switch_to_blog( $two );
		$wpdb->insert( Lifecycle::shipments_table(), self::SHIPMENT ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		restore_current_blog();

		switch_to_blog( $one );
		$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		restore_current_blog();
		$this->assertSame( 0, $count );
	}
}
