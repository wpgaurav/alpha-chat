<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Chat\Handoff;
use AlphaChat\Chat\MessageRepository;
use AlphaChat\Chat\ThreadRepository;
use AlphaChat\REST\ChatController;
use Brain\Monkey\Functions;

/** "Talk to a person" sends a conversation only to someone who proves it is theirs. */
final class HandoffTest extends ChatStorageTestCase {

	private const UUID = '0b3c6a1e-1111-4222-8333-944455556666';

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		WordPressDoubles::register();
		Functions\when( 'current_time' )->justReturn( '2026-11-06 00:00:00' );
		Functions\when( 'esc_sql' )->returnArg( 1 );
		$this->db->pdo->exec( 'CREATE TABLE wp_alpha_chat_threads (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL, user_id INTEGER NULL, session_hash TEXT NOT NULL DEFAULT \'\', visitor_email TEXT NOT NULL DEFAULT \'\', title TEXT NOT NULL DEFAULT \'\', title_generated INTEGER NOT NULL DEFAULT 0, origin_url TEXT NOT NULL DEFAULT \'\', message_count INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)' );
		$this->db->pdo->exec( 'CREATE TABLE wp_alpha_chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER NOT NULL, role TEXT NOT NULL, content TEXT NOT NULL, token_count INTEGER NOT NULL DEFAULT 0, metadata TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)' );
	}

	/**
	 * @param array<string, mixed>|null                  $thread
	 * @param list<array{role: string, content: string}> $messages
	 */
	private function handoff( ?array $thread, array $messages = [] ): Handoff {
		if ( null !== $thread ) {
			$this->db->insert(
				'wp_alpha_chat_threads',
				[
					'id'           => $thread['id'],
					'uuid'         => $thread['uuid'],
					'user_id'      => $thread['user_id'],
					'session_hash' => $thread['session_hash'],
				]
			);
		}
		$store = new MessageRepository();
		foreach ( $messages as $message ) {
			$store->append( 3, $message['role'], $message['content'] );
		}
		return new Handoff( new ThreadRepository(), $store );
	}

	public function test_the_token_the_conversation_was_issued_with_proves_it(): void {
		$token  = str_repeat( 'ab', 32 );
		$thread = [ 'id' => 3, 'uuid' => self::UUID, 'user_id' => null, 'session_hash' => hash( 'sha256', $token ) ];

		$handoff = $this->handoff( $thread );

		$this->assertSame( 3, $handoff->owned( self::UUID, $token )['id'] ?? null );
		$this->assertNull( $handoff->owned( self::UUID, str_repeat( 'cd', 32 ) ), 'Another token.' );
		$this->assertNull( $handoff->owned( self::UUID, '' ), 'No token.' );
		$this->assertNull( $handoff->owned( 'not-a-uuid', $token ) );
	}

	public function test_a_signed_in_visitors_conversation_belongs_to_their_account(): void {
		$thread = [ 'id' => 3, 'uuid' => self::UUID, 'user_id' => 7, 'session_hash' => '' ];

		$handoff = $this->handoff( $thread );

		$this->assertSame( 3, $handoff->owned( self::UUID, '', 7 )['id'] ?? null );
		$this->assertNull( $handoff->owned( self::UUID, '', 8 ) );
		$this->assertNull( $handoff->owned( self::UUID, str_repeat( 'ab', 32 ) ), 'A token never opens an account\'s conversation.' );
	}

	public function test_transcript_is_plain_text_with_where_it_started(): void {
		$thread = [ 'id' => 3, 'origin_url' => 'https://example.com/pricing/' ];

		$text = $this->handoff(
			null,
			[
				[ 'role' => 'user', 'content' => 'Do you offer refunds?' ],
				[ 'role' => 'assistant', 'content' => 'Yes, **within 30 days**. See [the policy](https://example.com/refunds/).' ],
				[ 'role' => 'system', 'content' => 'never shown' ],
			]
		)->transcript( $thread );

		$this->assertSame(
			"Visitor: Do you offer refunds?\n\nAssistant: Yes, within 30 days. See the policy (https://example.com/refunds/).\n\nStarted on https://example.com/pricing/",
			$text
		);
	}

	public function test_a_request_without_a_valid_token_starts_a_new_conversation_with_a_new_token(): void {
		$token = str_repeat( 'ab', 32 );
		$this->assertSame( [ self::UUID, $token ], ChatController::identity( self::UUID, strtoupper( $token ) ) );

		[ $uuid, $fresh ] = ChatController::identity( self::UUID, 'short' );
		$this->assertNull( $uuid );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $fresh );

		[ $uuid ] = ChatController::identity( '', $token );
		$this->assertNull( $uuid, 'A token alone does not pick a conversation.' );
	}
}
