<?php
/**
 * Status facts, the green/amber/red state, Site Health and the diagnostics text (SPEC §8 F6, §9; CORE C3, C8).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use Performant\IncomingStock\Core\Events;
use Performant\IncomingStock\Core\Jobs;
use Performant\IncomingStock\Jobs\RolloverJob;

/**
 * Reads the facts and decides the state. No HTML here; Admin\StatusHeader prints.
 */
final class Status {

	private const PLUGIN_HEADERS = array(
		'n' => 'Plugin Name',
		'v' => 'Version',
	);

	public const STALE_AFTER = 172800; // 2 days, in seconds.

	/**
	 * Facts and table check read once per request, so the header and the diagnostics share the queries.
	 *
	 * @var array<string, mixed>
	 */
	private static array $memo = array();

	/**
	 * Forget what was read (tests, and after a change in the same request).
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * Whether both tables exist, read once per request.
	 */
	public static function tables_exist(): bool {
		if ( ! isset( self::$memo['tables'] ) ) {
			self::$memo['tables'] = Lifecycle::table_exists( Lifecycle::shipments_table() ) && Lifecycle::table_exists( Lifecycle::lines_table() );
		}
		return (bool) self::$memo['tables'];
	}

	/**
	 * Hook Site Health. Called from Plugin::boot() in the admin only.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
		add_filter( 'debug_information', array( self::class, 'add_debug_information' ) );
	}

	/**
	 * Open shipments and lines past their date, from the shared memoised queries.
	 *
	 * @return array{open: int, past: int, last_rollover: int, last_error: string}
	 */
	public static function facts(): array {
		if ( ! isset( self::$memo['facts'] ) ) {
			self::$memo['facts'] = self::read_facts();
		}
		return self::$memo['facts'];
	}

	/**
	 * Shipments per status, from one grouped query read once per request.
	 *
	 * @return array<string, int>
	 */
	public static function status_counts(): array {
		global $wpdb;
		if ( ! isset( self::$memo['statuses'] ) ) {
			$counts = array();
			if ( self::tables_exist() ) {
				$sql  = $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', Lifecycle::shipments_table() );
				$rows = Lines::quietly( fn() => $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
				foreach ( is_array( $rows ) ? $rows : array() as $r ) {
					$counts[ (string) $r['status'] ] = (int) $r['n'];
				}
			}
			self::$memo['statuses'] = $counts;
		}
		return self::$memo['statuses'];
	}

	/**
	 * All lines, and lines past their date, in one query read once per request.
	 *
	 * @return array{total: int, past: int}
	 */
	private static function line_counts(): array {
		global $wpdb;
		if ( ! isset( self::$memo['lines'] ) ) {
			$row = array();
			if ( self::tables_exist() ) {
				$sql = $wpdb->prepare(
					"SELECT COUNT(*) AS total, COALESCE(SUM(s.status = 'open' AND l.received < l.qty AND s.expected < %s), 0) AS past FROM %i l INNER JOIN %i s ON s.id = l.shipment_id",
					DateRules::today(),
					Lifecycle::lines_table(),
					Lifecycle::shipments_table()
				);
				$row = (array) Lines::quietly( fn() => $wpdb->get_row( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Prepared above.
			}
			self::$memo['lines'] = array(
				'total' => (int) ( $row['total'] ?? 0 ),
				'past'  => (int) ( $row['past'] ?? 0 ),
			);
		}
		return self::$memo['lines'];
	}

	/**
	 * Read the facts.
	 *
	 * @return array{open: int, past: int, last_rollover: int, last_error: string}
	 */
	private static function read_facts(): array {
		global $wpdb;
		$state = get_option( RolloverJob::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		$open  = self::status_counts()['open'] ?? 0;
		$past  = self::line_counts()['past'];
		return array(
			'open'          => $open,
			'past'          => $past,
			'last_rollover' => (int) ( $state['last_rollover'] ?? 0 ),
			'last_error'    => is_string( $state['last_error'] ?? '' ) ? (string) ( $state['last_error'] ?? '' ) : '',
		);
	}

	/**
	 * The state: color (green, amber, red), cause and fix.
	 *
	 * @param array<string, mixed>|null $facts From facts(); null reads them.
	 * @param int|null                  $now   Unix time; null means now.
	 * @return array{color: string, cause: string, fix: string}
	 */
	public static function state( ?array $facts = null, ?int $now = null ): array {
		$now = $now ?? time();
		if ( ! self::tables_exist() ) {
			return array(
				'color' => 'red',
				'cause' => __( "The plugin's tables are missing.", 'performant-incoming-stock' ),
				'fix'   => __( 'Deactivate and activate the plugin to create them.', 'performant-incoming-stock' ),
			);
		}
		$facts = $facts ?? self::facts();
		$last  = (int) $facts['last_rollover'];
		$error = (string) $facts['last_error'];
		$fix   = __( 'Check that WP-Cron or WooCommerce → Status → Scheduled Actions is running, then reload this page.', 'performant-incoming-stock' );
		if ( '' !== $error ) {
			return array(
				'color' => 'amber',
				'cause' => $error,
				'fix'   => $fix,
			);
		}
		if ( $last > 0 && $now - $last > self::STALE_AFTER ) {
			return array(
				'color' => 'amber',
				/* translators: %s: the date of the last run. */
				'cause' => sprintf( __( 'The daily job that clears passed dates has not run since %s.', 'performant-incoming-stock' ), wp_date( get_option( 'date_format' ), $last ) ),
				'fix'   => $fix,
			);
		}
		if ( 0 === $last && ! Jobs::is_scheduled( RolloverJob::HOOK ) ) {
			return array(
				'color' => 'amber',
				'cause' => __( 'The daily job that clears passed dates has not run yet and is not scheduled.', 'performant-incoming-stock' ),
				'fix'   => $fix,
			);
		}
		return array(
			'color' => 'green',
			'cause' => __( 'Incoming Stock is working.', 'performant-incoming-stock' ),
			'fix'   => '',
		);
	}

	/**
	 * Add our Site Health test.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function add_test( $tests ) {
		$tests['direct']['perfinc_rollover'] = array(
			'label' => __( "Incoming Stock's daily job runs", 'performant-incoming-stock' ),
			'test'  => array( self::class, 'site_health_test' ),
		);
		return $tests;
	}

	/**
	 * The Site Health result for the state.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_health_test(): array {
		$state  = self::state();
		$status = array(
			'green' => 'good',
			'amber' => 'recommended',
			'red'   => 'critical',
		)[ $state['color'] ];
		$text   = $state['cause'] . ( '' !== $state['fix'] ? ' ' . $state['fix'] : '' );
		return array(
			'label'       => 'good' === $status ? __( "Incoming Stock's daily job runs", 'performant-incoming-stock' ) : __( "Incoming Stock's daily job needs attention", 'performant-incoming-stock' ),
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Incoming Stock', 'performant-incoming-stock' ),
				'color' => 'good' === $status ? 'green' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $text ) . '</p>',
			'actions'     => '',
			'test'        => 'perfinc_rollover',
		);
	}

	/**
	 * Add the Site Health → Info section.
	 *
	 * @param array<string, mixed> $info Sections.
	 * @return array<string, mixed>
	 */
	public static function add_debug_information( $info ) {
		$fields = array();
		foreach ( self::report() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['performant-incoming-stock'] = array(
			'label'  => __( 'Incoming Stock', 'performant-incoming-stock' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The diagnostics as label => value. Never supplier or product names, nor any option of other plugins' values.
	 *
	 * @return array<string, mixed>
	 */
	public static function report(): array {
		global $wpdb;
		$facts = self::facts();
		$state = self::state( $facts );
		$rows  = array(
			'Plugin version'      => PERFINC_VERSION,
			'perfinc_db_version'  => (string) get_option( Lifecycle::VERSION_OPTION, '' ),
			'WordPress'           => get_bloginfo( 'version' ),
			'PHP'                 => PHP_VERSION,
			'Database'            => $wpdb->db_version(),
			'Web server'          => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'WooCommerce'         => Requirements::woocommerce_version(),
			'Site'                => (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'Theme'               => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
			'Active plugins'      => self::active_plugins(),
			'Job runner'          => Jobs::uses_action_scheduler() ? 'Action Scheduler' : 'WP-Cron',
			'Next rollover'       => self::next_rollover(),
			'Last rollover'       => $facts['last_rollover'] ? gmdate( 'Y-m-d H:i', $facts['last_rollover'] ) . ' UTC' : 'never',
			'Last error'          => '' !== $facts['last_error'] ? $facts['last_error'] : 'none',
			'Shipments by status' => self::counts(),
			'Status'              => $state['color'] . ': ' . $state['cause'] . ( '' !== $state['fix'] ? ' ' . $state['fix'] : '' ),
			'Open shipments'      => (string) $facts['open'],
			'Lines past date'     => (string) $facts['past'],
		);

		$log = array();
		foreach ( Events::lines( 20 ) as $e ) {
			$data  = is_array( $e['data'] ?? null ) ? wp_json_encode( $e['data'] ) : '';
			$log[] = gmdate( 'Y-m-d H:i:s', (int) $e['time'] ) . ' ' . $e['kind'] . ' ' . $e['code'] . ' ' . $e['result'] . ' ' . $data;
		}
		$rows['Last events'] = $log ? "\n" . implode( "\n", $log ) : 'none';
		return $rows;
	}

	/**
	 * The report as text for the box.
	 */
	public static function diagnostics_text(): string {
		$out = array();
		foreach ( self::report() as $label => $value ) {
			$out[] = $label . ': ' . $value;
		}
		return implode( "\n", $out );
	}

	/**
	 * Active plugins as "name version", comma separated.
	 */
	private static function active_plugins(): string {
		$names = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( is_string( $file ) && is_readable( $path ) ) {
				$data    = get_file_data( $path, self::PLUGIN_HEADERS );
				$names[] = trim( $data['n'] . ' ' . $data['v'] );
			}
		}
		return implode( ', ', $names );
	}

	/**
	 * Next rollover time as text.
	 */
	private static function next_rollover(): string {
		$time = function_exists( 'wp_next_scheduled' ) && ! Jobs::uses_action_scheduler() ? wp_next_scheduled( RolloverJob::HOOK ) : false;
		if ( ! $time && Jobs::uses_action_scheduler() && function_exists( 'as_next_scheduled_action' ) ) {
			$time = as_next_scheduled_action( RolloverJob::HOOK, null, Jobs::GROUP );
		}
		return is_int( $time ) && $time > 0 ? gmdate( 'Y-m-d H:i', $time ) . ' UTC' : 'not scheduled';
	}

	/**
	 * Shipments by status and the number of lines.
	 */
	private static function counts(): string {
		if ( ! self::tables_exist() ) {
			return 'tables missing';
		}
		$parts = array();
		foreach ( self::status_counts() as $status => $n ) {
			$parts[] = $status . ' ' . $n;
		}
		return implode( ', ', $parts ) . '; lines ' . self::line_counts()['total'];
	}
}
