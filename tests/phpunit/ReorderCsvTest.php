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
}
