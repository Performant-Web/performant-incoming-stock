<?php
/**
 * Deactivate, the "Keep data" tick and uninstall.php on a single site (SPEC §9 Data, §14, CORE C12).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\Screen;
use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Core\Jobs;
use Performant\IncomingStock\DateRules;
use Performant\IncomingStock\Jobs\RolloverJob;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Lifecycle::deactivate(), Lifecycle::uninstall(), uninstall.php and Screen::save_keep_data().
 */
class UninstallTest extends WP_UnitTestCase {

	/**
	 * Product IDs seen by perfinc_product_changed.
	 *
	 * @var int[]
	 */
	private array $changed = array();

	/**
	 * Tables, a scheduled rollover, and the handler's stops turned into exceptions.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		Lifecycle::install();
		add_action( 'perfinc_product_changed', array( $this, 'note_changed' ) );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 10, 2 );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
	}

	/**
	 * Clean the request and put the tables back for the next test class.
	 */
	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		RolloverJob::unschedule();
		Lifecycle::install();
		parent::tear_down();
	}

	/**
	 * Count a perfinc_product_changed.
	 *
	 * @param int $id Product ID.
	 */
	public function note_changed( $id ): void {
		$this->changed[] = (int) $id;
	}

	/**
	 * Turn a redirect into an exception carrying the URL.
	 *
	 * @param string $location URL.
	 * @param int    $status   Status.
	 * @throws \RuntimeException Always.
	 */
	public function stop_at_redirect( $location, $status ) {
		throw new \RuntimeException( $status . ' ' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Carry the response code out of wp_die.
	 *
	 * @param string $message Message.
	 * @param string $title   Title.
	 * @param array  $args    Args.
	 * @throws \RuntimeException Always.
	 */
	public function die_handler( $message = '', $title = '', $args = array() ): void {
		throw new \RuntimeException( 'die ' . ( $args['response'] ?? 0 ) . ' ' . wp_strip_all_tags( (string) $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private function product( int $stock = 3 ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		return $product->save();
	}

	private function day( int $offset ): string {
		return gmdate( 'Y-m-d', strtotime( DateRules::today() . ' UTC' ) + $offset * DAY_IN_SECONDS );
	}

	/**
	 * Data in both tables, the log, the run state, a transient and a scheduled rollover.
	 *
	 * @return int The product's ID.
	 */
	private function seed(): int {
		$product = $this->product();
		Shipments::create( 'Acme', $this->day( 5 ), array( array( $product, 4 ) ) );
		Events::record( 'shipment', 'saved', 'ok', array( 'shipment' => 1 ) );
		update_option( RolloverJob::STATE_OPTION, array( 'last_rollover' => 1 ), false );
		set_transient( 'perfinc_form_1', array( 'x' ), HOUR_IN_SECONDS );
		RolloverJob::ensure_scheduled();
		$this->assertTrue( Jobs::is_scheduled( RolloverJob::HOOK ) );
		return $product;
	}

	/**
	 * Run uninstall.php as WordPress does.
	 */
	private function run_uninstall_file(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-incoming-stock/performant-incoming-stock.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own constant.
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		wp_cache_flush();
	}

	/**
	 * Our tables, by SHOW TABLES LIKE.
	 *
	 * @return string[]
	 */
	private function tables(): array {
		global $wpdb;
		// Test tables are temporary, so SHOW TABLES misses them: check both ways.
		$found = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfinc_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array( Lifecycle::shipments_table(), Lifecycle::lines_table() ) as $table ) {
			if ( Lifecycle::table_exists( $table ) ) {
				$found[] = $table;
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Option names starting perfinc_ or a perfinc_ transient.
	 *
	 * @return string[]
	 */
	private function options(): array {
		global $wpdb;
		$like = array( 'perfinc_%', '_transient_perfinc_%', '_transient_timeout_perfinc_%' );
		$sql  = "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s";
		return (array) $wpdb->get_col( $wpdb->prepare( $sql, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	private function pending(): bool {
		return Jobs::is_scheduled( RolloverJob::HOOK ) || Jobs::is_scheduled( 'perfinc_purge' );
	}

	public function test_uninstall_removes_everything_and_keeps_stock(): void {
		$product = $this->seed();
		$this->run_uninstall_file();

		$this->assertSame( array(), $this->tables() );
		$this->assertSame( array(), $this->options() );
		$this->assertFalse( $this->pending() );
		$this->assertSame( 3, wc_get_product( $product )->get_stock_quantity() );
	}

	public function test_keep_data_keeps_tables_rows_and_log(): void {
		$this->seed();
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		$this->run_uninstall_file();

		global $wpdb;
		$this->assertCount( 2, $this->tables() );
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::lines_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertSame( array( Events::OPTION ), $this->options() );
		$this->assertFalse( $this->pending() );
	}

	/**
	 * Two products with reorder settings and another meta of their own.
	 *
	 * @return int[]
	 */
	private function seed_reorder(): array {
		$ids = array( $this->product(), $this->product() );
		foreach ( $ids as $id ) {
			foreach ( array( '_perfinc_reorder_point', '_perfinc_lead_days', '_perfinc_target' ) as $key ) {
				update_post_meta( $id, $key, '4' );
			}
			update_post_meta( $id, '_other_plugin', 'stays' );
		}
		return $ids;
	}

	public function test_uninstall_removes_reorder_settings_from_every_product_and_leaves_other_meta(): void {
		$ids = $this->seed_reorder();
		$this->run_uninstall_file();

		foreach ( $ids as $id ) {
			foreach ( array( '_perfinc_reorder_point', '_perfinc_lead_days', '_perfinc_target' ) as $key ) {
				$this->assertFalse( metadata_exists( 'post', $id, $key ), $key );
			}
			$this->assertSame( 'stays', get_post_meta( $id, '_other_plugin', true ) );
			$this->assertSame( 3, wc_get_product( $id )->get_stock_quantity() );
		}
	}

	public function test_keep_data_keeps_reorder_settings(): void {
		$ids = $this->seed_reorder();
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		$this->run_uninstall_file();

		foreach ( $ids as $id ) {
			$this->assertSame( '4', get_post_meta( $id, '_perfinc_target', true ) );
		}
	}

	public function test_uninstall_twice_is_quiet(): void {
		global $wpdb;
		$this->run_uninstall_file();
		$this->run_uninstall_file();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( array(), $this->tables() );
	}

	public function test_deactivate_keeps_data_and_purges_products_still_showing_a_date(): void {
		global $wpdb;
		$today     = $this->product( 0 );
		$later     = $this->product( 0 );
		$yesterday = $this->product( 0 );
		Shipments::create( 'A', $this->day( 0 ), array( array( $today, 2 ), array( $later, 2 ) ) );
		Shipments::create( 'B', $this->day( 9 ), array( array( $later, 2 ) ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A past shipment the form would not save.
			Lifecycle::shipments_table(),
			array(
				'supplier' => 'C',
				'expected' => $this->day( -1 ),
				'status'   => 'open',
				'created'  => '2026-01-01 00:00:00',
			)
		);
		$line = array(
			'shipment_id' => $wpdb->insert_id,
			'product_id'  => $yesterday,
			'qty'         => 2,
		);
		$wpdb->insert( Lifecycle::lines_table(), $line ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Events::record( 'shipment', 'saved', 'ok', array() );
		RolloverJob::ensure_scheduled();
		$options       = $this->options();
		$this->changed = array();

		Lifecycle::deactivate();

		sort( $this->changed );
		$this->assertSame( array( $today, $later ), $this->changed );
		$this->assertSame( 4, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::lines_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertSame( 3, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::shipments_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertEqualSets( $options, $this->options() );
		$this->assertFalse( $this->pending() );
	}

	private function keep( array $post ): string {
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			Screen::save_keep_data();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'returned';
	}

	public function test_administrator_saves_keep_data(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$out = $this->keep(
			array(
				'_wpnonce'          => wp_create_nonce( 'perfinc_keep_data' ),
				'perfinc_keep_data' => '1',
			)
		);
		$this->assertStringStartsWith( '303 ', $out );
		$this->assertStringContainsString( 'page=perfinc', $out );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );

		$this->keep( array( '_wpnonce' => wp_create_nonce( 'perfinc_keep_data' ) ) );
		$this->assertSame( '0', get_option( Lifecycle::KEEP_OPTION ) );
	}

	public function test_shop_manager_and_wrong_nonce_get_403(): void {
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$out = $this->keep(
			array(
				'_wpnonce'          => wp_create_nonce( 'perfinc_keep_data' ),
				'perfinc_keep_data' => '1',
			)
		);
		$this->assertSame( 'die 403 Sorry, you are not allowed to do that.', $out );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$out = $this->keep(
			array(
				'_wpnonce'          => 'wrong',
				'perfinc_keep_data' => '1',
			)
		);
		$this->assertStringStartsWith( 'die 403', $out );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}

	public function test_tick_shows_only_to_users_who_can_delete_plugins(): void {
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		ob_start();
		Screen::render_keep_data();
		$this->assertSame( '', ob_get_clean() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		ob_start();
		Screen::render_keep_data();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'When the plugin is deleted', $html );
		$this->assertStringContainsString( 'Keep shipments, reorder settings and the event log when the plugin is deleted', $html );
		$this->assertMatchesRegularExpression( '/name="perfinc_keep_data" value="1"\s+checked/', $html );
		$this->assertStringContainsString( 'value="perfinc_keep_data"', $html );
	}
}
