<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Filters;
use AlphaChat\Http\HttpClient;
use AlphaChat\KnowledgeBase\SearchModel;
use AlphaChat\Providers\OpenAI\OpenAIEmbeddings;
use AlphaChat\Providers\OpenAICompatible\EmbeddingsClient;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Providers\Voyage\VoyageEmbeddings;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Vault;

/** 512-dimension vectors, their stored ids, and which model a question is embedded with. */
final class SearchEmbeddingsTest extends ChatStorageTestCase {

	protected function setUp(): void {
		parent::setUp();
		WordPressDoubles::register();
	}

	public function test_vectors_are_stored_at512_dimensions_under_their_own_id(): void {
		$this->settings( [ 'embedding_provider' => 'openai', 'embedding_model' => 'text-embedding-3-small' ] );
		$openai = $this->factory()->embeddings();
		$this->assertSame( 'text-embedding-3-small@512', $openai->model() );
		$this->assertSame( 512, $openai->dimensions() );

		$this->settings( [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4-lite' ] );
		$this->assertSame( 'voyage-4-lite@512', $this->factory()->embeddings()->model() );
	}

	public function test_models_without_shorter_vectors_keep_their_size(): void {
		$this->assertSame( 'text-embedding-ada-002', ( new OpenAIEmbeddings( new HttpClient(), 'k', 'text-embedding-ada-002', 512 ) )->model() );
		$this->assertSame( 'voyage-4', ( new VoyageEmbeddings( new HttpClient(), 'k', 'voyage-4', 300 ) )->model(), 'Voyage takes 256, 512, 1024 or 2048.' );
		$this->assertSame( 'voyage-4', ( new VoyageEmbeddings( new HttpClient(), 'k', 'voyage-4', 1024 ) )->model(), 'The default size keeps the plain id.' );
		$this->assertSame( 'text-embedding-3-large@1024', ( new OpenAIEmbeddings( new HttpClient(), 'k', 'text-embedding-3-large', 1024 ) )->model() );
	}

	public function test_the_size_can_be_filtered_back_to_native(): void {
		Filters\expectApplied( 'alpha_chat_embedding_dimensions' )->andReturn( 0 );
		$this->settings( [ 'embedding_provider' => 'openai', 'embedding_model' => 'text-embedding-3-small' ] );
		$this->assertSame( 'text-embedding-3-small', $this->factory()->embeddings()->model() );
	}

	public function test_requests_ask_for_the_shorter_size(): void {
		$openai = EmbeddingsClient::build_payload( 'text-embedding-3-small', [ 'q' ], [], false, 'dimensions', 512 );
		$voyage = EmbeddingsClient::build_payload( 'voyage-4-lite', [ 'q' ], [ 'input_type' => 'query' ], true, 'output_dimension', 512 );
		$native = EmbeddingsClient::build_payload( 'text-embedding-3-small', [ 'q' ], [], false );

		$this->assertSame( 512, $openai['dimensions'] );
		$this->assertSame( 512, $voyage['output_dimension'] );
		$this->assertSame( 'query', $voyage['input_type'] );
		$this->assertArrayNotHasKey( 'dimensions', $native );
	}

	public function test_questions_use_the_model_the_passages_were_learned_with(): void {
		// A site upgraded from 0.8.0: passages at 1,536 dimensions, and no search model saved yet.
		$this->store( 1, 'text-embedding-3-small', [ [ 1.0, 0.0 ] ] );
		$this->settings( [ 'embedding_provider' => 'openai', 'embedding_model' => 'text-embedding-3-small' ] );
		$factory = $this->factory();

		$search = $factory->search_embeddings();

		$this->assertSame( 'text-embedding-3-small', $search->model() );
		$this->assertSame( 1536, $search->dimensions() );
		$this->assertSame( 'text-embedding-3-small@512', $factory->embeddings()->model() );
		$this->assertSame( 'text-embedding-3-small', SearchModel::active(), 'Saved, so later questions skip the lookup.' );
	}

	public function test_questions_use_the_chosen_model_once_it_is_searched(): void {
		$this->settings( [ 'embedding_provider' => 'openai', 'embedding_model' => 'text-embedding-3-small' ] );
		SearchModel::set( 'text-embedding-3-small@512' );
		$this->assertSame( 'text-embedding-3-small@512', $this->factory()->search_embeddings()->model() );
	}

	public function test_a_new_site_searches_the_chosen_model(): void {
		$this->settings( [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4' ] );
		$this->assertSame( 'voyage-4@512', $this->factory()->search_embeddings()->model() );
	}

	public function test_a_switch_between_providers_keeps_searching_the_old_provider(): void {
		$this->settings( [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4-lite' ] );
		SearchModel::set( 'text-embedding-3-large@512' );

		$search = $this->factory()->search_embeddings();

		$this->assertInstanceOf( OpenAIEmbeddings::class, $search );
		$this->assertSame( 'text-embedding-3-large@512', $search->model() );
	}

	public function test_a_chosen_model_without_a_key_keeps_searching_the_stored_passages(): void {
		// Voyage chosen, its key never entered: questions stay on the OpenAI passages already learned.
		$this->options[ SettingsRepository::OPTION_KEY ] = [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4-lite', 'openai_api_key' => Vault::seal( 'sk-openai' ) ];
		SearchModel::set( 'text-embedding-3-small@512' );

		$search = $this->factory()->search_embeddings();

		$this->assertInstanceOf( OpenAIEmbeddings::class, $search );
		$this->assertSame( 'text-embedding-3-small@512', $search->model() );
	}

	public function test_a_chosen_model_without_a_key_adopts_the_stored_passages_on_an_upgraded_site(): void {
		$this->store( 1, 'text-embedding-3-small@512', [ [ 1.0, 0.0 ] ] );
		$this->options[ SettingsRepository::OPTION_KEY ] = [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4-lite', 'openai_api_key' => Vault::seal( 'sk-openai' ) ];

		$this->assertSame( 'text-embedding-3-small@512', $this->factory()->search_embeddings()->model() );
	}

	public function test_no_usable_model_still_says_which_key_is_missing(): void {
		$this->options[ SettingsRepository::OPTION_KEY ] = [ 'embedding_provider' => 'voyage', 'embedding_model' => 'voyage-4-lite' ];
		SearchModel::set( 'text-embedding-3-small@512' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Voyage API key is not configured.' );
		$this->factory()->search_embeddings();
	}

	public function test_stored_ids_parse_back_to_their_model(): void {
		$this->assertSame( [ 'provider' => 'openai', 'model' => 'text-embedding-3-small', 'dimensions' => 512 ], ProviderFactory::parse_model_id( 'text-embedding-3-small@512' ) );
		$this->assertSame( [ 'provider' => 'voyage', 'model' => 'voyage-4-lite', 'dimensions' => 0 ], ProviderFactory::parse_model_id( 'voyage-4-lite' ) );
		$this->assertSame( [ 'provider' => 'keyword', 'model' => 'keyword', 'dimensions' => 0 ], ProviderFactory::parse_model_id( 'keyword' ) );
		$this->assertNull( ProviderFactory::parse_model_id( 'my-own-model' ) );
		$this->assertNull( ProviderFactory::parse_model_id( 'text-embedding-3-small@big' ) );
	}

	/** @param array<string, mixed> $settings */
	private function settings( array $settings ): void {
		$this->options[ SettingsRepository::OPTION_KEY ] = $settings + [
			'openai_api_key' => Vault::seal( 'sk-openai' ),
			'voyage_api_key' => Vault::seal( 'pa-voyage' ),
		];
	}

	private function factory(): ProviderFactory {
		return new ProviderFactory( new SettingsRepository(), new HttpClient() );
	}
}
