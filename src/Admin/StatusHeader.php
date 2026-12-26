<?php
/**
 * Prints the status header and the Copy diagnostics box (SPEC §8 F6; CORE C3, C8).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Admin;

use Performant\IncomingStock\Status;

/**
 * Only on our list screen, for users who may manage WooCommerce (checked by Screen).
 */
final class StatusHeader {

	/**
	 * Print the header: state, cause and fix, and the past-date fact.
	 */
	public static function render(): void {
		$facts = Status::facts();
		$state = Status::state( $facts );
		$class = array(
			'green' => 'notice-success',
			'amber' => 'notice-warning',
			'red'   => 'notice-error',
		)[ $state['color'] ];
		printf(
			'<div class="notice %s inline perfinc-status perfinc-status-%s"><p><strong>%s</strong> %s</p>',
			esc_attr( $class ),
			esc_attr( $state['color'] ),
			esc_html( $state['cause'] ),
			esc_html( $state['fix'] )
		);
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: number of open shipments. */
					_n( '%d open shipment.', '%d open shipments.', $facts['open'], 'performant-incoming-stock' ),
					$facts['open']
				)
			)
		);
		if ( $facts['past'] > 0 ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: number of lines. */
						_n( '%d line is past its expected date; shoppers see no date for it until you change it.', '%d lines are past their expected date; shoppers see no date for them until you change it.', $facts['past'], 'performant-incoming-stock' ),
						$facts['past']
					)
				)
			);
		}
		echo '</div>';
	}

	/**
	 * Print the diagnostics box and its button.
	 */
	public static function render_diagnostics(): void {
		wp_enqueue_script( 'perfinc-diagnostics', plugins_url( 'assets/js/diagnostics.js', PERFINC_FILE ), array(), PERFINC_VERSION, true );
		echo '<h2>' . esc_html__( 'Diagnostics', 'performant-incoming-stock' ) . '</h2>';
		echo '<p>' . esc_html__( 'If you ask for help, paste this into your message.', 'performant-incoming-stock' ) . '</p>';
		printf(
			'<p><textarea id="perfinc-diagnostics" class="large-text code" rows="8" readonly aria-label="%s">%s</textarea></p><p><button type="button" class="button" id="perfinc-copy" data-done="%s">%s</button></p>',
			esc_attr__( 'Diagnostics', 'performant-incoming-stock' ),
			esc_textarea( Status::diagnostics_text() ),
			esc_attr__( 'Copied', 'performant-incoming-stock' ),
			esc_html__( 'Copy diagnostics', 'performant-incoming-stock' )
		);
	}
}
