<?php
/**
 * The reorder report's CSV download (part of Admin\Screen, SPEC §7 Reorder report): every listed row, read in
 * batches, with text cells neutralised against spreadsheet formulas.
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ReorderReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams the file to the owner's browser. Nothing is sent off the site and nothing is kept on disk.
 */
final class ReorderCsv {

	/**
	 * Rows read from the database per batch; keeps memory flat on a large catalogue.
	 */
	public const BATCH = 500;

	/**
	 * The admin-post.php action and the nonce action.
	 */
	public const ACTION = 'perfinc_reorder_csv';

	/**
	 * Column titles, in the order of the file.
	 */
	private const HEADER = array( 'Product', 'SKU', 'Stock', 'Threshold', 'Lead time (days)', 'Target', 'Incoming', 'Suggested' );

	/**
	 * Characters that spreadsheet apps read as the start of a formula.
	 */
	private const FORMULA_START = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * Hook up. Called from Screen::register().
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Refuse the wrong user or a bad nonce (403), otherwise send the file and stop.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked on the next line.
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'The link has expired. Reload the report and try again.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		foreach ( self::headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
		self::send();
		exit;
	}

	/**
	 * Write the file to the response. Callers check the user and the nonce, and send the HTTP headers, first; this does
	 * not exit, so tests can call it.
	 */
	public static function send(): void {
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the response.
		if ( false !== $out ) {
			self::write( $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the response stream.
		}
	}

	/**
	 * The response headers of the file. The name carries the store's date.
	 *
	 * @return array<string, string>
	 */
	public static function headers(): array {
		return array(
			'Content-Type'        => 'text/csv; charset=utf-8',
			'Content-Disposition' => 'attachment; filename="incoming-stock-reorder-' . current_time( 'Y-m-d' ) . '.csv"',
		);
	}

	/**
	 * Write the BOM (so spreadsheet apps read accents), the header and every listed row to the stream.
	 *
	 * @param resource $stream Where the file goes.
	 * @param int      $batch  Rows per read.
	 */
	public static function write( $stream, int $batch = self::BATCH ): void {
		fwrite( $stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing to the response stream.
		fputcsv( $stream, self::HEADER, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- Writing to the response stream.
		for ( $paged = 1; ; $paged++ ) {
			$page = ReorderReport::page( $paged, $batch );
			foreach ( $page['rows'] as $row ) {
				fputcsv( $stream, self::line( $row ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- Writing to the response stream.
			}
			if ( count( $page['rows'] ) < $batch ) {
				break;
			}
		}
	}

	/**
	 * One file row from one report row, in the header's order.
	 *
	 * @param array<string, mixed> $row A report row.
	 * @return array<int, string|int>
	 */
	private static function line( array $row ): array {
		$product = wc_get_product( (int) $row['id'] );
		return array(
			self::text( $product ? $product->get_name() : '#' . (int) $row['id'] ),
			self::text( $product ? $product->get_sku() : '' ),
			(int) $row['stock'],
			(int) $row['threshold'],
			self::number( $row['lead_days'] ),
			self::number( $row['target'] ),
			(int) $row['incoming'],
			self::number( $row['suggested'] ),
		);
	}

	/**
	 * A text cell, with a leading apostrophe when a spreadsheet would read it as a formula (OWASP CSV injection).
	 *
	 * @param string $value The text.
	 */
	private static function text( string $value ): string {
		return '' !== $value && in_array( $value[0], self::FORMULA_START, true ) ? "'" . $value : $value;
	}

	/**
	 * A number cell as an integer, or empty when the report has none. Never prefixed, so negative stock stays a number.
	 *
	 * @param int|null $value The number.
	 * @return int|string
	 */
	private static function number( ?int $value ) {
		return null === $value ? '' : $value;
	}
}
