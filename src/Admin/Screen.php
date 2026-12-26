<?php
/**
 * WooCommerce → Incoming Stock: the menu entry and the shipments list (SPEC §9 Admin UI).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\Lifecycle;

/**
 * Registers the one submenu and routes to the list. The add/edit form and the confirm page come with their own issues.
 */
final class Screen {

	/**
	 * Menu slug, also the `page` query arg.
	 */
	public const SLUG = 'perfinc';

	/**
	 * Hook up. Called from Plugin::boot() in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
	}

	/**
	 * Add WooCommerce → Incoming Stock. WordPress itself refuses users without the capability (403).
	 */
	public static function add_menu(): void {
		// phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		add_submenu_page(
			'woocommerce',
			__( 'Incoming Stock', 'performant-incoming-stock' ),
			__( 'Incoming Stock', 'performant-incoming-stock' ),
			'manage_woocommerce',
			self::SLUG,
			array( self::class, 'render' )
		);
		// phpcs:enable WordPress.WP.Capabilities.Unknown
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Incoming Stock', 'performant-incoming-stock' ) . '</h1> ';
		printf(
			'<a href="%s" class="page-title-action">%s</a><hr class="wp-header-end">',
			esc_url( self::url( array( 'action' => 'add' ) ) ),
			esc_html__( 'Add shipment', 'performant-incoming-stock' )
		);
		if ( ! Lifecycle::table_exists( Lifecycle::shipments_table() ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( "The plugin's tables are missing. Deactivate and activate the plugin to create them.", 'performant-incoming-stock' )
			);
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * Admin URL of this screen.
	 *
	 * @param array<string, string|int> $args Extra query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Print the status views and the table.
	 */
	private static function render_list(): void {
		$table = new ShipmentsTable();
		$table->prepare_items();
		$table->views();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		$table->display();
		echo '</form>';
	}
}
