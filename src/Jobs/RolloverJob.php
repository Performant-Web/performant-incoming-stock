<?php
/**
 * The daily rollover: purge the pages of products whose expected date ended (SPEC §8 F4, §9, §10).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Performant\IncomingStock\CachePurge;
use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Core\Jobs;
use Performant\IncomingStock\DateRules;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;

/**
 * One single action a day at 00:05 store time, scheduling the next when it finishes. A run purges the
 * products of open lines whose date ended since the last run; a big run continues in follow-up actions.
 */
final class RolloverJob {

	public const HOOK         = 'perfinc_rollover';
	public const STATE_OPTION = 'perfinc_state';
	public const BATCH        = 200;
	public const SECONDS      = 20;

	/**
	 * Hook the job. Called from Plugin::boot().
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Schedule the next run at 00:05 if no run is pending.
	 */
	public static function ensure_scheduled(): void {
		if ( ! Jobs::is_scheduled( self::HOOK ) ) {
			Jobs::schedule_single( self::next_run_time(), self::HOOK );
		}
	}

	/**
	 * Remove the rollover and any queued purge (deactivation, SPEC §14).
	 */
	public static function unschedule(): void {
		Jobs::unschedule( self::HOOK );
		Jobs::unschedule( CachePurge::ACTION );
	}

	/**
	 * The next 00:05 in the store's time zone after $now, so a daylight-saving change keeps the wall time.
	 *
	 * @param int|null $now Unix time; null means now.
	 * @return int
	 */
	public static function next_run_time( ?int $now = null ): int {
		$now  = $now ?? time();
		$zone = wp_timezone();
		$at   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 5 );
		if ( $at->getTimestamp() <= $now ) {
			$at = $at->modify( '+1 day' )->setTime( 0, 5 );
		}
		return $at->getTimestamp();
	}

	/**
	 * Run the job. Arguments arrive by name when Action Scheduler passes an associative array.
	 *
	 * @param mixed ...$args Optional `after`: the last line id a previous run of the chain finished.
	 */
	public static function run( ...$args ): void {
		$after = max( 0, (int) ( $args['after'] ?? $args[0] ?? 0 ) );
		$state = self::state();
		$start = microtime( true );
		$error = '';
		$count = 0;
		$more  = 0;

		$rows = self::ended( $state, $after );
		if ( null === $rows ) {
			$error = Lifecycle::table_exists( Lifecycle::lines_table() ) && Lifecycle::table_exists( Lifecycle::shipments_table() )
				? __( 'The rollover could not read the database.', 'performant-incoming-stock' )
				: __( "The plugin's tables are missing.", 'performant-incoming-stock' );
			Events::record( 'rollover', 'db-error', 'failed', array() );
			$rows = array();
		}

		foreach ( $rows as $i => $row ) {
			if ( $i >= self::BATCH || ( $i > 0 && microtime( true ) - $start >= self::SECONDS ) ) {
				$more = (int) $rows[ $i - 1 ]['id'];
				break;
			}
			CachePurge::products( array( $row['product_id'] ) );
			++$count;
		}

		if ( $count ) {
			Events::record( 'rollover', 'purged', 'ok', array( 'qty' => $count ) );
		}
		if ( $more ) {
			Jobs::schedule_single( time(), self::HOOK, array( 'after' => $more ) );
			return;
		}
		$state['last_error'] = $error;
		if ( '' === $error ) {
			$state['last_rollover'] = time();
		}
		update_option( self::STATE_OPTION, $state, false );
		Jobs::schedule_single( self::next_run_time(), self::HOOK );
	}

	/**
	 * Run state: last_rollover (Unix time) and last_error.
	 *
	 * @return array<string, mixed>
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'last_rollover' => 0,
				'last_error'    => '',
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Lines to purge, by line id: one more than the batch, so the caller can tell more remain. Null on a database error.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @param int                  $after Only lines with a higher id.
	 * @return array<int, array{id: int, product_id: int}>|null
	 */
	private static function ended( array $state, int $after ): ?array {
		global $wpdb;
		$today = DateRules::today();
		$utc   = new DateTimeZone( 'UTC' );
		$last  = (int) $state['last_rollover'];
		$from  = $last > 0
			? (string) wp_date( 'Y-m-d', $last )
			: ( new DateTimeImmutable( $today, $utc ) )->modify( '-1 day' )->format( 'Y-m-d' );

		$sql  = $wpdb->prepare(
			"SELECT l.id, l.product_id FROM %i l INNER JOIN %i s ON s.id = l.shipment_id WHERE s.status = 'open' AND l.received < l.qty AND s.expected < %s AND s.expected >= %s AND l.id > %d ORDER BY l.id ASC LIMIT %d",
			Lifecycle::lines_table(),
			Lifecycle::shipments_table(),
			$today,
			$from,
			$after,
			self::BATCH + 1
		);
		$rows = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
		if ( ! is_array( $rows ) ) {
			return null;
		}
		return array_map(
			static fn( array $r ): array => array(
				'id'         => (int) $r['id'],
				'product_id' => (int) $r['product_id'],
			),
			$rows
		);
	}
}
