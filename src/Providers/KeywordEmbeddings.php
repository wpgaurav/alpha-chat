<?php

declare(strict_types=1);

namespace AlphaChat\Providers;

use AlphaChat\Providers\Contracts\EmbeddingProvider;

/**
 * Keyword search for sites whose AI provider has no embeddings (DeepSeek, Anthropic, xAI) or that
 * want no second key. Every passage gets the same one-number vector; DatabaseVectorStore then
 * ranks passages by how many of the question's words they contain instead of by meaning.
 */
final class KeywordEmbeddings implements EmbeddingProvider {

	public const MODEL = 'keyword';

	public function embed( array $inputs, array $options = [] ): array {
		return array_map( static fn (): array => [ 1.0 ], $inputs );
	}

	public function model(): string {
		return self::MODEL;
	}

	public function dimensions(): int {
		return 1;
	}
}
