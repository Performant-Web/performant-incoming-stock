<?php
/**
 * WP-CLI: `wp performant-incoming list`. Read-only (SPEC §8 F6, §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use WP_CLI;
use WP_CLI\Utils;

/**
 * Prints shipments for the shell. Registered only under WP-CLI (Plugin::boot).
 */
final class Cli {

	/**
	 * Every column `list` can print, in the default order.
	 */
	public const FIELDS = array( 'id', 'expected', 'status', 'supplier', 'lines', 'units', 'units_received' );

	/**
	 * Statuses `--status` accepts.
	 */
	public const STATUSES = array( 'open', 'received', 'cancelled' );

	/**
	 * Register the command with WP-CLI.
	 */
	public static function register(): void {
		WP_CLI::add_command( 'performant-incoming', self::class );
	}

	/**
	 * List shipments in expected-date order.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : open, received or cancelled. Default: all.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated columns. Default: all of them.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Unused.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		unset( $args );
		$error = self::argument_error( $assoc_args ) ?? self::tables_error();
		if ( null !== $error ) {
			WP_CLI::error( $error );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$fields = self::requested_fields( $assoc_args );
		$status = (string) ( $assoc_args['status'] ?? '' );
		$rows   = self::rows( $status, $fields );

		if ( array() === $rows && 'table' === $format ) {
			WP_CLI::log( 'No shipments.' );
			return;
		}
		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * The problem with the options, or null when they are fine.
	 *
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public static function argument_error( array $assoc_args ): ?string {
		if ( isset( $assoc_args['status'] ) && ! in_array( (string) $assoc_args['status'], self::STATUSES, true ) ) {
			return sprintf( 'Unknown status "%s". Use open, received or cancelled.', (string) $assoc_args['status'] );
		}
		foreach ( self::requested_fields( $assoc_args ) as $field ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				return sprintf( 'Unknown field "%s". Use %s.', $field, implode( ', ', self::FIELDS ) );
			}
		}
		return null;
	}

	/**
	 * The problem with the plugin's tables, or null when they exist. Checked after the options, so a typo reports first.
	 */
	public static function tables_error(): ?string {
		if ( Lifecycle::table_exists( Lifecycle::shipments_table() ) ) {
			return null;
		}
		return "The plugin's tables are missing. Deactivate and activate the plugin to create them.";
	}

	/**
	 * Every shipment matching the status, read page by page, up to the shipment cap, with only the given fields.
	 *
	 * @param string   $status Status, or empty for all.
	 * @param string[] $fields Columns to keep, in order.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( string $status, array $fields ): array {
		$first = self::page_of( $status, 1 );
		$limit = min( (int) $first['total'], Shipments::CAP );
		$found = $first['rows'];
		$have  = count( $found );
		for ( $paged = 2; $have < $limit; $paged++ ) {
			$page = self::page_of( $status, $paged );
			if ( array() === $page['rows'] ) {
				break;
			}
			$found = array_merge( $found, $page['rows'] );
			$have  = count( $found );
		}

		return array_map( static fn( array $row ): array => self::project( $row, $fields ), array_slice( $found, 0, $limit ) );
	}

	/**
	 * One page from Shipments::page().
	 *
	 * @param string $status Status, or empty for all.
	 * @param int    $paged  Page, from 1.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	private static function page_of( string $status, int $paged ): array {
		return Shipments::page(
			array(
				'status' => $status,
				'paged'  => $paged,
			)
		);
	}

	/**
	 * One row with only the given columns, in that order.
	 *
	 * @param array<string, mixed> $row    A row from Shipments::page().
	 * @param string[]             $fields Columns to keep.
	 * @return array<string, mixed>
	 */
	private static function project( array $row, array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$out[ $field ] = $row[ $field ] ?? null;
		}
		return $out;
	}

	/**
	 * The columns asked for, or all of them.
	 *
	 * @param array<string, mixed> $assoc_args Options.
	 * @return string[]
	 */
	private static function requested_fields( array $assoc_args ): array {
		if ( empty( $assoc_args['fields'] ) ) {
			return self::FIELDS;
		}
		return array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) );
	}
}
