<?php
/**
 * The few WooCommerce declarations our code uses, so PHPStan can check it without WooCommerce installed.
 *
 * @package Performant\IncomingStock
 */

// phpcs:disable

class WC_Product {
	/** @param string|string[] $type */
	public function is_type( $type ): bool {}
	public function get_id(): int {}
	public function get_stock_managed_by_id(): int {}
	public function managing_stock(): bool {}
	public function get_formatted_name(): string {}
	public function get_name(): string {}
	public function get_sku(): string {}
}

class WC_Product_Simple extends WC_Product {}

/** @param mixed $product */
function wc_get_product( $product = false ): WC_Product|false {}
