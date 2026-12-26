<?php
/**
 * The suggested privacy-policy text. The plugin stores no personal data, so it registers no exporter or eraser
 * (SPEC §13, CORE C13).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock;

/**
 * Adds the plugin's policy text to Settings > Privacy on admin_init.
 */
final class Privacy {

	/**
	 * Plain words, one paragraph (design-guidance 15). Written by the planner (SPEC §13).
	 */
	public const POLICY_TEXT = 'Performant Incoming Stock stores no personal data. It keeps a list of incoming shipments (a supplier\'s business name, an expected date, products and quantities) and shows shoppers the date a sold-out product is expected. It sets no cookies, sends no email and makes no request to any other site.';

	/**
	 * Hook the policy text in. Called from Plugin::boot() in the admin only.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Suggest the text to the site owner under Settings > Privacy.
	 */
	public static function add_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Performant Incoming Stock', '<p>' . self::POLICY_TEXT . '</p>' );
		}
	}
}
