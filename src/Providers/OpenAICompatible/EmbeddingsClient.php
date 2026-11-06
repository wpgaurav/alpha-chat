<?php

declare(strict_types=1);

namespace AlphaChat\Providers\OpenAICompatible;

use AlphaChat\Http\HttpClient;
use AlphaChat\Providers\Contracts\EmbeddingProvider;

final class EmbeddingsClient implements EmbeddingProvider {

	/**
	 * @param int    $dimensions      Vector size the API returns.
	 * @param string $dimension_param Request field that shortens vectors (`dimensions` for OpenAI,
	 *                                `output_dimension` for Voyage), or '' to keep the native size.
	 */
	public function __construct(
		private readonly HttpClient $http,
		private readonly string $endpoint,
		private readonly string $api_key,
		private readonly string $model,
		private readonly int $dimensions,
		private readonly bool $supports_input_type = false,
		private readonly string $dimension_param = '',
	) {
	}

	/**
	 * The id stored with every vector: the API model, plus "@size" when vectors are shortened, so
	 * vectors of different sizes are never compared and a size change re-learns every post.
	 */
	public function model(): string {
		return self::stored_id( $this->model, '' !== $this->dimension_param ? $this->dimensions : 0 );
	}

	public static function stored_id( string $model, int $dimensions ): string {
		return $dimensions > 0 ? $model . '@' . $dimensions : $model;
	}

	public function dimensions(): int {
		return $this->dimensions;
	}

	/**
	 * @param list<string>         $inputs
	 * @param array<string, mixed> $options
	 *
	 * @return list<list<float>>
	 */
	public function embed( array $inputs, array $options = [] ): array {
		$inputs = array_values( array_filter( $inputs, static fn ( string $s ): bool => '' !== $s ) );
		if ( empty( $inputs ) ) {
			return [];
		}

		$response = $this->http->post_json(
			$this->endpoint,
			[ 'Authorization' => 'Bearer ' . $this->api_key ],
			self::build_payload( $this->model, $inputs, $options, $this->supports_input_type, $this->dimension_param, $this->dimensions )
		);

		$data = $response['data'] ?? [];
		if ( ! is_array( $data ) ) {
			return [];
		}

		usort(
			$data,
			static fn ( mixed $a, mixed $b ): int => (int) ( is_array( $a ) ? ( $a['index'] ?? 0 ) : 0 ) <=> (int) ( is_array( $b ) ? ( $b['index'] ?? 0 ) : 0 )
		);

		$vectors = [];
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$embedding = $row['embedding'] ?? [];
			if ( is_array( $embedding ) ) {
				$vectors[] = array_values( array_map( 'floatval', $embedding ) );
			}
		}

		return $vectors;
	}

	/**
	 * @param list<string>         $inputs
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	public static function build_payload( string $model, array $inputs, array $options, bool $supports_input_type, string $dimension_param = '', int $dimensions = 0 ): array {
		$payload = [
			'input' => $inputs,
			'model' => $model,
		];

		if ( '' !== $dimension_param && $dimensions > 0 ) {
			$payload[ $dimension_param ] = $dimensions;
		}

		$input_type = (string) ( $options['input_type'] ?? '' );
		if ( $supports_input_type && in_array( $input_type, [ 'query', 'document' ], true ) ) {
			$payload['input_type'] = $input_type;
		}

		return $payload;
	}
}
