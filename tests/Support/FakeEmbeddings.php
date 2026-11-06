<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Support;

use AlphaChat\Providers\Contracts\EmbeddingProvider;

/** A search model with a fixed id: each text's vector is its length and its word count. */
final class FakeEmbeddings implements EmbeddingProvider {

	/** @var list<list<string>> */
	public array $calls = [];
	/** @var (callable(list<string>): void)|null Runs during each embed call, as a slow provider would let other work happen. */
	public $during = null;

	public function __construct( private readonly string $id = 'fake@2' ) {
	}

	public function embed( array $inputs, array $options = [] ): array {
		$this->calls[] = $inputs;
		if ( null !== $this->during ) {
			( $this->during )( $inputs );
		}
		return array_map( static fn ( string $text ): array => [ (float) strlen( $text ), (float) str_word_count( $text ) ], $inputs );
	}

	public function model(): string {
		return $this->id;
	}

	public function dimensions(): int {
		return 2;
	}
}
