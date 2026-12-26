<?php
/**
 * Uninstall: removes the options, the scheduled actions and, unless "Keep data" is ticked, the tables and
 * the event log, on every site of a network (SPEC §9 Data, §14). Stock already added stays.
 *
 * @package Performant\IncomingStock
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// On PHP or WordPress below the minimums the plugin never ran, so it stored nothing, and its classes may not parse.
if ( Performant\IncomingStock\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	if ( ! class_exists( 'Performant\\IncomingStock\\Lifecycle' ) ) {
		require_once __DIR__ . '/src/Autoloader.php';
		Performant\IncomingStock\Autoloader::register( __DIR__ . '/src' );
	}
	Performant\IncomingStock\Lifecycle::uninstall();
}
