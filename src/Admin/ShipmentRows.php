<?php
/**
 * Checks the rows of the shipment form: what is wrong with each line, and where the rules' errors go (SPEC §8 F1, F4).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\Lines;
use Performant\IncomingStock\ProductKinds;
use Performant\IncomingStock\Shipments;
use Performant\IncomingStock\ShipmentRules;
use WP_Error;

/**
 * Helper of ShipmentForm. Split out so the form's handlers stay under the file-size guideline (AGENTS.md).
 */
final class ShipmentRows {

	/**
	 * Put a message on each row that has a problem.
	 *
	 * @param array<string, mixed>                  $state    Form state.
	 * @param array<int, array<string, int|string>> $existing Lines already on the shipment.
	 * @return array{state: array<string, mixed>, pairs: array<int, array<int, mixed>>, bad_rows: int}
	 */
	public static function check_rows( array $state, array $existing ): array {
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
	public static function note_error( array &$state, WP_Error $error, bool $row_errs ): void {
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
	public static function has_errors( array $state ): bool {
		return '' !== implode( '', $state['errors'] ) || '' !== implode( '', array_column( $state['rows'], 'error' ) );
	}

	/**
	 * A form row.
	 *
	 * @param int    $product   Product ID.
	 * @param string $qty       Quantity as typed.
	 * @param int    $received  Units received.
	 * @param string $unit_cost Unit cost as typed.
	 * @return array<string, mixed>
	 */
	public static function row( int $product, string $qty, int $received, string $unit_cost = '' ): array {
		return array(
			'product'   => $product,
			'qty'       => $qty,
			'received'  => $received,
			'unit_cost' => $unit_cost,
			'error'     => '',
		);
	}

	/**
	 * Check the unit costs, freight, duty, fees and allocation of a form state; messages go beside the field.
	 *
	 * @param array<string, mixed> $state Form state.
	 * @return array<string, mixed> The state with messages.
	 */
	public static function check_costs( array $state ): array {
		$message = self::amount_message();
		foreach ( $state['rows'] as $i => $row ) {
			$cost = self::to_amount( (string) ( $row['unit_cost'] ?? '' ) );
			if ( '' !== $cost && '' === $row['error'] && ! ShipmentRules::is_amount( $cost ) ) {
				$state['rows'][ $i ]['error'] = $message;
			}
		}
		foreach ( array( 'freight', 'duty', 'fees' ) as $key ) {
			$amount = self::to_amount( (string) ( $state[ $key ] ?? '' ) );
			if ( '' !== $amount && ! ShipmentRules::is_amount( $amount ) ) {
				$state['errors'][ $key ] = $message;
			}
		}
		if ( ! in_array( $state['allocation'] ?? 'value', ShipmentRules::ALLOCATIONS, true ) ) {
			$state['errors']['general'] = __( 'Choose how to share the costs: by value, by quantity or by weight.', 'performant-incoming-stock' );
		}
		return $state;
	}

	/**
	 * An amount as typed, with the store's decimal separator turned into a dot. '' stays ''.
	 *
	 * @param string $typed Text from the form.
	 */
	public static function to_amount( string $typed ): string {
		$separator = wc_get_price_decimal_separator();
		$typed     = trim( $typed );
		return '.' === $separator ? $typed : str_replace( $separator, '.', $typed );
	}

	/**
	 * A stored amount as the form shows it: no trailing zeros, the store's separator; '' for none.
	 *
	 * @param string|null $stored       Amount from the database, or null.
	 * @param bool        $blank_zero   Whether 0 shows as an empty field.
	 */
	public static function display_amount( ?string $stored, bool $blank_zero ): string {
		if ( null === $stored || '' === $stored ) {
			return '';
		}
		$shown = false === strpos( $stored, '.' ) ? $stored : rtrim( rtrim( $stored, '0' ), '.' );
		if ( '' === $shown || ( $blank_zero && '0' === $shown ) ) {
			return '';
		}
		return str_replace( '.', wc_get_price_decimal_separator(), $shown );
	}

	/**
	 * Save freight, duty, fees and the method on the shipment, and each line's unit cost.
	 *
	 * @param int                  $id    Shipment ID.
	 * @param array<string, mixed> $state Checked form state.
	 * @return true|WP_Error
	 */
	public static function store_costs( int $id, array $state ) {
		$charges = array();
		foreach ( array( 'freight', 'duty', 'fees' ) as $key ) {
			$amount    = self::to_amount( $state[ $key ] );
			$charges[] = '' === $amount ? '0' : $amount;
		}
		$done = Shipments::set_costs( $id, $charges[0], $charges[1], $charges[2], $state['allocation'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$costs = array();
		foreach ( $state['rows'] as $row ) {
			$cost                           = self::to_amount( (string) $row['unit_cost'] );
			$costs[ (int) $row['product'] ] = '' === $cost ? ( $costs[ (int) $row['product'] ] ?? null ) : $cost;
		}
		foreach ( Lines::for_shipment( $id ) as $line ) {
			if ( ! Lines::set_unit_cost( (int) $line['id'], $costs[ (int) $line['product_id'] ] ?? null ) ) {
				return new WP_Error( 'perfinc_db', __( 'The costs could not be saved. Please try again.', 'performant-incoming-stock' ) );
			}
		}
		return true;
	}

	/**
	 * An errors array with nothing in it.
	 *
	 * @return array<string, string>
	 */
	public static function no_errors(): array {
		return array(
			'supplier' => '',
			'expected' => '',
			'general'  => '',
			'freight'  => '',
			'duty'     => '',
			'fees'     => '',
		);
	}

	/**
	 * The message for an amount that is not allowed.
	 */
	private static function amount_message(): string {
		$places = min( 4, max( 0, (int) wc_get_price_decimals() ) );
		/* translators: %d: number of decimals. */
		return sprintf( _n( 'Enter an amount of 0 or more, with at most %d decimal.', 'Enter an amount of 0 or more, with at most %d decimals.', $places, 'performant-incoming-stock' ), $places );
	}
}
