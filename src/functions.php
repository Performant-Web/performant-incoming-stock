<?php
/**
 * Public functions other plugins may call.
 *
 * @package Performant\IncomingStock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'perfinc_expected_date' ) ) {
	/**
	 * The date a product (or variation) is expected back, from its earliest open shipment.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string|null Y-m-d, or null when none.
	 */
	function perfinc_expected_date( int $product_id ): ?string {
		return Performant\IncomingStock\Display\ExpectedLine::date_for_product( $product_id );
	}
}
