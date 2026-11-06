<?php

declare(strict_types=1);

namespace AlphaChat\Chat;

use AlphaChat\Database\Schema;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Providers\ReasoningMap;
use AlphaChat\Scheduler\Recurring;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Logger;

/**
 * Questions Chat could not answer: those it found nothing to learn from. They are read from the
 * conversations themselves, so they follow Chat's retention and privacy erasure. With summaries on
 * (Alpha Chat → Settings → Insights), a model groups the last 30 days of them into topics once a
 * day, each with a page to write.
 */
final class Gaps {

	public const HOOK   = 'alpha_chat_summarize_gaps';
	public const OPTION = 'alpha_chat_gaps';
	public const DAYS   = 30;
	/** Questions a summary reads at most, newest first. */
	private const LIMIT  = 200;
	private const TOPICS = 8;

	public function __construct(
		private readonly ProviderFactory $providers,
		private readonly SettingsRepository $settings,
		private readonly Logger $logger,
	) {}

	public function register(): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->run();
			}
		);
		// Turned off, the scheduled run does nothing; turning it off in Settings also unschedules it.
		// Read on init: settings defaults are translated, and translations load on init.
		add_action(
			'init',
			function (): void {
				if ( (bool) $this->settings->get( 'gap_summaries', false ) ) {
					Recurring::ensure( self::HOOK, DAY_IN_SECONDS );
				}
			},
			20
		);
	}

	/** The daily summary, while summaries are on. */
	public function run(): void {
		if ( (bool) $this->settings->get( 'gap_summaries', false ) ) {
			$this->summarize();
		}
	}

	/**
	 * Visitor questions whose answer had no passage behind it, newest first.
	 *
	 * @return list<array{question:string, thread:string, at:string}>
	 */
	public static function questions( int $days = self::DAYS, int $limit = self::LIMIT ): array {
		global $wpdb;
		if ( ! Schema::ready() ) {
			return [];
		}
		$messages = Schema::messages_table();
		// An answer with nothing retrieved is stored with an empty "retrieved" list; its question is the visitor message just before it.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Report query, bounded by date and limit.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.content AS question, t.uuid AS thread, a.created_at AS at FROM %i a'
				. ' JOIN %i u ON u.id = (SELECT MAX(m.id) FROM %i m WHERE m.thread_id = a.thread_id AND m.id < a.id AND m.role = %s)'
				. ' JOIN %i t ON t.id = a.thread_id'
				. ' WHERE a.role = %s AND a.created_at >= %s AND a.metadata LIKE %s ORDER BY a.id DESC LIMIT %d',
				$messages,
				$messages,
				$messages,
				'user',
				Schema::threads_table(),
				'assistant',
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
				'%' . $wpdb->esc_like( '"retrieved":[]' ) . '%',
				$limit,
			),
			ARRAY_A
		);
		return array_values(
			array_map(
				static fn ( array $row ): array => [
					'question' => (string) $row['question'],
					'thread'   => (string) $row['thread'],
					'at'       => (string) $row['at'],
				],
				is_array( $rows ) ? $rows : []
			)
		);
	}

	/**
	 * The latest summary: when it was written, how many questions it read, and its topics, or the
	 * reason it could not be written.
	 *
	 * @return array{at:int, questions:int, model:string, topics:list<array{topic:string, count:int, summary:string, doc:string, examples:list<string>}>, error:string}|null
	 */
	public static function latest(): ?array {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) || ! isset( $saved['at'] ) ) {
			return null;
		}
		return [
			'at'        => (int) $saved['at'],
			'questions' => (int) ( $saved['questions'] ?? 0 ),
			'model'     => (string) ( $saved['model'] ?? '' ),
			'topics'    => self::topics( [ 'topics' => $saved['topics'] ?? [] ] ),
			'error'     => (string) ( $saved['error'] ?? '' ),
		];
	}

	/** Writes a new summary now. Returns false, with the reason saved, when it could not. */
	public function summarize(): bool {
		$questions = self::questions();
		$task      = $this->providers->task( Tasks::GAPS ) ?? [ 'provider' => 'openai', 'model' => '', 'reasoning' => 'low' ];
		$result    = [ 'at' => time(), 'questions' => count( $questions ), 'model' => $task['model'], 'topics' => [], 'error' => '' ];
		if ( [] === $questions ) {
			update_option( self::OPTION, $result, false );
			return true;
		}
		if ( Budget::exhausted( (int) $this->settings->get( 'daily_token_budget', 0 ) ) ) {
			update_option( self::OPTION, [ 'error' => __( 'Today\'s token budget is spent. The summary runs again tomorrow.', 'alpha-chat' ) ] + $result, false );
			return false;
		}
		$list = '';
		foreach ( $questions as $i => $question ) {
			$list .= ( $i + 1 ) . '. ' . mb_substr( (string) preg_replace( '/\s+/u', ' ', trim( $question['question'] ) ), 0, 300 ) . "\n";
		}
		$prompt = [
			[
				'role'    => 'system',
				'content' => 'You help a support team find what is missing from their documentation. You get questions visitors asked a support chat that the documentation could not answer. '
					. 'Group them into at most ' . self::TOPICS . ' topics, the most asked first. Leave out greetings, tests, spam and questions unrelated to the product. '
					. 'Reply with JSON only, no prose and no code fence, in this shape: {"topics":[{"topic":"a short name","count":3,"summary":"one sentence on what visitors want to know","doc":"the title of a doc that would answer them","examples":["up to three of the questions, copied exactly"]}]}. '
					. 'count is how many of the questions belong to the topic. Write in the language most of the questions use.',
			],
			[ 'role' => 'user', 'content' => "Questions from the last " . self::DAYS . " days:\n\n" . $list ],
		];
		try {
			$completion = $this->providers->llm( Tasks::GAPS )->complete(
				$prompt,
				[
					'max_tokens'       => 1600 + ReasoningMap::headroom( $task['provider'], $task['reasoning'], $task['model'] ),
					'temperature'      => 0.2,
					'reasoning_effort' => $task['reasoning'],
				]
			);
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Unanswered question summary failed', [ 'error' => $e->getMessage() ] );
			update_option( self::OPTION, [ 'error' => $e->getMessage() ] + $result, false );
			return false;
		}
		$usage = is_array( $completion['usage'] ?? null ) ? $completion['usage'] : [];
		Budget::add( [] !== $usage ? $usage : [ 'total_tokens' => (int) ceil( ( mb_strlen( $prompt[0]['content'] . $list ) + mb_strlen( $completion['content'] ) ) / 4 ) ] );
		$topics = self::topics( self::decode( $completion['content'] ) );
		if ( [] === $topics ) {
			update_option( self::OPTION, [ 'error' => __( 'The model did not return topics. Try again, or choose another model.', 'alpha-chat' ) ] + $result, false );
			return false;
		}
		update_option( self::OPTION, [ 'topics' => $topics ] + $result, false );
		return true;
	}

	/** @return array<string, mixed> The JSON object in a reply, even when wrapped in a code fence or a sentence. */
	public static function decode( string $reply ): array {
		$start = strpos( $reply, '{' );
		$end   = strrpos( $reply, '}' );
		if ( false === $start || false === $end || $end < $start ) {
			return [];
		}
		$data = json_decode( substr( $reply, $start, $end - $start + 1 ), true );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * Topics as stored and shown: known fields only, plain text, within length limits.
	 *
	 * @param array<string, mixed> $data
	 * @return list<array{topic:string, count:int, summary:string, doc:string, examples:list<string>}>
	 */
	public static function topics( array $data ): array {
		$out  = [];
		$text = static fn ( mixed $value, int $length ): string => is_scalar( $value ) ? mb_substr( sanitize_text_field( (string) $value ), 0, $length ) : '';
		foreach ( is_array( $data['topics'] ?? null ) ? $data['topics'] : [] as $topic ) {
			if ( ! is_array( $topic ) || $text( $topic['topic'] ?? '', 120 ) === '' ) {
				continue;
			}
			$examples = array_values( array_filter( array_map( static fn ( mixed $example ): string => $text( $example, 300 ), is_array( $topic['examples'] ?? null ) ? array_slice( $topic['examples'], 0, 3 ) : [] ) ) );
			$out[]    = [
				'topic'    => $text( $topic['topic'], 120 ),
				'count'    => max( 0, (int) ( $topic['count'] ?? 0 ) ),
				'summary'  => $text( $topic['summary'] ?? '', 300 ),
				'doc'      => $text( $topic['doc'] ?? '', 160 ),
				'examples' => $examples,
			];
			if ( count( $out ) === self::TOPICS ) {
				break;
			}
		}
		return $out;
	}
}
