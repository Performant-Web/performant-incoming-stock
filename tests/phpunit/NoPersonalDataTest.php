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
use WP_UnitTestCase;

/**
 * Covers Privacy and the "no personal data" promise (SPEC §13, Must never 5).
 */
class NoPersonalDataTest extends WP_UnitTestCase {

	/**
	 * The columns SPEC §9 lists, and nothing else.
	 */
	private const SHIPMENT_COLUMNS = array( 'id', 'supplier', 'expected', 'status', 'created' );
	private const LINE_COLUMNS     = array( 'id', 'shipment_id', 'product_id', 'qty', 'received' );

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

	public function test_readme_has_external_services_section_saying_none() {
		$readme = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertMatchesRegularExpression( '/^=+ ?External services ?=+$/mi', $readme );
		$this->assertStringContainsString( 'This plugin connects to no external services.', $readme );
	}
}
