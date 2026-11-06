<?php

declare(strict_types=1);

namespace AlphaChat\Providers\Voyage;

use AlphaChat\Http\HttpClient;
use AlphaChat\Providers\Contracts\EmbeddingProvider;
use AlphaChat\Providers\OpenAICompatible\EmbeddingsClient;

final class VoyageEmbeddings implements EmbeddingProvider {

	private const ENDPOINT = 'https://api.voyageai.com/v1/embeddings';

	private const DIMENSIONS = [
		'voyage-4-lite'  => 1024,
		'voyage-4'       => 1024,
		'voyage-4-large' => 1024,
	];

	/** Sizes the voyage-4 models return through `output_dimension` (docs.voyageai.com, October 2026). */
	private const OUTPUT_DIMENSIONS = [ 256, 512, 1024, 2048 ];

	private readonly EmbeddingsClient $client;

	/** @param int $dimensions Vector size to ask for, or 0 for the model's default size. */
	public function __construct(
		HttpClient $http,
		string $api_key,
		string $model = 'voyage-4-lite',
		int $dimensions = 0,
	) {
		$dimensions   = self::supported( $model, $dimensions );
		$this->client = new EmbeddingsClient(
			$http,
			self::ENDPOINT,
			$api_key,
			$model,
			$dimensions > 0 ? $dimensions : ( self::DIMENSIONS[ $model ] ?? 1024 ),
			true,
			$dimensions > 0 ? 'output_dimension' : '',
		);
	}

	/** The size to ask this model for, or 0 to keep its default (1,024 for voyage-4 models). */
	public static function supported( string $model, int $dimensions ): int {
		$native = self::DIMENSIONS[ $model ] ?? 0;
		if ( 0 === $native || $dimensions === $native || ! in_array( $dimensions, self::OUTPUT_DIMENSIONS, true ) ) {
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
