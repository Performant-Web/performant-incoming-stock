<?php
/**
 * Prints the add/edit form, the read-only shipment and the delete confirm page (SPEC §9 Admin UI).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ProductKinds;

/**
 * Output only; ShipmentForm decides what to show and handles the posts.
 *
 * A form state is: id, supplier, expected, rows (each: product, qty, received, error) and errors (supplier, expected, general).
 */
final class ShipmentFormView {

	/**
	 * Rows an empty form starts with, so it works without JavaScript.
	 */
	public const BLANK_ROWS = 5;

	/**
	 * Print the form for adding (id 0) or editing an open shipment.
	 *
	 * @param array<string, mixed> $state Form state.
	 */
	public static function form( array $state ): void {
		$id    = (int) $state['id'];
		$rows  = $state['rows'];
		$blank = array(
			'product'  => 0,
			'qty'      => '',
			'received' => 0,
			'error'    => '',
		);
		$want  = $id ? count( $rows ) + 2 : self::BLANK_ROWS;
		for ( $i = count( $rows ); $i < $want; $i++ ) {
			$rows[] = $blank;
		}
		echo '<h2>' . esc_html( $id ? __( 'Edit shipment', 'performant-incoming-stock' ) : __( 'Add shipment', 'performant-incoming-stock' ) ) . '</h2>';
		if ( '' !== $state['errors']['general'] ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $state['errors']['general'] ) );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'perfinc_save' );
		printf( '<input type="hidden" name="action" value="perfinc_save"><input type="hidden" name="id" value="%d">', (int) $id );
		echo '<table class="form-table" role="presentation"><tbody>';
		self::field_row( 'perfinc-supplier', __( 'Supplier', 'performant-incoming-stock' ), sprintf( '<input type="text" id="perfinc-supplier" name="supplier" class="regular-text" maxlength="100" value="%s">', esc_attr( $state['supplier'] ) ), $state['errors']['supplier'], __( "Use the business name, not a person's name.", 'performant-incoming-stock' ) );
		self::field_row( 'perfinc-expected', __( 'Expected date', 'performant-incoming-stock' ), sprintf( '<input type="date" id="perfinc-expected" name="expected" required value="%s">', esc_attr( $state['expected'] ) ), $state['errors']['expected'], '' );
		echo '</tbody></table>';
		self::lines_table( $rows );
		printf( '<p><button type="button" class="button" id="perfinc-add-row">%s</button></p>', esc_html__( 'Add another product', 'performant-incoming-stock' ) );
		echo '<template id="perfinc-row-template">';
		self::line_row( $blank );
		echo '</template>';
		submit_button( __( 'Save', 'performant-incoming-stock' ) );
		echo '</form>';
	}

	/**
	 * Print a shipment that can no longer be changed.
	 *
	 * @param array<string, mixed> $shipment A row from Shipments::get().
	 */
	public static function read_only( array $shipment ): void {
		echo '<h2>' . esc_html( sprintf( /* translators: %d: shipment number. */ __( 'Shipment #%d', 'performant-incoming-stock' ), (int) $shipment['id'] ) ) . '</h2>';
		printf(
			'<p>%s</p><p>%s</p>',
			esc_html( sprintf( /* translators: %s: supplier name. */ __( 'Supplier: %s', 'performant-incoming-stock' ), '' === $shipment['supplier'] ? '—' : $shipment['supplier'] ) ),
			esc_html( sprintf( /* translators: 1: date, 2: status. */ __( 'Expected: %1$s (%2$s)', 'performant-incoming-stock' ), $shipment['expected'], $shipment['status'] ) )
		);
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'performant-incoming-stock' ) . '</th><th>' . esc_html__( 'Received', 'performant-incoming-stock' ) . '</th></tr></thead><tbody>';
		foreach ( $shipment['lines'] as $line ) {
			$product = wc_get_product( (int) $line['product_id'] );
			printf(
				'<tr><td>%s</td><td>%s</td></tr>',
				esc_html( $product ? $product->get_formatted_name() : ProductKinds::note( (int) $line['product_id'] ) ),
				/* translators: 1: units received, 2: units on the line. */
				esc_html( sprintf( __( '%1$d of %2$d', 'performant-incoming-stock' ), $line['received'], $line['qty'] ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Print the delete confirm page, which posts to perfinc_delete.
	 *
	 * @param int $id Shipment ID.
	 */
	public static function confirm_delete( int $id ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'perfinc_delete_' . $id );
		printf( '<input type="hidden" name="action" value="perfinc_delete"><input type="hidden" name="id" value="%d">', (int) $id );
		/* translators: %d: shipment number. */
		printf( '<p>%s</p>', esc_html( sprintf( __( "Delete shipment #%d? This can't be undone.", 'performant-incoming-stock' ), $id ) ) );
		submit_button( __( 'Delete', 'performant-incoming-stock' ), 'delete', 'submit', false );
		printf( ' <a class="button" href="%s">%s</a></form>', esc_url( Screen::url() ), esc_html__( 'Keep it', 'performant-incoming-stock' ) );
	}

	/**
	 * One field's table row, with its message and help.
	 *
	 * @param string $input_id The input's id.
	 * @param string $label   Label text.
	 * @param string $input   Input markup, already escaped.
	 * @param string $error   Message, or ''.
	 * @param string $help    Help text, or ''.
	 */
	private static function field_row( string $input_id, string $label, string $input, string $error, string $help ): void {
		printf( '<tr><th scope="row"><label for="%s">%s</label></th><td>%s', esc_attr( $input_id ), esc_html( $label ), $input ); // phpcs:ignore WordPress.Security.EscapeOutput -- $input is escaped by the caller.
		if ( '' !== $help ) {
			printf( '<p class="description">%s</p>', esc_html( $help ) );
		}
		if ( '' !== $error ) {
			printf( '<p class="perfinc-error" style="color:#b32d2e" role="alert">%s</p>', esc_html( $error ) );
		}
		echo '</td></tr>';
	}

	/**
	 * The lines table.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 */
	private static function lines_table( array $rows ): void {
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'performant-incoming-stock' ) . '</th><th>' . esc_html__( 'Quantity', 'performant-incoming-stock' ) . '</th></tr></thead><tbody id="perfinc-lines">';
		foreach ( $rows as $row ) {
			self::line_row( $row );
		}
		echo '</tbody></table>';
	}

	/**
	 * One product and quantity row, with the product's note and any message.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function line_row( array $row ): void {
		$product = $row['product'] ? wc_get_product( (int) $row['product'] ) : false;
		echo '<tr><td><select class="wc-product-search" name="product[]" aria-label="' . esc_attr__( 'Product', 'performant-incoming-stock' ) . '" style="width:100%" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-placeholder="' . esc_attr__( 'Search by name or SKU', 'performant-incoming-stock' ) . '">';
		if ( $product ) {
			printf( '<option value="%d" selected>%s</option>', (int) $row['product'], esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) );
		} elseif ( $row['product'] ) {
			printf( '<option value="%d" selected>#%d</option>', (int) $row['product'], (int) $row['product'] );
		}
		echo '</select>';
		$note = $row['product'] ? ProductKinds::note( (int) $row['product'] ) : '';
		if ( '' !== $note ) {
			printf( '<p class="description">%s</p>', esc_html( $note ) );
		}
		if ( '' !== $row['error'] ) {
			printf( '<p class="perfinc-error" style="color:#b32d2e" role="alert">%s</p>', esc_html( $row['error'] ) );
		}
		printf( '</td><td><input type="text" inputmode="numeric" name="qty[]" aria-label="%s" class="small-text" value="%s"></td></tr>', esc_attr__( 'Quantity', 'performant-incoming-stock' ), esc_attr( (string) $row['qty'] ) );
	}
}
