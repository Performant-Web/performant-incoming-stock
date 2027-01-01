<?php
/**
 * The landed cost preview and its handler (SPEC §8 F7, hook perfinc_apply_cost).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\CostApplier;
use Performant\IncomingStock\Shipments;
use WP_Error;

/**
 * Shows old and new cost per product, and applies them on Confirm. Everything is recomputed from the database;
 * only the chosen mode per line is read from the request.
 */
final class CostForm {

	/**
	 * Hook up. Called from Screen::register().
	 */
	public static function register(): void {
		add_action( 'admin_post_perfinc_apply_cost', array( self::class, 'handle' ) );
	}

	/**
	 * Print the preview for a shipment that is not cancelled.
	 *
	 * @param array<string, mixed> $shipment Shipment with its lines.
	 */
	public static function render( array $shipment ): void {
		$id = (int) $shipment['id'];
		echo '<h2>' . esc_html( sprintf( /* translators: %d: shipment number. */ __( 'Apply landed cost: shipment #%d', 'performant-incoming-stock' ), $id ) ) . '</h2>';
		self::notice();
		$edit = Screen::url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
		$rows = CostApplier::plan( $shipment );
		if ( $rows instanceof WP_Error ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div><p><a href="%s" class="button">%s</a></p>', esc_html( $rows->get_error_message() ), esc_url( $edit ), esc_html__( 'Edit the shipment', 'performant-incoming-stock' ) );
			return;
		}
		$enabled = CostApplier::enabled();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'perfinc_apply_cost_' . $id );
		printf( '<input type="hidden" name="action" value="perfinc_apply_cost"><input type="hidden" name="id" value="%d">', (int) $id );
		echo '<table class="widefat striped"><thead><tr>';
		$heads = array(
			__( 'Product', 'performant-incoming-stock' ),
			__( 'Received', 'performant-incoming-stock' ),
			__( 'Unit cost', 'performant-incoming-stock' ),
			__( 'Share of charges', 'performant-incoming-stock' ),
			__( 'Landed cost per unit', 'performant-incoming-stock' ),
			__( 'Current cost', 'performant-incoming-stock' ),
			__( 'New cost', 'performant-incoming-stock' ),
			__( 'Choice', 'performant-incoming-stock' ),
		);
		foreach ( $heads as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			self::row( $row );
		}
		echo '</tbody></table>';
		if ( $enabled ) {
			submit_button( __( 'Confirm', 'performant-incoming-stock' ) );
		} else {
			echo '<p>' . esc_html__( 'Turn on Cost of Goods Sold in WooCommerce → Settings → Advanced → Features to save these costs to your products.', 'performant-incoming-stock' ) . '</p>';
		}
		echo '</form>';
	}

	/**
	 * One table row.
	 *
	 * @param array<string, mixed> $row From CostApplier::plan().
	 */
	private static function row( array $row ): void {
		$product = $row['product'];
		$name    = $product ? esc_html( $product->get_formatted_name() ) : esc_html__( 'Product missing', 'performant-incoming-stock' );
		echo '<tr><td>' . wp_kses( $name, array() ) . '</td>';
		/* translators: 1: units received, 2: units on the line. */
		echo '<td>' . esc_html( sprintf( __( '%1$d of %2$d', 'performant-incoming-stock' ), $row['received'], $row['qty'] ) ) . '</td>';
		if ( 'ready' !== $row['state'] ) {
			$text = array(
				'missing'      => __( 'Product missing; skipped', 'performant-incoming-stock' ),
				'not-received' => __( 'Not received yet; nothing is applied', 'performant-incoming-stock' ),
				/* translators: %s: date. */
				'applied'      => sprintf( __( 'Applied on %s', 'performant-incoming-stock' ), (string) $row['applied_on'] ),
			);
			echo '<td colspan="6">' . esc_html( $text[ $row['state'] ] ) . '</td></tr>';
			return;
		}
		$none = esc_html__( 'None', 'performant-incoming-stock' );
		foreach ( array( 'unit', 'share', 'landed' ) as $key ) {
			echo '<td>' . wp_kses_post( wc_price( (float) $row[ $key ] ) ) . '</td>';
		}
		echo '<td>' . self::current_cell( $row['current'], $none ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in current_cell().
		echo '<td>' . wp_kses_post( wc_price( (float) $row['new_use'] ) ) . '</td><td>';
		self::choices( $row );
		echo '</td></tr>';
	}

	/**
	 * The current cost cell: a price, "None" (feature on, no cost) or a dash (unknown while the feature is off).
	 *
	 * @param string|null $current Row's current cost.
	 * @param string      $none    Escaped "None".
	 */
	private static function current_cell( ?string $current, string $none ): string {
		if ( null === $current ) {
			return self::dash();
		}
		return '' === $current ? $none : wp_kses_post( wc_price( (float) $current ) );
	}

	/**
	 * The dash shown where a price is unknown while the feature is off, with screen-reader text. Never "None".
	 */
	private static function dash(): string {
		return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not available while Cost of Goods Sold is off', 'performant-incoming-stock' ) . '</span>';
	}

	/**
	 * The radio choice for one line. While the feature is off the weighted average is unknown: it is listed
	 * with the dash and cannot be picked, so the owner sees why it is missing.
	 *
	 * @param array<string, mixed> $row A ready row.
	 */
	private static function choices( array $row ): void {
		$name = 'perfinc_cost_mode[' . (int) $row['line_id'] . ']';
		printf( '<label><input type="radio" name="%s" value="use" checked> %s</label>', esc_attr( $name ), esc_html__( 'Use this cost', 'performant-incoming-stock' ) );
		if ( ! $row['can_weighted'] ) {
			return;
		}
		if ( null !== $row['new_weighted'] ) {
			printf(
				'<br><label><input type="radio" name="%s" value="weighted"> %s (%s)</label>',
				esc_attr( $name ),
				esc_html__( 'Weighted average with units in stock', 'performant-incoming-stock' ),
				wp_kses_post( wc_price( (float) $row['new_weighted'] ) )
			);
		} elseif ( null === $row['current'] ) {
			printf(
				'<br><label><input type="radio" name="%s" value="weighted" disabled> %s (%s)</label>',
				esc_attr( $name ),
				esc_html__( 'Weighted average with units in stock', 'performant-incoming-stock' ),
				self::dash() // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in dash().
			);
		}
	}

	/**
	 * Check, apply, and go back to the preview with the counts.
	 */
	public static function handle(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- The nonce is built from this ID and checked next.
		check_admin_referer( 'perfinc_apply_cost_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		$shipment = Shipments::get( $id );
		if ( ! $shipment || 'cancelled' === $shipment['status'] ) {
			wp_safe_redirect( Screen::url( array( 'notice' => 'no_cost' ) ), 303 );
			exit;
		}
		$result = CostApplier::apply( $shipment, self::posted_modes() );
		$args   = array(
			'action' => 'cost',
			'id'     => $id,
		);
		if ( $result instanceof WP_Error ) {
			$args['perfinc_cost'] = 'off';
		} else {
			$args['perfinc_cost'] = $result['applied'] . '-' . $result['skipped'] . '-' . $result['failed'];
		}
		wp_safe_redirect( Screen::url( $args ), 303 );
		exit;
	}

	/**
	 * The chosen mode per line id. Only `weighted` is read; everything else means "use this cost".
	 *
	 * @return array<int, string>
	 */
	private static function posted_modes(): array {
		$raw = $_POST['perfinc_cost_mode'] ?? array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked in handle(); each value is compared to a fixed word.
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $lid => $value ) {
			$out[ (int) $lid ] = is_string( $value ) && CostApplier::WEIGHTED === wp_unslash( $value ) ? CostApplier::WEIGHTED : CostApplier::USE;
		}
		return $out;
	}

	/**
	 * The result of the last apply, from the redirect.
	 */
	private static function notice(): void {
		$raw = isset( $_GET['perfinc_cost'] ) ? sanitize_text_field( wp_unslash( $_GET['perfinc_cost'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Shows a message only.
		if ( preg_match( '/^(\d{1,6})-(\d{1,6})-(\d{1,6})$/', $raw, $m ) ) {
			/* translators: %d: number of products. */
			$text = sprintf( _n( 'Cost applied to %d product.', 'Cost applied to %d products.', (int) $m[1], 'performant-incoming-stock' ), (int) $m[1] );
			if ( (int) $m[2] > 0 ) {
				/* translators: %d: number of lines. */
				$text .= ' ' . sprintf( _n( '%d line was skipped (not received, already applied or missing).', '%d lines were skipped (not received, already applied or missing).', (int) $m[2], 'performant-incoming-stock' ), (int) $m[2] );
			}
			if ( (int) $m[3] > 0 ) {
				/* translators: %d: number of lines. */
				$text .= ' ' . sprintf( _n( '%d line failed; try again.', '%d lines failed; try again.', (int) $m[3], 'performant-incoming-stock' ), (int) $m[3] );
			}
			printf( '<div class="notice notice-%s inline"><p>%s</p></div>', (int) $m[3] > 0 ? 'error' : 'success', esc_html( $text ) );
		} elseif ( 'off' === $raw ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Nothing was written. Cost of Goods Sold is off, or the charges could not be split.', 'performant-incoming-stock' ) . '</p></div>';
		}
	}
}
