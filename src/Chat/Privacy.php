<?php
declare(strict_types=1);

namespace AlphaChat\Chat;

use AlphaChat\Database\Schema;
use AlphaChat\Scheduler\Recurring;
use AlphaChat\Settings\SettingsRepository;

/**
 * Conversations are kept for the retention period, then deleted, and visitors who gave their
 * email (the contact form, "talk to a person") are covered by WordPress's privacy export and
 * erasure tools: their contact messages and the conversations they attached.
 */
final class Privacy {

	public const PRUNE_HOOK = 'alpha_chat_prune_conversations';
	public const GROUP      = 'alpha-chat';

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MessageRepository $messages,
	) {}

	public function register(): void {
		add_action(
			self::PRUNE_HOOK,
			function (): void {
				$this->prune();
			}
		);
		Recurring::ensure( self::PRUNE_HOOK, DAY_IN_SECONDS );
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'exporters' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'erasers' ] );
	}

	/**
	 * Deletes conversations not touched within the retention period, 200 at a time. Returns how
	 * many were deleted.
	 */
	public function prune(): int {
		global $wpdb;
		$days = (int) $this->settings->get( 'retention_days', 180 );
		if ( $days <= 0 || ! Schema::ready() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Retention.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE updated_at < %s LIMIT 200',
				Schema::threads_table(),
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			)
		);
		foreach ( $ids as $id ) {
			self::delete_thread( (int) $id );
		}
		return count( $ids );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function exporters( array $exporters ): array {
		$exporters['alpha-chat'] = [
			'exporter_friendly_name' => __( 'Alpha Chat conversations and messages', 'alpha-chat' ),
			'callback'               => [ $this, 'export' ],
		];
		return $exporters;
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function erasers( array $erasers ): array {
		$erasers['alpha-chat'] = [
			'eraser_friendly_name' => __( 'Alpha Chat conversations and messages', 'alpha-chat' ),
			'callback'             => [ $this, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		unset( $page );
		$data  = [];
		$group = __( 'Alpha Chat', 'alpha-chat' );
		foreach ( self::contacts( $email ) as $contact ) {
			$data[] = [
				'group_id'    => 'alpha-chat',
				'group_label' => $group,
				'item_id'     => 'alpha-chat-contact-' . $contact['id'],
				'data'        => [
					[
						'name'  => __( 'Sent', 'alpha-chat' ),
						'value' => (string) $contact['created_at'],
					],
					[
						'name'  => __( 'Name', 'alpha-chat' ),
						'value' => (string) $contact['name'],
					],
					[
						'name'  => __( 'Message', 'alpha-chat' ),
						'value' => (string) $contact['message'],
					],
				],
			];
		}
		foreach ( self::threads( $email ) as $thread ) {
			$text = '';
			foreach ( $this->messages->for_thread( (int) $thread['id'], 200 ) as $message ) {
				$text .= $message['role'] . ': ' . $message['content'] . "\n";
			}
			$data[] = [
				'group_id'    => 'alpha-chat',
				'group_label' => $group,
				'item_id'     => 'alpha-chat-thread-' . $thread['uuid'],
				'data'        => [
					[
						'name'  => __( 'Started', 'alpha-chat' ),
						'value' => (string) $thread['created_at'],
					],
					[
						'name'  => __( 'Conversation', 'alpha-chat' ),
						'value' => $text,
					],
				],
			];
		}
		return [
			'data' => $data,
			'done' => true,
		];
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		unset( $page );
		global $wpdb;
		$removed = false;
		foreach ( self::threads( $email ) as $thread ) {
			self::delete_thread( (int) $thread['id'] );
			$removed = true;
		}
		if ( is_email( $email ) && Schema::ready() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Privacy erasure.
			$removed = (bool) $wpdb->delete( Schema::contacts_table(), [ 'email' => $email ], [ '%s' ] ) || $removed;
		}
		return [
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}

	private static function delete_thread( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables.
		$wpdb->delete( Schema::messages_table(), [ 'thread_id' => $id ], [ '%d' ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables.
		$wpdb->delete( Schema::threads_table(), [ 'id' => $id ], [ '%d' ] );
	}

	/** @return list<array<string, mixed>> Conversations a visitor attached when contacting the site. */
	private static function threads( string $email ): array {
		global $wpdb;
		if ( ! Schema::ready() || ! is_email( $email ) ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Privacy tools.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, uuid, created_at FROM %i WHERE visitor_email = %s LIMIT 500', Schema::threads_table(), $email ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/** @return list<array<string, mixed>> Contact messages sent from this email address. */
	private static function contacts( string $email ): array {
		global $wpdb;
		if ( ! Schema::ready() || ! is_email( $email ) ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Privacy tools.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, message, created_at FROM %i WHERE email = %s LIMIT 500', Schema::contacts_table(), $email ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : [];
	}
}
