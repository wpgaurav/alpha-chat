<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use AlphaChat\Http\HttpClient;
use AlphaChat\KnowledgeBase\Indexer;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Logger;
use AlphaChat\Text\Chunker;
use AlphaChat\Text\TokenCounter;

/** Every passage starts with its doc title and product, and passages follow H2 and H3 sections. */
final class ChunkContextTest extends ChatTestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/wp-post.php';
		WordPressDoubles::register();
		Functions\when( 'get_option' )->alias( static fn ( string $name ): mixed => 'admin_email' === $name ? '' : [] );
	}

	public function test_sections_split_at_h2_and_h3_with_their_heading_path(): void {
		$sections = Chunker::sections(
			'<p>Intro.</p><h2 id="a">Install</h2><p>Upload the zip.</p>'
			. '<h3>On multisite</h3><p>Network activate.</p><h2>Renew &amp; upgrade</h2><p>Open Account.</p>'
		);

		$this->assertSame( [ '', 'Install', 'Install › On multisite', 'Renew & upgrade' ], array_column( $sections, 'heading' ) );
		$this->assertSame( "Install\nUpload the zip.", $sections[1]['text'] );
		$this->assertSame( "On multisite\nNetwork activate.", $sections[2]['text'] );
	}

	public function test_blocks_are_separated_when_tags_are_removed(): void {
		$this->assertSame( "One.\nTwo.\n", Chunker::sections( '<p>One.</p><p>Two.</p>' )[0]['text'] . "\n" );
	}

	public function test_every_chunk_starts_with_the_context_once(): void {
		$chunker = new Chunker( new TokenCounter(), 60, 0 );
		$long    = str_repeat( 'Each license covers one site and renews every year. ', 20 );
		$chunks  = $chunker->split_sections(
			[
				[ 'heading' => '', 'text' => 'Intro paragraph.' ],
				[ 'heading' => 'Install', 'text' => "Install\nUpload the zip." ],
				[ 'heading' => 'Licenses', 'text' => "Licenses\n" . $long ],
			],
			'Core Forms › Getting started'
		);

		$this->assertGreaterThan( 3, count( $chunks ) );
		foreach ( $chunks as $chunk ) {
			$this->assertStringStartsWith( 'Core Forms › Getting started', $chunk );
			$this->assertSame( 1, substr_count( $chunk, 'Core Forms › Getting started' ), 'The title is not repeated in the first chunk.' );
		}
		// The two short sections share one chunk; the long one starts its own.
		$this->assertSame( "Core Forms › Getting started\n\nIntro paragraph.\n\nInstall Upload the zip.", $chunks[0] );
		$this->assertStringStartsWith( "Core Forms › Getting started\n\nLicenses Each license", $chunks[1] );
		// Later pieces of a long section carry its heading.
		$this->assertStringStartsWith( "Core Forms › Getting started › Licenses\n\nEach license", $chunks[2] );
	}

	public function test_chunks_stay_within_the_size_with_their_context(): void {
		$counter = new TokenCounter();
		$chunks  = ( new Chunker( $counter, 80, 10 ) )->split_sections(
			[ [ 'heading' => 'Setup', 'text' => str_repeat( 'Configure the mailbox before you invite agents. ', 40 ) ] ],
			'A long product name › A long documentation page title'
		);
		foreach ( $chunks as $chunk ) {
			// The heading path on later pieces is the only part outside the budget.
			$this->assertLessThanOrEqual( 80 + $counter->count( ' › Setup' ), $counter->count( $chunk ) );
		}
	}

	public function test_context_is_the_decoded_title(): void {
		$post = new \WP_Post( (object) [ 'ID' => 1, 'post_title' => 'Install &amp; activate', 'post_type' => 'page' ] );
		$this->assertSame( 'Install & activate', Indexer::context( $post ) );
	}

	public function test_context_can_be_filtered(): void {
		Filters\expectApplied( 'alpha_chat_chunk_context' )->once()->andReturn( 'Custom › Title' );
		$this->assertSame( 'Custom › Title', Indexer::context( new \WP_Post( (object) [ 'ID' => 1, 'post_title' => 'Title' ] ) ) );
	}

	public function test_indexer_passages_start_with_the_title_and_store_facts_come_first(): void {
		Filters\expectApplied( 'alpha_chat_product_facts' )->andReturn( [ 'Price: $39.00' ] );
		$settings = new SettingsRepository();
		$indexer  = new Indexer( new ProviderFactory( $settings, new HttpClient() ), $settings, new TokenCounter(), new Logger() );
		$post     = new \WP_Post( (object) [ 'ID' => 5, 'post_title' => 'Core Forms Pro', 'post_type' => 'product', 'post_content' => '<h2>Features</h2><p>Unlimited forms.</p>' ] );

		$chunks = $indexer->chunks( $post );

		$this->assertSame( [ "Core Forms Pro\n\nProduct facts (from the store): - Price: $39.00\n\nFeatures Unlimited forms." ], $chunks );
	}

	public function test_posts_without_content_are_learned_from_their_excerpt_terms_and_fields(): void {
		$taxonomy = (object) [ 'name' => 'tool_type', 'public' => true, 'show_ui' => true, 'labels' => (object) [ 'name' => 'Tool types' ] ];
		Functions\when( 'get_object_taxonomies' )->justReturn( [ 'tool_type' => $taxonomy ] );
		Functions\when( 'get_the_terms' )->justReturn( [ new \WP_Term( (object) [ 'name' => 'Hosting' ] ), new \WP_Term( (object) [ 'name' => 'WordPress &amp; more' ] ) ] );
		Functions\when( 'get_registered_meta_keys' )->justReturn( [ 'coupon' => [ 'description' => 'Coupon code' ], '_internal' => [], 'notes' => [] ] );
		Functions\when( 'get_post_meta' )->alias( static fn ( int $id, string $key ): string => [ 'coupon' => 'SAVE20', '_internal' => 'secret', 'notes' => 'Internal only' ][ $key ] ?? '' );
		Functions\when( 'get_option' )->alias( static fn ( string $name ): mixed => SettingsRepository::OPTION_KEY === $name ? [ 'knowledge_hidden_fields' => "notes\nother" ] : ( 'admin_email' === $name ? '' : [] ) );
		$settings = new SettingsRepository();
		$indexer  = new Indexer( new ProviderFactory( $settings, new HttpClient() ), $settings, new TokenCounter(), new Logger() );
		$post     = new \WP_Post( (object) [ 'ID' => 9, 'post_title' => 'Acme Hosting', 'post_type' => 'tool', 'post_content' => '', 'post_excerpt' => 'Managed <b>WordPress</b> hosting.' ] );

		$this->assertSame( [ "Acme Hosting\n\nSummary: Managed WordPress hosting. Details: - Tool types: Hosting, WordPress & more - Coupon code: SAVE20" ], $indexer->chunks( $post ) );
	}
}
