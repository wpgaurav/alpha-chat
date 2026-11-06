<?php
declare(strict_types=1);

namespace AlphaChat\Scheduler;

/**
 * Recurring background jobs (the 30-minute knowledge check, daily summaries, retention) on
 * Action Scheduler, with WP-Cron only when Action Scheduler is missing.
 */
final class Recurring {

	public const GROUP = 'alpha-chat';

	/**
	 * Schedules $hook every $interval seconds unless it already is. Safe to call on every load:
	 * Action Scheduler's own store is checked, which it caches per request.
	 */
	public static function ensure( string $hook, int $interval ): void {
		// Action Scheduler starts on init; the plugin boots earlier, on plugins_loaded.
		if ( ! did_action( 'init' ) ) {
			add_action(
				'init',
				static function () use ( $hook, $interval ): void {
					self::ensure( $hook, $interval );
				},
				20
			);
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			// Action Scheduler is ready only after its own init; earlier calls are skipped and
			// made again on the next load.
			if ( did_action( 'action_scheduler_init' ) && ! as_has_scheduled_action( $hook, null, self::GROUP ) ) {
				as_schedule_recurring_action( time() + min( $interval, HOUR_IN_SECONDS ), $interval, $hook, [], self::GROUP, true );
			}
			return;
		}
		if ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + min( $interval, HOUR_IN_SECONDS ), $interval >= DAY_IN_SECONDS ? 'daily' : 'hourly', $hook );
		}
	}

	/** Stops a recurring job. */
	public static function clear( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, [], self::GROUP );
		}
		wp_clear_scheduled_hook( $hook );
	}
}
