<?php

declare(strict_types=1);

namespace AlphaChat\Providers\Anthropic;

use AlphaChat\Http\HttpClient;
use AlphaChat\Http\HttpException;
use AlphaChat\Providers\Contracts\LLMProvider;
use AlphaChat\Providers\ReasoningMap;

final class AnthropicChat implements LLMProvider {

	private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
	private const VERSION  = '2023-06-01';

	public function __construct(
		private readonly HttpClient $http,
		private readonly string $api_key,
		private readonly string $model = 'claude-haiku-4-5-20251001',
	) {
	}

	public function id(): string {
		return 'anthropic';
	}

	/**
	 * @param list<array{role: string, content: string}> $messages
	 * @param array<string, mixed>                       $options
	 *
	 * @return array{content: string, usage?: array<string, int>}
	 */
	public function complete( array $messages, array $options = [] ): array {
		$payload = $this->build_payload( $messages, $options );

		$response = $this->http->post_json(
			self::ENDPOINT,
			[
				'x-api-key'         => $this->api_key,
				'anthropic-version' => self::VERSION,
			],
			$payload
		);

		$content_parts = $response['content'] ?? [];
		$content       = '';
		foreach ( $content_parts as $part ) {
			if ( is_array( $part ) && 'text' === ( $part['type'] ?? '' ) ) {
				$content .= (string) ( $part['text'] ?? '' );
			}
		}

		$result = [ 'content' => $content ];

		if ( isset( $response['usage'] ) && is_array( $response['usage'] ) ) {
			$input           = (int) ( $response['usage']['input_tokens'] ?? 0 ) + (int) ( $response['usage']['cache_read_input_tokens'] ?? 0 ) + (int) ( $response['usage']['cache_creation_input_tokens'] ?? 0 );
			$output          = (int) ( $response['usage']['output_tokens'] ?? 0 );
			$result['usage'] = [
				'prompt_tokens'     => $input,
				'completion_tokens' => $output,
				'total_tokens'      => $input + $output,
			];
		}

		return $result;
	}

	/**
	 * @param list<array{role: string, content: string}> $messages
	 * @param array<string, mixed>                       $options
	 * @param callable(string): void                     $on_delta
	 *
	 * @return array{content: string, usage?: array<string, int>}
	 */
	public function stream( array $messages, array $options, callable $on_delta ): array {
		if ( ! $this->http->can_stream() ) {
			$result = $this->complete( $messages, $options );
			if ( '' !== $result['content'] ) {
				$on_delta( $result['content'] );
			}
			return $result;
		}

		$payload           = $this->build_payload( $messages, $options );
		$payload['stream'] = true;

		$content = '';
		$usage   = null;
		$event   = '';
		$failure = '';

		$this->http->post_sse(
			self::ENDPOINT,
			[
				'x-api-key'         => $this->api_key,
				'anthropic-version' => self::VERSION,
			],
			$payload,
			function ( string $line ) use ( &$content, &$usage, &$event, &$failure, $on_delta ): void {
				$parsed = self::parse_sse_line( $line, $event );
				if ( isset( $parsed['event'] ) ) {
					$event = $parsed['event'];
				}
				if ( isset( $parsed['error'] ) ) {
					$failure = $parsed['error'];
				}
				if ( isset( $parsed['delta'] ) && '' !== $parsed['delta'] ) {
					$content .= $parsed['delta'];
					$on_delta( $parsed['delta'] );
				}
				if ( isset( $parsed['usage'] ) ) {
					// message_start carries the input tokens; message_delta the running output total.
					$input  = max( (int) ( $usage['prompt_tokens'] ?? 0 ), $parsed['usage']['prompt_tokens'] );
					$output = max( (int) ( $usage['completion_tokens'] ?? 0 ), $parsed['usage']['completion_tokens'] );
					$usage  = [ 'prompt_tokens' => $input, 'completion_tokens' => $output, 'total_tokens' => $input + $output ];
				}
			}
		);

		// An error event (an overloaded model, say) can end a stream that started with HTTP 200; what
		// arrived before it is a cut-off answer, not the answer.
		if ( '' !== $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not rendered as HTML.
			throw new HttpException( $failure, 0 );
		}

		$result = [ 'content' => $content ];
		if ( is_array( $usage ) ) {
			$result['usage'] = $usage;
		}

		return $result;
	}

	/**
	 * @return array{event?: string, delta?: string, usage?: array<string, int>, error?: string}
	 */
	public static function parse_sse_line( string $line, string $current_event = '' ): array {
		$line = rtrim( $line, "\r" );
		if ( str_starts_with( $line, 'event:' ) ) {
			return [ 'event' => trim( substr( $line, 6 ) ) ];
		}
		if ( ! str_starts_with( $line, 'data:' ) ) {
			return [];
		}

		$decoded = json_decode( trim( substr( $line, 5 ) ), true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		$type = (string) ( $decoded['type'] ?? $current_event );
		$out  = [];

		if ( 'error' === $type ) {
			$message      = $decoded['error']['message'] ?? '';
			$out['error'] = is_string( $message ) && '' !== $message ? $message : 'The provider stopped the answer with an error.';
			return $out;
		}

		if ( 'content_block_delta' === $type ) {
			$text = $decoded['delta']['text'] ?? '';
			if ( is_string( $text ) && '' !== $text ) {
				$out['delta'] = $text;
			}
		}

		$usage = match ( $type ) {
			'message_start' => $decoded['message']['usage'] ?? null,
			'message_delta' => $decoded['usage'] ?? null,
			default => null,
		};
		if ( is_array( $usage ) ) {
			$input        = (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_read_input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
			$output       = (int) ( $usage['output_tokens'] ?? 0 );
			$out['usage'] = [
				'prompt_tokens'     => $input,
				'completion_tokens' => $output,
				'total_tokens'      => $input + $output,
			];
		}

		return $out;
	}

	/**
	 * @param list<array{role: string, content: string}> $messages
	 * @param array<string, mixed>                       $options
	 *
	 * @return array<string, mixed>
	 */
	private function build_payload( array $messages, array $options ): array {
		$system   = '';
		$filtered = [];
		foreach ( $messages as $message ) {
			if ( 'system' === $message['role'] ) {
				$system = '' === $system ? $message['content'] : $system . "\n\n" . $message['content'];
				continue;
			}
			$filtered[] = [
				'role'    => 'assistant' === $message['role'] ? 'assistant' : 'user',
				'content' => $message['content'],
			];
		}

		$model = (string) ( $options['model'] ?? $this->model );
		// The thinking level becomes output_config.effort, and thinking off where the model allows it.
		$reasoning = isset( $options['reasoning_effort'] ) && is_string( $options['reasoning_effort'] )
			? ReasoningMap::payload( 'anthropic', $options['reasoning_effort'], $model ) : [];
		$thinking  = (string) ( $reasoning['thinking']['type'] ?? '' );
		// Claude 5 models think adaptively unless thinking is disabled, and thinking fixes sampling,
		// so temperature and top_p are left out whenever thinking can run.
		$thinks   = 1 === preg_match( '/^claude-[a-z]+-([5-9]|\d{2,})(-|$)/', $model ) ? 'disabled' !== $thinking : in_array( $thinking, [ 'adaptive', 'enabled' ], true );
		$sampling = ! $thinks;
		// Claude 4.1 and later reject a request that sets both temperature and top_p, and Chat always
		// has a temperature, so top_p goes only when no temperature was given.
		$temperature = $sampling ? ( $options['temperature'] ?? null ) : null;
		$top_p       = $sampling && null === $temperature ? ( $options['top_p'] ?? null ) : null;

		return array_filter(
			[
				'model'       => $model,
				'system'      => '' === $system ? null : $system,
				'messages'    => $filtered,
				'max_tokens'  => $options['max_tokens'] ?? 1024,
				'temperature' => $temperature,
				'top_p'       => $top_p,
			],
			static fn ( $v ): bool => null !== $v
		) + $reasoning;
	}
}
