<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use AlphaChat\Http\HttpClient;
use AlphaChat\KnowledgeBase\Indexer;
use AlphaChat\KnowledgeBase\PostHooks;
use AlphaChat\Scheduler\ReindexScheduler;
use AlphaChat\KnowledgeBase\Sweep;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Logger;
use AlphaChat\Text\TokenCounter;
use AlphaChat\Tests\Support\FakeEmbeddings;

/**
 * Knowledge stays current: a change only marks a post, and the 30-minute check learns marked,
 * modified and missed posts again, embedding only those whose passages changed.
 */
final class KnowledgeSweepTest extends ChatStorageTestCase {

	private FakeEmbeddings $embeddings;
	/** @var array<int, \WP_Post> */
	private array $posts = [];
	private Indexer $indexer;
	/**
	 * Builds the built-in OpenAI model, whose key the settings never have.
	 *
	 * @var bool
	 */
	private bool $no_key = false;

	protected function setUp(): void {
		parent::setUp();
		WordPressDoubles::register();
		Functions\when( 'get_post' )->alias( fn ( int $id ): ?\WP_Post => $this->posts[ $id ] ?? null );
		Functions\when( 'get_post_status' )->alias( fn ( int $id ): string|false => isset( $this->posts[ $id ] ) ? $this->posts[ $id ]->post_status : false );
		// Post meta lives in the database, where the 30-minute check reads it in bulk.
		Functions\when( 'get_post_meta' )->alias(
			fn ( int $id, string $key ): mixed => $this->db->get_var(
				$this->db->prepare( 'SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key )
			) ?? ''
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, mixed $value ): bool {
				$this->db->query( $this->db->prepare( 'DELETE FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key ) );
				$this->db->query( $this->db->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (%d, %s, %s)', $id, $key, (string) $value ) );
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ): bool {
				$this->db->query( $this->db->prepare( 'DELETE FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key ) );
				return true;
			}
		);
		$this->embeddings = new FakeEmbeddings( 'fake@2' );
		Filters\expectApplied( 'alpha_chat_pre_embedding_provider' )->zeroOrMoreTimes()->andReturnUsing( fn (): ?FakeEmbeddings => $this->no_key ? null : $this->embeddings );
		$this->options[ SettingsRepository::OPTION_KEY ] = [ 'chat_enabled' => true, 'knowledge_post_types' => [ 'doc' ] ];
		$settings                                        = new SettingsRepository();
		$this->indexer                                   = new Indexer( new ProviderFactory( $settings, new HttpClient() ), $settings, new TokenCounter(), new Logger() );
	}

	public function test_marks_come_first_then_edits_then_missed_posts_then_the_longest_unchecked(): void {
		$now  = 1_800_000_000;
		$rows = [
			[ 'id' => 1, 'modified' => $now - 900, 'learned' => $now - 600, 'checked' => 0, 'marked' => 0 ],      // Unchanged, learned 10 min ago.
			[ 'id' => 2, 'modified' => $now - 900, 'learned' => $now - 3600, 'checked' => 0, 'marked' => $now - 60 ], // Marked a minute ago.
			[ 'id' => 3, 'modified' => $now - 200, 'learned' => $now - 3600, 'checked' => 0, 'marked' => 0 ],      // Modified after it was learned.
			[ 'id' => 4, 'modified' => $now - 9000, 'learned' => 0, 'checked' => 0, 'marked' => 0 ],              // Never learned.
			[ 'id' => 5, 'modified' => $now - 9000, 'learned' => 0, 'checked' => $now - 100, 'marked' => 0 ],     // Checked: has no passages.
			[ 'id' => 6, 'modified' => $now - 90000, 'learned' => $now - 86400, 'checked' => 0, 'marked' => 0 ],   // Unchanged, learned a day ago.
			[ 'id' => 7, 'modified' => $now - 9000, 'learned' => $now - 7200, 'checked' => 0, 'marked' => $now - 5000 ], // Marked earlier.
		];

		$this->assertSame( [ 'ids' => [ 7, 2, 3, 4, 6, 1 ], 'waiting' => 0 ], Sweep::pick( $rows, $now, 25, 10 ), 'Marked, modified, never learned, then unchecked.' );
		$this->assertSame( [ 'ids' => [ 7, 2 ], 'waiting' => 2 ], Sweep::pick( $rows, $now, 2, 10 ), 'The batch holds; the rest waits.' );
		$this->assertSame( [ 'ids' => [ 7, 2, 3, 4 ], 'waiting' => 0 ], Sweep::pick( $rows, $now, 25, 0 ), 'Checks of unchanged posts can be turned off.' );
		$this->assertSame( [ 'ids' => [ 7, 2, 3, 4, 6 ], 'waiting' => 0 ], Sweep::pick( $rows, $now, 5, 10 ), 'Checks only fill what the batch leaves.' );
	}

	public function test_the_check_learns_what_changed_and_embeds_nothing_else(): void {
		$this->post( 1, 'Unchanged', '<p>Install the plugin from the zip.</p>' );
		$this->post( 2, 'Edited', '<p>Version 1.0.4 is current.</p>' );
		$this->post( 4, 'Removed', '<p>An old page.</p>' );
		$this->post( 5, 'Not knowledge', '<p>A blog post nobody chose.</p>', 'post' );
		foreach ( [ 1, 2, 4 ] as $id ) {
			$this->assertTrue( $this->indexer->index_post( $id ) );
		}
		$this->post( 3, 'New doc', '<p>Renew a licence from your account.</p>' );
		$this->age( [ 1, 2, 3, 4 ], 3600 );
		$this->embeddings->calls = [];

		// Edited without any hook, but its modified time moves; post 4 left by a path without hooks.
		$this->post( 2, 'Edited', '<p>Version 1.5.1 is current.</p>', 'doc', time() );
		$this->db->query( "UPDATE wp_posts SET post_status = 'draft' WHERE ID = 4" );
		$result = ( new Sweep( $this->indexer, new SettingsRepository() ) )->run();

		$this->assertSame( [ 'learned' => 2, 'unchanged' => 1, 'forgotten' => 1, 'waiting' => 0, 'failed' => 0 ], array_diff_key( $result, [ 'time' => 0 ] ) );
		$embedded = array_merge( ...$this->embeddings->calls );
		$this->assertSame( [ "Edited\n\nVersion 1.5.1 is current.", "New doc\n\nRenew a licence from your account." ], $embedded, 'Only the changed and the missed post are embedded.' );
		$this->assertSame( [], $this->chunk_rows( 'source_id IN (4, 5)' ), 'The unpublished post is forgotten; a type nobody chose is not learned.' );
		$this->assertSame( $result, Sweep::last() );
	}

	public function test_a_marked_post_whose_passages_did_not_change_costs_no_embedding(): void {
		$this->post( 1, 'Install', '<p>Download the zip.</p>' );
		$this->assertTrue( $this->indexer->index_post( 1 ) );
		$this->age( [ 1 ], 3600 );
		$this->embeddings->calls = [];
		update_post_meta( 1, '_alpha_chat_needs_update', time() - 120 );

		$result = ( new Sweep( $this->indexer, new SettingsRepository() ) )->run();

		$this->assertSame( [ 1, 0 ], [ $result['unchanged'], $result['learned'] ] );
		$this->assertSame( [], $this->embeddings->calls );
		$this->assertSame( '', get_post_meta( 1, '_alpha_chat_needs_update', true ), 'The mark is cleared.' );
	}

	public function test_a_provider_that_keeps_failing_stops_the_check_and_keeps_the_marks(): void {
		foreach ( [ 1, 2, 3, 4 ] as $id ) {
			$this->post( $id, 'Doc ' . $id, '<p>Text ' . $id . '.</p>' );
		}
		$this->age( [ 1, 2, 3, 4 ], 3600 );
		$this->embeddings->during = static function (): void {
			throw new \RuntimeException( 'Invalid API key' );
		};

		$result = ( new Sweep( $this->indexer, new SettingsRepository() ) )->run();

		$this->assertSame( [ 3, 1, 0 ], [ $result['failed'], $result['waiting'], $result['learned'] ] );
		$this->assertCount( 3, $this->embeddings->calls, 'Three failures in a row stop the check.' );
		foreach ( [ 1, 2, 3 ] as $id ) {
			$this->assertGreaterThan( 0, (int) get_post_meta( $id, '_alpha_chat_needs_update', true ), "Post {$id} stays marked." );
		}
	}

	public function test_all_learned_posts_of_a_type_can_be_marked_once(): void {
		$this->post( 1, 'Changelog', '<p>1.0.0</p>', 'changelog' );
		$this->post( 2, 'Changelog draft', '<p>0.1.0</p>', 'changelog' );
		$this->post( 3, 'Doc', '<p>Text.</p>' );
		$this->assertTrue( $this->indexer->index_post( 1 ) );
		$this->assertTrue( $this->indexer->index_post( 3 ) );

		$this->assertSame( 1, ( new Sweep( $this->indexer, new SettingsRepository() ) )->mark_type( 'changelog' ) );
		$this->assertGreaterThan( 0, (int) get_post_meta( 1, '_alpha_chat_needs_update', true ) );
		$this->assertSame( '', get_post_meta( 2, '_alpha_chat_needs_update', true ), 'Never learned: the check finds it anyway.' );
		$this->assertSame( '', get_post_meta( 3, '_alpha_chat_needs_update', true ) );
	}

	public function test_forgetting_a_type_forgets_every_learned_post_of_it_not_just_the_first2000(): void {
		// More learned docs than one read returns, and a learned post of another type.
		foreach ( array_chunk( range( 1, 2005 ), 500 ) as $ids ) {
			$this->db->query( 'INSERT INTO wp_posts (ID, post_type) VALUES ' . implode( ', ', array_map( static fn ( int $id ): string => "($id, 'doc')", $ids ) ) );
			$this->db->query(
				'INSERT INTO wp_alpha_chat_chunks (source_type, source_id, content, embedding_model, status) VALUES '
				. implode( ', ', array_map( static fn ( int $id ): string => "('post', $id, 'Passage', 'fake@2', 'ready')", $ids ) )
			);
		}
		$this->post( 3000, 'Blog post', '<p>Added by hand.</p>', 'post' );
		$this->assertTrue( $this->indexer->index_post( 3000 ) );

		$this->assertSame( 2005, $this->indexer->forget_type( 'doc' ) );
		$this->assertSame( [], $this->chunk_rows( 'source_id <> 3000' ), 'No doc keeps its passages.' );
		$this->assertNotSame( [], $this->chunk_rows( 'source_id = 3000' ), 'Posts of other types stay learned.' );
	}

	public function test_nothing_runs_while_chat_is_off(): void {
		$this->post( 1, 'Doc', '<p>Text.</p>' );
		$this->options[ SettingsRepository::OPTION_KEY ]['chat_enabled'] = false;

		$result = ( new Sweep( $this->indexer, new SettingsRepository() ) )->run();

		$this->assertSame( 0, $result['learned'] );
		$this->assertSame( [], $this->embeddings->calls );
	}

	public function test_changes_only_mark_posts_and_never_learn_right_away(): void {
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'get_post_type' )->alias( fn ( int $id ): string|false => isset( $this->posts[ $id ] ) ? $this->posts[ $id ]->post_type : false );
		Functions\when( 'registered_meta_key_exists' )->justReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->never();
		Filters\expectApplied( 'alpha_chat_watched_meta' )->andReturn( [ '_history_text' ] );
		$hooks = new PostHooks( $this->indexer, new ReindexScheduler( $this->indexer ), new SettingsRepository() );
		$this->post( 1, 'Doc', '<p>Text.</p>' );
		$this->post( 2, 'Changelog', '<p>1.0.0</p>' );
		$this->assertTrue( $this->indexer->index_post( 2 ) );
		$this->post( 3, 'Blog post', '<p>Not chosen.</p>', 'post' );
		$this->embeddings->calls = [];

		$hooks->on_save_post( 1, $this->posts[1], true );
		$hooks->on_meta_change( 9, 2, '_history_text' );
		$hooks->on_meta_change( 9, 3, '_history_text' );
		$hooks->on_meta_change( 9, 1, '_edit_lock' );

		$this->assertGreaterThan( 0, (int) get_post_meta( 1, '_alpha_chat_needs_update', true ), 'A saved doc is marked.' );
		$this->assertGreaterThan( 0, (int) get_post_meta( 2, '_alpha_chat_needs_update', true ), 'A learned post whose watched meta changed is marked.' );
		$this->assertSame( '', get_post_meta( 3, '_alpha_chat_needs_update', true ), 'A post nobody chose is left alone.' );
		$this->assertSame( [], $this->embeddings->calls, 'Nothing is learned until the 30-minute check.' );

		$first = (int) get_post_meta( 1, '_alpha_chat_needs_update', true );
		$hooks->on_save_post( 1, $this->posts[1], true );
		$this->assertSame( $first, (int) get_post_meta( 1, '_alpha_chat_needs_update', true ), 'The first change keeps its place in line.' );

		$this->indexer->index_post( 2 );
		$this->posts[2]->post_status = 'draft';
		$hooks->on_save_post( 2, $this->posts[2], true );
		$this->assertSame( [], $this->chunk_rows( 'source_id = 2' ), 'Unpublishing forgets at once.' );
	}

	public function test_a_chosen_model_without_a_key_is_reported_on_the_post(): void {
		$this->post( 1, 'Doc', '<p>Text.</p>' );
		$this->no_key = true;

		$this->assertFalse( $this->indexer->index_post( 1 ), 'Fails like any provider error instead of throwing.' );
		$this->assertSame( 'OpenAI API key is not configured.', get_post_meta( 1, '_alpha_chat_index_error', true ) );
		$this->assertSame( '', $this->indexer->target_model() );
	}

	public function test_restricting_a_post_forgets_it_at_once_on_every_save_path(): void {
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		$hooks = new PostHooks( $this->indexer, new ReindexScheduler( $this->indexer ), new SettingsRepository() );
		$this->post( 1, 'Doc', '<p>Pricing for partners.</p>' );
		$this->post( 2, 'Runbook', '<p>Restart the worker.</p>' );
		$this->post( 3, 'Public doc', '<p>Install the plugin.</p>' );
		$this->assertTrue( $this->indexer->index_post( 1 ) );
		$this->assertTrue( $this->indexer->index_post( 2 ) );
		$this->assertTrue( $this->indexer->index_post( 3 ) );

		// A password set from Quick Edit while Chat is off, which used to skip the hook entirely.
		$this->options[ SettingsRepository::OPTION_KEY ]['chat_enabled'] = false;
		$_REQUEST['_inline_edit']                                        = 'nonce';
		try {
			$this->posts[1]->post_password = 'partners';
			$hooks->on_save_post( 1, $this->posts[1], true );
			$hooks->on_save_post( 3, $this->posts[3], true );
		} finally {
			unset( $_REQUEST['_inline_edit'] );
		}
		$this->assertSame( [], $this->chunk_rows( 'source_id = 1' ), 'Forgotten before the 30-minute check.' );
		$this->assertGreaterThan( 0, (int) get_post_meta( 1, Indexer::NOTHING, true ) );
		$this->assertNotSame( [], $this->chunk_rows( 'source_id = 3' ), 'An unrestricted post is left alone.' );
	}

	private function post( int $id, string $title, string $content, string $type = 'doc', ?int $modified = null ): void {
		$this->posts[ $id ] = new \WP_Post( (object) [ 'ID' => $id, 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_type' => $type ] );
		$this->db->query(
			$this->db->prepare(
				'INSERT OR REPLACE INTO wp_posts (ID, post_status, post_type, post_modified_gmt) VALUES (%d, %s, %s, %s)',
				$id,
				'publish',
				$type,
				gmdate( 'Y-m-d H:i:s', $modified ?? time() )
			)
		);
	}

	/**
	 * Moves posts' modified and learned times into the past, as if they were learned a while ago.
	 *
	 * @param list<int> $ids
	 */
	private function age( array $ids, int $seconds ): void {
		foreach ( $ids as $id ) {
			$this->db->query( $this->db->prepare( 'UPDATE wp_posts SET post_modified_gmt = %s WHERE ID = %d', gmdate( 'Y-m-d H:i:s', time() - $seconds - 60 ), $id ) );
			if ( '' !== get_post_meta( $id, '_alpha_chat_indexed_at', true ) ) {
				update_post_meta( $id, '_alpha_chat_indexed_at', time() - $seconds );
			}
		}
	}
}
