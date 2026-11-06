<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Providers\ReasoningMap;

final class ReasoningMapTest extends ChatTestCase {

	public function test_sanitize_falls_back_to_low(): void {
		$this->assertSame( 'low', ReasoningMap::sanitize( 'xhigh' ) );
		$this->assertSame( 'low', ReasoningMap::sanitize( '' ) );
		$this->assertSame( 'high', ReasoningMap::sanitize( 'HIGH' ) );
	}

	public function test_openai_maps_off_to_none(): void {
		$this->assertSame(
			[ 'reasoning_effort' => 'none' ],
			ReasoningMap::payload( 'openai', 'off' )
		);
		$this->assertSame(
			[ 'reasoning_effort' => 'medium' ],
			ReasoningMap::payload( 'openai', 'medium' )
		);
	}

	public function test_xai_maps_off_to_low(): void {
		$this->assertSame(
			[ 'reasoning_effort' => 'low' ],
			ReasoningMap::payload( 'xai', 'off' )
		);
		$this->assertSame(
			[ 'reasoning_effort' => 'high' ],
			ReasoningMap::payload( 'xai', 'high' )
		);
	}

	public function test_deepseek_off_disables_thinking(): void {
		$this->assertSame(
			[ 'thinking' => [ 'type' => 'disabled' ] ],
			ReasoningMap::payload( 'deepseek', 'off' )
		);

		$low = ReasoningMap::payload( 'deepseek', 'low' );
		$this->assertSame( [ 'type' => 'enabled' ], $low['thinking'] );
		$this->assertSame( 'low', $low['reasoning_effort'] );

		$high = ReasoningMap::payload( 'deepseek', 'high' );
		$this->assertSame( 'high', $high['reasoning_effort'] );
	}

	public function test_off_maps_to_the_lowest_level_each_open_ai_model_accepts(): void {
		$this->assertSame( [ 'reasoning_effort' => 'none' ], ReasoningMap::payload( 'openai', 'off', 'gpt-6-luna' ) );
		$this->assertSame( [ 'reasoning_effort' => 'low' ], ReasoningMap::payload( 'openai', 'off', 'gpt-6-astra' ) );
		$this->assertSame( [ 'reasoning_effort' => 'low' ], ReasoningMap::payload( 'openai', 'off', 'gpt-6.1-sol' ) );
		$this->assertSame( [ 'reasoning_effort' => 'high' ], ReasoningMap::payload( 'openai', 'high', 'gpt-6-astra' ) );
	}

	public function test_anthropic_sends_nothing(): void {
		$this->assertSame( [], ReasoningMap::payload( 'anthropic', 'high' ) );
	}

	public function test_claude_five_sets_effort_and_switches_thinking_off_where_allowed(): void {
		$this->assertSame( [ 'output_config' => [ 'effort' => 'medium' ] ], ReasoningMap::payload( 'anthropic', 'medium', 'claude-sonnet-5-5' ) );
		$this->assertSame( [ 'thinking' => [ 'type' => 'disabled' ], 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'off', 'claude-haiku-5-5' ) );
		$this->assertSame( [ 'thinking' => [ 'type' => 'between_tools' ], 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'off', 'claude-sonnet-5-5' ) );
		$this->assertSame( [ 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'off', 'claude-opus-5-5' ) );
		$this->assertSame( [ 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'off', 'claude-fable-5-1' ) );
		$this->assertSame( [ 'thinking' => [ 'type' => 'disabled' ], 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'off', 'claude-sonnet-5' ) );
	}

	public function test_older_claude_models_think_only_when_asked(): void {
		$this->assertSame( [], ReasoningMap::payload( 'anthropic', 'off', 'claude-sonnet-4-6' ) );
		$this->assertSame( [ 'thinking' => [ 'type' => 'adaptive' ], 'output_config' => [ 'effort' => 'high' ] ], ReasoningMap::payload( 'anthropic', 'high', 'claude-opus-4-8' ) );
		$this->assertSame( [ 'output_config' => [ 'effort' => 'low' ] ], ReasoningMap::payload( 'anthropic', 'low', 'claude-opus-4-5-20251101' ) );
		$this->assertSame( [], ReasoningMap::payload( 'anthropic', 'high', 'claude-haiku-4-5-20251001' ) );
		$this->assertSame( [], ReasoningMap::payload( 'anthropic', 'high', 'claude-sonnet-4-20250514' ) );
	}

	public function test_headroom_follows_the_level_that_really_runs(): void {
		$this->assertSame( 0, ReasoningMap::headroom( 'openai', 'off', 'gpt-6-luna' ) );
		$this->assertSame( 768, ReasoningMap::headroom( 'openai', 'off', 'gpt-6-astra' ) );
		$this->assertSame( 0, ReasoningMap::headroom( 'anthropic', 'off', 'claude-haiku-5-5' ) );
		$this->assertSame( 768, ReasoningMap::headroom( 'anthropic', 'off', 'claude-opus-5-5' ) );
		$this->assertSame( 2048, ReasoningMap::headroom( 'anthropic', 'medium', 'claude-haiku-5-5' ) );
		$this->assertSame( 0, ReasoningMap::headroom( 'deepseek', 'off', 'deepseek-v4-flash' ) );
		$this->assertSame( 768, ReasoningMap::headroom( 'xai', 'off', 'grok-4.6' ) );
		$this->assertSame( 4096, ReasoningMap::headroom( 'openai', 'high', 'gpt-6.1-sol' ) );
	}
}
