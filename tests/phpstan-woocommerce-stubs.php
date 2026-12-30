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
	public function is_in_stock(): bool {}
	public function is_on_backorder(): bool {}
	public function get_parent_id(): int {}
	/** @return int[] */
	public function get_children(): array {}
	public function get_weight(): string {}
	public function get_stock_quantity(): ?int {}
	/** @return float|null */
	public function get_cogs_value() {}
	/** @param float|null $value */
	public function set_cogs_value( $value ): void {}
	public function save(): int {}
	/** @return mixed */
	public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) {}
	/** @param mixed $value */
	public function update_meta_data( string $key, $value, int $meta_id = 0 ): void {}
	public function delete_meta_data( string $key ): void {}
}

class WC_Product_Variation extends WC_Product {}

class WC_Product_Simple extends WC_Product {}

class WC_Admin_Meta_Boxes {
	public static function add_error( string $text ): void {}
}

/** @param array<string, mixed> $field */
function woocommerce_wp_text_input( array $field, ?WC_Data $data = null ): void {}

class WC_Data {}

function wc_get_price_decimals(): int {}

function wc_get_price_decimal_separator(): string {}

function get_woocommerce_currency_symbol(): string {}

/** @param mixed $price */
function wc_price( $price ): string {}

/** @param mixed $product */
function wc_get_product( $product = false ): WC_Product|false {}
