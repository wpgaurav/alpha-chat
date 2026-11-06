<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Providers\Anthropic\AnthropicChat;

final class AnthropicChatTest extends ChatTestCase {

	public function test_parse_sse_line_reads_event_and_text_delta(): void {
		$event = AnthropicChat::parse_sse_line( 'event: content_block_delta' );
		$this->assertSame( 'content_block_delta', $event['event'] ?? null );

		$delta = AnthropicChat::parse_sse_line(
			'data: {"type":"content_block_delta","delta":{"type":"text_delta","text":"Hi"}}',
			'content_block_delta'
		);
		$this->assertSame( 'Hi', $delta['delta'] ?? null );
	}

	public function test_parse_sse_line_reads_usage_from_message_delta(): void {
		$usage = AnthropicChat::parse_sse_line(
			'data: {"type":"message_delta","usage":{"input_tokens":10,"output_tokens":4}}'
		);

		$this->assertSame( 10, $usage['usage']['prompt_tokens'] ?? null );
		$this->assertSame( 4, $usage['usage']['completion_tokens'] ?? null );
		$this->assertSame( 14, $usage['usage']['total_tokens'] ?? null );
	}

	public function test_parse_sse_line_reads_input_tokens_from_message_start(): void {
		$start = AnthropicChat::parse_sse_line(
			'data: {"type":"message_start","message":{"usage":{"input_tokens":2900,"cache_read_input_tokens":100,"output_tokens":1}}}'
		);

		$this->assertSame( [ 'prompt_tokens' => 3000, 'completion_tokens' => 1, 'total_tokens' => 3001 ], $start['usage'] ?? null );
	}

	public function test_thinking_deltas_are_not_shown_as_text(): void {
		$this->assertSame( [], AnthropicChat::parse_sse_line( 'data: {"type":"content_block_delta","delta":{"type":"thinking_delta","thinking":"Let me see"}}' ) );
	}

	public function test_an_error_event_is_reported_as_an_error(): void {
		$this->assertSame( [ 'error' => 'Overloaded' ], AnthropicChat::parse_sse_line( 'data: {"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}' ) );
		$this->assertSame( [ 'error' => 'The provider stopped the answer with an error.' ], AnthropicChat::parse_sse_line( 'data: {"error":{}}', 'error' ) );
	}

	public function test_payload_carries_effort_and_drops_sampling_while_thinking(): void {
		$chat     = new AnthropicChat( new \AlphaChat\Http\HttpClient( 30 ), 'key', 'claude-haiku-5-5' );
		$build    = new \ReflectionMethod( $chat, 'build_payload' );
		$messages = [ [ 'role' => 'system', 'content' => 'Rules' ], [ 'role' => 'user', 'content' => 'Hi' ] ];

		$on = $build->invoke( $chat, $messages, [ 'reasoning_effort' => 'medium', 'temperature' => 0.4, 'max_tokens' => 2648 ] );
		$this->assertSame( [ 'effort' => 'medium' ], $on['output_config'] );
		$this->assertArrayNotHasKey( 'temperature', $on );
		$this->assertArrayNotHasKey( 'thinking', $on );

		$old = $build->invoke( $chat, $messages, [ 'model' => 'claude-haiku-4-5-20251001', 'reasoning_effort' => 'off', 'temperature' => 0.4 ] );
		$this->assertSame( 0.4, $old['temperature'] );
		$this->assertArrayNotHasKey( 'output_config', $old );

		$adaptive = $build->invoke( $chat, $messages, [ 'model' => 'claude-sonnet-4-6', 'reasoning_effort' => 'low', 'temperature' => 0.4 ] );
		$this->assertSame( [ 'type' => 'adaptive' ], $adaptive['thinking'] );
		$this->assertArrayNotHasKey( 'temperature', $adaptive );
	}

	public function test_payload_never_sends_temperature_and_top_p_together(): void {
		$chat     = new AnthropicChat( new \AlphaChat\Http\HttpClient( 30 ), 'key', 'claude-haiku-4-5-20251001' );
		$build    = new \ReflectionMethod( $chat, 'build_payload' );
		$messages = [ [ 'role' => 'user', 'content' => 'Hi' ] ];

		// What ChatService sends for answers: a temperature and the default top_p, thinking off.
		$both = $build->invoke( $chat, $messages, [ 'reasoning_effort' => 'off', 'temperature' => 0.7, 'top_p' => 1.0, 'max_tokens' => 800 ] );
		$this->assertSame( 0.7, $both['temperature'] );
		$this->assertArrayNotHasKey( 'top_p', $both, 'Claude 4.1 and later reject temperature with top_p.' );

		$top_p = $build->invoke( $chat, $messages, [ 'reasoning_effort' => 'off', 'top_p' => 0.9 ] );
		$this->assertSame( 0.9, $top_p['top_p'], 'top_p goes when no temperature is given.' );
		$this->assertArrayNotHasKey( 'temperature', $top_p );

		$thinking = $build->invoke( $chat, $messages, [ 'model' => 'claude-sonnet-4-6', 'reasoning_effort' => 'low', 'top_p' => 0.9 ] );
		$this->assertArrayNotHasKey( 'top_p', $thinking, 'Thinking fixes sampling, so neither goes.' );
	}
}
