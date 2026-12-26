<?php
/**
 * Events: the plugin's event log, 90 days and 1,000 entries, ids and counts only (CORE C6, SPEC §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests\Core;

use Performant\IncomingStock\Core\Events;
use WP_UnitTestCase;

/**
 * Covers Events::record(), Events::lines() and Events::last().
 */
class EventsTest extends WP_UnitTestCase {

	const OPTION = 'perfinc_log';
	const DAY    = 86400;

	/**
	 * Build one stored entry with the five keys.
	 *
	 * @param int   $time Unix time.
	 * @param array $data Integer data.
	 * @return array
	 */
	private function entry( int $time, array $data = array() ): array {
		return array(
			'time'   => $time,
			'kind'   => 'receive',
			'code'   => 'received',
			'result' => 'ok',
			'data'   => $data,
		);
	}

	/**
	 * Record stores one entry with the five keys.
	 */
	public function test_record_stores_one_entry_with_five_keys() {
		Events::record(
			'receive',
			'received',
			'ok',
			array(
				'shipment' => 7,
				'qty'      => 3,
			)
		);

		$lines = Events::lines( 20 );

		$this->assertCount( 1, $lines );
		$this->assertSame( array( 'time', 'kind', 'code', 'result', 'data' ), array_keys( $lines[0] ) );
		$this->assertSame( 'receive', $lines[0]['kind'] );
		$this->assertSame( 'received', $lines[0]['code'] );
		$this->assertSame( 'ok', $lines[0]['result'] );
		$this->assertSame(
			array(
				'shipment' => 7,
				'qty'      => 3,
			),
			$lines[0]['data']
		);
		$this->assertEqualsWithDelta( time(), $lines[0]['time'], 5 );
	}

	/**
	 * The log option is never autoloaded.
	 */
	public function test_option_is_not_autoloaded() {
		Events::record( 'receive', 'received', 'ok' );

		$this->assertArrayNotHasKey( self::OPTION, wp_load_alloptions() );
	}

	/**
	 * Only integer values survive in data; strings (a supplier name, a numeric string) are dropped.
	 */
	public function test_non_integer_data_is_dropped() {
		Events::record(
			'receive',
			'received',
			'ok',
			array(
				'shipment' => 4,
				'supplier' => 'Acme Ltd',
				'qty'      => '5',
			)
		);

		$this->assertSame( array( 'shipment' => 4 ), Events::lines( 1 )[0]['data'] );
	}

	/**
	 * Entries older than 90 days are dropped on record; 89 days old is kept.
	 */
	public function test_entries_older_than_ninety_days_are_dropped() {
		$now = time();
		update_option(
			self::OPTION,
			array(
				$this->entry( $now - 91 * self::DAY, array( 'shipment' => 1 ) ),
				$this->entry( $now - 89 * self::DAY, array( 'shipment' => 2 ) ),
			),
			false
		);

		Events::record( 'receive', 'received', 'ok', array( 'shipment' => 3 ) );

		$shipments = array_map(
			static function ( array $line ) {
				return $line['data']['shipment'];
			},
			Events::lines( 20 )
		);
		$this->assertSame( array( 3, 2 ), $shipments );
	}

	/**
	 * With 1,000 entries, a new record drops the oldest by time.
	 */
	public function test_cap_of_one_thousand_drops_the_oldest() {
		$now     = time();
		$entries = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			// Newer entries have a higher index, so entry 0 is the oldest.
			$entries[] = $this->entry( $now - 1000 + $i, array( 'shipment' => $i ) );
		}
		update_option( self::OPTION, $entries, false );

		Events::record( 'receive', 'received', 'ok', array( 'shipment' => 1000 ) );

		$lines = Events::lines( 1000 );
		$this->assertCount( 1000, $lines );
		$this->assertSame( 1000, $lines[0]['data']['shipment'] );
		$this->assertSame( 1, $lines[999]['data']['shipment'] );
	}

	/**
	 * Lines() returns at most the limit, newest first.
	 */
	public function test_lines_returns_limit_newest_first() {
		for ( $i = 1; $i <= 25; $i++ ) {
			Events::record( 'receive', 'received', 'ok', array( 'shipment' => $i ) );
		}

		$lines = Events::lines( 20 );

		$this->assertCount( 20, $lines );
		$this->assertSame( 25, $lines[0]['data']['shipment'] );
		$this->assertSame( 6, $lines[19]['data']['shipment'] );
	}

	/**
	 * Last() returns the newest entry of the given kind, or null.
	 */
	public function test_last_returns_newest_of_kind() {
		Events::record( 'receive', 'received', 'ok', array( 'shipment' => 1 ) );
		Events::record( 'purge', 'purged', 'ok', array( 'qty' => 2 ) );
		Events::record( 'receive', 'stock-failed', 'failed', array( 'shipment' => 3 ) );

		$this->assertSame( 'stock-failed', Events::last( 'receive' )['code'] );
		$this->assertSame( 'purged', Events::last( 'purge' )['code'] );
		$this->assertNull( Events::last( 'rollover' ) );
	}

	/**
	 * A corrupt option (a string, or entries missing keys) is read as empty, with no notice.
	 */
	public function test_corrupt_option_is_read_as_empty() {
		update_option( self::OPTION, 'not an array', false );
		$this->assertSame( array(), Events::lines( 20 ) );

		update_option( self::OPTION, array( array( 'time' => time() ), 'junk' ), false );
		$this->assertSame( array(), Events::lines( 20 ) );
		$this->assertNull( Events::last( 'receive' ) );
	}
}
