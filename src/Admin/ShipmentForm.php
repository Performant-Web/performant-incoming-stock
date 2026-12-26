<?php
/**
 * The add/edit form's request handling, and the cancel and delete handlers (SPEC §8 F1, F4, F5; §9 Hooks).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\CachePurge;
use Performant\IncomingStock\DateRules;
use Performant\IncomingStock\ProductKinds;
use Performant\IncomingStock\ShipmentRules;
use Performant\IncomingStock\Shipments;
use WP_Error;

/**
 * Handlers on admin-post.php for logged-in users only: nonce first, then the capability, then the work.
 */
final class ShipmentForm {

	/**
	 * Hook up. Called from Screen::register() in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_post_perfinc_save', array( self::class, 'save' ) );
		add_action( 'admin_post_perfinc_cancel', array( self::class, 'cancel' ) );
		add_action( 'admin_post_perfinc_delete', array( self::class, 'delete' ) );
	}

	/**
	 * Save a new or edited shipment, or send the user back to the form with messages and what they typed.
	 */
	public static function save(): void {
		check_admin_referer( 'perfinc_save' );
		self::require_capability();
		$id       = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$existing = $id ? Shipments::get( $id ) : null;
		if ( $id && ( null === $existing || 'open' !== $existing['status'] ) ) {
			self::go( array( 'notice' => 'not_open' ) );
		}
		$state = array(
			'id'       => $id,
			'supplier' => self::posted( 'supplier' ),
			'expected' => self::posted( 'expected' ),
			'rows'     => self::rows(),
			'errors'   => array(
				'supplier' => '',
				'expected' => '',
				'general'  => '',
			),
		);
		$lines = self::check_rows( $state, $existing['lines'] ?? array() );
		$state = $lines['state'];
		$clean = ShipmentRules::validate( $state['supplier'], $state['expected'], $lines['pairs'] );
		if ( is_wp_error( $clean ) ) {
			self::note_error( $state, $clean, (bool) $lines['bad_rows'] );
		}
		$result = null;
		if ( ! self::has_errors( $state ) ) {
			$result = $id ? Shipments::update( $id, $state['supplier'], $state['expected'], $lines['pairs'] ) : Shipments::create( $state['supplier'], $state['expected'], $lines['pairs'] );
			if ( is_wp_error( $result ) ) {
				$state['errors']['general'] = $result->get_error_message();
			}
		}
		if ( ! self::has_errors( $state ) && isset( $result ) ) {
			$saved_id = $id ? $id : (int) ( is_int( $result ) ? $result : 0 );
			CachePurge::after_change( array_merge( CachePurge::shipment_products( $saved_id ), array_map( 'intval', array_column( $existing['lines'] ?? array(), 'product_id' ) ) ) );
		}
		if ( self::has_errors( $state ) ) {
			set_transient( self::transient_key(), $state, 300 );
			self::go( $id ? self::edit_args( $id ) : array( 'action' => 'add' ) );
		}
		$args = array( 'notice' => 'saved' );
		if ( $state['expected'] < DateRules::today() ) {
			$args['passed'] = 1;
		}
		self::go( $args );
	}

	/**
	 * Cancel an open shipment.
	 */
	public static function cancel(): void {
		$id = self::id_from_request();
		check_admin_referer( 'perfinc_cancel_' . $id );
		self::require_capability();
		$result = null === Shipments::get( $id ) ? new WP_Error( 'perfinc_missing' ) : Shipments::cancel( $id );
		if ( ! is_wp_error( $result ) ) {
			CachePurge::after_change( CachePurge::shipment_products( $id ) );
		}
		self::go( array( 'notice' => is_wp_error( $result ) ? self::notice_for( $result ) : 'cancelled' ) );
	}

	/**
	 * Delete a shipment that has no receipts.
	 */
	public static function delete(): void {
		$id = self::id_from_request();
		check_admin_referer( 'perfinc_delete_' . $id );
		self::require_capability();
		$products = CachePurge::shipment_products( $id );
		$result   = null === Shipments::get( $id ) ? new WP_Error( 'perfinc_missing' ) : Shipments::delete( $id );
		if ( ! is_wp_error( $result ) ) {
			CachePurge::after_change( $products );
		}
		self::go( array( 'notice' => is_wp_error( $result ) ? self::notice_for( $result ) : 'deleted' ) );
	}

	/**
	 * The form state to print for add (id 0) or edit: the saved shipment, or what the user typed before a refusal.
	 *
	 * @param int $id Shipment ID, 0 to add.
	 * @return array<string, mixed>
	 */
	public static function state_for( int $id ): array {
		$kept = get_transient( self::transient_key() );
		delete_transient( self::transient_key() );
		if ( is_array( $kept ) && (int) ( $kept['id'] ?? -1 ) === $id ) {
			return $kept;
		}
		$state = array(
			'id'       => $id,
			'supplier' => '',
			'expected' => '',
			'rows'     => array(),
			'errors'   => array(
				'supplier' => '',
				'expected' => '',
				'general'  => '',
			),
		);
		$saved = $id ? Shipments::get( $id ) : null;
		if ( $saved ) {
			$state['supplier'] = (string) $saved['supplier'];
			$state['expected'] = (string) $saved['expected'];
			foreach ( $saved['lines'] as $line ) {
				$state['rows'][] = self::row( (int) $line['product_id'], (string) $line['qty'], (int) $line['received'] );
			}
		}
		return $state;
	}

	/**
	 * The posted rows; rows with neither a product nor a quantity are dropped.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows(): array {
		$products = self::posted_list( 'product' );
		$qtys     = self::posted_list( 'qty' );
		$rows     = array();
		foreach ( $products as $i => $product ) {
			$qty = $qtys[ $i ] ?? '';
			if ( '' !== $product || '' !== $qty ) {
				$rows[] = self::row( (int) ( preg_match( '/^\d{1,18}$/', $product ) ? $product : 0 ), $qty, 0 );
			}
		}
		return $rows;
	}

	/**
	 * Put a message on each row that has a problem.
	 *
	 * @param array<string, mixed>                  $state    Form state.
	 * @param array<int, array<string, int|string>> $existing Lines already on the shipment.
	 * @return array{state: array<string, mixed>, pairs: array<int, array<int, mixed>>, bad_rows: int}
	 */
	private static function check_rows( array $state, array $existing ): array {
		$saved  = array_column( $existing, null, 'product_id' );
		$totals = array();
		foreach ( $state['rows'] as $row ) {
			if ( preg_match( '/^\d{1,10}$/', (string) $row['qty'] ) ) {
				$totals[ $row['product'] ] = ( $totals[ $row['product'] ] ?? 0 ) + (int) $row['qty'];
			}
		}
		$pairs = array();
		$bad   = 0;
		foreach ( $state['rows'] as $i => $row ) {
			$message = self::row_problem( $row, $saved, $totals );
			if ( '' !== $message ) {
				$state['rows'][ $i ]['error'] = $message;
				++$bad;
			} else {
				$pairs[] = array( $row['product'], $row['qty'] );
			}
		}
		foreach ( $saved as $product_id => $line ) {
			if ( (int) $line['received'] > 0 && ! isset( $totals[ $product_id ] ) && ! $bad ) {
				$state['errors']['general'] = __( "This line has receipts and can't be removed.", 'performant-incoming-stock' );
			}
		}
		return array(
			'state'    => $state,
			'pairs'    => $pairs,
			'bad_rows' => $bad,
		);
	}

	/**
	 * What is wrong with one row, or ''.
	 *
	 * @param array<string, mixed>                         $row    Row.
	 * @param array<int|string, array<string, int|string>> $saved  Saved lines by product ID.
	 * @param array<int, int>                              $totals Posted quantity per product.
	 */
	private static function row_problem( array $row, array $saved, array $totals ): string {
		if ( $row['product'] < 1 ) {
			return __( 'Choose a product.', 'performant-incoming-stock' );
		}
		if ( ! preg_match( '/^\d{1,10}$/', (string) $row['qty'] ) || (int) $row['qty'] < 1 ) {
			return __( 'Enter a whole number, 1 or more.', 'performant-incoming-stock' );
		}
		$line = $saved[ $row['product'] ] ?? null;
		if ( $line && $totals[ $row['product'] ] < (int) $line['received'] ) {
			/* translators: %d: units already received. */
			return sprintf( __( "You can't set this below the %d already received.", 'performant-incoming-stock' ), (int) $line['received'] );
		}
		return $line ? '' : (string) ProductKinds::refusal( $row['product'] );
	}

	/**
	 * Put the rules' error on the field it belongs to.
	 *
	 * @param array<string, mixed> $state    Form state, changed.
	 * @param WP_Error             $error    From ShipmentRules::validate().
	 * @param bool                 $row_errs Whether rows already carry messages.
	 */
	private static function note_error( array &$state, WP_Error $error, bool $row_errs ): void {
		$field = array(
			'perfinc_bad_supplier' => 'supplier',
			'perfinc_bad_date'     => 'expected',
		)[ $error->get_error_code() ] ?? 'general';
		if ( 'general' === $field && $row_errs ) {
			return;
		}
		$state['errors'][ $field ] = $error->get_error_message();
	}

	/**
	 * Whether the state carries any message.
	 *
	 * @param array<string, mixed> $state Form state.
	 */
	private static function has_errors( array $state ): bool {
		return '' !== implode( '', $state['errors'] ) || '' !== implode( '', array_column( $state['rows'], 'error' ) );
	}

	/**
	 * A form row.
	 *
	 * @param int    $product  Product ID.
	 * @param string $qty      Quantity as typed.
	 * @param int    $received Units received.
	 * @return array<string, mixed>
	 */
	private static function row( int $product, string $qty, int $received ): array {
		return array(
			'product'  => $product,
			'qty'      => $qty,
			'received' => $received,
			'error'    => '',
		);
	}

	/**
	 * Refuse a user who may not manage WooCommerce.
	 */
	private static function require_capability(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-incoming-stock' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The shipment ID in the request.
	 */
	private static function id_from_request(): int {
		return isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- The caller checks the nonce built from this ID.
	}

	/**
	 * Notice code for a refused change.
	 *
	 * @param WP_Error $error Error from Shipments.
	 */
	private static function notice_for( WP_Error $error ): string {
		return array(
			'perfinc_has_receipts' => 'has_receipts',
			'perfinc_not_open'     => 'not_open',
			'perfinc_missing'      => 'missing',
		)[ $error->get_error_code() ] ?? 'failed';
	}

	/**
	 * Query args of the edit form.
	 *
	 * @param int $id Shipment ID.
	 * @return array<string, string|int>
	 */
	private static function edit_args( int $id ): array {
		return array(
			'action' => 'edit',
			'id'     => $id,
		);
	}

	/**
	 * One posted field as text. The nonce is checked in save().
	 *
	 * @param string $key Field name.
	 */
	private static function posted( string $key ): string {
		return self::text( $_POST[ $key ] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked in save(); sanitized in text().
	}

	/**
	 * One posted array field as a list of texts. The nonce is checked in save().
	 *
	 * @param string $key Field name.
	 * @return string[]
	 */
	private static function posted_list( string $key ): array {
		$raw = $_POST[ $key ] ?? array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked in save(); sanitized in text().
		return is_array( $raw ) ? array_map( array( self::class, 'text' ), array_values( $raw ) ) : array();
	}

	/**
	 * A text field from the request, as a trimmed string.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( wp_unslash( (string) $value ) ) ) : '';
	}

	/**
	 * Where this user's refused form is kept for the next render.
	 */
	private static function transient_key(): string {
		return 'perfinc_form_' . get_current_user_id();
	}

	/**
	 * Redirect to the screen (303) and stop.
	 *
	 * @param array<string, string|int> $args Query args.
	 */
	private static function go( array $args ): void {
		wp_safe_redirect( Screen::url( $args ), 303 );
		exit;
	}
}
