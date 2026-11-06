<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use AlphaChat\Http\HttpClient;
use AlphaChat\KnowledgeBase\Indexer;
use AlphaChat\KnowledgeBase\IndexLock;
use AlphaChat\Scheduler\ReindexScheduler;
use AlphaChat\KnowledgeBase\SearchModel;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Logger;
use AlphaChat\Text\TokenCounter;
use AlphaChat\Tests\Support\FakeEmbeddings;

/** Learning with a newly chosen search model while search stays on the old passages. */
final class SearchModelTest extends ChatStorageTestCase {

	private FakeEmbeddings $embeddings;
	/** @var array<int, \WP_Post> */
	private array $posts = [];
	/** @var array<int, array<string, mixed>> */
	private array $meta = [];

	protected function setUp(): void {
		parent::setUp();
		WordPressDoubles::register();
		Functions\when( 'get_post' )->alias( fn ( int $id ): ?\WP_Post => $this->posts[ $id ] ?? null );
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ): mixed => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, mixed $value ): bool {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ): bool {
				unset( $this->meta[ $id ][ $key ] );
				return true;
			}
		);
		$this->embeddings = new FakeEmbeddings( 'fake-b@2' );
		Filters\expectApplied( 'alpha_chat_pre_embedding_provider' )->zeroOrMoreTimes()->andReturnUsing( fn (): FakeEmbeddings => $this->embeddings );
	}

	public function test_learning_with_a_new_model_keeps_the_old_models_passages(): void {
		$this->post( 3, 'Install the plugin', '<p>Download the zip.</p>' );
		$this->store( 3, 'fake-a@2', [ [ 1.0, 0.0 ] ], 'Old' );

		$this->assertTrue( $this->indexer()->index_post( 3 ) );

		$rows = $this->chunk_rows( 'source_id = 3' );
		$this->assertSame( [ 'fake-a@2', 'fake-b@2' ], array_column( $rows, 'embedding_model' ) );
		$this->assertSame( "Install the plugin\n\nDownload the zip.", $rows[1]['content'] );
		$this->assertSame( 'fake-b@2', $this->meta[3]['_alpha_chat_embedding_model'] );
	}

	public function test_search_stays_on_the_old_model_until_every_post_is_learned(): void {
		$this->post( 3, 'Install', '<p>Download the zip.</p>' );
		$this->post( 4, 'Renew', '<p>Renew a licence.</p>' );
		$this->store( 3, 'fake-a@2', [ [ 1.0, 0.0 ] ] );
		$this->store( 4, 'fake-a@2', [ [ 0.9, 0.1 ] ] );
		SearchModel::set( 'fake-a@2' );
		$indexer = $this->indexer();

		$indexer->index_post( 3 );
		$this->assertFalse( $indexer->switch_search_if_ready() );
		$this->assertSame( 'fake-a@2', SearchModel::active() );
		$this->assertSame( [ 'missing' => 1, 'total' => 2 ], SearchModel::progress( 'fake-a@2', 'fake-b@2' ) );
		$this->assertSame( [ 4 ], $indexer->posts_to_relearn( false ) );
		$this->assertSame( [ 3, 4 ], $indexer->posts_to_relearn( true ) );
		$found = ( new DatabaseVectorStore() )->search( [ 1.0, 0.0 ], 5, 0.35, SearchModel::active() );
		$this->assertSame( [ 3, 4 ], array_map( static fn ( array $item ): int => $item['metadata']['source_id'], $found ), 'Both posts still answer.' );

		Actions\expectDone( 'alpha_chat_search_model_switched' )->once()->with( 'fake-a@2', 'fake-b@2' );
		$indexer->index_post( 4 );
		$this->assertTrue( $indexer->switch_search_if_ready() );

		$this->assertSame( 'fake-b@2', SearchModel::active() );
		$this->assertSame( [ 'fake-b@2', 'fake-b@2' ], array_column( $this->chunk_rows(), 'embedding_model' ), 'The old passages are gone.' );
	}

	public function test_switching_back_deletes_the_unfinished_models_passages(): void {
		$this->store( 3, 'fake-b@2', [ [ 1.0, 0.0 ] ] );
		$this->store( 3, 'fake-c@2', [ [ 1.0, 0.0 ] ] );
		SearchModel::set( 'fake-b@2' );

		$this->assertTrue( $this->indexer()->switch_search_if_ready() );
		$this->assertSame( [ 'fake-b@2' ], array_column( $this->chunk_rows(), 'embedding_model' ) );
	}

	public function test_a_busy_post_is_queued_again_and_not_embedded(): void {
		$this->post( 3, 'Install', '<p>Download the zip.</p>' );
		$this->assertTrue( IndexLock::acquire( 3 ) );
		Actions\expectDone( 'alpha_chat_post_index_busy' )->once()->with( 3 );

		$this->assertFalse( $this->indexer()->index_post( 3 ) );

		$this->assertSame( [], $this->embeddings->calls );
		$this->assertGreaterThan( 0, $this->meta[3]['_alpha_chat_needs_update'], 'Marked with the time it changed.' );
	}

	public function test_the_lock_is_released_after_learning(): void {
		$this->post( 3, 'Install', '<p>Download the zip.</p>' );
		$this->embeddings->during = function (): void {
			$this->assertFalse( IndexLock::acquire( 3 ), 'Held while embedding.' );
		};

		$this->assertTrue( $this->indexer()->index_post( 3 ) );
		$this->assertTrue( IndexLock::acquire( 3 ) );
	}

	public function test_an_unchanged_post_is_skipped_without_an_embedding_call(): void {
		$this->post( 3, 'Install', '<p>Download the zip.</p>' );
		$indexer = $this->indexer();

		$this->assertTrue( $indexer->index_post( 3 ) );
		$this->assertTrue( $indexer->index_post( 3 ) );

		$this->assertCount( 1, $this->embeddings->calls );
	}

	public function test_a_post_trashed_while_it_is_embedded_is_forgotten(): void {
		$this->post( 3, 'Install', '<p>Download the zip.</p>' );
		$this->store( 3, 'fake-a@2', [ [ 1.0, 0.0 ] ] );
		$this->embeddings->during = function (): void {
			$this->db->query( "UPDATE wp_posts SET post_status = 'trash' WHERE ID = 3" );
		};

		$this->assertFalse( $this->indexer()->index_post( 3 ) );
		$this->assertSame( [], $this->chunk_rows() );
	}

	public function test_passages_of_a_deleted_post_are_forgotten_so_the_switch_can_finish(): void {
		$this->store( 9, 'fake-a@2', [ [ 1.0, 0.0 ] ] );
		SearchModel::set( 'fake-a@2' );

		$this->assertFalse( $this->indexer()->index_post( 9 ) );
		$this->assertTrue( $this->indexer()->switch_search_if_ready() );
		$this->assertSame( 'fake-b@2', SearchModel::active() );
	}

	public function test_a_relearn_waits_for_chat_to_be_on_and_is_never_narrowed(): void {
		$scheduled = [];
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $time, string $hook, array $args ) use ( &$scheduled ): bool {
				$scheduled[] = $args;
				return true;
			}
		);
		$this->store( 3, 'fake-b@2', [ [ 1.0, 0.0 ] ] );
		$this->store( 4, 'fake-a@2', [ [ 1.0, 0.0 ] ] );
		SearchModel::set( 'fake-a@2' );
		$scheduler = new ReindexScheduler( $this->indexer() );

		$this->assertSame( 0, $scheduler->request_relearn( true, false ), 'Chat is off: nothing is queued yet.' );
		$scheduler->request_relearn( false, false );
		$this->assertSame( 1, $this->options[ ReindexScheduler::RELEARN_OPTION ], 'A request for every post stays one.' );
		$scheduler->maybe_relearn( false );
		$this->assertSame( [], $scheduled );

		// Another request is already queuing it: this one backs off and queues nothing.
		\AlphaChat\Support\Mutex::claim( ReindexScheduler::RELEARN_LOCK );
		$scheduler->maybe_relearn( true );
		$this->assertSame( [], $scheduled, 'Only the request holding the lock queues the relearn.' );
		$this->assertSame( 1, $this->options[ ReindexScheduler::RELEARN_OPTION ] );
		\AlphaChat\Support\Mutex::release( ReindexScheduler::RELEARN_LOCK );

		$scheduler->maybe_relearn( true );
		$this->assertSame( [ [ [ 3, 4 ], '' ] ], $scheduled, 'Every learned post, in one batch of up to five.' );
		$this->assertSame( 0, $this->options[ ReindexScheduler::RELEARN_OPTION ] );

		$scheduled = [];
		$this->assertSame( 1, $scheduler->request_relearn( false, true ) );
		$this->assertSame( [ [ [ 4 ], '' ] ], $scheduled, 'A model change queues only posts without new passages.' );
	}

	private function post( int $id, string $title, string $content, string $type = 'post' ): void {
		$this->posts[ $id ] = new \WP_Post( (object) [ 'ID' => $id, 'post_title' => $title, 'post_content' => $content, 'post_status' => 'publish', 'post_type' => $type ] );
		$this->db->query( "INSERT INTO wp_posts (ID, post_status, post_type) VALUES ($id, 'publish', '$type')" );
	}

	private function indexer(): Indexer {
		$settings = new SettingsRepository();
		return new Indexer( new ProviderFactory( $settings, new HttpClient() ), $settings, new TokenCounter(), new Logger() );
	}
}
