<?php
/**
 * The "Expected on <date>" line under the stock status of sold-out products (SPEC §8 F2).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Display;

use DateTimeImmutable;
use Performant\IncomingStock\DateRules;
use Performant\IncomingStock\Lines;

/**
 * Adds one short paragraph through woocommerce_get_stock_html. Nothing is loaded for in-stock products.
 */
final class ExpectedLine {

	/**
	 * Dates by product ID, filled one parent at a time during the request.
	 *
	 * @var array<int, string|null>
	 */
	private static array $dates = array();

	/**
	 * Hook the line in.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_stock_html', array( self::class, 'filter_stock_html' ), 10, 2 );
	}

	/**
	 * Append the line to the stock HTML of a sold-out or backordered product.
	 *
	 * @param string $html    Stock HTML.
	 * @param mixed  $product The product.
	 * @return string
	 */
	public static function filter_stock_html( $html, $product ) {
		if ( ! $product instanceof \WC_Product || ( $product->is_in_stock() && ! $product->is_on_backorder() ) ) {
			return $html;
		}
		$date = perfinc_expected_date( $product->get_id() );
		if ( null === $date ) {
			return $html;
		}
		$text = sprintf(
			/* translators: %s: the expected date, in the site's date format. */
			__( 'Expected on %s', 'performant-incoming-stock' ),
			self::format( $date )
		);
		/**
		 * Filters the words of the expected line.
		 *
		 * @param string      $text    The text.
		 * @param string      $date    Y-m-d.
		 * @param \WC_Product $product The product.
		 */
		$text = (string) apply_filters( 'perfinc_expected_text', $text, $date, $product );
		return $html . '<p class="perfinc-expected">' . esc_html( $text ) . '</p>';
	}

	/**
	 * The date a product is expected, Y-m-d, or null. Same answer whatever the stock status.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string|null
	 */
	public static function date_for_product( int $product_id ): ?string {
		if ( ! array_key_exists( $product_id, self::$dates ) ) {
			self::load( $product_id );
		}
		$date = apply_filters( 'perfinc_expected_date', self::$dates[ $product_id ] ?? '', $product_id );
		return is_string( $date ) && '' !== $date ? $date : null;
	}

	/**
	 * Forget what was read (tests, and after the data changes in one request).
	 */
	public static function reset(): void {
		self::$dates = array();
	}

	/**
	 * One query: the product, or all variations of its parent.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	private static function load( int $product_id ): void {
		$ids     = array( $product_id );
		$product = wc_get_product( $product_id );
		// A deleted product cannot be received (Receiver reports "product missing"), so it shows no date.
		if ( ! $product ) {
			self::$dates[ $product_id ] = null;
			return;
		}
		if ( $product instanceof \WC_Product_Variation && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				$ids = array_map( 'intval', $parent->get_children() );
			}
			$ids[] = $product_id;
		}
		$by_product = array();
		foreach ( Lines::for_products( $ids ) as $line ) {
			$by_product[ (int) $line['product_id'] ][] = $line;
		}
		$today = DateRules::today();
		foreach ( array_unique( $ids ) as $id ) {
			self::$dates[ $id ] = DateRules::date_for( $by_product[ $id ] ?? array(), $today );
		}
	}

	/**
	 * A Y-m-d date in the site's format. Noon, so no time zone can move the day.
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	private static function format( string $date ): string {
		$stamp = ( new DateTimeImmutable( $date . ' 12:00', wp_timezone() ) )->getTimestamp();
		return (string) wp_date( get_option( 'date_format' ), $stamp );
	}
}
