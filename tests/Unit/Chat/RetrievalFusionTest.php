<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Providers\VectorStore\DatabaseVectorStore;

final class RetrievalFusionTest extends ChatTestCase {

	public function test_an_exact_match_from_fulltext_outranks_the_top_meaning_match(): void {
		// Row 4 names the error code: fourth by meaning, first by FULLTEXT.
		$semantic = [ 1 => 0.71, 2 => 0.69, 3 => 0.66, 4 => 0.62, 5 => 0.50 ];
		$ranked   = DatabaseVectorStore::fuse( $semantic, [ 4, 9 ], 0.35, [], 2, 5 );

		$this->assertSame( [ 4, 1, 2, 3, 5 ], array_column( $ranked, 'id' ) );
		$this->assertSame( 0.62, $ranked[0]['score'], 'The score stays the meaning score.' );
		$this->assertEqualsWithDelta( 1 / 64 + 1 / 61, $ranked[0]['fused'], 1e-12 );
	}

	public function test_the_threshold_still_applies_to_meaning_scores(): void {
		// Row 7 is FULLTEXT's best match but unrelated in meaning: a question with no matching
		// docs must still find nothing, so the handoff and the unanswered report keep working.
		$ranked = DatabaseVectorStore::fuse( [ 7 => 0.12, 8 => 0.30 ], [ 7, 8 ], 0.35, [], 2, 5 );
		$this->assertSame( [], $ranked );
	}

	public function test_current_page_passages_are_forced_in_below_the_threshold(): void {
		$semantic = [ 1 => 0.80, 2 => 0.20, 3 => 0.18, 4 => 0.15 ];
		$page     = [ 2 => true, 3 => true, 4 => true ];
		$ranked   = DatabaseVectorStore::fuse( $semantic, [], 0.35, $page, 2, 5 );

		$this->assertSame( [ 1, 2, 3 ], array_column( $ranked, 'id' ), 'The page\'s top two, not its third.' );
	}

	public function test_limit_and_k_are_respected(): void {
		$semantic = [];
		for ( $id = 1; $id <= 10; $id++ ) {
			$semantic[ $id ] = 1 - $id / 20;
		}
		// Row 10 is last by meaning and fifth by FULLTEXT (rows 96 to 99 did not pass the threshold).
		$lexical = [ 99, 98, 97, 96, 10 ];

		$this->assertCount( 2, DatabaseVectorStore::fuse( $semantic, $lexical, 0.0, [], 0, 2 ) );
		$this->assertSame( 10, DatabaseVectorStore::fuse( $semantic, $lexical, 0.0, [], 0, 1 )[0]['id'], 'k = 60: being in both rankings wins.' );
		$this->assertSame( 1, DatabaseVectorStore::fuse( $semantic, $lexical, 0.0, [], 0, 1, 1 )[0]['id'], 'k = 1: the top of one ranking wins.' );
	}

	public function test_ties_keep_the_higher_meaning_score(): void {
		// k = 1: row 1 is 1/2 + 1/3, row 2 is 1/3 + 1/2.
		$ranked = DatabaseVectorStore::fuse( [ 1 => 0.9, 2 => 0.8, 3 => 0.7 ], [ 2, 1 ], 0.0, [], 0, 2, 1 );
		$this->assertSame( [ 1, 2 ], array_column( $ranked, 'id' ) );
		$this->assertSame( $ranked[0]['fused'], $ranked[1]['fused'] );
	}
}
