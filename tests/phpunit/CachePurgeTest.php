<?php
/**
 * CachePurge: what is purged, when, and how many per request (SPEC §8 F4, §10).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\ShipmentForm;
use Performant\IncomingStock\CachePurge;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Receiver;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers CachePurge and its callers.
 */
class CachePurgeTest extends WP_UnitTestCase {

	/**
	 * Product IDs seen by perfinc_product_changed, in order.
	 *
	 * @var int[]
	 */
	private array $changed = array();

	/**
	 * Product IDs seen by woocommerce_delete_product_transients.
	 *
	 * @var int[]
	 */
	private array $transients = array();

	/**
	 * Tables, a manager, and the counters.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );
		add_filter( 'wp_die_handler', fn() => array( $this, 'die_handler' ) );
		add_action( 'perfinc_product_changed', array( $this, 'note_changed' ) );
		add_action( 'woocommerce_delete_product_transients', array( $this, 'note_transient' ) );
	}

	/**
	 * Count a perfinc_product_changed.
	 *
	 * @param int $id Product ID.
	 */
	public function note_changed( $id ): void {
		$this->changed[] = (int) $id;
	}

	/**
	 * Count a woocommerce_delete_product_transients.
	 *
	 * @param int $id Product ID.
	 */
	public function note_transient( $id ): void {
		$this->transients[] = (int) $id;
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
	 * Turn a redirect into an exception.
	 *
	 * @throws \RuntimeException Always.
	 */
	public function stop_at_redirect(): void {
		throw new \RuntimeException( 'redirect' );
	}

	/**
	 * Turn wp_die into an exception.
	 *
	 * @throws \RuntimeException Always.
	 */
	public function die_handler(): void {
		throw new \RuntimeException( 'die' );
	}

	private function product(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		return $product->save();
	}

	/**
	 * Run a handler and swallow its redirect; return what it threw.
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

	private function save( array $products, int $id = 0, string $date = '2030-01-01' ): string {
		return $this->call(
			array( ShipmentForm::class, 'save' ),
			array(
				'_wpnonce' => wp_create_nonce( 'perfinc_save' ),
				'id'       => $id,
				'supplier' => 'A',
				'expected' => $date,
				'product'  => array_map( 'strval', $products ),
				'qty'      => array_fill( 0, count( $products ), '5' ),
			)
		);
	}

	private function req( int $id, string $action ): array {
		return array(
			'id'       => $id,
			'_wpnonce' => wp_create_nonce( $action . $id ),
		);
	}

	private function sorted( array $ids ): array {
		sort( $ids );
		return $ids;
	}

	public function test_variation_purges_itself_and_its_parent_once(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent_id = $parent->save();
		$child     = new \WC_Product_Variation();
		$child->set_parent_id( $parent_id );
		$child_id = $child->save();

		$this->changed    = array();
		$this->transients = array();

		CachePurge::products( array( $child_id, $child_id ) );

		$this->assertSame( $this->sorted( array( $child_id, $parent_id ) ), $this->sorted( $this->changed ) );
		$this->assertSame( $this->sorted( array( $child_id, $parent_id ) ), $this->sorted( $this->transients ) );
	}

	public function test_save_edit_cancel_delete_and_receive_purge_the_affected_products(): void {
		list( $a, $b, $c ) = array( $this->product(), $this->product(), $this->product() );

		$this->save( array( $a, $b ) );
		$this->assertSame( $this->sorted( array( $a, $b ) ), $this->sorted( $this->changed ) );
		$id = (int) Shipments::page()['rows'][0]['id'];

		$this->changed = array();
		$this->save( array( $b, $c ), $id, '2031-02-02' );
		$this->assertSame( $this->sorted( array( $a, $b, $c ) ), $this->sorted( $this->changed ), 'A removed line is purged too.' );

		$this->changed = array();
		$line          = Shipments::get( $id )['lines'][0]['id'];
		Receiver::receive_line( (int) $line, 0, 1 );
		$this->assertSame( array( $b ), $this->changed );

		$this->changed = array();
		$this->call( array( ShipmentForm::class, 'cancel' ), $this->req( $id, 'perfinc_cancel_' ) );
		$this->assertSame( $this->sorted( array( $b, $c ) ), $this->sorted( $this->changed ) );

		$other         = Shipments::create( 'B', '2030-01-01', array( array( $a, 2 ) ) );
		$this->changed = array();
		$this->call( array( ShipmentForm::class, 'delete' ), $this->req( $other, 'perfinc_delete_' ) );
		$this->assertSame( array( $a ), $this->changed );
	}

	public function test_forty_five_lines_purge_twenty_and_queue_the_rest(): void {
		$ids = array();
		for ( $i = 0; $i < 45; $i++ ) {
			$ids[] = $this->product();
		}
		$this->save( $ids );

		$this->assertSame( array_slice( $ids, 0, 20 ), $this->changed );
		$query  = array(
			'hook'   => 'perfinc_purge',
			'group'  => 'performant-incoming-stock',
			'status' => \ActionScheduler_Store::STATUS_PENDING,
		);
		$queued = as_get_scheduled_actions( $query, 'ids' );
		$this->assertCount( 2, $queued );

		$args = array();
		foreach ( $queued as $action_id ) {
			$args[] = \ActionScheduler::store()->fetch_action( $action_id )->get_args()[0];
		}
		// The queue may return the two chunks in either order; the ids are what matter.
		$queued_ids = array_merge( ...$args );
		sort( $queued_ids );
		$this->assertSame( array_slice( $ids, 20 ), $queued_ids );

		$this->changed = array();
		foreach ( $args as $chunk ) {
			do_action( 'perfinc_purge', $chunk );
		}
		// Order is deliberately not asserted: Action Scheduler may run same-timestamp chunks in either order.
		// The exact set of purged ids is what must hold.
		sort( $this->changed );
		$this->assertSame( array_slice( $ids, 20 ), $this->changed );
	}

	public function test_a_refused_change_purges_nothing(): void {
		$a = $this->product();
		$this->save( array( $a ), 0, 'not a date' );
		$this->assertSame( array(), $this->changed );

		$id = Shipments::create( 'A', '2030-01-01', array( array( $a, 1 ) ) );
		Receiver::receive_line( (int) Shipments::get( $id )['lines'][0]['id'], 0, 1 );
		$this->changed = array();
		Receiver::receive_line( (int) Shipments::get( $id )['lines'][0]['id'], 0, 1 );
		$this->call( array( ShipmentForm::class, 'delete' ), $this->req( $id, 'perfinc_delete_' ) );
		$this->save( array( $a ), $id );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$other = Shipments::create( 'B', '2030-01-01', array( array( $a, 2 ) ) );
		$this->call( array( ShipmentForm::class, 'cancel' ), $this->req( $other, 'perfinc_cancel_' ) );
		$this->assertSame( array(), $this->changed );
	}
}
