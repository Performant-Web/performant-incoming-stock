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
			'product'   => 0,
			'qty'       => '',
			'received'  => 0,
			'unit_cost' => '',
			'error'     => '',
		);
		$fixed = 'received' === ( $state['status'] ?? 'open' );
		$want  = $id ? count( $rows ) + 2 : self::BLANK_ROWS;
		for ( $i = count( $rows ); ! $fixed && $i < $want; $i++ ) {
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
		if ( $fixed ) {
			self::field_row( 'perfinc-supplier', __( 'Supplier', 'performant-incoming-stock' ), esc_html( '' === $state['supplier'] ? '—' : $state['supplier'] ), '', '' );
			self::field_row( 'perfinc-expected', __( 'Expected date', 'performant-incoming-stock' ), esc_html( $state['expected'] ), '', __( 'This shipment is received; only its costs can change.', 'performant-incoming-stock' ) );
		} else {
			self::field_row( 'perfinc-supplier', __( 'Supplier', 'performant-incoming-stock' ), sprintf( '<input type="text" id="perfinc-supplier" name="supplier" class="regular-text" maxlength="100" value="%s">', esc_attr( $state['supplier'] ) ), $state['errors']['supplier'], __( "Use the business name, not a person's name.", 'performant-incoming-stock' ) );
			self::field_row( 'perfinc-expected', __( 'Expected date', 'performant-incoming-stock' ), sprintf( '<input type="date" id="perfinc-expected" name="expected" required value="%s">', esc_attr( $state['expected'] ) ), $state['errors']['expected'], '' );
		}
		echo '</tbody></table>';
		self::lines_table( $rows, $fixed );
		if ( ! $fixed ) {
			printf( '<p><button type="button" class="button" id="perfinc-add-row">%s</button></p>', esc_html__( 'Add another product', 'performant-incoming-stock' ) );
			echo '<template id="perfinc-row-template">';
			self::line_row( $blank, false );
			echo '</template>';
		}
		self::costs_section( $state );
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
		self::read_only_costs( $shipment );
		self::cost_link( $shipment );
	}

	/**
	 * The "Apply landed cost" link, when the shipment is not cancelled and something has been received.
	 *
	 * @param array<string, mixed> $shipment A row from Shipments::get().
	 */
	private static function cost_link( array $shipment ): void {
		if ( 'cancelled' === $shipment['status'] || ! array_filter( array_column( $shipment['lines'], 'received' ) ) ) {
			return;
		}
		$url = Screen::url(
			array(
				'action' => 'cost',
				'id'     => (int) $shipment['id'],
			)
		);
		printf( '<p><a href="%s" class="button">%s</a></p>', esc_url( $url ), esc_html__( 'Apply landed cost', 'performant-incoming-stock' ) );
	}

	/**
	 * The shipment's costs, when it has any.
	 *
	 * @param array<string, mixed> $shipment A row from Shipments::get().
	 */
	private static function read_only_costs( array $shipment ): void {
		$charges = array(
			__( 'Freight', 'performant-incoming-stock' ) => (string) $shipment['freight'],
			__( 'Duty', 'performant-incoming-stock' )    => (string) $shipment['duty'],
			__( 'Fees', 'performant-incoming-stock' )    => (string) $shipment['fees'],
		);
		$costed  = array_filter( array_column( $shipment['lines'], 'unit_cost' ), static fn( $c ) => null !== $c );
		if ( ! $costed && ! (float) array_sum( array_map( 'floatval', $charges ) ) ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Costs', 'performant-incoming-stock' ) . '</h3><ul>';
		foreach ( $charges as $label => $amount ) {
			printf( '<li>%s: %s</li>', esc_html( $label ), wp_kses_post( wc_price( (float) $amount ) ) );
		}
		$labels = self::allocation_labels();
		if ( isset( $labels[ $shipment['allocation'] ] ) ) {
			/* translators: %s: Value, Quantity or Weight. */
			printf( '<li>%s</li>', esc_html( sprintf( __( 'Split by: %s', 'performant-incoming-stock' ), $labels[ $shipment['allocation'] ] ) ) );
		}
		foreach ( $shipment['lines'] as $line ) {
			if ( null !== $line['unit_cost'] ) {
				$product = wc_get_product( (int) $line['product_id'] );
				/* translators: 1: product, 2: unit cost. */
				printf( '<li>%s</li>', wp_kses_post( sprintf( __( '%1$s: %2$s each', 'performant-incoming-stock' ), esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . (int) $line['product_id'] ), wc_price( (float) $line['unit_cost'] ) ) ) );
			}
		}
		echo '</ul>';
	}

	/**
	 * The split methods the form offers and the read-only Costs list names, by stored value.
	 *
	 * One map for both, so a translated label is the same on each screen.
	 *
	 * @return array<string, string>
	 */
	public static function allocation_labels(): array {
		return array(
			'value'    => __( 'Value', 'performant-incoming-stock' ),
			'quantity' => __( 'Quantity', 'performant-incoming-stock' ),
			'weight'   => __( 'Weight', 'performant-incoming-stock' ),
		);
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
	 * @param array<int, array<string, mixed>> $rows  Rows.
	 * @param bool                             $fixed Whether products and quantities are locked (a received shipment).
	 */
	private static function lines_table( array $rows, bool $fixed ): void {
		/* translators: %s: currency symbol. */
		$cost_label = sprintf( __( 'Unit cost (%s)', 'performant-incoming-stock' ), html_entity_decode( get_woocommerce_currency_symbol() ) );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'performant-incoming-stock' ) . '</th><th>' . esc_html__( 'Quantity', 'performant-incoming-stock' ) . '</th><th>' . esc_html( $cost_label ) . '</th></tr></thead><tbody id="perfinc-lines">';
		foreach ( $rows as $row ) {
			self::line_row( $row, $fixed );
		}
		echo '</tbody></table>';
	}

	/**
	 * One product and quantity row, with the product's note and any message.
	 *
	 * @param array<string, mixed> $row   Row.
	 * @param bool                 $fixed Whether the product and quantity are locked.
	 */
	private static function line_row( array $row, bool $fixed ): void {
		$product = $row['product'] ? wc_get_product( (int) $row['product'] ) : false;
		if ( $fixed ) {
			printf( '<tr><td>%s<input type="hidden" name="product[]" value="%d">', esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . (int) $row['product'] ), (int) $row['product'] );
			self::row_error( $row );
			printf( '</td><td>%d</td><td>%s</td></tr>', (int) $row['qty'], self::cost_input( $row ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in cost_input().
			return;
		}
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
		self::row_error( $row );
		printf( '</td><td><input type="text" inputmode="numeric" name="qty[]" aria-label="%s" class="small-text" value="%s"></td><td>%s</td></tr>', esc_attr__( 'Quantity', 'performant-incoming-stock' ), esc_attr( (string) $row['qty'] ), self::cost_input( $row ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in cost_input().
	}

	/**
	 * A row's message, if any.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function row_error( array $row ): void {
		if ( '' !== $row['error'] ) {
			printf( '<p class="perfinc-error" style="color:#b32d2e" role="alert">%s</p>', esc_html( $row['error'] ) );
		}
	}

	/**
	 * A row's unit cost input.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function cost_input( array $row ): string {
		return sprintf( '<input type="text" inputmode="decimal" name="unit_cost[]" aria-label="%s" class="small-text" value="%s">', esc_attr__( 'Unit cost', 'performant-incoming-stock' ), esc_attr( (string) ( $row['unit_cost'] ?? '' ) ) );
	}

	/**
	 * The Costs section: freight, duty, fees and how to split them.
	 *
	 * @param array<string, mixed> $state Form state.
	 */
	private static function costs_section( array $state ): void {
		echo '<h3>' . esc_html__( 'Costs', 'performant-incoming-stock' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$help  = array(
			'freight' => __( "Amounts in your store's currency. Nothing is written to your products until you apply the cost and confirm.", 'performant-incoming-stock' ),
			'duty'    => '',
			'fees'    => '',
		);
		$names = array(
			'freight' => __( 'Freight', 'performant-incoming-stock' ),
			'duty'    => __( 'Duty', 'performant-incoming-stock' ),
			'fees'    => __( 'Fees', 'performant-incoming-stock' ),
		);
		foreach ( $names as $key => $label ) {
			$input = sprintf( '<input type="text" inputmode="decimal" id="perfinc-%1$s" name="%1$s" class="small-text" value="%2$s">', esc_attr( $key ), esc_attr( (string) ( $state[ $key ] ?? '' ) ) );
			self::field_row( 'perfinc-' . $key, $label, $input, (string) ( $state['errors'][ $key ] ?? '' ), $help[ $key ] );
		}
		$select = '<select id="perfinc-allocation" name="allocation">';
		foreach ( self::allocation_labels() as $value => $label ) {
			$select .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( (string) ( $state['allocation'] ?? 'value' ), $value, false ), esc_html( $label ) );
		}
		self::field_row( 'perfinc-allocation', __( 'Split charges by', 'performant-incoming-stock' ), $select . '</select>', '', '' );
		echo '</tbody></table>';
	}
}
