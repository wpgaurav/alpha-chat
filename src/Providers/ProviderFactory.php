<?php

declare(strict_types=1);

namespace AlphaChat\Providers;

use AlphaChat\Http\HttpClient;
use AlphaChat\KnowledgeBase\SearchModel;
use AlphaChat\Providers\Anthropic\AnthropicChat;
use AlphaChat\Providers\Contracts\EmbeddingProvider;
use AlphaChat\Providers\Contracts\LLMProvider;
use AlphaChat\Providers\Contracts\ModerationProvider;
use AlphaChat\Providers\Contracts\VectorStore;
use AlphaChat\Providers\DeepSeek\DeepSeekChat;
use AlphaChat\Providers\NullModeration;
use AlphaChat\Providers\OpenAI\OpenAIChat;
use AlphaChat\Providers\OpenAI\OpenAIEmbeddings;
use AlphaChat\Providers\OpenAI\OpenAIModeration;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Providers\Voyage\VoyageEmbeddings;
use AlphaChat\Providers\XAI\GrokChat;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Chat\Tasks;
use RuntimeException;

final class ProviderFactory {

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HttpClient $http,
	) {
	}

	/**
	 * The model a task runs on: answers by default, or follow-up questions and conversation
	 * titles, which can each use their own model.
	 */
	public function llm( string $task = Tasks::ANSWERS ): LLMProvider {
		$resolved = $this->task( $task ) ?? $this->task( Tasks::ANSWERS );
		$provider = (string) ( $resolved['provider'] ?? 'openai' );
		$model    = (string) ( $resolved['model'] ?? '' );

		/**
		 * Short-circuit provider resolution with your own implementation.
		 *
		 * Runs before the built-in provider is constructed. The
		 * alpha_chat_llm_provider filter below can only decorate an instance
		 * that already exists, which means the built-in provider's API key has
		 * to be configured first — so it cannot be used to replace a provider
		 * outright. Return an LLMProvider here to take over completely.
		 *
		 * @param LLMProvider|null $override Null to use the built-in provider.
		 * @param string           $provider Configured provider id.
		 * @param string           $task     The task: answers, followups or titles.
		 */
		$override = apply_filters( 'alpha_chat_pre_llm_provider', null, $provider, $task );
		if ( $override instanceof LLMProvider ) {
			return $override;
		}

		$llm = match ( $provider ) {
			'anthropic' => new AnthropicChat(
				$this->http,
				$this->require_secret( 'anthropic_api_key', 'Anthropic' ),
				'' !== $model ? $model : 'claude-haiku-5-5',
			),
			'xai' => new GrokChat(
				$this->http,
				$this->require_secret( 'xai_api_key', 'xAI' ),
				'' !== $model ? $model : 'grok-4.6',
			),
			'deepseek' => new DeepSeekChat(
				$this->http,
				$this->require_secret( 'deepseek_api_key', 'DeepSeek' ),
				'' !== $model ? $model : 'deepseek-v4-flash',
			),
			default => new OpenAIChat(
				$this->http,
				$this->require_secret( 'openai_api_key', 'OpenAI' ),
				'' !== $model ? $model : 'gpt-6-luna',
			),
		};

		/**
		 * Filter the LLM provider used for completions.
		 *
		 * @param LLMProvider $llm  Default provider.
		 * @param string      $task The task: answers, followups or titles.
		 */
		return apply_filters( 'alpha_chat_llm_provider', $llm, $task );
	}

	/**
	 * The provider, model and thinking level for a task, or null when it uses no model.
	 *
	 * @return array{provider: string, model: string, reasoning: string}|null
	 */
	public function task( string $task ): ?array {
		return Tasks::resolve( $this->settings->all(), $task );
	}

	/**
	 * The search model new passages are learned with: the one chosen in Settings, at the size
	 * from dimensions().
	 */
	public function embeddings(): EmbeddingProvider {
		$provider = (string) $this->settings->get( 'embedding_provider', 'openai' );

		/**
		 * Short-circuit embedding provider resolution.
		 *
		 * This filter is documented in src/Providers/ProviderFactory.php
		 *
		 * @param EmbeddingProvider|null $override Null to use the built-in provider.
		 * @param string                 $provider Configured provider id.
		 */
		$override = apply_filters( 'alpha_chat_pre_embedding_provider', null, $provider );
		if ( $override instanceof EmbeddingProvider ) {
			return $override;
		}

		$model = (string) $this->settings->get( 'embedding_model', 'voyage' === $provider ? 'voyage-4-lite' : 'text-embedding-3-small' );

		return $this->build( $provider, $model, self::dimensions( $provider, $model ) );
	}

	/**
	 * The model questions are searched with. It stays on the model the stored passages were
	 * learned with until every post is learned again with a newly chosen model or size, so
	 * Chat keeps answering while a change is learned in the background.
	 *
	 * When the chosen model cannot be built (its API key is missing), questions keep using the
	 * model the stored passages were learned with, so a half-finished switch never stops Chat.
	 *
	 * @throws RuntimeException When neither the chosen model nor the stored passages' model can be used.
	 */
	public function search_embeddings(): EmbeddingProvider {
		try {
			$target = $this->embeddings();
		} catch ( RuntimeException $e ) {
			$active   = SearchModel::active();
			$fallback = $this->embeddings_for( '' !== $active ? $active : SearchModel::adopt( '' ) );
			if ( null === $fallback ) {
				throw $e;
			}
			return $fallback;
		}
		$active = SearchModel::active();
		if ( '' === $active ) {
			$active = SearchModel::adopt( $target->model() );
		}
		if ( $active === $target->model() ) {
			return $target;
		}
		return $this->embeddings_for( $active ) ?? $target;
	}

	/**
	 * A built-in search model from the id stored with its vectors ("text-embedding-3-small@512"),
	 * or null when the id is not one of ours or its key is missing.
	 */
	public function embeddings_for( string $id ): ?EmbeddingProvider {
		$parsed = self::parse_model_id( $id );
		if ( null === $parsed ) {
			return null;
		}
		try {
			return $this->build( $parsed['provider'], $parsed['model'], $parsed['dimensions'] );
		} catch ( RuntimeException ) {
			return null;
		}
	}

	/**
	 * Provider, API model and size from a stored model id; null for ids of other providers.
	 *
	 * @return array{provider: string, model: string, dimensions: int}|null
	 */
	public static function parse_model_id( string $id ): ?array {
		[ $model, $size ] = array_pad( explode( '@', $id, 2 ), 2, '' );
		$provider         = match ( true ) {
			KeywordEmbeddings::MODEL === $model => 'keyword',
			str_starts_with( $model, 'voyage-' ) => 'voyage',
			str_starts_with( $model, 'text-embedding-' ) => 'openai',
			default => '',
		};
		if ( '' === $provider || ( '' !== $size && ! ctype_digit( $size ) ) ) {
			return null;
		}
		return [ 'provider' => $provider, 'model' => $model, 'dimensions' => (int) $size ];
	}

	/**
	 * Vector size to store for a search model: 512 by default, which keeps search fast on large
	 * sites at a small cost in accuracy. 0 keeps the model's native size. Models that cannot
	 * return shorter vectors keep their native size whatever this returns.
	 */
	public static function dimensions( string $provider, string $model ): int {
		/**
		 * Filter the vector size Chat stores for a search model. Changing it learns every post
		 * again in the background; search keeps the old vectors until that finishes.
		 *
		 * @param int    $dimensions 512, or 0 for the model's native size.
		 * @param string $provider   openai or voyage.
		 * @param string $model      API model id.
		 */
		return max( 0, (int) apply_filters( 'alpha_chat_embedding_dimensions', 512, $provider, $model ) );
	}

	private function build( string $provider, string $model, int $dimensions ): EmbeddingProvider {
		$embeddings = match ( $provider ) {
			'keyword' => new KeywordEmbeddings(),
			'voyage' => new VoyageEmbeddings(
				$this->http,
				$this->require_secret( 'voyage_api_key', 'Voyage' ),
				$model,
				$dimensions,
			),
			default => new OpenAIEmbeddings(
				$this->http,
				$this->require_secret( 'openai_api_key', 'OpenAI' ),
				$model,
				$dimensions,
			),
		};

		/**
		 * Filter the embedding provider.
		 *
		 * @param EmbeddingProvider $embeddings Default provider.
		 */
		return apply_filters( 'alpha_chat_embedding_provider', $embeddings );
	}

	public function moderation(): ModerationProvider {
		$key = (string) $this->settings->get( 'openai_api_key', '' );

		$moderation = '' === $key
			? new NullModeration()
			: new OpenAIModeration( $this->http, $key );

		/**
		 * Filter the moderation provider.
		 *
		 * @param ModerationProvider $moderation Default provider.
		 */
		return apply_filters( 'alpha_chat_moderation_provider', $moderation );
	}

	public function vector_store(): VectorStore {
		/**
		 * Filter the vector store implementation.
		 *
		 * @param VectorStore $vector Default store (site DB).
		 */
		return apply_filters( 'alpha_chat_vector_store', new DatabaseVectorStore() );
	}

	private function require_secret( string $key, string $label ): string {
		$value = (string) $this->settings->get( $key, '' );
		if ( '' === $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not HTML output.
			throw new RuntimeException( sprintf( '%s API key is not configured.', $label ) );
		}
		return $value;
	}
}
