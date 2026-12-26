<?php
/**
 * Scheduling for the plugin's background work (CORE C5, SPEC §9).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Core;

/**
 * Schedules single actions: Action Scheduler when it is there, WP-Cron when it is not. Only what the
 * rollover job needs: schedule at a time, ask whether one is pending, remove every one of a hook.
 */
final class Jobs {

	/**
	 * Action Scheduler group for every action of this plugin.
	 */
	public const GROUP = 'performant-incoming-stock';

	/**
	 * Whether Action Scheduler is loaded and ready.
	 *
	 * @return bool
	 */
	public static function uses_action_scheduler(): bool {
		$ready = function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& class_exists( 'ActionScheduler' )
			&& \ActionScheduler::is_initialized();
		/**
		 * Filters whether Action Scheduler runs the plugin's jobs. Return false to use WP-Cron.
		 *
		 * @param bool $ready True when Action Scheduler is loaded and initialised.
		 */
		return (bool) apply_filters( 'perfinc_use_action_scheduler', $ready );
	}

	/**
	 * Run a hook once, at a time.
	 *
	 * @param int                  $timestamp Unix time.
	 * @param string               $hook      Hook name.
	 * @param array<string, mixed> $args      Arguments passed to the hook.
	 */
	public static function schedule_single( int $timestamp, string $hook, array $args = array() ): void {
		if ( self::uses_action_scheduler() ) {
			as_schedule_single_action( $timestamp, $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( $timestamp, $hook, array_values( $args ) );
	}

	/**
	 * Whether the hook has a pending action, with any arguments.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function is_scheduled( string $hook ): bool {
		if ( self::uses_action_scheduler() ) {
			return (bool) as_has_scheduled_action( $hook, null, self::GROUP );
		}
		foreach ( (array) _get_cron_array() as $events ) {
			if ( isset( $events[ $hook ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove every pending action of the hook, from both schedulers.
	 *
	 * @param string $hook Hook name.
	 */
	public static function unschedule( string $hook ): void {
		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			// as_unschedule_all_actions() with no arguments skips actions that have some, so each one is cancelled.
			$pending = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => -1,
				),
				'ids'
			);
			foreach ( $pending as $action_id ) {
				\ActionScheduler::store()->cancel_action( (int) $action_id );
			}
		}
		wp_unschedule_hook( $hook );
	}
}
