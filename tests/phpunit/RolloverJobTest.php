<?php
/**
 * RolloverJob: what a daily run purges, how it batches and when it runs next (SPEC §8 F4, §10, §12).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Jobs\RolloverJob;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers RolloverJob and Core\Jobs.
 */
class RolloverJobTest extends WP_UnitTestCase {

	/**
	 * Product IDs seen by perfinc_product_changed, in order.
	 *
	 * @var int[]
	 */
	private array $changed = array();

	/**
	 * Tables and counters.
	 */
	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		delete_option( RolloverJob::STATE_OPTION );
		RolloverJob::unschedule();
		add_action( 'perfinc_product_changed', array( $this, 'note_changed' ) );
	}

	/**
	 * Back to UTC and no leftover actions.
	 */
	public function tear_down(): void {
		RolloverJob::unschedule();
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * Count a perfinc_product_changed.
	 *
	 * @param int $id Product ID.
	 */
	public function note_changed( $id ): void {
		$this->changed[] = (int) $id;
	}

	private function product(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' . wp_generate_password( 6, false ) );
		return $product->save();
	}

	private function day( int $offset ): string {
		return gmdate( 'Y-m-d', strtotime( \Performant\IncomingStock\DateRules::today() . ' UTC' ) + $offset * DAY_IN_SECONDS );
	}

	/**
	 * A shipment of one new product dated $offset days from today.
	 *
	 * @param int $offset Days from the store's today.
	 * @param int $product Product ID; a new product when 0.
	 * @return int[] Shipment ID and product ID.
	 */
	private function shipment( int $offset, int $product = 0 ): array {
		$product = $product ? $product : $this->product();
		$id      = Shipments::create( 'S', $this->day( $offset ), array( array( $product, 5 ) ) );
		return array( (int) $id, $product );
	}

	/**
	 * A run purges what ended yesterday, in either zone.
	 *
	 * @dataProvider zones
	 * @param string $zone Time zone.
	 */
	public function test_yesterdays_open_line_is_purged_and_others_are_not( string $zone ): void {
		update_option( 'timezone_string', $zone );
		list( , $ended ) = $this->shipment( -1 );
		list( , $today ) = $this->shipment( 0 );
		list( $cid, $c ) = $this->shipment( -1 );
		list( $rid, $r ) = $this->shipment( -1 );
		Shipments::cancel( $cid );
		$line = Lines::for_shipment( $rid )[0];
		Lines::add_received( (int) $line['id'], 0, 5 );

		$variation = new \WC_Product_Variation();
		$parent    = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent_id = $parent->save();
		$variation->set_parent_id( $parent_id );
		$variation_id = $variation->save();
		$this->shipment( -1, $variation_id );

		RolloverJob::run();

		$this->assertContains( $ended, $this->changed );
		$this->assertContains( $variation_id, $this->changed );
		$this->assertContains( $parent_id, $this->changed );
		$this->assertNotContains( $today, $this->changed );
		$this->assertNotContains( $c, $this->changed );
		$this->assertNotContains( $r, $this->changed );
	}

	/**
	 * Time zones either side of UTC.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function zones(): array {
		return array(
			'Auckland'  => array( 'Pacific/Auckland' ),
			'Pago Pago' => array( 'Pacific/Pago_Pago' ),
		);
	}

	public function test_missed_days_are_caught_up_and_state_recorded(): void {
		update_option( RolloverJob::STATE_OPTION, array( 'last_rollover' => time() - 3 * DAY_IN_SECONDS ) );
		$expect = array();
		foreach ( array( -4, -3, -2, -1 ) as $offset ) {
			$expect[ $offset ] = $this->shipment( $offset )[1];
		}
		RolloverJob::run();

		$this->assertContains( $expect[-3], $this->changed );
		$this->assertContains( $expect[-2], $this->changed );
		$this->assertContains( $expect[-1], $this->changed );
		$this->assertNotContains( $expect[-4], $this->changed );
		$state = get_option( RolloverJob::STATE_OPTION );
		$this->assertEqualsWithDelta( time(), $state['last_rollover'], 5 );
		$this->assertSame( '', $state['last_error'] );
	}

	public function test_four_hundred_fifty_products_purge_in_batches_once_each_in_line_order(): void {
		$ids = array();
		for ( $i = 0; $i < 450; $i++ ) {
			$ids[] = $this->shipment( -1 )[1];
		}
		RolloverJob::run();
		$this->assertCount( 200, $this->changed );
		$queued = $this->queued();
		$this->assertCount( 1, $queued );
		$this->assertArrayHasKey( 'after', $queued[0] );

		for ( $guard = 0; $guard < 5 && $queued; $guard++ ) {
			$args = $queued[0];
			RolloverJob::unschedule();
			RolloverJob::run( ...$args );
			$queued = array_filter( $this->queued(), static fn( $a ) => isset( $a['after'] ) );
			$queued = array_values( $queued );
		}
		$this->assertSame( $ids, $this->changed );
	}

	public function test_idle_run_reads_once_and_writes_nothing_to_our_tables(): void {
		global $wpdb;
		$this->shipment( 5 );
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		$wpdb->queries = array();
		RolloverJob::run();

		$ours = array_filter(
			array_column( $wpdb->queries, 0 ),
			static fn( $q ) => false !== strpos( $q, 'perfinc_shipments' ) || false !== strpos( $q, 'perfinc_lines' )
		);
		$this->assertCount( 1, $ours );
		$this->assertDoesNotMatchRegularExpression( '/^\s*(INSERT|UPDATE|DELETE)/i', (string) reset( $ours ) );
		$this->assertSame( array(), $this->changed );
	}

	public function test_next_run_is_at_five_past_midnight_store_time_across_dst(): void {
		update_option( 'timezone_string', 'Europe/London' );
		// The last Sunday of March 2026 is the 29th; clocks go forward at 01:00 UTC.
		$now  = strtotime( '2026-03-28 12:00:00 UTC' );
		$next = RolloverJob::next_run_time( $now );
		$this->assertSame( '2026-03-29 00:05', wp_date( 'Y-m-d H:i', $next ) );
		$after = RolloverJob::next_run_time( $next + 60 );
		$this->assertSame( '2026-03-30 00:05', wp_date( 'Y-m-d H:i', $after ) );
		$this->assertSame( 23 * HOUR_IN_SECONDS, $after - $next );
	}

	public function test_a_run_schedules_the_next_one_and_deactivation_removes_it(): void {
		RolloverJob::run();
		$this->assertTrue( \Performant\IncomingStock\Core\Jobs::is_scheduled( RolloverJob::HOOK ) );
		Lifecycle::deactivate();
		$this->assertFalse( \Performant\IncomingStock\Core\Jobs::is_scheduled( RolloverJob::HOOK ) );
		$_GET['page'] = \Performant\IncomingStock\Admin\Screen::SLUG; // The check runs on our own screen only.
		Lifecycle::ensure();
		unset( $_GET['page'] );
		$this->assertTrue( \Performant\IncomingStock\Core\Jobs::is_scheduled( RolloverJob::HOOK ) );
	}

	public function test_without_action_scheduler_a_cron_event_is_scheduled(): void {
		add_filter( 'perfinc_use_action_scheduler', '__return_false' );
		RolloverJob::run();
		$this->assertNotFalse( wp_next_scheduled( RolloverJob::HOOK ) );
		RolloverJob::unschedule();
		$this->assertFalse( wp_next_scheduled( RolloverJob::HOOK ) );
		remove_filter( 'perfinc_use_action_scheduler', '__return_false' );
	}

	/**
	 * Args of the pending rollover actions.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function queued(): array {
		$ids  = as_get_scheduled_actions(
			array(
				'hook'   => RolloverJob::HOOK,
				'group'  => 'performant-incoming-stock',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$args = array();
		foreach ( $ids as $id ) {
			$args[] = \ActionScheduler::store()->fetch_action( $id )->get_args();
		}
		return $args;
	}
}
