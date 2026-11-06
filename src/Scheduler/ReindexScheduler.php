<?php
declare(strict_types=1);

namespace AlphaChat\Scheduler;

use AlphaChat\KnowledgeBase\Indexer;
use AlphaChat\Support\Mutex;

/**
 * Indexing runs in the background on Action Scheduler, never while someone saves a post or waits
 * for a reply. Bulk reindexing is split into batches of five posts, a few seconds apart.
 */
final class ReindexScheduler {

	public const SINGLE_HOOK   = 'alpha_chat_index_post';
	public const BULK_HOOK     = 'alpha_chat_bulk_index';
	public const PRODUCTS_HOOK = 'alpha_chat_refresh_products';
	public const GROUP         = Recurring::GROUP;
	/** 1: learn every learned post again (an upgrade changed passages); 2: those the search model lacks. */
	public const RELEARN_OPTION = 'alpha_chat_relearn';
	public const BATCH          = 5;
	/** Held while a pending relearn is queued. */
	public const RELEARN_LOCK = 'alpha_chat_relearn_lock';

	public function __construct( private readonly Indexer $indexer ) {}

	public function register(): void {
		add_action( self::SINGLE_HOOK, [ $this, 'run_single' ], 10, 1 );
		add_action( self::BULK_HOOK, [ $this, 'run_bulk' ], 10, 2 );
		// A post another run was learning is learned again once that run is done.
		add_action(
			'alpha_chat_post_index_busy',
			function ( $post_id ): void {
				$this->queue_index( (int) $post_id, 60 );
			}
		);
	}

	public function queue_index( int $post_id, int $delay = 0 ): void {
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::SINGLE_HOOK, [ $post_id ], self::GROUP ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) && 0 === $delay ) {
			as_enqueue_async_action( self::SINGLE_HOOK, [ $post_id ], self::GROUP );
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::SINGLE_HOOK, [ $post_id ], self::GROUP );
			return;
		}
		if ( false === wp_next_scheduled( self::SINGLE_HOOK, [ $post_id ] ) ) {
			wp_schedule_single_event( time() + $delay, self::SINGLE_HOOK, [ $post_id ] );
		}
	}

	/** Queues every published post of a type and returns how many were queued. */
	public function queue_all( string $post_type = 'post' ): int {
		/**
		 * Filter the ceiling on posts queued by a single reindex request.
		 *
		 * An unbounded query loaded every published id into memory at once, which
		 * is a timeout on a large site. Run the action again to queue the rest.
		 *
		 * @param int    $max       Maximum posts per request.
		 * @param string $post_type Post type being queued.
		 */
		$max = (int) apply_filters( 'alpha_chat_max_queued_posts', 5000, $post_type );

		$ids = get_posts(
			[
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'posts_per_page'         => max( 1, $max ),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		return $this->queue_batches( array_values( array_map( 'intval', $ids ) ), $post_type );
	}

	/**
	 * Queues posts in batches of five, a few seconds apart, and returns how many were queued.
	 *
	 * @param list<int> $post_ids
	 */
	public function queue_sources( array $post_ids ): int {
		return $this->queue_batches( array_values( array_unique( array_map( 'intval', $post_ids ) ) ), '' );
	}

	/**
	 * Queues the posts to learn again so search can move on: every learned post after an
	 * upgrade that changes passages ($all), otherwise those the chosen search model lacks.
	 */
	public function queue_relearn( bool $all = false ): int {
		// A new relearn replaces one still waiting, so it is never queued twice.
		$this->clear_type( '' );
		return $this->queue_sources( $this->indexer->posts_to_relearn( $all ) );
	}

	/**
	 * Asks for the posts to be learned again: now while Chat is on, otherwise once it is.
	 * A pending request for every post is never narrowed.
	 */
	public function request_relearn( bool $all, bool $enabled ): int {
		$pending = (int) get_option( self::RELEARN_OPTION, 0 );
		if ( $enabled ) {
			update_option( self::RELEARN_OPTION, 0, true );
			return $this->queue_relearn( $all || 1 === $pending );
		}
		if ( 1 !== $pending ) {
			update_option( self::RELEARN_OPTION, $all ? 1 : 2, true );
		}
		return 0;
	}

	/** On every load: queues a relearn that waited for Chat to be on. The option is autoloaded. */
	public function maybe_relearn( bool $enabled ): void {
		$pending = (int) get_option( self::RELEARN_OPTION, 0 );
		if ( 0 === $pending || ! $enabled ) {
			return;
		}
		// Every request that loaded the option before it was cleared would queue the relearn
		// again: on a busy site, right after an update, that was 16 copies. One request takes
		// the lock and re-reads the option from the database; the rest back off.
		if ( ! Mutex::claim( self::RELEARN_LOCK ) ) {
			return;
		}
		try {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::RELEARN_OPTION, 'options' );
			$pending = (int) get_option( self::RELEARN_OPTION, 0 );
			if ( 0 === $pending ) {
				return;
			}
			update_option( self::RELEARN_OPTION, 0, true );
			$this->queue_relearn( 1 === $pending );
		} finally {
			Mutex::release( self::RELEARN_LOCK );
		}
	}

	/** Unschedules the bulk jobs queued for a post type ('' for relearn batches). @return int Jobs removed. */
	public function clear_type( string $post_type ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_action' ) ) {
			return 0;
		}
		$removed = 0;
		$offset  = 0;
		do {
			$actions = as_get_scheduled_actions(
				[
					'hook'     => self::BULK_HOOK,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 500,
					'offset'   => $offset,
					'orderby'  => 'action_id',
				]
			);
			$kept    = 0;
			foreach ( $actions as $action ) {
				$args = $action instanceof \ActionScheduler_Action ? array_values( $action->get_args() ) : [];
				if ( ( $args[1] ?? '' ) === $post_type ) {
					as_unschedule_action( self::BULK_HOOK, $args, self::GROUP );
					++$removed;
				} else {
					++$kept;
				}
			}
			// Unscheduled actions leave the pending list; the ones kept stay ahead of the next page.
			$offset += $kept;
			$read    = count( $actions );
		} while ( 500 === $read );
		return $removed;
	}

	/**
	 * @return array{pending: int, in_progress: int, complete: int, failed: int}
	 */
	public function queue_counts(): array {
		global $wpdb;

		$groups_table  = $wpdb->prefix . 'actionscheduler_groups';
		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$empty         = [
			'pending'     => 0,
			'in_progress' => 0,
			'complete'    => 0,
			'failed'      => 0,
		];

		// Remember the prior state so we restore it instead of forcing it off.
		$was_suppressing = $wpdb->suppress_errors( true );
		$show_errors     = $wpdb->hide_errors();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_table = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$wpdb->esc_like( $groups_table )
			)
		);
		if ( ! $has_table ) {
			self::restore_error_state( $show_errors, $was_suppressing );
			return $empty;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$group_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT group_id FROM ' . esc_sql( $groups_table ) . ' WHERE slug = %s',
				self::GROUP
			)
		);
		if ( ! $group_id || '' !== (string) $wpdb->last_error ) {
			self::restore_error_state( $show_errors, $was_suppressing );
			return $empty;
		}

		// Only indexing jobs: the group also holds the recurring checks and summaries.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS c FROM ' . esc_sql( $actions_table ) . ' WHERE group_id = %d AND hook IN (%s, %s) GROUP BY status',
				(int) $group_id,
				self::SINGLE_HOOK,
				self::BULK_HOOK
			),
			ARRAY_A
		);
		self::restore_error_state( $show_errors, $was_suppressing );
		if ( ! is_array( $rows ) ) {
			return $empty;
		}

		$out = $empty;
		foreach ( (array) $rows as $row ) {
			$status = str_replace( '-', '_', (string) ( $row['status'] ?? '' ) );
			if ( isset( $out[ $status ] ) ) {
				$out[ $status ] = (int) $row['c'];
			}
		}

		return $out;
	}

	private static function restore_error_state( bool $show_errors, bool $was_suppressing ): void {
		global $wpdb;

		$wpdb->suppress_errors( $was_suppressing );
		if ( $show_errors ) {
			$wpdb->show_errors();
		}
	}

	public function run_single( int $post_id ): void {
		$this->indexer->index_post( $post_id );
		$this->indexer->switch_search_if_ready();
	}

	/**
	 * @param list<int> $post_ids
	 */
	public function run_bulk( array $post_ids, string $post_type = '' ): void {
		unset( $post_type );
		foreach ( $post_ids as $id ) {
			$this->indexer->index_post( (int) $id );
		}
		$this->indexer->switch_search_if_ready();
	}

	/**
	 * @param list<int> $ids
	 */
	private function queue_batches( array $ids, string $post_type ): int {
		$count = 0;
		foreach ( array_chunk( $ids, self::BATCH ) as $index => $batch ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $index * 5, self::BULK_HOOK, [ $batch, $post_type ], self::GROUP );
			} else {
				wp_schedule_single_event( time() + $index * 5, self::BULK_HOOK, [ $batch, $post_type ] );
			}
			$count += count( $batch );
		}
		return $count;
	}
}
