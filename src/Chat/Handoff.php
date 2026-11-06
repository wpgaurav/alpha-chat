<?php
declare(strict_types=1);

namespace AlphaChat\Chat;

use AlphaChat\Text\PlainText;

/**
 * "Talk to a person": the contact form with the conversation attached. A visitor who holds the
 * conversation's token sends its transcript and the page it started on, so whoever replies sees
 * what was already asked and answered.
 */
final class Handoff {

	public function __construct(
		private readonly ThreadRepository $threads,
		private readonly MessageRepository $messages,
	) {}

	/**
	 * The conversation, when the caller proves it is theirs: the token it was issued with, or the
	 * signed-in account it belongs to.
	 *
	 * @return array<string, mixed>|null
	 */
	public function owned( string $uuid, string $token, int $user_id = 0 ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $uuid ) ) {
			return null;
		}
		$thread = $this->threads->find_by_uuid( $uuid );
		if ( null === $thread ) {
			return null;
		}
		$owner = (int) ( $thread['user_id'] ?? 0 );
		if ( $owner > 0 || $user_id > 0 ) {
			return $owner === $user_id ? $thread : null;
		}
		$token = strtolower( $token );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return null;
		}
		return hash_equals( (string) $thread['session_hash'], hash( 'sha256', $token ) ) ? $thread : null;
	}

	/**
	 * Remembers the visitor's email on the conversation, for privacy export and erasure.
	 *
	 * @param array<string, mixed> $thread
	 */
	public function attach( array $thread, string $email ): void {
		$this->threads->set_visitor_email( (int) $thread['id'], $email );
		/**
		 * Fires when a visitor asks for a person from a conversation.
		 *
		 * @param int    $thread_id Conversation ID.
		 * @param string $email     The visitor's email address.
		 */
		do_action( 'alpha_chat_handoff', (int) $thread['id'], $email );
	}

	/**
	 * The conversation as plain text: every question and answer, then where it started.
	 *
	 * @param array<string, mixed> $thread
	 */
	public function transcript( array $thread ): string {
		$lines = [];
		foreach ( $this->messages->for_thread( (int) $thread['id'], 100 ) as $message ) {
			if ( 'user' === $message['role'] ) {
				$lines[] = '';
				$lines[] = __( 'Visitor:', 'alpha-chat' ) . ' ' . $message['content'];
			} elseif ( 'assistant' === $message['role'] ) {
				$lines[] = '';
				$lines[] = __( 'Assistant:', 'alpha-chat' ) . ' ' . PlainText::from_markdown( (string) $message['content'] );
			}
		}
		$origin = (string) ( $thread['origin_url'] ?? '' );
		if ( '' !== $origin ) {
			$lines[] = '';
			/* translators: %s: web address. */
			$lines[] = sprintf( __( 'Started on %s', 'alpha-chat' ), $origin );
		}
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}
}
