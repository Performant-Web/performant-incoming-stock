<?php
/**
 * The reorder report's CSV download: every listed row, formulas neutralised, 403 for the wrong user (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ReorderCsv;
use Performant\IncomingStock\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Admin\ReorderCsv.
 */
class ReorderCsvTest extends WP_UnitTestCase {

	/**
	 * URLs of requests made.
	 *
	 * @var array<int, string>
	 */
	private array $http = array();

	/**
	 * Emails sent.
	 *
	 * @var int
	 */
	private int $mails = 0;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		Lifecycle::install();
		update_option( 'woocommerce_notify_low_stock_amount', 2 );
		wp_cache_flush();
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'wp_die_handler', fn() => fn( $m = '', $t = '', $a = array() ) => throw new \RuntimeException( 'die ' . (int) ( $a['response'] ?? 0 ) ) );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->http[] = $url;
				return $pre;
			},
			10,
			3
		);
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->mails;
				return true;
			}
		);
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		parent::tear_down();
	}

	/**
	 * A managed simple product on the reorder report.
	 *
	 * @param string   $name   Product name.
	 * @param int      $stock  Stock.
	 * @param int|null $point  Reorder point, or null.
	 * @param string   $sku    SKU, or ''.
	 * @param int|null $target Target level, or null.
	 * @param int|null $lead   Lead time in days, or null.
	 */
	private function product( string $name, int $stock, ?int $point, string $sku = '', ?int $target = null, ?int $lead = null ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_sku( $sku );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		if ( null !== $point ) {
			$product->update_meta_data( '_perfinc_reorder_point', (string) $point );
		}
		if ( null !== $target ) {
			$product->update_meta_data( '_perfinc_target', (string) $target );
		}
		if ( null !== $lead ) {
			$product->update_meta_data( '_perfinc_lead_days', (string) $lead );
		}
		return $product->save();
	}

	/**
	 * The CSV body as the handler would stream it, with the BOM still in place.
	 *
	 * @param int $batch Rows per read.
	 */
	private function csv( int $batch = ReorderCsv::BATCH ): string {
		$stream = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		ReorderCsv::write( $stream, $batch );
		rewind( $stream );
		$text = (string) stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		return $text;
	}

	/**
	 * The CSV's rows as arrays, without the BOM.
	 *
	 * @param string $text The body.
	 * @return array<int, array<int, string>>
	 */
	private function rows( string $text ): array {
		$rows = array();
		foreach ( explode( "\n", substr( $text, 3 ) ) as $line ) {
			if ( '' !== $line ) {
				$rows[] = str_getcsv( $line, ',', '"', '\\' );
			}
		}
		return $rows;
	}

	/**
	 * Run the handler the way admin-post.php does; returns 'die <code>' when it refuses.
	 *
	 * @param string|null $nonce Nonce, or null for a valid one.
	 */
	private function post( ?string $nonce = null ): string {
		// phpcs:disable WordPress.Security.NonceVerification
		$_POST    = array(
			'action'   => 'perfinc_reorder_csv',
			'_wpnonce' => $nonce ?? wp_create_nonce( 'perfinc_reorder_csv' ),
		);
		$_REQUEST = $_POST;
		// phpcs:enable
		ob_start();
		try {
			ReorderCsv::handle();
		} catch ( \RuntimeException $e ) {
			ob_end_clean();
			return $e->getMessage();
		}
		ob_end_clean();
		return 'returned';
	}

	public function test_starts_with_bom_then_header_and_the_report_numbers(): void {
		$this->product( 'Alpha', 2, 5, 'A-1', 10, 3 );
		$text = $this->csv();
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $text );
		$rows = $this->rows( $text );
		$this->assertSame( array( 'Product', 'SKU', 'Stock', 'Threshold', 'Lead time (days)', 'Target', 'Incoming', 'Suggested' ), $rows[0] );
		$this->assertSame( array( 'Alpha', 'A-1', '2', '5', '3', '10', '0', '8' ), $rows[1] );
	}

	public function test_rows_are_in_report_order_and_empty_cells_stay_empty(): void {
		$this->product( 'Late', 4, 5 );
		$this->product( 'Early', 0, 5 );
		$this->product( 'Above', 9, 5 );
		$rows = $this->rows( $this->csv() );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'Early', $rows[1][0] );
		$this->assertSame( 'Late', $rows[2][0] );
		$this->assertSame( array( '', '' ), array( $rows[1][4], $rows[1][5] ) );
		$this->assertSame( '', $rows[1][7] );
	}

	public function test_neutralises_formulas_in_text_and_keeps_negative_stock_a_number(): void {
		$this->product( '=HYPERLINK("x")', -3, 5, '+1' );
		$rows = $this->rows( $this->csv() );
		$this->assertSame( '\'=HYPERLINK("x")', $rows[1][0] );
		$this->assertSame( "'+1", $rows[1][1] );
		$this->assertSame( '-3', $rows[1][2] );
	}

	public function test_streams_every_batch_in_order(): void {
		$names = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$names[] = sprintf( 'P%02d', $i );
			$this->product( end( $names ), 0, 5 );
		}
		$rows = $this->rows( $this->csv( 5 ) );
		$this->assertCount( 13, $rows );
		$this->assertSame( $names, array_column( array_slice( $rows, 1 ), 0 ) );
	}

	public function test_an_empty_report_downloads_only_the_header(): void {
		$rows = $this->rows( $this->csv() );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Product', $rows[0][0] );
	}

	public function test_headers_name_the_file_by_store_date(): void {
		$headers = ReorderCsv::headers();
		$this->assertSame( 'text/csv; charset=utf-8', $headers['Content-Type'] );
		$this->assertSame( 'attachment; filename="incoming-stock-reorder-' . current_time( 'Y-m-d' ) . '.csv"', $headers['Content-Disposition'] );
	}

	public function test_editor_gets_403_and_bad_nonce_gets_403(): void {
		$this->assertSame( 'die 403', $this->post( 'bad' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'die 403', $this->post() );
	}

	public function test_the_export_makes_no_http_request_and_sends_no_mail(): void {
		$this->product( 'Alpha', 0, 5 );
		$this->csv();
		$this->assertSame( array(), $this->http );
		$this->assertSame( 0, $this->mails );
	}

	public function test_send_writes_the_bom_and_header_for_a_shop_manager(): void {
		$this->product( 'Alpha', 2, 5, 'A-1' );
		ob_start();
		ReorderCsv::send();
		$text = (string) ob_get_clean();
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $text );
		$rows = $this->rows( $text );
		$this->assertSame( array( 'Product', 'SKU', 'Stock', 'Threshold', 'Lead time (days)', 'Target', 'Incoming', 'Suggested' ), $rows[0] );
		$this->assertSame( 'Alpha', $rows[1][0] );
	}

	public function test_a_backslash_before_a_quote_is_doubled_quote_only(): void {
		// RFC 4180: the cell is quoted and each quote doubled; the backslash is kept as it is. WordPress escapes the title
		// on save, so the expected cell is built from the name as stored, not from the fixture.
		$id   = $this->product( 'A\\\\"B', 0, 5 );
		$name = wc_get_product( $id )->get_name();
		$this->assertStringContainsString( '\\"', $name, 'The stored name keeps a backslash before a quote.' );
		$this->assertStringContainsString( '"' . str_replace( '"', '""', $name ) . '"', $this->csv() );
	}

	public function test_1200_listed_products_give_1201_lines_in_three_batch_reads(): void {
		global $wpdb;
		// SAVEQUERIES is set once in tests/phpunit/bootstrap.php, so $wpdb->queries records every read.
		update_option( 'woocommerce_notify_low_stock_amount', 5 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixture built with raw SQL for speed, as ReorderReportTest does.
		$lookup = array();
		$metas  = array();
		$listed = array();
		for ( $i = 0; $i < 1200; $i++ ) {
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_type'         => 'product',
					'post_status'       => 'publish',
					'post_title'        => 'Bulk ' . $i,
					'post_date'         => '2030-01-01 00:00:00',
					'post_date_gmt'     => '2030-01-01 00:00:00',
					'post_modified'     => '2030-01-01 00:00:00',
					'post_modified_gmt' => '2030-01-01 00:00:00',
				)
			); // phpcs:ignore WordPress.DB
			$id       = (int) $wpdb->insert_id;
			$stock    = $i % 5;
			$lookup[] = $wpdb->prepare( '(%d, %d)', $id, $stock );
			$metas[]  = $wpdb->prepare( "(%d, '_manage_stock', 'yes')", $id );
			$listed[] = array( $stock, $i, 'Bulk ' . $i ); // Ids rise with $i, so $i breaks ties the way the ID does.
		}
		$wpdb->query( "INSERT INTO {$wpdb->wc_product_meta_lookup} (product_id, stock_quantity) VALUES " . implode( ',', $lookup ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $metas ) ); // phpcs:ignore WordPress.DB
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		usort( $listed, fn( $x, $y ) => array( $x[0], $x[1] ) <=> array( $y[0], $y[1] ) );

		$before = count( (array) $wpdb->queries );
		$rows   = $this->rows( $this->csv() );
		$reads  = 0;
		foreach ( array_slice( (array) $wpdb->queries, $before ) as $query ) {
			if ( false !== strpos( $query[0], 'LIMIT ' . ReorderCsv::BATCH ) ) {
				++$reads;
			}
		}

		$this->assertCount( 1201, $rows );
		$this->assertSame( array_column( $listed, 2 ), array_column( array_slice( $rows, 1 ), 0 ) );
		$this->assertSame( 3, $reads, 'Expected 500 + 500 + 200 rows in three reads.' );
	}
}
