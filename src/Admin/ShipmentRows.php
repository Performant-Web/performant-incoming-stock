<?php
/**
 * Checks the rows of the shipment form: what is wrong with each line, and where the rules' errors go (SPEC §8 F1, F4).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\ProductKinds;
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
	 * @param int    $product  Product ID.
	 * @param string $qty      Quantity as typed.
	 * @param int    $received Units received.
	 * @return array<string, mixed>
	 */
	public static function row( int $product, string $qty, int $received ): array {
		return array(
			'product'  => $product,
			'qty'      => $qty,
			'received' => $received,
			'error'    => '',
		);
	}
}
