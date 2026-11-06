<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\KnowledgeBase\IndexLock;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Database\Schema;
use PDOException;

final class ChunkStorageTest extends ChatStorageTestCase {

	public function test_rewrite_is_one_transaction_with_one_multi_row_insert(): void {
		$this->store( 7, 'm', [ [ 1.0 ], [ 1.0 ], [ 1.0 ] ], 'Old' );
		$before = count( $this->db->log );

		$this->store( 7, 'm', [ [ 1.0 ], [ 1.0 ] ], 'New' );

		$statements = array_slice( $this->db->log, $before );
		$this->assertSame( 'BEGIN', $statements[0] );
		$this->assertStringStartsWith( 'DELETE FROM `wp_alpha_chat_chunks` WHERE source_type = \'post\' AND source_id = 7 AND embedding_model = \'m\'', $statements[1] );
		$this->assertSame( 1, $this->db->count( '/^INSERT INTO/', $before ), 'One INSERT for both passages.' );
		$this->assertSame( 0, $this->db->count( '/^SELECT/', $before ), 'No lookup per passage.' );
		$this->assertSame( 'COMMIT', $statements[3] );
		$this->assertSame( [ 'New 0', 'New 1' ], array_column( $this->chunk_rows(), 'content' ) );
	}

	public function test_failed_rewrite_rolls_back_and_keeps_the_old_passages(): void {
		$this->store( 7, 'm', [ [ 1.0 ], [ 1.0 ] ], 'Old' );
		$this->db->fail_on = '/^INSERT INTO/';

		$ok = ( new DatabaseVectorStore() )->replace_source(
			'post',
			7,
			'm',
			[
				0 => [ 'vector' => [ 1.0 ], 'content' => 'New', 'token_count' => 1, 'content_hash' => 'h' ],
			]
		);

		$this->assertFalse( $ok );
		$this->assertSame( 'ROLLBACK', end( $this->db->log ) );
		$this->assertSame( [ 'Old 0', 'Old 1' ], array_column( $this->chunk_rows(), 'content' ) );
	}

	public function test_rewrite_keeps_other_models_passages_of_the_post(): void {
		$this->store( 7, 'old', [ [ 1.0 ], [ 1.0 ] ], 'Old' );
		$this->store( 7, 'new@512', [ [ 1.0 ] ], 'New' );
		$this->store( 7, 'new@512', [ [ 1.0 ], [ 1.0 ], [ 1.0 ] ], 'Newer' );

		$this->assertSame( [ 'old', 'old', 'new@512', 'new@512', 'new@512' ], array_column( $this->chunk_rows(), 'embedding_model' ) );
	}

	public function test_long_posts_insert_fifty_passages_a_statement(): void {
		$before = count( $this->db->log );
		$this->store( 7, 'm', array_fill( 0, 120, [ 1.0 ] ) );

		$this->assertSame( 3, $this->db->count( '/^INSERT INTO/', $before ) );
		$this->assertCount( 120, $this->chunk_rows() );
		$this->assertSame( [ 0, 119 ], [ (int) $this->chunk_rows()[0]['chunk_index'], (int) $this->chunk_rows()[119]['chunk_index'] ] );
	}

	public function test_dedupe_keeps_the_newest_row_so_the_unique_key_can_be_added(): void {
		$db = new \AlphaChat\Tests\Support\SqliteWpdb(); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.sqliteRemoved -- A class name, not the old extension.
		$db->install( false );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test database.
		// Version 1 rewrote a post's passages without a key, so a crash or two runs at once left copies.
		$db->query(
			"INSERT INTO wp_alpha_chat_chunks (source_type, source_id, chunk_index, embedding_model, content) VALUES
            ('post', 1, 0, 'text-embedding-3-small', 'first copy'),
            ('post', 1, 0, 'text-embedding-3-small', 'second copy'),
            ('post', 1, 1, 'text-embedding-3-small', 'only copy'),
            ('post', 2, 0, NULL, 'no model, old'),
            ('post', 2, 0, '', 'no model, new'),
            ('post', 2, 0, 'voyage-4-lite', 'other model')"
		);
		try {
			$db->add_unique_key();
			$this->fail( 'Duplicates should block the key.' );
		} catch ( PDOException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Expected before the migration.
			// Expected before the migration.
		}

		$this->assertSame( 2, Schema::dedupe_chunks() );
		$db->add_unique_key();

		$left = $db->rows( 'SELECT source_id, chunk_index, embedding_model, content FROM wp_alpha_chat_chunks ORDER BY id' );
		$this->assertSame( [ 'second copy', 'only copy', 'no model, new', 'other model' ], array_column( $left, 'content' ) );
		$this->assertSame( [ 'text-embedding-3-small', 'text-embedding-3-small', '', 'voyage-4-lite' ], array_column( $left, 'embedding_model' ) );
		$this->assertSame( 0, Schema::dedupe_chunks(), 'Running it again changes nothing.' );
	}

	public function test_lock_allows_one_run_per_post(): void {
		$this->assertTrue( IndexLock::acquire( 5 ) );
		$this->assertFalse( IndexLock::acquire( 5 ), 'A second run waits.' );
		$this->assertTrue( IndexLock::acquire( 6 ), 'Other posts are not blocked.' );

		IndexLock::release( 5 );
		$this->assertTrue( IndexLock::acquire( 5 ) );
	}

	public function test_stale_lock_is_taken_over(): void {
		$this->db->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('alpha_chat_lock_5', '" . ( time() - 600 ) . "', 'off')" );

		$this->assertTrue( IndexLock::acquire( 5, 300 ) );
		$this->assertFalse( IndexLock::acquire( 5, 300 ) );
	}
}
