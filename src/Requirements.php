<?php
/**
 * Minimum PHP and WordPress versions.
 *
 * Loaded before the version check, so it must parse on old PHP: no PHP 8 syntax.
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Checks the running PHP and WordPress against the minimums (80% rule, factory DECISIONS.md row 29).
 */
final class Requirements {

	const MIN_PHP = '8.0';
	const MIN_WP  = '6.8';
	const MIN_WC  = '11.2';

	/**
	 * Whether the running versions meet the minimums. No translation calls, so it is safe while plugins load.
	 *
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @return bool
	 */
	public static function are_met( $php_version, $wp_version ) {
		return version_compare( $php_version, self::MIN_PHP, '>=' )
			&& version_compare( self::release( $wp_version ), self::MIN_WP, '>=' );
	}

	/**
	 * Unmet requirements as human-readable messages; empty when all are met.
	 *
	 * @param string $php_version Running PHP version.
	 * @param string $wp_version  Running WordPress version (pre-release suffixes allowed).
	 * @return string[]
	 */
	public static function unmet( $php_version, $wp_version ) {
		$unmet = array();
		if ( version_compare( $php_version, self::MIN_PHP, '<' ) ) {
			/* translators: 1: required PHP version, 2: running PHP version. */
			$unmet[] = sprintf( __( 'Performant Incoming Stock needs PHP %1$s or newer; this site runs %2$s.', 'performant-incoming-stock' ), self::MIN_PHP, $php_version );
		}
		if ( version_compare( self::release( $wp_version ), self::MIN_WP, '<' ) ) {
			/* translators: 1: required WordPress version, 2: running WordPress version. */
			$unmet[] = sprintf( __( 'Performant Incoming Stock needs WordPress %1$s or newer; this site runs %2$s.', 'performant-incoming-stock' ), self::MIN_WP, $wp_version );
		}
		return $unmet;
	}

	/**
	 * The WooCommerce version to check. Null when WooCommerce is not loaded.
	 *
	 * The filter is the seam tests use to force a version; it is not a public API.
	 *
	 * @return string|null
	 */
	public static function woocommerce_version() {
		return apply_filters( 'perfinc_woocommerce_version', defined( 'WC_VERSION' ) ? WC_VERSION : null );
	}

	/**
	 * Which WooCommerce requirement fails, as a code. Returns a code rather than a message because this runs at
	 * plugins_loaded, before translations can load; render_notice() translates it.
	 *
	 * @param string|null $wc_version Running WooCommerce version, or null when WooCommerce is not loaded.
	 * @return string 'missing', 'old', or '' when met.
	 */
	public static function woocommerce_problem( $wc_version ) {
		if ( null === $wc_version || '' === $wc_version ) {
			return 'missing';
		}
		return version_compare( self::release( $wc_version ), self::MIN_WC, '<' ) ? 'old' : '';
	}

	/**
	 * Show the unmet requirements on the Plugins screen only, to users who can activate plugins.
	 *
	 * @return void
	 */
	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$messages   = self::unmet( PHP_VERSION, get_bloginfo( 'version' ) );
		$wc_version = self::woocommerce_version();
		$wc_problem = self::woocommerce_problem( $wc_version );
		if ( 'missing' === $wc_problem ) {
			$messages[] = __( 'Performant Incoming Stock needs WooCommerce. Install and activate WooCommerce, or deactivate this plugin.', 'performant-incoming-stock' );
		} elseif ( 'old' === $wc_problem ) {
			/* translators: 1: required WooCommerce version, 2: running WooCommerce version. */
			$messages[] = sprintf( __( 'Performant Incoming Stock needs WooCommerce %1$s or later. You have %2$s. Update WooCommerce.', 'performant-incoming-stock' ), self::MIN_WC, $wc_version );
		}
		foreach ( $messages as $message ) {
			printf( '<div class="notice notice-error" data-perfinc-notice><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * The release number without a pre-release suffix, so 6.8-RC1 counts as 6.8.
	 *
	 * @param string $wp_version WordPress version.
	 * @return string
	 */
	private static function release( $wp_version ) {
		return (string) preg_replace( '/-.*$/', '', $wp_version );
	}
}
