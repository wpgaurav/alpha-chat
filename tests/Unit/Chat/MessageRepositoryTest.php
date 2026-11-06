<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Chat\MessageRepository;

/** A long conversation replays its latest turns, oldest first; titles read its opening. */
final class MessageRepositoryTest extends ChatStorageTestCase {

	private MessageRepository $messages;

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		WordPressDoubles::register();
		Functions\when( 'current_time' )->justReturn( '2026-10-23 00:00:00' );
		$this->db->pdo->exec(
			'CREATE TABLE wp_alpha_chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER NOT NULL, role TEXT NOT NULL, '
			. 'content TEXT NOT NULL, token_count INTEGER NOT NULL DEFAULT 0, metadata TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)'
		);
		$this->messages = new MessageRepository();
	}

	public function test_for_thread_returns_the_latest_messages_in_order(): void {
		for ( $turn = 1; $turn <= 10; $turn++ ) {
			$this->messages->append( 1, 'user', 'Question ' . $turn );
			$this->messages->append( 1, 'assistant', 'Answer ' . $turn );
		}
		$this->messages->append( 2, 'user', 'Another conversation' );

		$history = $this->messages->for_thread( 1, 4 );

		$this->assertSame( [ 'Question 9', 'Answer 9', 'Question 10', 'Answer 10' ], array_column( $history, 'content' ) );
	}

	public function test_for_thread_returns_every_message_of_a_short_conversation(): void {
		$this->messages->append( 1, 'user', 'Hi', 0, [ 'page' => 'x' ] );
		$this->messages->append( 1, 'assistant', 'Hello' );

		$history = $this->messages->for_thread( 1, 12 );

		$this->assertSame( [ 'Hi', 'Hello' ], array_column( $history, 'content' ) );
		$this->assertSame( [ 'page' => 'x' ], $history[0]['metadata'] );
	}

	public function test_first_in_thread_returns_the_opening_messages(): void {
		for ( $turn = 1; $turn <= 5; $turn++ ) {
			$this->messages->append( 1, 'user', 'Question ' . $turn );
			$this->messages->append( 1, 'assistant', 'Answer ' . $turn );
		}

		$this->assertSame( [ 'Question 1', 'Answer 1' ], array_column( $this->messages->first_in_thread( 1, 2 ), 'content' ) );
	}
}
