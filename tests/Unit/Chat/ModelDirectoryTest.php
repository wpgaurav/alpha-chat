<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Providers\ModelDirectory;

final class ModelDirectoryTest extends ChatTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
	}

	public function test_open_ai_keeps_the_newest_four_versions_and_drops_non_chat_models(): void {
		$raw = array_map(
			static fn ( string $id ): array => [ 'id' => $id, 'created' => 1 ],
			[
				'gpt-5.6-luna',
				'gpt-5.6-sol',
				'gpt-5.5',
				'gpt-5.5-mini',
				'gpt-5.4',
				'gpt-5.4-2026-03-01',
				'gpt-5.2',
				'gpt-5.1',
				'gpt-4.1-mini',
				'gpt-4o',
				'o3',
				'text-embedding-3-small',
				'gpt-image-1',
				'gpt-realtime',
				'gpt-5-codex',
				'gpt-5-chat-latest',
				'whisper-1',
			]
		);

		$ids = array_column( ModelDirectory::pick( 'openai', $raw ), 'id' );

		self::assertSame( [ 'gpt-5.6-luna', 'gpt-5.6-sol', 'gpt-5.5', 'gpt-5.5-mini', 'gpt-5.4', 'gpt-5.2' ], $ids );
		self::assertSame( 'GPT-5.6 Luna · latest', ModelDirectory::pick( 'openai', $raw )[0]['label'] );
	}

	public function test_anthropic_prefers_aliases_and_uses_display_names(): void {
		$raw = [
			[ 'id' => 'claude-opus-4-7', 'label' => 'Claude Opus 4.7', 'created' => 5 ],
			[ 'id' => 'claude-sonnet-4-6', 'label' => 'Claude Sonnet 4.6', 'created' => 4 ],
			[ 'id' => 'claude-haiku-4-5-20251001', 'label' => 'Claude Haiku 4.5', 'created' => 3 ],
			[ 'id' => 'claude-haiku-4-5', 'label' => 'Claude Haiku 4.5', 'created' => 3 ],
			[ 'id' => 'claude-opus-4-1', 'label' => 'Claude Opus 4.1', 'created' => 2 ],
			[ 'id' => 'claude-3-7-sonnet-20250219', 'label' => 'Claude Sonnet 3.7', 'created' => 1 ],
		];

		self::assertSame(
			[
				[ 'id' => 'claude-opus-4-7', 'label' => 'Claude Opus 4.7 · latest' ],
				[ 'id' => 'claude-sonnet-4-6', 'label' => 'Claude Sonnet 4.6' ],
				[ 'id' => 'claude-haiku-4-5', 'label' => 'Claude Haiku 4.5' ],
				[ 'id' => 'claude-opus-4-1', 'label' => 'Claude Opus 4.1' ],
			],
			ModelDirectory::pick( 'anthropic', $raw ),
		);
	}

	public function test_versions_and_labels(): void {
		self::assertSame( '4.1', ModelDirectory::version( 'grok-4-1-fast-reasoning' ) );
		self::assertSame( '4', ModelDirectory::version( 'deepseek-v4-flash' ) );
		self::assertSame( '', ModelDirectory::version( 'deepseek-chat' ) );
		self::assertSame( 'Grok 4.1 Fast Reasoning', ModelDirectory::label( 'xai', 'grok-4-1-fast-reasoning' ) );
		self::assertSame( 'DeepSeek V4 Flash', ModelDirectory::label( 'deepseek', 'deepseek-v4-flash' ) );
		self::assertSame( 'DeepSeek Chat', ModelDirectory::label( 'deepseek', 'deepseek-chat' ) );
		// An alias without a version in its ID takes the version from its name.
		self::assertSame(
			[ [ 'id' => 'deepseek-flash', 'label' => 'DeepSeek V4.1 Flash · latest' ], [ 'id' => 'deepseek-v4-pro', 'label' => 'DeepSeek V4 Pro' ] ],
			ModelDirectory::pick( 'deepseek', [ [ 'id' => 'deepseek-flash', 'label' => 'DeepSeek-V4.1-Flash' ], [ 'id' => 'deepseek-v4-pro', 'label' => 'DeepSeek-V4-Pro' ] ] )
		);
		// Without any versioned model, every chat model is offered.
		self::assertSame( [ 'deepseek-chat', 'deepseek-reasoner' ], array_column( ModelDirectory::pick( 'deepseek', [ [ 'id' => 'deepseek-chat' ], [ 'id' => 'deepseek-reasoner' ] ] ), 'id' ) );
	}
}
