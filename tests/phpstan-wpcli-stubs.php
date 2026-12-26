<?php
/**
 * The few WP-CLI declarations our code uses, so PHPStan can check it without WP-CLI loaded.
 *
 * @package Performant\IncomingStock
 */

// phpcs:disable

namespace {
	class WP_CLI {
		/** @param class-string $class */
		public static function add_command( string $name, string $class ): void {}
		/** @return never */
		public static function error( $message ) {}
		public static function log( string $message ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param array<int, array<string, mixed>> $items
	 * @param string[]                         $fields
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
