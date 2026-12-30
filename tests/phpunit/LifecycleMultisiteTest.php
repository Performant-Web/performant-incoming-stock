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
	private function rows_on( int $site_id ): int {
		global $wpdb;
		switch_to_blog( $site_id );
		$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::shipments_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		restore_current_blog();
		return $count;
	}

	public function test_uninstall_removes_every_sites_tables_unless_that_site_keeps_data() {
		global $wpdb;
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Lifecycle::activate( true );
		foreach ( array( $one, $two ) as $site ) {
			switch_to_blog( $site );
			$wpdb->insert( Lifecycle::shipments_table(), self::SHIPMENT ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			restore_current_blog();
		}
		switch_to_blog( $two );
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertFalse( $this->exists_on( $one ) );
		$this->assertFalse( $this->exists_on( get_main_site_id() ) );
		$this->assertTrue( $this->exists_on( $two ) );
		$this->assertSame( 1, $this->rows_on( $two ) );
		$this->assertFalse( get_blog_option( $two, Lifecycle::KEEP_OPTION ) );
		$this->assertFalse( get_blog_option( $one, Lifecycle::VERSION_OPTION ) );
		Lifecycle::activate( true );
	}

	private function post_with_reorder_meta_on( int $site_id ): int {
		switch_to_blog( $site_id );
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $id, '_perfinc_reorder_point', '4' );
		update_post_meta( $id, '_perfinc_lead_days', '7' );
		update_post_meta( $id, '_perfinc_target', '20' );
		restore_current_blog();
		return $id;
	}

	private function reorder_meta_on( int $site_id, int $post_id ): int {
		global $wpdb;
		switch_to_blog( $site_id );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $post_id, $wpdb->esc_like( '_perfinc_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		restore_current_blog();
		return $count;
	}

	public function test_uninstall_removes_reorder_settings_on_each_site_by_its_own_keep_data() {
		$one = self::factory()->blog->create();
		$two = self::factory()->blog->create();
		Lifecycle::activate( true );
		$post_one = $this->post_with_reorder_meta_on( $one );
		$post_two = $this->post_with_reorder_meta_on( $two );
		switch_to_blog( $two );
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertSame( 0, $this->reorder_meta_on( $one, $post_one ) );
		$this->assertSame( 3, $this->reorder_meta_on( $two, $post_two ) );
		Lifecycle::activate( true );
	}

	public function test_deleting_a_site_drops_its_tables() {
		global $wpdb;
		$id = self::factory()->blog->create();
		Lifecycle::activate( true );
		Lifecycle::register();
		switch_to_blog( $id );
		$shipments = Lifecycle::shipments_table();
		$lines     = Lifecycle::lines_table();
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		restore_current_blog();
		$this->assertTrue( Lifecycle::table_exists( $lines ) );

		wp_delete_site( $id );

		$this->assertFalse( Lifecycle::table_exists( $shipments ) );
		$this->assertFalse( Lifecycle::table_exists( $lines ) );
	}
}
