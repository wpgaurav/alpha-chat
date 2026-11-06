<?php

declare(strict_types=1);

namespace AlphaChat\Providers;

use AlphaChat\Http\HttpClient;
use AlphaChat\Http\HttpException;
use AlphaChat\Providers\Anthropic\AnthropicChat;
use AlphaChat\Providers\Contracts\EmbeddingProvider;
use AlphaChat\Providers\Contracts\LLMProvider;
use AlphaChat\Providers\DeepSeek\DeepSeekChat;
use AlphaChat\Providers\OpenAI\OpenAIChat;
use AlphaChat\Providers\OpenAI\OpenAIEmbeddings;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Providers\ReasoningMap;
use AlphaChat\Providers\Voyage\VoyageEmbeddings;
use AlphaChat\Providers\XAI\GrokChat;

/**
 * "Test connection" on Core Support → AI and Chat: one tiny request to the chosen chat model and one to the
 * search model, with the key typed in the form or the saved one. Reports whether each answered,
 * how fast, and a readable reason when it did not. Keys are never returned.
 */
final class Tester {

	private const PROVIDERS = [ 'openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'xai' => 'xAI', 'deepseek' => 'DeepSeek', 'voyage' => 'Voyage AI' ];

	public function __construct( private readonly HttpClient $http ) {
	}

	/**
	 * @return array{ok: bool, message: string, seconds: float, reply: string, tokens: int}
	 */
	public function chat( string $provider, string $model, string $key ): array {
		if ( '' === $key ) {
			return self::failed( sprintf( /* translators: %s: provider name. */ __( 'Add a %s API key first.', 'alpha-chat' ), self::PROVIDERS[ $provider ] ?? $provider ) );
		}
		$llm     = $this->llm( $provider, $model, $key );
		$started = microtime( true );
		try {
			$answer = $llm->complete(
				[ [ 'role' => 'system', 'content' => 'This is a connection test. Reply with the single word OK.' ], [ 'role' => 'user', 'content' => 'Connection test' ] ],
				[ 'max_tokens' => 256 + ReasoningMap::headroom( $provider, 'off', $model ), 'reasoning_effort' => 'off', 'temperature' => 0.0 ],
			);
		} catch ( \Throwable $error ) {
			return self::failed( self::reason( $error, $provider, $model ), microtime( true ) - $started );
		}
		$seconds = microtime( true ) - $started;
		$usage   = $answer['usage'] ?? [];
		return [
			'ok'      => true,
			/* translators: 1: model ID, 2: seconds. */
			'message' => sprintf( __( '%1$s answered in %2$s s.', 'alpha-chat' ), $model, number_format_i18n( $seconds, 1 ) ),
			'seconds' => round( $seconds, 2 ),
			'reply'   => mb_substr( trim( wp_strip_all_tags( $answer['content'] ) ), 0, 80 ),
			'tokens'  => (int) ( $usage['total_tokens'] ?? ( (int) ( $usage['prompt_tokens'] ?? 0 ) + (int) ( $usage['completion_tokens'] ?? 0 ) ) ),
		];
	}

	/**
	 * @return array{ok: bool, message: string, seconds: float, reply: string, tokens: int}
	 */
	public function embeddings( string $provider, string $model, string $key ): array {
		if ( 'keyword' === $provider ) {
			return [ 'ok' => true, 'message' => __( 'Keyword search needs no API, so there is nothing to test.', 'alpha-chat' ), 'seconds' => 0.0, 'reply' => '', 'tokens' => 0 ];
		}
		if ( '' === $key ) {
			return self::failed( sprintf( /* translators: %s: provider name. */ __( 'Add a %s API key first.', 'alpha-chat' ), self::PROVIDERS[ $provider ] ?? $provider ) );
		}
		$embeddings = $this->embedder( $provider, $model, $key );
		$started    = microtime( true );
		try {
			$vectors = $embeddings->embed( [ 'Connection test' ], [ 'input_type' => 'query' ] );
		} catch ( \Throwable $error ) {
			return self::failed( self::reason( $error, $provider, $model ), microtime( true ) - $started );
		}
		$seconds    = microtime( true ) - $started;
		$dimensions = count( $vectors[0] ?? [] );
		if ( 0 === $dimensions ) {
			return self::failed( __( 'The search model answered without a vector.', 'alpha-chat' ), $seconds );
		}
		return [
			'ok'      => true,
			/* translators: 1: model ID, 2: number of dimensions, 3: seconds. */
			'message' => sprintf( __( '%1$s returned %2$s dimensions in %3$s s.', 'alpha-chat' ), $model, number_format_i18n( $dimensions ), number_format_i18n( $seconds, 1 ) ),
			'seconds' => round( $seconds, 2 ),
			'reply'   => '',
			'tokens'  => 0,
		];
	}

	private function llm( string $provider, string $model, string $key ): LLMProvider {
		return match ( $provider ) {
			'anthropic' => new AnthropicChat( $this->http, $key, $model ),
			'xai' => new GrokChat( $this->http, $key, $model ),
			'deepseek' => new DeepSeekChat( $this->http, $key, $model ),
			default => new OpenAIChat( $this->http, $key, $model ),
		};
	}

	private function embedder( string $provider, string $model, string $key ): EmbeddingProvider {
		// The same vector size Chat stores, so the test proves the size is accepted.
		$dimensions = ProviderFactory::dimensions( $provider, $model );
		return 'voyage' === $provider ? new VoyageEmbeddings( $this->http, $key, $model, $dimensions ) : new OpenAIEmbeddings( $this->http, $key, $model, $dimensions );
	}

	/** A sentence a site owner can act on, from a provider error. */
	private static function reason( \Throwable $error, string $provider, string $model ): string {
		$name   = self::PROVIDERS[ $provider ] ?? $provider;
		$code   = $error instanceof HttpException ? $error->getCode() : 0;
		$detail = mb_substr( trim( wp_strip_all_tags( $error->getMessage() ) ), 0, 200 );
		return match ( true ) {
			/* translators: %s: provider name. */
			401 === $code || 403 === $code => sprintf( __( '%s refused the API key. Check that it is correct and active.', 'alpha-chat' ), $name ),
			/* translators: 1: provider name, 2: model ID. */
			404 === $code => sprintf( __( '%1$s does not offer %2$s to this key. Choose another model or refresh the list.', 'alpha-chat' ), $name, $model ),
			/* translators: %s: provider name. */
			429 === $code => sprintf( __( '%s is rate limiting this key, or its credit is used up.', 'alpha-chat' ), $name ),
			/* translators: %s: provider name. */
			$code >= 500 => sprintf( __( '%s had a server error. Try again in a moment.', 'alpha-chat' ), $name ),
			/* translators: 1: provider name, 2: error message. */
			default => sprintf( __( '%1$s did not answer: %2$s', 'alpha-chat' ), $name, '' !== $detail ? $detail : __( 'no response', 'alpha-chat' ) ),
		};
	}

	/** @return array{ok: bool, message: string, seconds: float, reply: string, tokens: int} */
	private static function failed( string $message, float $seconds = 0.0 ): array {
		return [ 'ok' => false, 'message' => $message, 'seconds' => round( $seconds, 2 ), 'reply' => '', 'tokens' => 0 ];
	}
}
