<?php
/**
 * CostApplier: works out and writes each product's landed cost to WooCommerce's cost field (SPEC §7 Landed cost, §8 F7).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use Performant\IncomingStock\Core\Events;
use WP_Error;

/**
 * Reads a shipment, asks LandedCostRules for the figures, and writes the cost once per line.
 * It never touches stock or prices. Permission checks are the caller's.
 */
final class CostApplier {

	const USE      = 'use';
	const WEIGHTED = 'weighted';

	/**
	 * Whether WooCommerce's Cost of Goods Sold feature is on. When it is off, nothing is written.
	 */
	public static function enabled(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
	}

	/**
	 * The preview: one row per line, in line id order.
	 *
	 * Row keys: line_id, product (WC_Product|null), state (ready, not-received, applied, missing), qty, received,
	 * unit, share, landed, current (null = unknown, '' = none), new, mode, can_weighted, new_use, new_weighted.
	 *
	 * @param array<string, mixed> $shipment A row from Shipments::get().
	 * @param array<int, string>   $modes    Chosen mode per line id; missing means "use".
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function plan( array $shipment, array $modes = array() ) {
		$decimals = wc_get_price_decimals();
		$lines    = (array) $shipment['lines'];
		$input    = array();
		foreach ( $lines as $line ) {
			$product = wc_get_product( (int) $line['product_id'] );
			$weight  = $product ? $product->get_weight() : '';
			$input[] = array(
				'id'        => (int) $line['id'],
				'qty'       => (int) $line['qty'],
				'unit_cost' => $line['unit_cost'],
				'weight'    => '' === (string) $weight ? null : (string) $weight,
			);
		}
		$charges = self::charges( $shipment, $decimals );
		$shares  = null === $charges ? new WP_Error( 'perfinc_bad_amount', __( 'Enter an amount of zero or more.', 'performant-incoming-stock' ) ) : LandedCostRules::allocate( $input, LandedCostRules::from_minor( $charges, $decimals ), (string) $shipment['allocation'], $decimals );
		if ( $shares instanceof WP_Error ) {
			return $shares;
		}
		$by_id = array_column( $shares, null, 'id' );
		$rows  = array();
		foreach ( $lines as $line ) {
			$rows[] = self::row( $line, $by_id[ (int) $line['id'] ], $modes[ (int) $line['id'] ] ?? self::USE, $decimals );
		}
		return $rows;
	}

	/**
	 * Write the planned costs. Each line is marked applied before its product is written, so one click
	 * (or a double click, or a second clerk) writes once.
	 *
	 * @param array<string, mixed> $shipment A row from Shipments::get().
	 * @param array<int, string>   $modes    Chosen mode per line id.
	 * @return array{applied: int, skipped: int, failed: int}|WP_Error
	 */
	public static function apply( array $shipment, array $modes ) {
		if ( ! self::enabled() ) {
			return new WP_Error( 'perfinc_cogs_off', __( 'Turn on Cost of Goods Sold in WooCommerce → Settings → Advanced → Features to save these costs to your products.', 'performant-incoming-stock' ) );
		}
		$rows = self::plan( $shipment, $modes );
		if ( $rows instanceof WP_Error ) {
			return $rows;
		}
		$applied = 0;
		$skipped = 0;
		$failed  = 0;
		foreach ( $rows as $row ) {
			$result = 'ready' === $row['state'] ? self::write( $row ) : 'skipped';
			if ( 'applied' === $result ) {
				++$applied;
			} elseif ( 'failed' === $result ) {
				++$failed;
			} else {
				++$skipped;
			}
			Events::record(
				'cost',
				$result,
				'applied' === $result ? 'ok' : $result,
				array(
					'shipment' => (int) $shipment['id'],
					'line'     => (int) $row['line_id'],
					'product'  => $row['product'] ? $row['product']->get_id() : 0,
				)
			);
		}
		return array(
			'applied' => $applied,
			'skipped' => $skipped,
			'failed'  => $failed,
		);
	}

	/**
	 * Mark, write and read back one line. Undoes the mark when the write does not stick.
	 *
	 * @param array<string, mixed> $row A ready row from plan().
	 * @return string applied, skipped or failed.
	 */
	private static function write( array $row ): string {
		if ( null === $row['new'] ) {
			return 'skipped'; // A weighted average was asked for where it is not offered.
		}
		if ( ! Lines::mark_cost_applied( (int) $row['line_id'] ) ) {
			return 'skipped';
		}
		try {
			$product = $row['product'];
			$product->set_cogs_value( (float) $row['new'] );
			$product->save();
			$stored = wc_get_product( $product->get_id() );
			if ( $stored && abs( (float) $stored->get_cogs_value() - (float) $row['new'] ) < 0.0000001 ) {
				return 'applied';
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Reported as failed below; the message is not kept (SPEC §13).
		}
		Lines::unmark_cost_applied( (int) $row['line_id'] );
		return 'failed';
	}

	/**
	 * Freight, duty and fees together, in smallest units, or null for a malformed amount.
	 *
	 * @param array<string, mixed> $shipment Shipment.
	 * @param int                  $decimals Price decimals.
	 */
	private static function charges( array $shipment, int $decimals ): ?int {
		$sum = 0;
		foreach ( array( 'freight', 'duty', 'fees' ) as $key ) {
			$part = LandedCostRules::to_minor( (string) ( $shipment[ $key ] ?? '0' ), $decimals );
			if ( null === $part ) {
				return null;
			}
			$sum += $part;
		}
		return $sum;
	}

	/**
	 * One preview row.
	 *
	 * @param array<string, mixed> $line     The stored line.
	 * @param array<string, mixed> $share    Its row from LandedCostRules::allocate().
	 * @param string               $mode     use or weighted.
	 * @param int                  $decimals Price decimals.
	 * @return array<string, mixed>
	 */
	private static function row( array $line, array $share, string $mode, int $decimals ): array {
		$product  = wc_get_product( (int) $line['product_id'] );
		$product  = $product ? $product : null;
		$received = (int) $line['received'];
		$state    = 'ready';
		if ( ! $product ) {
			$state = 'missing';
		} elseif ( null !== $line['cost_applied'] ) {
			$state = 'applied';
		} elseif ( $received < 1 ) {
			$state = 'not-received';
		}
		// Null means unknown: WooCommerce's getter can't be read while the feature is off (SPEC §15 Q4); '' means no cost.
		$current = $product && self::enabled() ? (string) $product->get_cogs_value() : null;
		$can_avg = $product && $product->managing_stock() && $product->get_stock_managed_by_id() === $product->get_id();
		$use     = $share['landed_unit'];
		$avg     = $can_avg && null !== $current && $received > 0 ? LandedCostRules::weighted( $current, (int) $product->get_stock_quantity(), $received, $use, $decimals ) : null;
		$avg     = $avg instanceof WP_Error ? null : $avg;
		return array(
			'line_id'      => (int) $line['id'],
			'product'      => $product,
			'state'        => $state,
			'qty'          => (int) $line['qty'],
			'received'     => $received,
			'applied_on'   => $line['cost_applied'],
			'unit'         => (string) $line['unit_cost'],
			'share'        => $share['share'],
			'landed'       => $use,
			'current'      => null === $current ? null : ( '' === $current || 0.0 === (float) $current ? '' : $current ),
			'can_weighted' => $can_avg,
			'new_use'      => $use,
			'new_weighted' => $avg,
			'mode'         => self::WEIGHTED === $mode ? self::WEIGHTED : self::USE,
			'new'          => self::WEIGHTED === $mode ? $avg : $use,
		);
	}
}
