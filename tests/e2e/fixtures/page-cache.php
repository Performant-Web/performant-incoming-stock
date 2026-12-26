<?php
/**
 * Test-only full-page cache (SPEC §8 "The hard part: page caches", #44). It simulates what page-cache
 * plugins do, so tests/e2e/cache.spec.ts can prove our purge reaches them. tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it, and the cache
 * folder, afterwards. An anonymous GET of a single product page is served from one file per URL under
 * wp-content/cache/perfinc-test-page-cache/ (header `X-Perfinc-Test-Cache: hit`), or built and stored
 * (`miss`). It deletes a page's file on `clean_post_cache` for that post and does nothing else, no
 * flush-all, so only a targeted purge can keep a page fresh.
 *
 * @package Performant\IncomingStock
 */

// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions, WordPress.NamingConventions.PrefixAllGlobals -- a test-only fixture.

/**
 * File for a URL path.
 *
 * @param string $path URL path.
 */
function perfinc_test_cache_file( string $path ): string {
	return WP_CONTENT_DIR . '/cache/perfinc-test-page-cache/' . md5( $path ) . '.html';
}

add_action(
	'template_redirect',
	static function () {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '';
		if ( 'GET' !== $method || is_user_logged_in() || ! is_singular( 'product' ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$file = perfinc_test_cache_file( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		if ( is_readable( $file ) ) {
			header( 'X-Perfinc-Test-Cache: hit' );
			readfile( $file );
			exit;
		}
		header( 'X-Perfinc-Test-Cache: miss' );
		ob_start(
			static function ( $html ) use ( $file ) {
				wp_mkdir_p( dirname( $file ) );
				file_put_contents( $file, $html );
				return $html;
			}
		);
	},
	0
);

add_action(
	'clean_post_cache',
	static function ( $post_id ) {
		$link = get_permalink( (int) $post_id );
		if ( $link ) {
			@unlink( perfinc_test_cache_file( (string) wp_parse_url( $link, PHP_URL_PATH ) ) );
		}
	}
);
