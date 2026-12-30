<?php
/**
 * Reorder point, lead time and target level on a product's Inventory tab (SPEC §7 Reorder report).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ProductKinds;
use WC_Product;
use WP_Post;

/**
 * Prints the three fields where WooCommerce keeps its own low stock amount, and saves them as product meta
 * through the product object WooCommerce is already saving.
 */
final class ReorderFields {

	/**
	 * Meta key of the reorder point.
	 */
	public const POINT = '_perfinc_reorder_point';

	/**
	 * Meta key of the lead time in days.
	 */
	public const LEAD_DAYS = '_perfinc_lead_days';

	/**
	 * Meta key of the target stock level.
	 */
	public const TARGET = '_perfinc_target';

	/**
	 * Every meta key this class writes; uninstall removes them.
	 */
	public const META_KEYS = array( self::POINT, self::LEAD_DAYS, self::TARGET );

	/**
	 * Hook up. Called from Plugin::boot() in admin.
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_stock_fields', array( self::class, 'render_product' ) );
		add_action( 'woocommerce_variation_options_inventory', array( self::class, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_product' ) );
		// Before WooCommerce's own save of the variation, so ours rides along in the same save().
		add_action( 'woocommerce_admin_process_variation_object', array( self::class, 'save_variation' ), 10, 2 );
	}

	/**
	 * Print the fields in the product's stock fields.
	 */
	public static function render_product(): void {
		global $product_object;
		if ( ! $product_object instanceof WC_Product || ! self::applies( $product_object ) ) {
			return;
		}
		foreach ( self::fields() as $key => $field ) {
			woocommerce_wp_text_input( self::input( $field, $key, $key, (string) $product_object->get_meta( $key ) ) );
		}
	}

	/**
	 * Print the fields in a variation's inventory options.
	 *
	 * @param int          $loop           The variation's position in the form.
	 * @param array<mixed> $variation_data Unused; WooCommerce passes it.
	 * @param mixed        $variation      The variation's post (WP_Post).
	 */
	public static function render_variation( $loop, $variation_data, $variation ): void {
		unset( $variation_data );
		$product = wc_get_product( $variation instanceof WP_Post ? $variation->ID : 0 );
		if ( ! $product instanceof WC_Product || ! self::applies( $product ) ) {
			return;
		}
		$loop  = (int) $loop;
		$class = array( 'form-row form-row-first', 'form-row form-row-last', 'form-row form-row-first' );
		$i     = 0;
		foreach ( self::fields() as $key => $field ) {
			$args                  = self::input( $field, $key . $loop, $key . '[' . $loop . ']', (string) $product->get_meta( $key ) );
			$args['wrapper_class'] = $class[ $i++ ];
			woocommerce_wp_text_input( $args );
		}
	}

	/**
	 * Read the fields of a product being saved. WooCommerce has checked the nonce and edit_product already.
	 *
	 * @param mixed $product The product (WC_Product), before WooCommerce saves it.
	 */
	public static function save_product( $product ): void {
		if ( ! $product instanceof WC_Product || ! self::applies( $product ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Inside WooCommerce's product save, which checked it.
		foreach ( array_keys( self::fields() ) as $key ) {
			$raw = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : null;
			self::store( $product, $key, $raw );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Read the fields of a variation being saved. WooCommerce has checked the nonce and edit_product already.
	 *
	 * @param mixed $variation The variation (WC_Product_Variation), before WooCommerce saves it.
	 * @param int   $i         The variation's position in the form.
	 */
	public static function save_variation( $variation, $i ): void {
		if ( ! $variation instanceof WC_Product || ! self::applies( $variation ) ) {
			return;
		}
		$i = (int) $i;
		foreach ( array_keys( self::fields() ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Inside WooCommerce's variation save, which checked the nonce; the one value read is sanitized below.
			$posted = isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array();
			$raw    = isset( $posted[ $i ] ) && is_scalar( $posted[ $i ] ) ? sanitize_text_field( (string) $posted[ $i ] ) : null;
			self::store( $variation, $key, $raw );
		}
	}

	/**
	 * Whether a product gets the fields: one a shipment line may hold, managing its own stock. A variation
	 * whose parent manages stock uses the parent's settings.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	private static function applies( WC_Product $product ): bool {
		return null === ProductKinds::refusal( $product->get_id() )
			&& $product->managing_stock()
			&& $product->get_stock_managed_by_id() === $product->get_id();
	}

	/**
	 * Set, delete or refuse one value. Not posted: left alone. Empty: deleted. Not a whole number of 0 or
	 * more: left as it was, with WooCommerce's error notice.
	 *
	 * @param WC_Product  $product Product or variation.
	 * @param string      $key     Meta key.
	 * @param string|null $raw     The posted text, or null when not posted.
	 */
	private static function store( WC_Product $product, string $key, ?string $raw ): void {
		if ( null === $raw ) {
			return;
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			$product->delete_meta_data( $key );
			return;
		}
		// Nine digits at most keeps the number an exact integer on every PHP and database.
		if ( 1 !== preg_match( '/^\d{1,9}$/', $raw ) ) {
			\WC_Admin_Meta_Boxes::add_error(
				/* translators: %s: field label, such as "Reorder point". */
				sprintf( __( '%s must be a whole number of 0 or more.', 'performant-incoming-stock' ), self::fields()[ $key ] )
			);
			return;
		}
		$product->update_meta_data( $key, (string) (int) $raw );
	}

	/**
	 * Meta key => label, in the order they show.
	 *
	 * @return array<string, string>
	 */
	private static function fields(): array {
		return array(
			self::POINT     => __( 'Reorder point', 'performant-incoming-stock' ),
			self::LEAD_DAYS => __( 'Lead time (days)', 'performant-incoming-stock' ),
			self::TARGET    => __( 'Target stock level', 'performant-incoming-stock' ),
		);
	}

	/**
	 * Arguments for woocommerce_wp_text_input().
	 *
	 * @param string $label The field's label.
	 * @param string $id    HTML id.
	 * @param string $name  Field name.
	 * @param string $value Saved value, or ''.
	 * @return array<string, mixed>
	 */
	private static function input( string $label, string $id, string $name, string $value ): array {
		$args = array(
			'id'                => $id,
			'name'              => $name,
			'label'             => $label,
			'value'             => $value,
			'type'              => 'number',
			'custom_attributes' => array(
				'min'  => '0',
				'step' => '1',
			),
		);
		if ( str_starts_with( $id, self::POINT ) ) {
			$args['desc_tip']    = true;
			$args['description'] = __( 'Used by WooCommerce → Incoming Stock → Reorder report. Leave empty to use the low stock threshold.', 'performant-incoming-stock' );
		}
		return $args;
	}
}
