<?php
/**
 * WooCommerce → Incoming Stock: the menu entry and the shipments list (SPEC §9 Admin UI).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Shipments;
use Performant\IncomingStock\Status;

/**
 * Registers the one submenu and routes to the list. The form and the confirm page are in ShipmentForm and ShipmentFormView.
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
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_action( 'admin_post_perfinc_keep_data', array( self::class, 'save_keep_data' ) );
		ShipmentForm::register();
		ReceiveForm::register();
		CostForm::register();
		ReorderCsv::register();
	}

	/**
	 * Load WooCommerce's product search and our row script on the add and edit form only.
	 *
	 * @param string $hook The admin page hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'woocommerce_page_' . self::SLUG !== $hook || ! in_array( self::requested_action(), array( 'add', 'edit' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_script( 'perfinc-shipment-form', plugins_url( 'assets/js/shipment-form.js', PERFINC_FILE ), array( 'wc-enhanced-select' ), PERFINC_VERSION, true );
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
		printf(
			'<a href="%s" class="page-title-action">%s</a>',
			esc_url( self::url( array( 'action' => 'reorder' ) ) ),
			esc_html__( 'Reorder report', 'performant-incoming-stock' )
		);
		if ( ! Status::tables_exist() ) {
			StatusHeader::render();
		} else {
			self::render_body();
		}
		echo '</div>';
	}

	/**
	 * The `action` query arg, or ''.
	 */
	private static function requested_action(): string {
		return isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Chooses what to show, changes nothing.
	}

	/**
	 * Route to the list, the form, the read-only view or the delete confirm page.
	 */
	private static function render_body(): void {
		$id       = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- Changes nothing.
		$action   = self::requested_action();
		$shipment = $id ? Shipments::get( $id ) : null;
		if ( 'reorder' === $action ) {
			self::render_reorder();
		} elseif ( 'add' === $action ) {
			ShipmentFormView::form( ShipmentForm::state_for( 0 ) );
		} elseif ( $shipment && 'edit' === $action && in_array( $shipment['status'], array( 'open', 'received' ), true ) ) {
			ShipmentFormView::form( ShipmentForm::state_for( $id ) );
		} elseif ( $shipment && 'receive' === $action && 'open' === $shipment['status'] ) {
			ReceiveForm::render( $shipment );
		} elseif ( $shipment && 'cost' === $action && 'cancelled' !== $shipment['status'] ) {
			CostForm::render( $shipment );
		} elseif ( $shipment && 'delete' === $action ) {
			ShipmentFormView::confirm_delete( $id );
		} elseif ( $shipment && in_array( $action, array( 'view', 'edit' ), true ) ) {
			ShipmentFormView::read_only( $shipment );
		} else {
			self::render_notice();
			StatusHeader::render();
			self::render_list();
			StatusHeader::render_diagnostics();
		}
	}

	/**
	 * Print the reorder report: a heading, the table, a link back.
	 */
	private static function render_reorder(): void {
		$table = new ReorderTable();
		$table->prepare_items();
		echo '<h2>' . esc_html__( 'Reorder report', 'performant-incoming-stock' ) . '</h2>';
		printf( '<p><a href="%s">%s</a></p>', esc_url( self::url() ), esc_html__( '← Shipments', 'performant-incoming-stock' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( ReorderCsv::ACTION ) . '">';
		wp_nonce_field( ReorderCsv::ACTION );
		printf( '<p><input type="submit" class="button" value="%s"></p>', esc_attr__( 'Download CSV', 'performant-incoming-stock' ) );
		echo '</form>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="action" value="reorder">';
		$table->display();
		echo '</form>';
	}

	/**
	 * Print the notice carried by the redirect from a handler.
	 */
	private static function render_notice(): void {
		$messages = array(
			'saved'        => __( 'Shipment saved.', 'performant-incoming-stock' ),
			'cancelled'    => __( 'Shipment cancelled.', 'performant-incoming-stock' ),
			'deleted'      => __( 'Shipment deleted.', 'performant-incoming-stock' ),
			'has_receipts' => __( 'This shipment has receipts, so it can only be cancelled.', 'performant-incoming-stock' ),
			'not_open'     => __( 'Only an open shipment can be changed or cancelled.', 'performant-incoming-stock' ),
			'missing'      => __( 'That shipment no longer exists.', 'performant-incoming-stock' ),
			'failed'       => __( 'The change could not be made. Try again.', 'performant-incoming-stock' ),
			'no_cost'      => __( 'This shipment cannot take a cost.', 'performant-incoming-stock' ),
			'keep_saved'   => __( 'Saved.', 'performant-incoming-stock' ),
		);
		foreach ( ReceiveForm::notices() as $note ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $note[0] ), esc_html( $note[1] ) );
		}
		$code = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Shows a message only.
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}
		$class = in_array( $code, array( 'saved', 'cancelled', 'deleted', 'keep_saved' ), true ) ? 'notice-success' : 'notice-error';
		$text  = $messages[ $code ];
		if ( 'saved' === $code && isset( $_GET['passed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$text .= ' ' . __( 'This date has passed; shoppers will see nothing until it is changed', 'performant-incoming-stock' );
		}
		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( $text ) );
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
		self::render_keep_data();
	}

	/**
	 * Print the "Keep data" tick, for users who may delete plugins only (SPEC §9 Admin UI, §14).
	 */
	public static function render_keep_data(): void {
		if ( ! current_user_can( 'delete_plugins' ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'When the plugin is deleted', 'performant-incoming-stock' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfinc_keep_data">';
		wp_nonce_field( 'perfinc_keep_data' );
		printf(
			'<p><label><input type="checkbox" name="perfinc_keep_data" value="1" %s> %s</label></p>',
			checked( (bool) get_option( Lifecycle::KEEP_OPTION, false ), true, false ),
			esc_html__( 'Keep shipments, reorder settings and the event log when the plugin is deleted', 'performant-incoming-stock' )
		);
		submit_button( __( 'Save', 'performant-incoming-stock' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Save the "Keep data" tick (admin-post.php, action perfinc_keep_data), then go back to the screen.
	 */
	public static function save_keep_data(): void {
		check_admin_referer( 'perfinc_keep_data' );
		if ( ! current_user_can( 'delete_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		$keep = ! empty( $_POST['perfinc_keep_data'] ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked above.
		update_option( Lifecycle::KEEP_OPTION, $keep ? '1' : '0', false );
		wp_safe_redirect( self::url( array( 'notice' => 'keep_saved' ) ), 303 );
		exit;
	}
}
