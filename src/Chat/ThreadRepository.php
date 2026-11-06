<?php

declare(strict_types=1);

namespace AlphaChat\Chat;

use AlphaChat\Database\Schema;

final class ThreadRepository {

	/** @return array<string, mixed>|null */
	public function find_by_uuid( string $uuid ): ?array {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . esc_sql( Schema::threads_table() ) . ' WHERE uuid = %s',
				$uuid
			),
			ARRAY_A
		);
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/** @return array<string, mixed>|null */
	public function find_by_id( int $id ): ?array {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . esc_sql( Schema::threads_table() ) . ' WHERE id = %d',
				$id
			),
			ARRAY_A
		);
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Set a thread's title.
	 *
	 * @param bool $generated Whether this came from the model, which marks the
	 *                        thread as named so it is not renamed again.
	 */
	public function set_title( int $thread_id, string $title, bool $generated = false ): void {
		global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->update(
			Schema::threads_table(),
			[
				'title'           => mb_substr( $title, 0, 255 ),
				'title_generated' => $generated ? 1 : 0,
				'updated_at'      => current_time( 'mysql', true ),
			],
			[ 'id' => $thread_id ],
			[ '%s', '%d', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Recount a thread's messages from the messages table.
	 *
	 * The counter used to be incremented only on a successful reply, so a failed
	 * provider call left a thread reporting zero messages while its rows existed.
	 */
	public function sync_message_count( int $thread_id ): void {
		global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . esc_sql( Schema::threads_table() ) . ' t
				 SET t.message_count = (
					SELECT COUNT(*) FROM ' . esc_sql( Schema::messages_table() ) . ' m WHERE m.thread_id = t.id
				 )
				 WHERE t.id = %d',
				$thread_id
			)
		);
	}

	/** @return array<string, mixed> */
	public function create( string $session_hash, ?int $user_id = null, string $origin_url = '' ): array {
		global $wpdb;
		$uuid = wp_generate_uuid4();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->insert(
			Schema::threads_table(),
			[
				'uuid'         => $uuid,
				'user_id'      => $user_id,
				'session_hash' => $session_hash,
				'title'        => '',
				'origin_url'   => $origin_url,
			],
			[ '%s', '%d', '%s', '%s', '%s' ]
		);
		return $this->find_by_uuid( $uuid ) ?? [];
	}

	/**
	 * @param int         $added_messages Deprecated. Counts are now derived with
	 *                                    sync_message_count() so they stay correct
	 *                                    when a request fails part-way.
	 */
	public function touch( int $thread_id, int $added_messages = 0, ?string $title = null ): void {
		global $wpdb;
		$updates = [ 'updated_at' => current_time( 'mysql', true ) ];
		$format  = [ '%s' ];

		if ( $added_messages > 0 ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . esc_sql( Schema::threads_table() ) . ' SET message_count = message_count + %d WHERE id = %d',
					$added_messages,
					$thread_id
				)
			);
		}

		if ( null !== $title ) {
			$updates['title'] = $title;
			$format[]         = '%s';
		}

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->update( Schema::threads_table(), $updates, [ 'id' => $thread_id ], $format, [ '%d' ] );
	}

	/** Records the email a visitor gave when they asked for a person, for privacy export and erasure. */
	public function set_visitor_email( int $thread_id, string $email ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->update( Schema::threads_table(), [ 'visitor_email' => $email ], [ 'id' => $thread_id ], [ '%s' ], [ '%d' ] );
	}

	public function delete( int $thread_id ): void {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->delete( Schema::messages_table(), [ 'thread_id' => $thread_id ], [ '%d' ] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->delete( Schema::threads_table(), [ 'id' => $thread_id ], [ '%d' ] );
	}

	/** @return list<array<string, mixed>> */
	public function list( int $per_page = 20, int $page = 1 ): array {
		global $wpdb;
		$offset = max( 0, ( $page - 1 ) * $per_page );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . esc_sql( Schema::threads_table() ) . ' ORDER BY updated_at DESC LIMIT %d OFFSET %d',
				$per_page,
				$offset
			),
			ARRAY_A
		);
		$output = [];
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$output[] = self::hydrate( $row );
			}
		}
		return $output;
	}

	public function total(): int {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . esc_sql( Schema::threads_table() ) );
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		return [
			'id'              => (int) $row['id'],
			'uuid'            => (string) $row['uuid'],
			'user_id'         => null === $row['user_id'] ? null : (int) $row['user_id'],
			'session_hash'    => (string) $row['session_hash'],
			'visitor_email'   => (string) ( $row['visitor_email'] ?? '' ),
			'title'           => (string) $row['title'],
			'title_generated' => ! empty( $row['title_generated'] ),
			'origin_url'      => (string) ( $row['origin_url'] ?? '' ),
			'message_count'   => (int) $row['message_count'],
			'created_at'      => (string) $row['created_at'],
			'updated_at'      => (string) $row['updated_at'],
		];
	}
}
