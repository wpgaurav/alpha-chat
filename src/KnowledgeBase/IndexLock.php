<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

/**
 * One learning run per post at a time, across requests: a save, a cron job and "Learn all now"
 * can all reach the same post. The lock is a row in the options table taken with INSERT IGNORE,
 * as WP_Upgrader::create_lock() does, so exactly one caller wins; a lock older than its timeout
 * belongs to a run that died and can be taken over.
 */
final class IndexLock {

	private const PREFIX = 'alpha_chat_lock_';

	public static function acquire( int $post_id, int $timeout = 300 ): bool {
		global $wpdb;
		$name = self::PREFIX . $post_id;
		$now  = (string) time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$wpdb->options,
				$name,
				$now
			)
		);
		if ( is_int( $taken ) && $taken > 0 ) {
			return true;
		}
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$since = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		if ( ! is_string( $since ) || (int) $since > time() - $timeout ) {
			return false;
		}
		// Take over a stale lock, unless another run took it over first.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				$now,
				$name,
				$since
			)
		);
		return is_int( $updated ) && $updated > 0;
	}

	public static function release( int $post_id ): void {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::PREFIX . $post_id ) );
	}
}
