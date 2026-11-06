<?php
declare(strict_types=1);

namespace AlphaChat\Support;

/**
 * A lock shared by every PHP process on the site, held as an options row. INSERT IGNORE on the
 * unique option name lets exactly one caller in; the others see no row inserted and back off.
 * add_option() cannot do this: it checks first and then upserts, so two requests can both win.
 * A lock older than its time to live is taken over, so a crashed holder never blocks forever.
 */
final class Mutex {

	/** Takes the lock. Returns false when another process holds it. */
	public static function claim( string $name, int $ttl = 600 ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value < %d', $wpdb->options, $name, time() - $ttl ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, (string) time(), 'no' ) );
		return 1 === (int) $wpdb->rows_affected;
	}

	public static function release( string $name ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock must bypass the options cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
	}
}
