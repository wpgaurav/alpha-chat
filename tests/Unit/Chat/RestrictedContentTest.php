<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\KnowledgeBase\Indexer;

/** Chat answers anyone, so it never learns password-protected posts or posts another plugin restricts. */
final class RestrictedContentTest extends ChatTestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/wp-post.php';
	}

	/** @param array<string, mixed> $fields */
	private function post( array $fields ): \WP_Post {
		return new \WP_Post( (object) ( $fields + [ 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish' ] ) );
	}

	public function test_password_protected_posts_are_restricted(): void {
		$this->assertTrue( Indexer::restricted( $this->post( [ 'post_password' => 'secret' ] ) ) );
	}

	public function test_ordinary_posts_are_not_restricted(): void {
		$this->assertFalse( Indexer::restricted( $this->post( [] ) ) );
	}

	public function test_another_plugin_can_restrict_a_post(): void {
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value, \WP_Post $post ): mixed => 'alpha_chat_post_restricted' === $hook ? 'lesson' === $post->post_type : $value );

		$this->assertTrue( Indexer::restricted( $this->post( [ 'post_type' => 'lesson' ] ) ) );
		$this->assertFalse( Indexer::restricted( $this->post( [ 'post_type' => 'post' ] ) ) );
	}

	public function test_retrieved_passages_of_restricted_or_unpublished_posts_are_dropped(): void {
		$posts = [
			1 => $this->post( [ 'ID' => 1, 'post_title' => 'Open' ] ),
			2 => $this->post( [ 'ID' => 2, 'post_password' => 'secret' ] ),
			3 => $this->post( [ 'ID' => 3, 'post_status' => 'draft' ] ),
		];
		Functions\when( 'get_post' )->alias( static fn ( int $id ): ?\WP_Post => $posts[ $id ] ?? null );
		Functions\when( 'get_the_title' )->alias( static fn ( int $id ): string => 'Title ' . $id );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'is_post_type_viewable' )->justReturn( true );
		Functions\when( 'get_permalink' )->alias( static fn ( int $id ): string => 'https://example.com/' . $id . '/' );
		Functions\when( 'get_the_post_thumbnail_url' )->justReturn( false );

		$chunk  = static fn ( string $type, int $id ): array => [ 'id' => $type . ':' . $id, 'score' => 0.9, 'metadata' => [ 'source_type' => $type, 'source_id' => $id, 'content' => 'Text' ] ];
		$enrich = new \ReflectionMethod( \AlphaChat\Chat\ChatService::class, 'enrich_chunks' );
		/** @var list<array{id: string, score: float, metadata: array<string, mixed>}> $out */
		$out = $enrich->invoke( null, [ $chunk( 'post', 1 ), $chunk( 'post', 2 ), $chunk( 'post', 3 ), $chunk( 'post', 4 ), $chunk( 'faq', 9 ) ] );

		$this->assertSame( [ 'post:1', 'faq:9' ], array_column( $out, 'id' ), 'Password-protected, unpublished and deleted posts never reach the prompt.' );
		$this->assertSame( 'https://example.com/1/', $out[0]['metadata']['url'] );
	}
}
