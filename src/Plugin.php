<?php
/**
 * Plugin entry point.
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		CachePurge::register();
		Jobs\RolloverJob::register();

		// Only under WP-CLI, so a normal request loads none of the command.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}

		if ( is_admin() ) {
			Admin\Screen::register();
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			Display\ExpectedLine::register();
		}

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfinc_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFINC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFINC_FILE, true );
		}
	}
}
