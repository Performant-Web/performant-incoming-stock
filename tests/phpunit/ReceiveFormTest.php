<?php
/**
 * The receive screen and handler (SPEC §8 F3, Must never 3).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ReceiveForm;
use Performant\IncomingStock\Admin\ShipmentsTable;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Admin\ReceiveForm and the Receive row action.
 */
class ReceiveFormTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ), 10, 2 );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		parent::tear_down();
	}

	public function stop_at_redirect( $location, $status ) {
		throw new \RuntimeException( $status . ' ' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function die_handler( $message = '', $title = '', $args = array() ): void {
		throw new \RuntimeException( 'die ' . ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private function product( int $stock ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		return $product->save();
	}

	private function stock( int $id ): int {
		return (int) wc_get_product( $id )->get_stock_quantity();
	}

	/**
	 * A shipment with lines of 10 (4 received) and 5.
	 *
	 * @return array{id: int, lines: array, a: int, b: int}
	 */
	private function shipment(): array {
		$a  = $this->product( 20 );
		$b  = $this->product( 0 );
		$id = Shipments::create( 'Acme', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $a, 10 ), array( $b, 5 ) ) );
		$this->assertIsInt( $id );
		$lines = Lines::for_shipment( $id );
		Lines::add_received( $lines[0]['id'], 0, 4 );
		return array(
			'id'    => $id,
			'lines' => Lines::for_shipment( $id ),
			'a'     => $a,
			'b'     => $b,
		);
	}

	private function screen( array $shipment, array $get ): string {
		$_GET = $get;
		ob_start();
		ReceiveForm::render( Shipments::get( $shipment['id'] ) );
		return (string) ob_get_clean();
	}

	private function post( array $s, array $n, array $seen, ?string $nonce = null ): string {
		// phpcs:disable WordPress.Security.NonceVerification
		$_POST    = array(
			'id'       => $s['id'],
			'n'        => $n,
			'seen'     => $seen,
			'_wpnonce' => $nonce ?? wp_create_nonce( 'perfinc_receive_' . $s['id'] ),
		);
		$_REQUEST = $_POST;
		// phpcs:enable
		try {
			ReceiveForm::handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'returned';
	}

	public function test_step_one_defaults_and_step_two_text(): void {
		$s    = $this->shipment();
		$html = $this->screen( $s, array() );
		$this->assertStringContainsString( 'value="6" min="0" max="6"', $html );
		$this->assertStringContainsString( 'value="5" min="0" max="5"', $html );
		$this->assertStringContainsString( '4 of 10 received', $html );
		$ids  = array_column( $s['lines'], 'id' );
		$html = $this->screen(
			$s,
			array(
				'n'    => array(
					$ids[0] => 6,
					$ids[1] => 5,
				),
				'seen' => array(
					$ids[0] => 4,
					$ids[1] => 0,
				),
			)
		);
		$this->assertStringContainsString( 'This adds 6 to stock for each product. It cannot be undone here.', $html );
		$this->assertStringContainsString( 'name="seen[' . $ids[0] . ']" value="4"', $html );
		$this->assertStringContainsString( 'name="seen[' . $ids[1] . ']" value="0"', $html );
	}

	public function test_confirm_receives_once_and_second_post_adds_nothing(): void {
		$s    = $this->shipment();
		$ids  = array_column( $s['lines'], 'id' );
		$n    = array(
			$ids[0] => 6,
			$ids[1] => 5,
		);
		$seen = array(
			$ids[0] => 4,
			$ids[1] => 0,
		);
		$r    = $this->post( $s, $n, $seen );
		$this->assertStringStartsWith( '303 ', $r );
		$this->assertSame( 26, $this->stock( $s['a'] ) );
		$this->assertSame( 5, $this->stock( $s['b'] ) );
		$this->assertSame( 'received', Shipments::get( $s['id'] )['status'] );

		$r = $this->post( $s, $n, $seen );
		$this->assertSame( 26, $this->stock( $s['a'] ) );
		$this->assertSame( 5, $this->stock( $s['b'] ) );
		$this->assertSame( 2, substr_count( urldecode( $r ), 'already-received' ) );
		$_GET = array( 'perfinc_received' => 'already-received:' . $s['a'] . ':6' );
		$this->assertStringContainsString( 'already received; nothing was added', ReceiveForm::notices()[0][1] );
	}

	public function test_stale_confirm_page_after_partial_receive_adds_nothing(): void {
		$s   = $this->shipment();
		$ids = array_column( $s['lines'], 'id' );
		Receiver::receive_line( $ids[0], 4, 2 ); // Someone else receives 2 while the confirm page is open.
		$this->assertSame( 22, $this->stock( $s['a'] ) );

		$r = $this->post( $s, array( $ids[0] => 6 ), array( $ids[0] => 4 ) ); // The old page: it saw 4 received.
		$this->assertSame( 22, $this->stock( $s['a'] ) );
		$this->assertSame( 6, Lines::for_shipment( $s['id'] )[0]['received'] );
		$this->assertStringContainsString( 'already-received:' . $s['a'] . ':6', urldecode( $r ) );
	}

	public function test_refusals_receive_nothing(): void {
		$s    = $this->shipment();
		$ids  = array_column( $s['lines'], 'id' );
		$n    = array( $ids[1] => 5 );
		$seen = array( $ids[1] => 0 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'die 403', $this->post( $s, $n, $seen ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertSame( 'die 403', $this->post( $s, $n, $seen, 'bad' ) );

		$other    = Shipments::create( 'Other', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $this->product( 1 ), 3 ) ) );
		$alien    = Lines::for_shipment( $other )[0]['id'];
		$bad_n    = $n + array( $alien => 3 );
		$bad_seen = $seen + array( $alien => 0 );
		$this->assertSame( 'die 400', $this->post( $s, $bad_n, $bad_seen ) );
		$this->assertSame( 0, $this->stock( $s['b'] ) );
		$this->assertSame( 0, Lines::for_shipment( $other )[0]['received'] );

		$zero = array(
			$ids[0] => 0,
			$ids[1] => 0,
		);
		$this->post( $s, $zero, array_combine( $ids, array( 4, 0 ) ) );
		$this->assertSame( array( 4, 0 ), array_column( Lines::for_shipment( $s['id'] ), 'received' ) );
		$this->assertSame( 20, $this->stock( $s['a'] ) );
	}

	public function test_receive_row_action_only_for_open(): void {
		$s = $this->shipment();
		$c = Shipments::create( 'C', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $this->product( 1 ), 3 ) ) );
		Shipments::cancel( $c );
		$r = Shipments::create( 'R', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $this->product( 1 ), 2 ) ) );
		Receiver::receive_line( Lines::for_shipment( $r )[0]['id'], 0, 2 );
		$this->assertSame( 'received', Shipments::get( $r )['status'] );
		$table = new ShipmentsTable();
		ob_start();
		$table->prepare_items();
		$table->display();
		$html = (string) ob_get_clean();
		$this->assertSame( 1, substr_count( $html, 'action=receive&#038;id=' . $s['id'] ) + substr_count( $html, 'action=receive&id=' . $s['id'] ) );
		$this->assertStringNotContainsString( 'action=receive&#038;id=' . $c, $html );
		$this->assertStringNotContainsString( 'action=receive&#038;id=' . $r, $html );
	}
}
