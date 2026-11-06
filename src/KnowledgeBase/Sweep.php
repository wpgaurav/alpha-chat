<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

use AlphaChat\Database\Schema;
use AlphaChat\Scheduler\Recurring;
use AlphaChat\Settings\SettingsRepository;

/**
 * Every 30 minutes, learns again the posts that changed since they were learned: those a save or a
 * store update marked, those modified since, and published posts of a learned
 * type that were never learned. A few unchanged posts are also checked, oldest first, for changes
 * no hook reports. Each post is learned only when its passages differ from what was learned, so
 * an unchanged post costs no embedding request.
 */
final class Sweep {

	public const HOOK     = 'alpha_chat_sweep';
	public const INTERVAL = 1800;
	/** Last run: time, learned, unchanged, forgotten and still waiting. Not autoloaded. */
	public const OPTION = 'alpha_chat_sweep';
	/** When a post that has no passages (an empty page) was last checked. */
	public const CHECKED = '_alpha_chat_checked_at';
	/** Set once passages of password-protected posts learned before 0.6.0 were forgotten. Autoloaded. */
	public const RESTRICTED_PURGE = 'alpha_chat_restricted_purge';

	public function __construct(
		private readonly Indexer $indexer,
		private readonly SettingsRepository $settings,
	) {
	}

	public function register(): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->run();
			}
		);
		Recurring::ensure( self::HOOK, self::INTERVAL );
		// Chat once learned password-protected posts: forget them.
		if ( '1' !== get_option( self::RESTRICTED_PURGE ) && Schema::ready() ) {
			$this->indexer->forget_restricted( PHP_INT_MAX );
			update_option( self::RESTRICTED_PURGE, '1', true );
		}
	}

	/**
	 * Lets published posts of the learned types that were checked but have no passages, and did
	 * not fail, through the next checks again, so those with nothing to learn are recorded.
	 *
	 * @param list<string> $types
	 * @return int Posts let through.
	 */
	public function recheck_unlearned( array $types ): int {
		if ( [] === $types ) {
			return 0;
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bulk read; the list placeholders are generated.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT p.ID FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s'
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only generated %s placeholders are concatenated; every type is prepared.
				. ' WHERE p.post_status = %s AND p.post_type IN (' . $placeholders . ')'
				. ' AND NOT EXISTS (SELECT 1 FROM %i c WHERE c.source_type = %s AND c.source_id = p.ID)'
				. ' AND NOT EXISTS (SELECT 1 FROM %i e WHERE e.post_id = p.ID AND e.meta_key = %s)',
				$wpdb->posts,
				$wpdb->postmeta,
				self::CHECKED,
				'publish',
				...[ ...$types, Schema::chunks_table(), 'post', $wpdb->postmeta, '_alpha_chat_index_error' ]
			)
		);
		foreach ( $ids as $id ) {
			delete_post_meta( (int) $id, self::CHECKED );
		}
		return count( $ids );
	}

	/** Marks every learned post of a type for the next check. @return int Posts marked. */
	public function mark_type( string $post_type ): int {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT c.source_id FROM %i c INNER JOIN %i p ON p.ID = c.source_id WHERE c.source_type = %s AND p.post_type = %s',
				Schema::chunks_table(),
				$wpdb->posts,
				'post',
				$post_type
			)
		);
		foreach ( $ids as $id ) {
			$this->indexer->mark_for_reindex( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * One check. Stops at the batch size, after the time budget, or at the first post the
	 * embedding provider fails on (a missing key fails every post alike).
	 *
	 * @return array{time: int, learned: int, unchanged: int, forgotten: int, waiting: int, failed: int}
	 */
	public function run(): array {
		$result = [ 'time' => time(), 'learned' => 0, 'unchanged' => 0, 'forgotten' => 0, 'waiting' => 0, 'failed' => 0 ];
		if ( ! (bool) $this->settings->get( 'chat_enabled', false ) ) {
			return $result;
		}
		$result['forgotten'] = $this->indexer->forget_unpublished();
		/**
		 * The most posts one 30-minute check learns; the rest wait for the next check.
		 *
		 * @param int $batch Posts per check.
		 */
		$batch = max( 1, (int) apply_filters( 'alpha_chat_sweep_batch', 25 ) );
		/**
		 * How many unchanged learned posts one check also compares, oldest checked first, for
		 * changes no hook reports. 0 turns this off.
		 *
		 * @param int $checks Posts per check.
		 */
		$checks = max( 0, (int) apply_filters( 'alpha_chat_sweep_checks', 10 ) );
		/**
		 * Seconds one check may spend learning before it leaves the rest for the next one.
		 *
		 * @param int $seconds Time budget.
		 */
		$budget            = max( 5, (int) apply_filters( 'alpha_chat_sweep_seconds', 20 ) );
		$types             = array_values( array_map( 'strval', (array) $this->settings->get( 'knowledge_post_types', [] ) ) );
		$rows              = $this->candidates( $types );
		$picked            = self::pick( $rows, $result['time'], $batch, $checks );
		$result['waiting'] = $picked['waiting'];
		$deadline          = microtime( true ) + $budget;
		$failing           = 0;
		foreach ( $picked['ids'] as $index => $id ) {
			if ( microtime( true ) > $deadline ) {
				$result['waiting'] += count( $picked['ids'] ) - $index;
				break;
			}
			$before  = (string) get_post_meta( $id, '_alpha_chat_content_hash', true );
			$started = time();
			$ok      = $this->indexer->index_post( $id );
			update_post_meta( $id, self::CHECKED, $started );
			if ( ! $ok && '' !== (string) get_post_meta( $id, '_alpha_chat_index_error', true ) ) {
				// Still marked, behind the other changes, so one post that keeps failing never
				// holds the rest back. Three failures in a row point at the provider: stop.
				delete_post_meta( $id, '_alpha_chat_needs_update' );
				$this->indexer->mark_for_reindex( $id );
				++$result['failed'];
				if ( ++$failing >= 3 ) {
					$result['waiting'] += count( $picked['ids'] ) - $index - 1;
					break;
				}
				continue;
			}
			$failing = 0;
			if ( $ok && (string) get_post_meta( $id, '_alpha_chat_content_hash', true ) !== $before ) {
				++$result['learned'];
			} else {
				++$result['unchanged'];
			}
		}
		$this->indexer->switch_search_if_ready();
		update_option( self::OPTION, $result, false );
		/**
		 * After a 30-minute check.
		 *
		 * @param array{time: int, learned: int, unchanged: int, forgotten: int, waiting: int, failed: int} $result
		 */
		do_action( 'alpha_chat_sweep_done', $result );
		return $result;
	}

	/**
	 * What to learn this time, in this order: marked posts (oldest mark first), posts modified at
	 * or after they were last learned or checked, published posts never learned or checked (oldest
	 * first), then unchanged learned posts checked longest ago. A backlog of never-learned posts
	 * never holds back a change someone just made.
	 *
	 * @param list<array{id: int, modified: int, learned: int, checked: int, marked: int}> $rows
	 * @return array{ids: list<int>, waiting: int}
	 */
	public static function pick( array $rows, int $now, int $batch, int $checks ): array {
		$changed   = [];
		$unchanged = [];
		foreach ( $rows as $row ) {
			$seen     = max( $row['learned'], $row['checked'] );
			$modified = min( $row['modified'], $now );
			if ( $row['marked'] > 0 ) {
				$changed[] = [ 'id' => $row['id'], 'tier' => 0, 'since' => $row['marked'] ];
			} elseif ( $seen > 0 && $row['modified'] >= $seen ) {
				$changed[] = [ 'id' => $row['id'], 'tier' => 1, 'since' => $modified ];
			} elseif ( 0 === $seen ) {
				$changed[] = [ 'id' => $row['id'], 'tier' => 2, 'since' => $modified ];
			} elseif ( $row['learned'] > 0 ) {
				$unchanged[] = [ 'id' => $row['id'], 'tier' => 3, 'since' => $seen ];
			}
		}
		$order = static fn ( array $a, array $b ): int => [ $a['tier'], $a['since'], $a['id'] ] <=> [ $b['tier'], $b['since'], $b['id'] ];
		usort( $changed, $order );
		usort( $unchanged, $order );
		$ids  = array_column( array_slice( $changed, 0, $batch ), 'id' );
		$room = min( $checks, $batch - count( $ids ) );
		if ( $room > 0 ) {
			$ids = [ ...$ids, ...array_column( array_slice( $unchanged, 0, $room ), 'id' ) ];
		}
		return [ 'ids' => array_map( 'intval', $ids ), 'waiting' => max( 0, count( $changed ) - $batch ) ];
	}

	/**
	 * Published posts of the learned types, and learned or marked posts of other types (added by
	 * hand), with when they were modified, learned, checked and marked.
	 *
	 * @param list<string> $types
	 * @return list<array{id: int, modified: int, learned: int, checked: int, marked: int}>
	 */
	public function candidates( array $types ): array {
		global $wpdb;
		$keys = [ '_alpha_chat_indexed_at' => 'learned', self::CHECKED => 'checked', '_alpha_chat_needs_update' => 'marked' ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Post meta read in bulk; nothing to cache.
		$meta   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, meta_key, meta_value FROM %i WHERE meta_key IN (%s, %s, %s)',
				$wpdb->postmeta,
				'_alpha_chat_indexed_at',
				self::CHECKED,
				'_alpha_chat_needs_update'
			),
			ARRAY_A
		);
		$stamps = [];
		foreach ( is_array( $meta ) ? $meta : [] as $row ) {
			$stamps[ (int) $row['post_id'] ][ $keys[ (string) $row['meta_key'] ] ] = (int) $row['meta_value'];
		}
		$posts = [];
		if ( [] !== $types ) {
			$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bulk read; the list placeholders are generated.
			$found = $wpdb->get_results(
				$wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only generated %s placeholders are concatenated; every type is prepared.
					'SELECT ID, post_modified_gmt FROM %i WHERE post_status = %s AND post_type IN (' . $placeholders . ')',
					$wpdb->posts,
					'publish',
					...$types
				),
				ARRAY_A
			);
			foreach ( is_array( $found ) ? $found : [] as $row ) {
				$posts[ (int) $row['ID'] ] = (string) $row['post_modified_gmt'];
			}
		}
		// Posts of other types count only when they were learned or marked (added by hand).
		$chosen = array_filter( $stamps, static fn ( array $s ): bool => ( $s['learned'] ?? 0 ) > 0 || ( $s['marked'] ?? 0 ) > 0 );
		$others = array_values( array_diff( array_keys( $chosen ), array_keys( $posts ) ) );
		foreach ( array_chunk( $others, 500 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bulk read; the list placeholders are generated.
			$found = $wpdb->get_results(
				$wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only generated %d placeholders are concatenated; every ID is prepared.
					'SELECT ID, post_modified_gmt FROM %i WHERE post_status = %s AND ID IN (' . $placeholders . ')',
					$wpdb->posts,
					'publish',
					...$chunk
				),
				ARRAY_A
			);
			foreach ( is_array( $found ) ? $found : [] as $row ) {
				$posts[ (int) $row['ID'] ] = (string) $row['post_modified_gmt'];
			}
		}
		$rows = [];
		foreach ( $posts as $id => $modified ) {
			$time   = strtotime( $modified . ' UTC' );
			$rows[] = [
				'id'       => $id,
				'modified' => false === $time || '0000-00-00 00:00:00' === $modified ? 0 : $time,
				'learned'  => $stamps[ $id ]['learned'] ?? 0,
				'checked'  => $stamps[ $id ]['checked'] ?? 0,
				'marked'   => $stamps[ $id ]['marked'] ?? 0,
			];
		}
		return $rows;
	}

	/** @return array{time: int, learned: int, unchanged: int, forgotten: int, waiting: int, failed: int}|null */
	public static function last(): ?array {
		$last = get_option( self::OPTION, null );
		if ( ! is_array( $last ) || ! isset( $last['time'] ) ) {
			return null;
		}
		$result = [ 'time' => 0, 'learned' => 0, 'unchanged' => 0, 'forgotten' => 0, 'waiting' => 0, 'failed' => 0 ];
		foreach ( array_keys( $result ) as $key ) {
			$result[ $key ] = (int) ( $last[ $key ] ?? 0 );
		}
		return $result;
	}
}
