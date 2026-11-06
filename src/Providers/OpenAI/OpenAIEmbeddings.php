<?php

declare(strict_types=1);

namespace AlphaChat\Providers\OpenAI;

use AlphaChat\Http\HttpClient;
use AlphaChat\Providers\Contracts\EmbeddingProvider;
use AlphaChat\Providers\OpenAICompatible\EmbeddingsClient;

final class OpenAIEmbeddings implements EmbeddingProvider {

	private const ENDPOINT = 'https://api.openai.com/v1/embeddings';

	private const DIMENSIONS = [
		'text-embedding-3-small' => 1536,
		'text-embedding-3-large' => 3072,
		'text-embedding-ada-002' => 1536,
	];

	private readonly EmbeddingsClient $client;

	/** @param int $dimensions Shorter vectors to ask for, or 0 for the model's native size. */
	public function __construct(
		HttpClient $http,
		string $api_key,
		string $model = 'text-embedding-3-small',
		int $dimensions = 0,
	) {
		$dimensions   = self::supported( $model, $dimensions );
		$this->client = new EmbeddingsClient(
			$http,
			self::ENDPOINT,
			$api_key,
			$model,
			$dimensions > 0 ? $dimensions : ( self::DIMENSIONS[ $model ] ?? 1536 ),
			false,
			$dimensions > 0 ? 'dimensions' : '',
		);
	}

	/**
	 * The shorter size this model can return, or 0 to keep its native size. Only the
	 * text-embedding-3 models (and later) take the `dimensions` parameter.
	 */
	public static function supported( string $model, int $dimensions ): int {
		$native = self::DIMENSIONS[ $model ] ?? 0;
		if ( ! str_starts_with( $model, 'text-embedding-3' ) || $dimensions <= 0 || 0 === $native || $dimensions >= $native ) {
			return 0;
		}
		return $dimensions;
	}

	public function model(): string {
		return $this->client->model();
	}

	public function dimensions(): int {
		return $this->client->dimensions();
	}

	/**
	 * @param list<string>         $inputs
	 * @param array<string, mixed> $options
	 *
	 * @return list<list<float>>
	 */
	public function embed( array $inputs, array $options = [] ): array {
		return $this->client->embed( $inputs, $options );
	}
}
