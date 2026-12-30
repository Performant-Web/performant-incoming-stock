<?php
/**
 * Activation, deactivation, uninstall and the database schema (SPEC §9 Data, §11, §14).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

use WP_Error;
use WP_Site;

/**
 * Creates the shipments and lines tables, records the schema version, and removes them on uninstall. The only class that names the tables.
 */
final class Lifecycle {

	/**
	 * Schema version. Raise it when the tables change; ensure() then runs install() again.
	 */
	public const DB_VERSION = '2';

	/**
	 * Option holding the installed schema version (autoloaded, tiny).
	 */
	public const VERSION_OPTION = 'perfinc_db_version';

	/**
	 * Option holding the "Keep data" choice: '1' keeps the tables, the reorder settings and the event log on uninstall (autoload off).
	 */
	public const KEEP_OPTION = 'perfinc_keep_data';

	/**
	 * Hook the upgrade check and new-site setup.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'run_ensure' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_site_tables' ), 10, 2 );
	}

	/**
	 * Name of the shipments table for the current site.
	 */
	public static function shipments_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfinc_shipments';
	}

	/**
	 * Name of the lines table for the current site.
	 */
	public static function lines_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfinc_lines';
	}

	/**
	 * Activation hook. On network activation, set up every site.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		self::on_sites( (bool) $network_wide, array( self::class, 'install' ) );
	}

	/**
	 * Deactivation hook. Stops the rollover and purges the pages that showed a date, all in this request:
	 * a queued purge could not run once the plugin is off. Keeps every table and option (SPEC §14).
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::on_sites(
			(bool) $network_wide,
			static function (): void {
				Jobs\RolloverJob::unschedule();
				CachePurge::products( Lines::showing_products() );
			}
		);
	}

	/**
	 * Uninstall, from uninstall.php: on every site of a network, each by its own "Keep data" choice.
	 */
	public static function uninstall(): void {
		self::on_sites( is_multisite(), array( self::class, 'uninstall_site' ) );
	}

	/**
	 * Remove this site's data (SPEC §9 Data). Product stock and product data are never touched.
	 */
	public static function uninstall_site(): void {
		global $wpdb;
		$keep = (bool) get_option( self::KEEP_OPTION, false );
		Jobs\RolloverJob::unschedule();
		foreach ( array( self::VERSION_OPTION, self::KEEP_OPTION, Jobs\RolloverJob::STATE_OPTION ) as $option ) {
			delete_option( $option );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing our own rows and tables on uninstall.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_perfinc_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perfinc_' ) . '%'
			)
		);
		if ( ! $keep ) {
			delete_option( Core\Events::OPTION );
			self::delete_reorder_meta();
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', self::lines_table(), self::shipments_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Remove the reorder settings from every product of this site, in one query. Our own keys only.
	 */
	private static function delete_reorder_meta(): void {
		global $wpdb;
		$keys = Admin\ReorderFields::META_KEYS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing our own meta on uninstall.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s)", $keys[0], $keys[1], $keys[2] ) );
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
	}

	/**
	 * Add our two tables to the ones WordPress drops when a network site is deleted, whatever "Keep data"
	 * says: every other table of that site goes too.
	 *
	 * @param string[] $tables  Tables WordPress will drop.
	 * @param int      $site_id The site being deleted.
	 * @return string[]
	 */
	public static function drop_site_tables( $tables, $site_id ): array {
		global $wpdb;
		$prefix   = $wpdb->get_blog_prefix( (int) $site_id );
		$tables   = (array) $tables;
		$tables[] = $prefix . 'perfinc_shipments';
		$tables[] = $prefix . 'perfinc_lines';
		return $tables;
	}

	/**
	 * Run $work on every site of the network when $network is true, else on the current site.
	 *
	 * @param bool     $network Whether to run on every site.
	 * @param callable $work    Work for one site.
	 */
	private static function on_sites( bool $network, callable $work ): void {
		if ( ! $network || ! is_multisite() ) {
			$work();
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			$work();
			restore_current_blog();
		}
	}

	/**
	 * Set up a site created while the plugin is network-active.
	 *
	 * @param WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( PERFINC_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Action callback for ensure(), which returns a result actions can't use.
	 */
	public static function run_ensure(): void {
		self::ensure();
	}

	/**
	 * Re-run install() when the stored version is missing or older. Reads one autoloaded option otherwise.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure() {
		$stored = get_option( self::VERSION_OPTION, '0' );
		if ( version_compare( (string) $stored, self::DB_VERSION, '>=' ) ) {
			// Asking the scheduler is a query, so only our own screen does, not every admin load (SPEC §10).
			if ( self::on_our_screen() ) {
				Jobs\RolloverJob::ensure_scheduled();
			}
			return true;
		}
		return self::install();
	}

	/**
	 * Whether this admin request is for the plugin's own screen. Reads the `page` argument only to compare it.
	 */
	private static function on_our_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only comparison, nothing is changed by it.
		return isset( $_GET['page'] ) && Admin\Screen::SLUG === $_GET['page'];
	}

	/**
	 * Whether a table exists. DESCRIBE rather than SHOW TABLES, so it also sees the temporary tables of the test suite.
	 *
	 * @param string $table Full table name from shipments_table() or lines_table().
	 */
	public static function table_exists( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $wpdb->prepare( 'DESCRIBE %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A schema check, never cached.
		$wpdb->suppress_errors( $suppress );
		return false !== $result;
	}

	/**
	 * Whether a table exists and has a column. False for a missing table, never a PHP warning.
	 *
	 * @param string $table  Full table name from shipments_table() or lines_table().
	 * @param string $column Column name.
	 */
	public static function has_column( string $table, string $column ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$found    = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( $column ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A schema check, never cached.
		$wpdb->suppress_errors( $suppress );
		return null !== $found;
	}

	/**
	 * Create or update the tables, then record the version. Safe to run again.
	 *
	 * @return true|WP_Error
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$shipment = self::shipments_table();
		$lines    = self::lines_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta() creating our own tables is the point.
		dbDelta(
			"CREATE TABLE {$shipment} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  supplier VARCHAR(100) NOT NULL DEFAULT '',
  expected DATE NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'open',
  created DATETIME NOT NULL,
  freight DECIMAL(19,4) NOT NULL DEFAULT 0,
  duty DECIMAL(19,4) NOT NULL DEFAULT 0,
  fees DECIMAL(19,4) NOT NULL DEFAULT 0,
  allocation VARCHAR(10) NOT NULL DEFAULT 'value',
  PRIMARY KEY  (id),
  KEY status_expected (status,expected)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$lines} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shipment_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  qty INT UNSIGNED NOT NULL,
  received INT UNSIGNED NOT NULL DEFAULT 0,
  unit_cost DECIMAL(19,4) NULL,
  cost_applied DATETIME NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY shipment_product (shipment_id,product_id),
  KEY product_shipment (product_id,shipment_id)
) {$charset};"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange

		// The newest column of each table: present only when the last migration ran, so a failed one keeps the old version.
		$newest = array(
			$shipment => 'allocation',
			$lines    => 'cost_applied',
		);
		foreach ( $newest as $table => $column ) {
			if ( ! self::has_column( $table, $column ) ) {
				return new WP_Error(
					'perfinc_no_table',
					__( 'The plugin could not create its tables. Check that the database user can create tables, then deactivate and activate the plugin.', 'performant-incoming-stock' )
				);
			}
		}

		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		Jobs\RolloverJob::ensure_scheduled();
		return true;
	}
}
