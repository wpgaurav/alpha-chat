<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Filters;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Database\Schema;
use AlphaChat\Text\Similarity;

final class VectorStoreTest extends ChatStorageTestCase {

	public function test_full_scan_finds_the_best_passage_among_all_of_them(): void {
		// 600 passages: more than the 400 the old fallback read, and the best one is the oldest.
		$this->store( 1, 'm@4', [ [ 1.0, 0.0, 0.0, 0.0 ] ], 'Renew your licence key' );
		for ( $i = 2; $i <= 601; $i++ ) {
			$this->store( $i, 'm@4', [ [ 0.0, 1.0, (float) ( $i % 7 ), 0.5 ] ] );
		}

		$results = ( new DatabaseVectorStore() )->search( [ 0.9, 0.1, 0.0, 0.0 ], 3, 0.35, 'm@4' );

		$this->assertSame( 'post:1:0', $results[0]['id'] );
		$this->assertSame( 'Renew your licence key 0', $results[0]['metadata']['content'] );
		$this->assertEqualsWithDelta( Similarity::cosine( [ 0.9, 0.1, 0.0, 0.0 ], [ 1.0, 0.0, 0.0, 0.0 ] ), $results[0]['score'], 1e-6 );
		$this->assertArrayHasKey( 'fused', $results[0]['metadata'] );
		// Text is read for the top passages only.
		$this->assertSame( 1, $this->db->count( '/SELECT id, source_type, source_id, chunk_index, content, token_count FROM .* WHERE id IN/' ) );
	}

	public function test_only_the_active_models_vectors_are_scored(): void {
		$this->store( 1, 'old', [ [ 1.0, 0.0 ] ] );
		$this->store( 1, 'new@2', [ [ 0.0, 1.0 ] ] );

		$results = ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'old' );

		$this->assertCount( 1, $results );
		$this->assertSame( 1, $results[0]['metadata']['source_id'] );
		$this->assertSame( [], ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'new@2' ) );
	}

	public function test_current_page_gets_its_bonus_and_its_top_two(): void {
		$this->store( 1, 'm', [ [ 1.0, 0.0 ] ] );
		$this->store( 2, 'm', [ [ 0.0, 1.0 ], [ 0.1, 1.0 ], [ 0.2, 1.0 ] ] );

		$results = ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'm', [ 'prefer_source_id' => 2 ] );

		$this->assertSame( [ 'post:1:0', 'post:2:2', 'post:2:1' ], array_column( $results, 'id' ) );
		$this->assertEqualsWithDelta( Similarity::cosine( [ 1.0, 0.0 ], [ 0.2, 1.0 ] ) + 0.05, $results[1]['score'], 1e-6 );
	}

	public function test_excluded_posts_are_left_out_of_every_search(): void {
		$this->store( 1, 'm', [ [ 1.0, 0.0 ] ], 'Licence keys for the excluded product' );
		$this->store( 2, 'm', [ [ 0.9, 0.1 ] ], 'Licence keys for the chosen product' );
		$exclude = [ 'exclude_sources' => [ 1 => true ] ];

		// Full scan, and the current page when it is excluded too.
		$this->assertSame( [ 'post:2:0' ], array_column( ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'm', $exclude + [ 'prefer_source_id' => 1 ] ), 'id' ) );

		Filters\expectApplied( 'alpha_chat_full_scan_max_chunks' )->andReturn( 1 );
		// The shortlist above the full-scan limit.
		$this->assertSame( [ 'post:2:0' ], array_column( ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'm', $exclude ), 'id' ) );
	}

	public function test_excluded_posts_are_left_out_of_keyword_search(): void {
		$this->store( 1, 'keyword', [ [ 1.0 ] ], 'Renew your licence key' );
		$this->store( 2, 'keyword', [ [ 1.0 ] ], 'Renew your licence key today' );

		$results = ( new DatabaseVectorStore() )->search( [ 1.0 ], 5, 0.35, 'keyword', [ 'text_query' => 'renew licence key', 'exclude_sources' => [ 2 => true ] ] );

		$this->assertSame( [ 1 ], array_values( array_unique( array_column( array_column( $results, 'metadata' ), 'source_id' ) ) ) );
	}

	public function test_above_the_full_scan_limit_a_shortlist_is_scored(): void {
		Filters\expectApplied( 'alpha_chat_full_scan_max_chunks' )->andReturn( 1 );
		$this->store( 1, 'm', [ [ 1.0, 0.0 ] ] );
		$this->store( 2, 'm', [ [ 0.0, 1.0 ] ] );
		$before = count( $this->db->log );

		$results = ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, 'm' );

		// Without FULLTEXT (SQLite) and no current page, the newest passages are the shortlist.
		$this->assertSame( [ 'post:1:0' ], array_column( $results, 'id' ) );
		$this->assertSame( 1, $this->db->count( '/ORDER BY id DESC LIMIT 400/', $before ) );
		$this->assertSame( 0, $this->db->count( '/id > \d+ ORDER BY id LIMIT/', $before ) );
	}

	public function test_the_full_scan_limit_shrinks_with_longer_vectors(): void {
		$this->assertSame( 5000, DatabaseVectorStore::full_scan_max( 'text-embedding-3-small@512', 512 ) );
		$this->assertSame( 2500, DatabaseVectorStore::full_scan_max( 'voyage-4', 1024 ) );
		$this->assertSame( 1666, DatabaseVectorStore::full_scan_max( 'text-embedding-3-small', 1536 ) );
		$this->assertSame( 2000, DatabaseVectorStore::full_scan_max( 'keyword', 1 ) );
	}

	public function test_vectors_are_read_from_the_persistent_cache_until_a_passage_changes(): void {
		$this->persistent_cache = true;
		$this->store( 1, 'm', [ [ 1.0, 0.0 ] ] );
		$this->store( 2, 'm', [ [ 0.6, 0.8 ] ] );
		$store = new DatabaseVectorStore();

		$store->search( [ 1.0, 0.0 ], 5, 0.35, 'm' );
		$warm    = count( $this->db->log );
		$results = $store->search( [ 1.0, 0.0 ], 5, 0.35, 'm' );

		$this->assertSame( [ 'post:1:0', 'post:2:0' ], array_column( $results, 'id' ) );
		$this->assertSame( 0, $this->db->count( '/SELECT id, source_id, embedding FROM/', $warm ), 'Warm: no vector reads.' );
		$this->assertSame( 0, $this->db->count( '/SELECT COUNT/', $warm ), 'Warm: the count comes from the cache.' );

		$this->store( 3, 'm', [ [ 1.0, 0.01 ] ] );
		$changed = count( $this->db->log );
		$results = $store->search( [ 1.0, 0.0 ], 5, 0.35, 'm' );

		$this->assertContains( 'post:3:0', array_column( $results, 'id' ) );
		$this->assertSame( 1, $this->db->count( '/SELECT id, source_id, embedding FROM/', $changed ) );
	}

	public function test_an_evicted_segment_is_read_from_the_database(): void {
		$this->persistent_cache = true;
		for ( $i = 1; $i <= 300; $i++ ) {
			$this->store( $i, 'm', [ [ 1.0, $i / 1000 ] ] );
		}
		$store = new DatabaseVectorStore();
		$first = $store->search( [ 1.0, 0.0 ], 400, 0.0, 'm' );
		// Drop the second segment, as a full cache would.
		foreach ( array_keys( $this->cache ) as $key ) {
			if ( str_ends_with( $key, ':1' ) ) {
				unset( $this->cache[ $key ] );
			}
		}

		$again = $store->search( [ 1.0, 0.0 ], 400, 0.0, 'm' );

		$this->assertCount( 300, $again );
		$this->assertSame( array_column( $first, 'id' ), array_column( $again, 'id' ) );
	}

	public function test_every_write_and_delete_changes_the_index_version(): void {
		$store    = new DatabaseVectorStore();
		$versions = [ DatabaseVectorStore::version() ];
		$this->store( 1, 'm', [ [ 1.0 ] ] );
		$versions[] = DatabaseVectorStore::version();
		$store->upsert( 'post:1:1', [ 1.0 ], [ 'embedding_model' => 'm', 'content' => 'x' ] );
		$versions[] = DatabaseVectorStore::version();
		$store->delete( 'post:1:-1' );
		$versions[] = DatabaseVectorStore::version();

		$this->assertCount( 4, array_unique( $versions ) );
	}

	public function test_stored_vectors_are_unit_length_float32(): void {
		$this->store( 1, 'm', [ [ 3.0, 4.0 ] ] );
		$blob = (string) $this->db->get_var( 'SELECT embedding FROM wp_alpha_chat_chunks' );

		$this->assertSame( 8, strlen( $blob ), 'Two float32 values.' );
		$this->assertEqualsWithDelta( [ 0.6, 0.8 ], Similarity::unpack( $blob ), 1e-6 );
	}

	public function test_keyword_search_without_fulltext_reads_every_passage(): void {
		for ( $i = 1; $i <= 450; $i++ ) {
			$this->store( $i, 'keyword', [ [ 1.0 ] ], 1 === $i ? 'How to renew a licence key' : 'Install the plugin' );
		}

		$results = ( new DatabaseVectorStore() )->search( [ 1.0 ], 3, 0.35, 'keyword', [ 'text_query' => 'renew licence key' ] );

		$this->assertSame( 'post:1:0', $results[0]['id'], 'The oldest passage is found, not only the newest 400.' );
	}

	public function test_chunks_table_has_the_unique_key_and_model_index(): void {
		$ddl = Schema::chunks_ddl( 'wp_alpha_chat_chunks', '' );
		$this->assertStringContainsString( 'UNIQUE KEY source_chunk (source_type, source_id, embedding_model, chunk_index)', $ddl );
		$this->assertStringContainsString( 'KEY model_status (embedding_model, status)', $ddl );
		$this->assertStringContainsString( 'FULLTEXT KEY content_ft (content)', $ddl );
	}
}
