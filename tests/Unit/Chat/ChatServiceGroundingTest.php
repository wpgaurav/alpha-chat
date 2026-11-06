<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Chat\ChatService;
use ReflectionMethod;

/** Under "Only what this site's content covers", what counts as something on the site to answer from. */
final class ChatServiceGroundingTest extends ChatTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) );
	}

	private function call( string $method, mixed ...$args ): bool {
		return (bool) ( new ReflectionMethod( ChatService::class, $method ) )->invoke( null, ...$args );
	}

	/** @return list<array<string, mixed>> */
	private function faqs(): array {
		return [ [ 'id' => 1, 'question' => 'How do refunds work for a license?', 'answer' => 'Within 30 days.', 'sort_order' => 0, 'enabled' => true, 'created_at' => '', 'updated_at' => '' ] ];
	}

	public function test_common_words_do_not_match_a_question(): void {
		$this->assertFalse( $this->call( 'faq_matches', $this->faqs(), 'How do I bake bread?' ) );
		$this->assertFalse( $this->call( 'faq_matches', $this->faqs(), 'what is osmosis' ) );
	}

	public function test_shared_meaningful_words_match(): void {
		$this->assertTrue( $this->call( 'faq_matches', $this->faqs(), 'Can I get refunds on my license?' ) );
		$this->assertTrue( $this->call( 'faq_matches', $this->faqs(), 'refunds?' ) );
		$this->assertFalse( $this->call( 'faq_matches', $this->faqs(), 'refunds for bread' ) );
	}

	public function test_a_page_counts_only_when_the_question_is_about_it(): void {
		$page = [ 'url' => 'https://example.com/docs/install/', 'title' => 'Install the plugin', 'content' => 'Upload the plugin ZIP under Plugins, then activate it.', 'post_id' => 4 ];

		$this->assertFalse( $this->call( 'page_matches', $page, 'definition of osmosis' ) );
		$this->assertTrue( $this->call( 'page_matches', $page, 'How do I activate the plugin?' ) );
		$this->assertTrue( $this->call( 'page_matches', $page, 'Can you summarize this?' ) );
		$this->assertFalse( $this->call( 'page_matches', null, 'Can you summarize this?' ) );
		$this->assertFalse( $this->call( 'page_matches', [ 'url' => 'https://example.com/', 'title' => 'Home', 'content' => '', 'post_id' => 0 ], 'summarize this' ) );
	}
}
