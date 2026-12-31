<?php
/**
 * The add/edit form's handlers: validation, nonce, capability, cancel, delete (SPEC §8 F1, F4, §13).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ShipmentForm;
use Performant\IncomingStock\Admin\ShipmentFormView;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Admin\ShipmentForm.
 */
class ShipmentFormTest extends WP_UnitTestCase {

	/**
	 * Tables, a shop manager and a product.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		// A shop manager can manage WooCommerce; make sure the test database's role says so.
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 10, 2 );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
	}

	/**
	 * Clean the request.
	 */
	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Turn a redirect into an exception carrying the URL.
	 *
	 * @param string $location URL.
	 * @param int    $status   Status.
	 * @throws \RuntimeException Always.
	 */
	public function stop_at_redirect( $location, $status ) {
		throw new \RuntimeException( $status . ' ' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Carry the response code out of wp_die.
	 *
	 * @param string $message Message.
	 * @param string $title   Title.
	 * @param array  $args    Args.
	 * @throws \RuntimeException Always.
	 */
	public function die_handler( $message = '', $title = '', $args = array() ): void {
		throw new \RuntimeException( 'die ' . ( $args['response'] ?? 0 ) . ' ' . wp_strip_all_tags( (string) $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private function product( string $type = 'WC_Product_Simple' ): int {
		$product = new $type();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		return $product->save();
	}

	/**
	 * Run a handler; return what it threw ('303 url' for a redirect, 'die 403').
	 *
	 * @param callable $handler Handler.
	 * @param array    $post    Request.
	 */
	private function call( callable $handler, array $post ): string {
		$_POST    = $post;
		$_REQUEST = $post;
		try {
			$handler();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'returned';
	}

	private function save( array $post ): string {
		$post += array(
			'_wpnonce' => wp_create_nonce( 'perfinc_save' ),
			'id'       => 0,
			'supplier' => 'Acme',
			'expected' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ),
		);
		return $this->call( array( ShipmentForm::class, 'save' ), $post );
	}

	private function req( int $id, string $action ): array {
		return array(
			'id'       => $id,
			'_wpnonce' => wp_create_nonce( $action . $id ),
		);
	}

	private function total(): int {
		return (int) Shipments::page()['total'];
	}

	public function test_manager_saves_one_open_shipment(): void {
		$a = $this->product();
		$b = $this->product();
		$r = $this->save(
			array(
				'product' => array( $a, $b ),
				'qty'     => array( '5', '7' ),
			)
		);
		$this->assertStringStartsWith( '303 ', $r );
		$this->assertStringContainsString( 'notice=saved', $r );
		$this->assertSame( 1, $this->total() );
		$row = Shipments::page()['rows'][0];
		$this->assertSame( 'open', $row['status'] );
		$lines = Lines::for_shipment( $row['id'] );
		$this->assertCount( 2, $lines );
		$this->assertSame( array( 0, 0 ), array_column( $lines, 'received' ) );
	}

	/**
	 * Zero, negative and fractional quantities are refused next to the field.
	 *
	 * @dataProvider bad_quantities
	 * @param string $qty Quantity.
	 */
	public function test_bad_quantity_stores_nothing( string $qty ): void {
		$r = $this->save(
			array(
				'product' => array( $this->product() ),
				'qty'     => array( $qty ),
			)
		);
		$this->assertStringContainsString( 'action=add', $r );
		$this->assertSame( 0, $this->total() );
		$state = ShipmentForm::state_for( 0 );
		$this->assertSame( 'Enter a whole number, 1 or more.', $state['rows'][0]['error'] );
		$this->assertSame( $qty, $state['rows'][0]['qty'] );
	}

	public function bad_quantities(): array {
		return array( array( '0' ), array( '-1' ), array( '1.5' ) );
	}

	public function test_impossible_date_stores_nothing(): void {
		$r = $this->save(
			array(
				'product'  => array( $this->product() ),
				'qty'      => array( '1' ),
				'expected' => '2027-02-30',
			)
		);
		$this->assertStringContainsString( 'action=add', $r );
		$this->assertSame( 0, $this->total() );
		$this->assertNotSame( '', ShipmentForm::state_for( 0 )['errors']['expected'] );
	}

	public function test_same_product_twice_is_one_line_with_the_sum(): void {
		$a = $this->product();
		$this->save(
			array(
				'product' => array( $a, $a ),
				'qty'     => array( '2', '3' ),
			)
		);
		$lines = Lines::for_shipment( Shipments::page()['rows'][0]['id'] );
		$this->assertCount( 1, $lines );
		$this->assertSame( 5, $lines[0]['qty'] );
	}

	public function test_past_date_is_stored_with_a_notice(): void {
		$r = $this->save(
			array(
				'product'  => array( $this->product() ),
				'qty'      => array( '1' ),
				'expected' => '2020-01-01',
			)
		);
		$this->assertStringContainsString( 'passed=1', $r );
		$this->assertSame( 1, $this->total() );
	}

	public function test_editor_and_customer_get_403_and_nothing_is_stored(): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 1 ) ) );
		foreach ( array( 'editor', 'customer' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertStringStartsWith(
				'die 403',
				$this->save(
					array(
						'product' => array( $product ),
						'qty'     => array( '1' ),
					)
				)
			);
			$this->assertStringStartsWith( 'die 403', $this->call( array( ShipmentForm::class, 'cancel' ), $this->req( $id, 'perfinc_cancel_' ) ) );
			$this->assertStringStartsWith( 'die 403', $this->call( array( ShipmentForm::class, 'delete' ), $this->req( $id, 'perfinc_delete_' ) ) );
		}
		$this->assertSame( 1, $this->total() );
		$this->assertSame( 'open', Shipments::get( $id )['status'] );
	}

	public function test_missing_or_wrong_nonce_stores_nothing(): void {
		$product = $this->product();
		$base    = array(
			'id'       => 0,
			'supplier' => 'A',
			'expected' => '2030-01-01',
			'product'  => array( $product ),
			'qty'      => array( '1' ),
		);
		$this->assertStringStartsWith( 'die 403', $this->call( array( ShipmentForm::class, 'save' ), $base ) );
		$this->assertStringStartsWith( 'die 403', $this->call( array( ShipmentForm::class, 'save' ), $base + array( '_wpnonce' => wp_create_nonce( 'perfinc_cancel_0' ) ) ) );
		$this->assertSame( 0, $this->total() );
	}

	/**
	 * Cancel and delete refuse a missing, other-action or other-shipment nonce and change nothing.
	 *
	 * @dataProvider bad_referers
	 * @param string $handler Handler method name.
	 * @param string $sent    Nonce action the request carries ('' for none).
	 * @param bool   $other   Whether the nonce is for a different shipment.
	 */
	public function test_cancel_and_delete_refuse_a_bad_nonce( string $handler, string $sent, bool $other ): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 10 ) ) );
		$post    = array( 'id' => $id );
		if ( '' !== $sent ) {
			$nonce_id         = $other ? $id + 1 : $id;
			$post['_wpnonce'] = wp_create_nonce( $sent . $nonce_id );
		}

		$this->assertStringStartsWith( 'die 403', $this->call( array( ShipmentForm::class, $handler ), $post ) );
		$this->assertSame( 'open', Shipments::get( $id )['status'] );
		$this->assertSame( 10, Lines::for_shipment( $id )[0]['qty'] );
		$this->assertSame( 1, $this->total() );
	}

	public function bad_referers(): array {
		return array(
			'cancel, no nonce'       => array( 'cancel', '', false ),
			'cancel, delete nonce'   => array( 'cancel', 'perfinc_delete_', false ),
			'cancel, other shipment' => array( 'cancel', 'perfinc_cancel_', true ),
			'delete, no nonce'       => array( 'delete', '', false ),
			'delete, cancel nonce'   => array( 'delete', 'perfinc_cancel_', false ),
			'delete, other shipment' => array( 'delete', 'perfinc_delete_', true ),
		);
	}

	public function test_lowering_below_received_is_refused(): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 10 ) ) );
		$line    = Lines::for_shipment( $id )[0];
		$this->assertTrue( Lines::add_received( $line['id'], 0, 4 ) );
		$r = $this->save(
			array(
				'id'      => $id,
				'product' => array( $product ),
				'qty'     => array( '3' ),
			)
		);
		$this->assertStringContainsString( 'action=edit', $r );
		$this->assertSame( 10, Lines::for_shipment( $id )[0]['qty'] );
		$this->assertSame( "You can't set this below the 4 already received.", ShipmentForm::state_for( $id )['rows'][0]['error'] );
	}

	public function test_cancel_and_delete(): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 10 ) ) );
		$cancel  = $this->call( array( ShipmentForm::class, 'cancel' ), $this->req( $id, 'perfinc_cancel_' ) );
		$this->assertStringContainsString( 'notice=cancelled', $cancel );
		$this->assertSame( 'cancelled', Shipments::get( $id )['status'] );

		$received = Shipments::create( 'S', '2030-01-01', array( array( $product, 10 ) ) );
		Lines::add_received( Lines::for_shipment( $received )[0]['id'], 0, 1 );
		$r = $this->call( array( ShipmentForm::class, 'delete' ), $this->req( $received, 'perfinc_delete_' ) );
		$this->assertStringContainsString( 'notice=has_receipts', $r );
		$this->assertNotNull( Shipments::get( $received ) );
		$this->assertCount( 1, Lines::for_shipment( $received ) );

		$r = $this->call( array( ShipmentForm::class, 'delete' ), $this->req( $id, 'perfinc_delete_' ) );
		$this->assertStringContainsString( 'notice=deleted', $r );
		$this->assertNull( Shipments::get( $id ) );
		$this->assertSame( array(), Lines::for_shipment( $id ) );
	}

	public function test_costs_are_stored_with_unit_costs(): void {
		$a = $this->product();
		$b = $this->product();
		$r = $this->save(
			array(
				'product'    => array( $a, $b ),
				'qty'        => array( '5', '7' ),
				'unit_cost'  => array( '2.50', '8' ),
				'freight'    => '12',
				'duty'       => '3.10',
				'fees'       => '',
				'allocation' => 'weight',
			)
		);
		$this->assertStringContainsString( 'notice=saved', $r );
		$shipment = Shipments::page()['rows'][0];
		$saved    = Shipments::get( $shipment['id'] );
		$this->assertSame( array( 12.0, 3.1, 0.0 ), array( (float) $saved['freight'], (float) $saved['duty'], (float) $saved['fees'] ) );
		$this->assertSame( 'weight', $saved['allocation'] );
		$this->assertSame( array( 2.5, 8.0 ), array_map( 'floatval', array_column( Lines::for_shipment( $shipment['id'] ), 'unit_cost' ) ) );
	}

	public function test_decimal_comma_is_stored_with_a_dot(): void {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$a = $this->product();
		$this->save(
			array(
				'product'   => array( $a ),
				'qty'       => array( '5' ),
				'unit_cost' => array( '2,50' ),
				'freight'   => '1,5',
			)
		);
		$shipment = Shipments::page()['rows'][0];
		$this->assertSame( 2.5, (float) Lines::for_shipment( $shipment['id'] )[0]['unit_cost'] );
		$this->assertSame( 1.5, (float) Shipments::get( $shipment['id'] )['freight'] );
		$this->assertSame( '2,5', ShipmentForm::state_for( (int) $shipment['id'] )['rows'][0]['unit_cost'] );
		delete_option( 'woocommerce_price_decimal_sep' );
	}

	/**
	 * A bad amount keeps the form and stores nothing.
	 *
	 * @dataProvider bad_amounts
	 * @param string $field Field with the bad amount.
	 * @param string $value The amount.
	 */
	public function test_bad_amount_stores_nothing( string $field, string $value ): void {
		$a    = $this->product();
		$post = array(
			'product'   => array( $a ),
			'qty'       => array( '5' ),
			'unit_cost' => array( '' ),
		);
		if ( 'unit_cost' === $field ) {
			$post['unit_cost'] = array( $value );
		} else {
			$post[ $field ] = $value;
		}
		$r = $this->save( $post );
		$this->assertStringContainsString( 'action=add', $r );
		$this->assertSame( 0, $this->total() );
		$state = ShipmentForm::state_for( 0 );
		$shown = 'unit_cost' === $field ? $state['rows'][0]['error'] : $state['errors'][ $field ];
		$this->assertSame( 'Enter an amount of 0 or more, with at most 2 decimals.', $shown );
	}

	public function bad_amounts(): array {
		return array(
			'negative freight' => array( 'freight', '-1' ),
			'text freight'     => array( 'freight', 'abc' ),
			'three decimals'   => array( 'unit_cost', '1.234' ),
			'exponent duty'    => array( 'duty', '1e3' ),
		);
	}

	public function test_costs_can_be_saved_on_received_but_not_cancelled(): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 2 ) ) );
		Lines::add_received( Lines::for_shipment( $id )[0]['id'], 0, 2 );
		Shipments::mark_received_if_full( $id );
		$r = $this->save(
			array(
				'id'        => $id,
				'product'   => array( $product ),
				'unit_cost' => array( '4' ),
				'freight'   => '9',
			)
		);
		$this->assertStringContainsString( 'notice=saved', $r );
		$this->assertSame( 9.0, (float) Shipments::get( $id )['freight'] );
		$this->assertSame( 4.0, (float) Lines::for_shipment( $id )[0]['unit_cost'] );
		$this->assertSame( 2, Lines::for_shipment( $id )[0]['qty'] );

		$cancelled = Shipments::create( 'S', '2030-01-01', array( array( $product, 2 ) ) );
		Shipments::cancel( $cancelled );
		$r = $this->save(
			array(
				'id'      => $cancelled,
				'freight' => '9',
			)
		);
		$this->assertStringContainsString( 'notice=not_open', $r );
		$this->assertSame( 0.0, (float) Shipments::get( $cancelled )['freight'] );
	}

	public function test_read_only_costs_show_the_translated_split_method(): void {
		$product = $this->product();
		$id      = Shipments::create( 'S', '2030-01-01', array( array( $product, 2 ) ) );
		Lines::add_received( Lines::for_shipment( $id )[0]['id'], 0, 2 );
		Shipments::mark_received_if_full( $id );
		Shipments::set_costs( $id, '9', '0', '0', 'weight' );
		$translate = static fn( $text ) => 'Weight' === $text ? 'Poids' : $text;
		add_filter( 'gettext', $translate );
		ob_start();
		ShipmentFormView::read_only( Shipments::get( $id ) );
		$html = ob_get_clean();
		remove_filter( 'gettext', $translate );
		$this->assertStringContainsString( 'Poids', $html );
		$this->assertStringNotContainsString( 'Weight', $html );
	}

	public function test_editor_cannot_save_costs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$a = $this->product();
		$r = $this->save(
			array(
				'product' => array( $a ),
				'qty'     => array( '5' ),
				'freight' => '5',
			)
		);
		$this->assertStringStartsWith( 'die 403', $r );
		$this->assertSame( 0, $this->total() );
	}
}
