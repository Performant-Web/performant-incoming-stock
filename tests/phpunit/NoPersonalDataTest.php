<?php
/**
 * The plugin stores no personal data: its tables hold no person's details, it registers no exporter or eraser,
 * its privacy-policy text is suggested, and the readme says it connects to no external service (SPEC §13, C13).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Privacy;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Privacy and the "no personal data" promise (SPEC §13, Must never 5).
 */
class NoPersonalDataTest extends WP_UnitTestCase {

	/**
	 * The columns SPEC §9 lists, and nothing else.
	 */
	private const SHIPMENT_COLUMNS = array( 'id', 'supplier', 'expected', 'status', 'created', 'freight', 'duty', 'fees', 'allocation' );
	private const LINE_COLUMNS     = array( 'id', 'shipment_id', 'product_id', 'qty', 'received', 'unit_cost', 'cost_applied' );

	/**
	 * The customer and the supplier marker for the exporter test.
	 */
	private const PRIVACY_EMAIL   = 'perfinc-privacy@example.com';
	private const SUPPLIER_MARKER = 'Perfinc Privacy Marker Supplies';

	/**
	 * Most pages one exporter may return before the test fails.
	 */
	private const MAX_PAGES = 50;

	/**
	 * Column names that would signal a person's details.
	 */
	private const PERSONAL_HINTS = array( 'mail', 'address', 'phone', 'name', 'ip', 'user', 'customer', 'first', 'last', 'city', 'zip', 'postcode', 'country', 'note', 'contact' );

	/**
	 * Install the tables so DESCRIBE can read them.
	 */
	public function set_up() {
		parent::set_up();
		Lifecycle::ensure();
	}

	/**
	 * Column names of a table, in order.
	 *
	 * @param string $table Full table name.
	 * @return string[]
	 */
	private function column_names( string $table ): array {
		global $wpdb;
		$rows = $wpdb->get_results( "DESCRIBE {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return array_column( $rows, 'Field' );
	}

	public function test_shipment_table_has_only_the_spec_columns() {
		$this->assertSame( self::SHIPMENT_COLUMNS, $this->column_names( Lifecycle::shipments_table() ) );
	}

	public function test_line_table_has_only_the_spec_columns() {
		$this->assertSame( self::LINE_COLUMNS, $this->column_names( Lifecycle::lines_table() ) );
	}

	public function test_no_column_is_named_like_personal_data() {
		$columns = array_merge( $this->column_names( Lifecycle::shipments_table() ), $this->column_names( Lifecycle::lines_table() ) );
		foreach ( $columns as $column ) {
			$words = explode( '_', $column );
			$this->assertSame( array(), array_intersect( $words, self::PERSONAL_HINTS ), "Column {$column} looks like personal data." );
		}
	}

	public function test_no_exporter_or_eraser_is_registered_for_the_plugin() {
		// WordPress's own filters: the test reads what core has registered, it does not add a hook.
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertArrayNotHasKey( 'performant-incoming-stock', $exporters );
		$this->assertArrayNotHasKey( 'performant-incoming-stock', $erasers );
	}

	public function test_policy_text_is_suggested_once_after_admin_init() {
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		}
		Privacy::register();
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ), 'Privacy must hook admin_init.' );

		// WordPress accepts privacy text only during admin_init. Fire only our callback: core's own admin_init
		// callbacks reach out to WordPress.org (wp_version_check), which the test must not do. WP_UnitTestCase
		// restores the hooks after each test.
		// WordPress also accepts the text only in wp-admin (is_admin()), so the test stands in the admin screen.
		set_current_screen( 'dashboard' );
		remove_all_actions( 'admin_init' );
		Privacy::register();
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		set_current_screen( 'front' );
		// The getter's return shape is not a plain string across WordPress versions; encode it so the text is searchable.
		$text = wp_json_encode( \WP_Privacy_Policy_Content::get_suggested_policy_text() );

		$this->assertStringContainsString( Privacy::POLICY_TEXT, $text );
		$this->assertSame( 1, substr_count( $text, Privacy::POLICY_TEXT ) );
	}

	/**
	 * Run every registered exporter for an email, following each one's pages (capped, so a broken exporter cannot loop).
	 *
	 * @param string $email Customer email.
	 * @return array[] Exported items.
	 */
	private function export_items( string $email ): array {
		$items = array();
		foreach ( apply_filters( 'wp_privacy_personal_data_exporters', array() ) as $id => $exporter ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$page = 1;
			do {
				$result = call_user_func( $exporter['callback'], $email, $page );
				$items  = array_merge( $items, $result['data'] ?? array() );
				$done   = (bool) ( $result['done'] ?? true );
				++$page;
			} while ( ! $done && $page <= self::MAX_PAGES );
			$this->assertTrue( $done, "Exporter {$id} did not finish within " . self::MAX_PAGES . ' pages.' );
		}
		return $items;
	}

	/**
	 * Every value an exported item carries, as text: its group and item IDs and each data value.
	 *
	 * @param array $item One exported item.
	 * @return string[]
	 */
	private function values_of( array $item ): array {
		$values = array( (string) ( $item['group_id'] ?? '' ), (string) ( $item['item_id'] ?? '' ) );
		foreach ( $item['data'] ?? array() as $pair ) {
			$value    = $pair['value'] ?? '';
			$values[] = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
		}
		return $values;
	}

	/**
	 * A WooCommerce order for the customer's email, for one product (no checkout, no clock).
	 *
	 * @param int $product_id Product ID.
	 */
	private function order_for_customer( int $product_id ): void {
		$user  = self::factory()->user->create( array( 'user_email' => self::PRIVACY_EMAIL ) );
		$order = wc_create_order( array( 'customer_id' => $user ) );
		$order->set_billing_email( self::PRIVACY_EMAIL );
		$order->add_product( wc_get_product( $product_id ), 1 );
		$order->calculate_totals();
		$order->save();
	}

	public function test_registered_exporters_find_nothing_of_ours_for_a_customer_on_a_shipment() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Privacy test product' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$shipment = Shipments::create( self::SUPPLIER_MARKER, '2030-01-01', array( array( $product->get_id(), 10 ) ) );
		$line     = Shipments::get( $shipment )['lines'][0]['id'];
		Receiver::receive_line( $line, 0, 4 );
		$this->order_for_customer( $product->get_id() );

		$items = $this->export_items( self::PRIVACY_EMAIL );
		// The order must be exported, or the loop below proves nothing.
		$this->assertNotEmpty( $items, 'The customer order should be exported.' );

		$ids = array( (string) $shipment, (string) $line );
		foreach ( $items as $item ) {
			// The customer's own email echoes back and carries the plugin's prefix, so only group and item IDs are checked for it.
			$this->assertFalse( stripos( (string) ( $item['group_id'] ?? '' ), 'perfinc' ), 'An exported group is ours.' );
			$this->assertFalse( stripos( (string) ( $item['item_id'] ?? '' ), 'perfinc' ), 'An exported item is ours.' );
			foreach ( $this->values_of( $item ) as $value ) {
				$this->assertStringNotContainsString( self::SUPPLIER_MARKER, $value );
				$this->assertNotContains( $value, $ids, 'An exported value is one of our shipment or line IDs.' );
				$this->assertStringNotContainsString( 'perfinc_', $value, "An exported value names one of our options: {$value}" );
			}
		}
	}

	public function test_readme_has_external_services_section_saying_none() {
		$readme = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertMatchesRegularExpression( '/^=+ ?External services ?=+$/mi', $readme );
		$this->assertStringContainsString( 'This plugin connects to no external services.', $readme );
	}
}
