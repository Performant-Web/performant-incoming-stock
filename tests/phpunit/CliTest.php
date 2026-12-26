<?php
/**
 * Cli: the rows of `wp performant-incoming list` and its argument checks (SPEC §8 F6, §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Cli;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Cli. The WP_CLI output itself is checked with `bin/dev wp performant-incoming list`, because WP-CLI's
 * formatter writes to STDOUT, which PHPUnit cannot capture.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Tables for each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
	}

	public function test_rows_come_in_expected_then_id_order(): void {
		$late  = Shipments::create( 'Late Co', '2027-03-02', array( array( 1, 2 ) ) );
		$early = Shipments::create( 'Early Co', '2027-03-01', array( array( 1, 3 ), array( 2, 4 ) ) );
		$same  = Shipments::create( 'Same Co', '2027-03-01', array( array( 3, 1 ) ) );

		$this->assertSame( array( $early, $same, $late ), array_column( Cli::rows( '', Cli::FIELDS ), 'id' ) );
	}

	public function test_rows_carry_exactly_the_seven_fields(): void {
		Shipments::create( 'Acme', '2027-03-01', array( array( 1, 5 ), array( 2, 3 ) ) );

		$row = Cli::rows( '', Cli::FIELDS )[0];

		$this->assertSame( Cli::FIELDS, array_keys( $row ) );
		$this->assertSame( 2, $row['lines'] );
		$this->assertSame( 8, $row['units'] );
		$this->assertSame( 0, $row['units_received'] );
		$this->assertSame( 'Acme', $row['supplier'] );
		$this->assertSame( '2027-03-01', $row['expected'] );
	}

	public function test_status_filter_keeps_only_that_status(): void {
		$open      = Shipments::create( 'Open Co', '2027-03-01', array( array( 1, 1 ) ) );
		$cancelled = Shipments::create( 'Cancelled Co', '2027-03-02', array( array( 1, 1 ) ) );
		Shipments::cancel( $cancelled );

		$this->assertSame( array( $cancelled ), array_column( Cli::rows( 'cancelled', Cli::FIELDS ), 'id' ) );
		$this->assertSame( array( $open ), array_column( Cli::rows( 'open', Cli::FIELDS ), 'id' ) );
	}

	public function test_no_shipments_gives_no_rows(): void {
		$this->assertSame( array(), Cli::rows( '', Cli::FIELDS ) );
	}

	public function test_reads_every_page_not_just_the_first(): void {
		for ( $i = 1; $i <= Shipments::PER_PAGE + 5; $i++ ) {
			Shipments::create( 'Bulk Co', '2027-04-01', array( array( 1, 1 ) ) );
		}

		$ids = array_column( Cli::rows( '', Cli::FIELDS ), 'id' );

		$this->assertCount( Shipments::PER_PAGE + 5, $ids );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
	}

	public function test_fields_are_projected_in_the_requested_order(): void {
		Shipments::create( 'Acme', '2027-03-01', array( array( 1, 5 ) ) );

		$row = Cli::rows( '', array( 'supplier', 'id' ) )[0];

		$this->assertSame( array( 'supplier', 'id' ), array_keys( $row ) );
	}

	public function test_valid_arguments_give_no_error(): void {
		$this->assertNull( Cli::argument_error( array() ) );
		$this->assertNull(
			Cli::argument_error(
				array(
					'status' => 'open',
					'fields' => 'id,supplier',
				)
			)
		);
	}

	public function test_unknown_status_is_an_error(): void {
		$this->assertSame(
			'Unknown status "late". Use open, received or cancelled.',
			Cli::argument_error( array( 'status' => 'late' ) )
		);
	}

	public function test_unknown_field_is_an_error(): void {
		$this->assertSame(
			'Unknown field "nope". Use id, expected, status, supplier, lines, units, units_received.',
			Cli::argument_error( array( 'fields' => 'id,nope' ) )
		);
	}

	public function test_tables_error_is_null_when_the_tables_exist(): void {
		$this->assertNull( Cli::tables_error() );
	}

	public function test_missing_shipments_table_is_an_error_with_the_fix(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::shipments_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates a missing table; restored in tear_down.

		$this->assertSame(
			"The plugin's tables are missing. Deactivate and activate the plugin to create them.",
			Cli::tables_error()
		);
	}

	public function tear_down(): void {
		// Dropping a table commits the test transaction, so put the table back for the next test.
		Lifecycle::install();
		parent::tear_down();
	}
}
