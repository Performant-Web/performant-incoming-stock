<?php
/**
 * The receive screen and its handler (SPEC §8 F3, §9 hook perfinc_receive).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ProductKinds;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;

/**
 * Step 1 asks how many arrived per line, step 2 confirms, the handler on admin-post.php receives each line.
 * A helper of the Admin\ShipmentForm component, kept apart to keep that file short.
 */
final class ReceiveForm {

	/**
	 * Hook up. Called from Screen::register().
	 */
	public static function register(): void {
		add_action( 'admin_post_perfinc_receive', array( self::class, 'handle' ) );
	}

	/**
	 * Print step 1 (no `n` in the request) or the confirm page, for an open shipment.
	 *
	 * @param array<string, mixed> $shipment Shipment with its lines.
	 */
	public static function render( array $shipment ): void {
		$id = (int) $shipment['id'];
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Shows a form, changes nothing; values are cast to integers.
		$asked = isset( $_GET['n'] ) && is_array( $_GET['n'] ) ? array_map( 'absint', wp_unslash( $_GET['n'] ) ) : null;
		echo '<h2>' . esc_html( sprintf( /* translators: %d: shipment number. */ __( 'Receive shipment #%d', 'performant-incoming-stock' ), $id ) ) . '</h2>';
		if ( null === $asked ) {
			self::step_one( $shipment );
		} else {
			self::step_two( $shipment, $asked );
		}
	}

	/**
	 * Step 1: one number per line that has something left.
	 *
	 * @param array<string, mixed> $shipment Shipment.
	 */
	private static function step_one( array $shipment ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		printf( '<input type="hidden" name="page" value="%s"><input type="hidden" name="action" value="receive"><input type="hidden" name="id" value="%d">', esc_attr( Screen::SLUG ), (int) $shipment['id'] );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'performant-incoming-stock' ) . '</th><th>' . esc_html__( 'Received', 'performant-incoming-stock' ) . '</th><th>' . esc_html__( 'Arrived now', 'performant-incoming-stock' ) . '</th></tr></thead><tbody>';
		$any = false;
		foreach ( $shipment['lines'] as $line ) {
			$left = (int) $line['qty'] - (int) $line['received'];
			if ( $left < 1 ) {
				continue;
			}
			$any = true;
			self::step_one_row( $line, $left );
		}
		echo '</tbody></table>';
		if ( $any ) {
			submit_button( __( 'Next', 'performant-incoming-stock' ) );
		}
		echo '</form>';
	}

	/**
	 * One row of step 1.
	 *
	 * @param array<string, int|string> $line Line.
	 * @param int                       $left Units left on it.
	 */
	private static function step_one_row( array $line, int $left ): void {
		$product = wc_get_product( (int) $line['product_id'] );
		$note    = ProductKinds::note( (int) $line['product_id'] );
		$note    = '' !== $note && $product ? '<br><span class="description">' . esc_html( $note ) . '</span>' : '';
		echo '<tr><td>' . self::name_html( $product ) . $note . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Both parts are escaped where built.
		/* translators: 1: units received, 2: units on the line. */
		echo '<td>' . esc_html( sprintf( __( '%1$d of %2$d received', 'performant-incoming-stock' ), $line['received'], $line['qty'] ) ) . '</td><td>';
		if ( $product ) {
			printf( '<input type="number" name="n[%1$d]" value="%2$d" min="0" max="%2$d" step="1" class="small-text" aria-label="%3$s">', (int) $line['id'], (int) $left, esc_attr__( 'Quantity that arrived', 'performant-incoming-stock' ) );
			printf( '<input type="hidden" name="seen[%d]" value="%d">', (int) $line['id'], (int) $line['received'] );
		} else {
			echo esc_html__( 'Product missing', 'performant-incoming-stock' );
		}
		echo '</td></tr>';
	}

	/**
	 * Step 2: the confirm page. Lines at 0 are left out; quantities above what is left are cut to it.
	 *
	 * @param array<string, mixed> $shipment Shipment.
	 * @param array<int, int>      $asked    Quantity per line ID from step 1.
	 */
	private static function step_two( array $shipment, array $asked ): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Shows a form, changes nothing; values are cast to integers.
		$seen = isset( $_GET['seen'] ) && is_array( $_GET['seen'] ) ? array_map( 'absint', wp_unslash( $_GET['seen'] ) ) : array();
		$id   = (int) $shipment['id'];
		$rows = '';
		$hid  = '';
		foreach ( $shipment['lines'] as $line ) {
			$lid  = (int) $line['id'];
			$left = (int) $line['qty'] - (int) ( $seen[ $lid ] ?? $line['received'] );
			$n    = min( $asked[ $lid ] ?? 0, $left );
			if ( $n < 1 || ! wc_get_product( (int) $line['product_id'] ) ) {
				continue;
			}
			/* translators: %d: units added to stock. */
			$rows .= '<tr><td>' . self::name_html( wc_get_product( (int) $line['product_id'] ) ) . '</td><td>' . esc_html( sprintf( __( 'This adds %d to stock for each product. It cannot be undone here.', 'performant-incoming-stock' ), $n ) ) . '</td></tr>';
			$hid  .= sprintf( '<input type="hidden" name="n[%1$d]" value="%2$d"><input type="hidden" name="seen[%1$d]" value="%3$d">', $lid, $n, (int) ( $seen[ $lid ] ?? $line['received'] ) );
		}
		if ( '' === $rows ) {
			$back = Screen::url(
				array(
					'action' => 'receive',
					'id'     => $id,
				)
			);
			printf( '<p>%s</p><p><a href="%s" class="button">%s</a></p>', esc_html__( 'Nothing to receive: every quantity is 0.', 'performant-incoming-stock' ), esc_url( $back ), esc_html__( 'Back', 'performant-incoming-stock' ) );
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'perfinc_receive_' . $id );
		printf( '<input type="hidden" name="action" value="perfinc_receive"><input type="hidden" name="id" value="%d">', (int) $id );
		echo $hid; // phpcs:ignore WordPress.Security.EscapeOutput -- Built from integers above.
		echo '<table class="widefat striped"><tbody>' . $rows . '</tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
		submit_button( __( 'Confirm', 'performant-incoming-stock' ) );
		echo '</form>';
	}

	/**
	 * Receive each posted line, then go back to the list with one notice per line.
	 */
	public static function handle(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- The nonce is built from this ID and checked next.
		check_admin_referer( 'perfinc_receive_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
		$shipment = Shipments::get( $id );
		$pairs    = self::posted_pairs( $shipment );
		$notes    = array();
		foreach ( $pairs as $lid => $pair ) {
			if ( $pair[1] < 1 ) {
				continue;
			}
			$result = Receiver::receive_line( $lid, $pair[0], $pair[1] );
			if ( 'not-open' === $result['code'] && $shipment && 'received' === $shipment['status'] ) {
				$result['code'] = 'already-received'; // Same confirm page posted again after the shipment was completed.
			}
			$notes[] = self::note_code( $result );
		}
		wp_safe_redirect( Screen::url( array( 'perfinc_received' => implode( ',', $notes ) ) ), 303 );
		exit;
	}

	/**
	 * The posted `seen` and `n` per line, in line ID order. Stops with 400 when anything is not valid.
	 *
	 * @param array<string, mixed>|null $shipment The shipment.
	 * @return array<int, array{0: int, 1: int}>
	 */
	private static function posted_pairs( ?array $shipment ): array {
		$n    = self::posted_map( 'n' );
		$seen = self::posted_map( 'seen' );
		$own  = $shipment ? array_column( $shipment['lines'], 'id' ) : array();
		$out  = array();
		foreach ( $own as $lid ) {
			if ( isset( $n[ $lid ] ) ) {
				$out[ (int) $lid ] = array( $seen[ $lid ] ?? -1, $n[ $lid ] );
			}
		}
		if ( ! $shipment || count( $out ) !== count( $n ) || in_array( -1, array_column( $out, 0 ), true ) ) {
			wp_die( esc_html__( "This receive form isn't valid. Open the shipment and press Receive again.", 'performant-incoming-stock' ), '', array( 'response' => 400 ) );
		}
		return $out;
	}

	/**
	 * A posted array of whole numbers by line ID; anything else is refused with 400.
	 *
	 * @param string $key Field name.
	 * @return array<int, int>
	 */
	private static function posted_map( string $key ): array {
		$raw = $_POST[ $key ] ?? array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked in handle(); validated below.
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array( 'x' => 'x' ) as $lid => $value ) {
			$value = is_scalar( $value ) ? trim( wp_unslash( (string) $value ) ) : '';
			if ( ! preg_match( '/^\d{1,9}$/', (string) $lid ) || ! preg_match( '/^\d{1,9}$/', $value ) ) {
				wp_die( esc_html__( "This receive form isn't valid. Open the shipment and press Receive again.", 'performant-incoming-stock' ), '', array( 'response' => 400 ) );
			}
			$out[ (int) $lid ] = (int) $value;
		}
		return $out;
	}

	/**
	 * `code:product:qty` for the redirect.
	 *
	 * @param array{code: string, shipment: int, product: int, qty: int} $result From Receiver.
	 */
	private static function note_code( array $result ): string {
		$code = $result['code'];
		if ( 'received' === $code ) {
			$product = wc_get_product( $result['product'] );
			$code    = $product && ! $product->managing_stock() ? 'unmanaged' : 'received';
		}
		return $code . ':' . $result['product'] . ':' . $result['qty'];
	}

	/**
	 * The notices carried by the redirect, as [ class, text ] pairs.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function notices(): array {
		$raw = isset( $_GET['perfinc_received'] ) ? sanitize_text_field( wp_unslash( $_GET['perfinc_received'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Shows a message only.
		$out = array();
		foreach ( array_slice( explode( ',', $raw ), 0, 100 ) as $item ) {
			$parts = explode( ':', $item );
			if ( 3 !== count( $parts ) ) {
				continue;
			}
			$out[] = self::notice( $parts[0], wc_get_product( (int) $parts[1] ), (int) $parts[2] );
		}
		return $out;
	}

	/**
	 * One notice.
	 *
	 * @param string                 $code    Outcome.
	 * @param \WC_Product|false|null $product The product, if it still exists.
	 * @param int                    $qty     Units.
	 * @return array{0: string, 1: string}
	 */
	private static function notice( string $code, $product, int $qty ): array {
		$name = $product ? $product->get_name() : __( 'A product', 'performant-incoming-stock' );
		switch ( $code ) {
			case 'received':
				/* translators: 1: units, 2: product name. */
				return array( 'success', sprintf( __( 'Added %1$d to stock for %2$s.', 'performant-incoming-stock' ), $qty, $name ) );
			case 'unmanaged':
				/* translators: %s: product name. */
				return array( 'success', sprintf( __( '%s: marked received; stock is not managed for this product.', 'performant-incoming-stock' ), $name ) );
			case 'already-received':
				/* translators: %s: product name. */
				return array( 'warning', sprintf( __( '%s: already received; nothing was added.', 'performant-incoming-stock' ), $name ) );
			case 'product-missing':
				/* translators: %s: product name. */
				return array( 'warning', sprintf( __( '%s: this product no longer exists; the line was skipped.', 'performant-incoming-stock' ), $name ) );
			case 'stock-failed':
				/* translators: %s: product name. */
				return array( 'error', sprintf( __( '%s: stock could not be updated, so nothing was received. Try again.', 'performant-incoming-stock' ), $name ) );
		}
		/* translators: %s: product name. */
		return array( 'warning', sprintf( __( '%s: nothing was added; the shipment has changed. Open it and press Receive again.', 'performant-incoming-stock' ), $name ) );
	}

	/**
	 * A product's name, escaped, with its SKU.
	 *
	 * @param \WC_Product|false|null $product The product.
	 */
	private static function name_html( $product ): string {
		if ( ! $product ) {
			return esc_html__( 'Product missing', 'performant-incoming-stock' );
		}
		return esc_html( $product->get_name() ) . ( '' !== $product->get_sku() ? ' <code>' . esc_html( $product->get_sku() ) . '</code>' : '' );
	}
}
