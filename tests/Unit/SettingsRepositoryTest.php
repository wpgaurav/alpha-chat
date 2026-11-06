<?php
declare(strict_types=1);

namespace AlphaChat\Tests\Unit;

use AlphaChat\Settings\SettingsRepository;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class SettingsRepositoryTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) );
		Functions\when( 'esc_url_raw' )->returnArg( 1 );
		Functions\when( 'wp_salt' )->justReturn( 'test-auth-salt' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'sanitize_hex_color' )->alias(
			static function ( string $value ): ?string {
				return preg_match( '/^#(?:[0-9a-fA-F]{3}){1,2}$/', $value ) === 1 ? $value : null;
			}
		);

		Filters\expectApplied( 'alpha_chat_default_settings' )
			->zeroOrMoreTimes()
			->andReturnFirstArg();
		Filters\expectApplied( 'alpha_chat_settings_sanitize' )
			->zeroOrMoreTimes()
			->andReturnFirstArg();
	}

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	public function test_defaults_contain_expected_keys(): void {
		$defaults = SettingsRepository::defaults();
		$this->assertArrayHasKey( 'llm_provider', $defaults );
		$this->assertArrayHasKey( 'chat_model', $defaults );
		$this->assertArrayHasKey( 'similarity_score_threshold', $defaults );
		$this->assertArrayHasKey( 'colors', $defaults );
		$this->assertArrayHasKey( 'xai_api_key', $defaults );
		$this->assertArrayHasKey( 'deepseek_api_key', $defaults );
		$this->assertArrayHasKey( 'voyage_api_key', $defaults );
		$this->assertSame( 'openai', $defaults['embedding_provider'] );
		$this->assertSame( 'low', $defaults['reasoning_effort'] );
		$this->assertSame( 'gpt-6-luna', $defaults['chat_model'] );
		$this->assertSame( 'short', $defaults['answer_length'] );
		$this->assertSame( 2000, $defaults['message_max_chars'] );
		$this->assertSame( 180, $defaults['retention_days'] );
		$this->assertSame( [], $defaults['knowledge_post_types'] );
	}

	public function test_mask_secret_returns_bullets(): void {
		$this->assertSame( '', SettingsRepository::mask_secret( '' ) );
		$this->assertSame( str_repeat( '•', 16 ), SettingsRepository::mask_secret( 'a' ) );
	}

	public function test_mask_secret_does_not_leak_key_length(): void {
		$short = SettingsRepository::mask_secret( 'a' );
		$long  = SettingsRepository::mask_secret( str_repeat( 'a', 100 ) );

		$this->assertSame( $short, $long );
	}

	public function test_mask_secrets_for_display_masks_api_keys(): void {
		$repo   = new SettingsRepository();
		$masked = $repo->mask_secrets_for_display(
			[
				'openai_api_key'    => 'sk-abcdef1234567890',
				'anthropic_api_key' => '',
				'xai_api_key'       => 'xai-secret-key',
				'deepseek_api_key'  => 'sk-deepseek-secret',
				'voyage_api_key'    => 'pa-voyage-secret',
				'other'             => 'keep me',
			]
		);

		$this->assertStringContainsString( '•', $masked['openai_api_key'] );
		$this->assertSame( '', $masked['anthropic_api_key'] );
		$this->assertStringContainsString( '•', $masked['xai_api_key'] );
		$this->assertStringContainsString( '•', $masked['deepseek_api_key'] );
		$this->assertStringContainsString( '•', $masked['voyage_api_key'] );
		$this->assertSame( 'keep me', $masked['other'] );
	}

	public function test_sanitize_clamps_ranges(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key ? 'admin@example.com' : []
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize(
			[
				'temperature'                => 9.9,
				'top_p'                      => -1.0,
				'similarity_score_threshold' => 0.55,
				'max_context_chunks'         => 999,
				'max_response_tokens'        => 10,
			]
		);

		$this->assertSame( 2.0, $sanitized['temperature'] );
		$this->assertSame( 0.0, $sanitized['top_p'] );
		$this->assertEqualsWithDelta( 0.55, $sanitized['similarity_score_threshold'], 0.0001 );
		$this->assertSame( 20, $sanitized['max_context_chunks'] );
		$this->assertSame( 64, $sanitized['max_response_tokens'] );
	}

	public function test_sanitize_preserves_existing_secret_when_bullet_placeholder_submitted(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key
				? 'admin@example.com'
				: [ 'openai_api_key' => 'sk-existing' ]
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize( [ 'openai_api_key' => str_repeat( '•', 12 ) ] );

		$this->assertSame( 'sk-existing', $sanitized['openai_api_key'] );
	}

	public function test_sanitize_preserves_new_provider_secrets_when_bullets_submitted(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key
				? 'admin@example.com'
				: [
					'xai_api_key'      => 'xai-existing',
					'deepseek_api_key' => 'ds-existing',
				]
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize(
			[
				'xai_api_key'      => str_repeat( '•', 12 ),
				'deepseek_api_key' => str_repeat( '•', 12 ),
			]
		);

		$this->assertSame( 'xai-existing', $sanitized['xai_api_key'] );
		$this->assertSame( 'ds-existing', $sanitized['deepseek_api_key'] );
	}

	public function test_all_remaps_retired_openai_models_without_rewriting_option(): void {
		$stored = [ 'chat_model' => 'gpt-5.4-mini' ];

		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = null ) use ( &$stored ): mixed {
				if ( 'admin_email' === $key ) {
					return 'admin@example.com';
				}
				if ( SettingsRepository::OPTION_KEY === $key ) {
					return $stored;
				}
				return $fallback ?? '';
			}
		);

		$repo = new SettingsRepository();

		$this->assertSame( 'gpt-5.6-luna', $repo->get( 'chat_model' ) );
		$this->assertSame( 'gpt-5.4-mini', $stored['chat_model'] );
	}

	public function test_sanitize_rejects_vendor_only_reasoning_levels(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key ? 'admin@example.com' : []
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize( [ 'reasoning_effort' => 'xhigh' ] );

		$this->assertSame( 'low', $sanitized['reasoning_effort'] );
	}

	public function test_sanitize_accepts_new_secret(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key ? 'admin@example.com' : []
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize( [ 'openai_api_key' => 'sk-new-value' ] );

		$this->assertStringStartsWith( 'vault:v1:', $sanitized['openai_api_key'], 'Keys are stored sealed.' );
		$this->assertSame( 'sk-new-value', \AlphaChat\Support\Vault::open( $sanitized['openai_api_key'] ) );
	}

	public function test_sanitize_rejects_a_key_with_spaces(): void {
		Functions\when( 'get_option' )->alias( static fn ( string $key ): mixed => 'admin_email' === $key ? '' : [] );

		$this->expectException( \InvalidArgumentException::class );
		( new SettingsRepository() )->sanitize( [ 'openai_api_key' => 'sk-new value' ] );
	}

	public function test_a_key_saved_before_sealing_is_still_read(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): mixed => 'alpha_chat_settings' === $key ? [ 'openai_api_key' => 'sk-plain' ] : ''
		);

		$this->assertSame( 'sk-plain', ( new SettingsRepository() )->get( 'openai_api_key' ) );
	}

	public function test_sanitize_bool_coerces_truthy_values(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key ? 'admin@example.com' : []
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize(
			[
				'chat_enabled'       => 1,
				'moderation_enabled' => '',
			]
		);

		$this->assertTrue( $sanitized['chat_enabled'] );
		$this->assertFalse( $sanitized['moderation_enabled'] );
	}

	public function test_launcher_offset_defaults_reproduce_the_previous_position(): void {
		$defaults = SettingsRepository::defaults();

		$this->assertSame(
			[
				'bottom'        => 20,
				'side'          => 20,
				'mobile_bottom' => 20,
				'mobile_side'   => 20,
			],
			$defaults['launcher_offset']
		);
	}

	public function test_sanitize_clamps_launcher_offset(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key ? 'admin@example.com' : []
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize(
			[
				'launcher_offset' => [
					'bottom'        => 9999,
					'side'          => -40,
					'mobile_bottom' => '72',
					'mobile_side'   => 16.9,
				],
			]
		);

		$this->assertSame(
			[
				'bottom'        => 400,
				'side'          => 0,
				'mobile_bottom' => 72,
				'mobile_side'   => 16,
			],
			$sanitized['launcher_offset']
		);
	}

	public function test_sanitize_keeps_launcher_offset_edges_absent_from_the_payload(): void {
		Functions\when( 'get_option' )->alias(
			static fn ( string $key ): string|array => 'admin_email' === $key
				? 'admin@example.com'
				: [
					'launcher_offset' => [
						'bottom'        => 30,
						'side'          => 40,
						'mobile_bottom' => 90,
						'mobile_side'   => 10,
					],
				]
		);

		$repo      = new SettingsRepository();
		$sanitized = $repo->sanitize( [ 'launcher_offset' => [ 'mobile_bottom' => 120 ] ] );

		$this->assertSame(
			[
				'bottom'        => 30,
				'side'          => 40,
				'mobile_bottom' => 120,
				'mobile_side'   => 10,
			],
			$sanitized['launcher_offset']
		);
	}
}
