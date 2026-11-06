<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Chat\Tasks;

final class TasksTest extends ChatTestCase {

	private const SETTINGS = [ 'llm_provider' => 'openai', 'chat_model' => 'gpt-6-luna', 'reasoning_effort' => 'medium' ];

	public function test_answers_use_the_chat_model_and_thinking_level(): void {
		$this->assertSame( [ 'provider' => 'openai', 'model' => 'gpt-6-luna', 'reasoning' => 'medium' ], Tasks::resolve( self::SETTINGS, Tasks::ANSWERS ) );
	}

	public function test_defaults_keep_follow_ups_on_rules_and_titles_on_the_answer_model(): void {
		$this->assertNull( Tasks::resolve( self::SETTINGS, Tasks::FOLLOWUPS ) );
		$this->assertSame( [ 'reasoning' => 'off', 'provider' => 'openai', 'model' => 'gpt-6-luna' ], Tasks::resolve( self::SETTINGS, Tasks::TITLES ) );
	}

	public function test_each_task_can_use_its_own_model_and_level(): void {
		$settings = self::SETTINGS + [
			'task_models' => [
				'followups' => [ 'model' => 'anthropic|claude-haiku-5-5', 'reasoning' => 'off' ],
				'titles'    => [ 'model' => 'deepseek|deepseek-v4-flash', 'reasoning' => 'low' ],
			],
		];
		$this->assertSame( [ 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'reasoning' => 'off' ], Tasks::resolve( $settings, Tasks::FOLLOWUPS ) );
		$this->assertSame( [ 'provider' => 'deepseek', 'model' => 'deepseek-v4-flash', 'reasoning' => 'low' ], Tasks::resolve( $settings, Tasks::TITLES ) );
	}

	public function test_summaries_use_the_answer_model_until_changed(): void {
		$this->assertSame( [ 'reasoning' => 'low', 'provider' => 'openai', 'model' => 'gpt-6-luna' ], Tasks::resolve( self::SETTINGS, Tasks::GAPS ) );
		$settings = self::SETTINGS + [ 'task_models' => [ 'gaps' => [ 'model' => 'anthropic|claude-opus-5-5', 'reasoning' => 'high' ] ] ];
		$this->assertSame( [ 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'reasoning' => 'high' ], Tasks::resolve( $settings, Tasks::GAPS ) );
	}

	public function test_sanitize_keeps_known_choices_only(): void {
		Functions\stubs( [ 'sanitize_text_field' ] );
		$clean = Tasks::sanitize(
			[
				'followups' => [ 'model' => 'same', 'reasoning' => 'extreme' ],
				'titles'    => [ 'model' => 'rules', 'reasoning' => 'high' ],
				'unknown'   => [ 'model' => 'openai|gpt-6-luna' ],
			]
		);
		$this->assertSame(
			[
				'followups' => [ 'model' => 'same', 'reasoning' => 'low' ],
				'titles'    => [ 'model' => 'rules', 'reasoning' => 'high' ],
				'gaps'      => [ 'model' => 'same', 'reasoning' => 'low' ],
			],
			$clean,
			'Titles may run on no model: the first words of the question.'
		);
		$this->assertSame( 'rules', Tasks::sanitize( [ 'followups' => [ 'model' => 'evil|<script>' ] ] )['followups']['model'] );
		$this->assertSame( 'openai|gpt-6.1-sol', Tasks::sanitize( [ 'followups' => [ 'model' => 'openai|gpt-6.1-sol' ] ] )['followups']['model'] );
	}
}
