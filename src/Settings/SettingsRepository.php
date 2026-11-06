<?php
declare(strict_types=1);

namespace AlphaChat\Settings;

use AlphaChat\Chat\ResponseRules;
use AlphaChat\Chat\Tasks;
use AlphaChat\Frontend\Placement;
use AlphaChat\KnowledgeBase\PostFields;
use AlphaChat\Providers\ModelCatalog;
use AlphaChat\Providers\ReasoningMap;
use AlphaChat\Support\Vault;

/**
 * Alpha Chat settings. API keys are sealed with the site's salts and never printed back. Any
 * setting, keys included, can come from the ALPHA_CHAT_CONFIG constant in wp-config.php instead;
 * those values win and are never saved to the database.
 */
final class SettingsRepository {

	public const OPTION_KEY = 'alpha_chat_settings';
	public const CONSTANT   = 'ALPHA_CHAT_CONFIG';

	/**
	 * Resolved settings for this request.
	 *
	 * Rebuilding meant a recursive merge, a filter pass, and several get_option
	 * and translation calls on every single get(), which a chat turn makes dozens
	 * of times.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $resolved = null;

	/** @return array<string, mixed> */
	public function all(): array {
		if ( null !== $this->resolved ) {
			return $this->resolved;
		}

		$saved = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $saved ) ) {
			$saved = [];
		}

		$settings = array_replace_recursive( self::defaults(), $saved );
		// Lists replace the default list rather than merging into it by index.
		foreach ( [ 'predefined_questions', 'knowledge_post_types', 'launcher_places' ] as $key ) {
			if ( isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ) {
				$settings[ $key ] = array_values( $saved[ $key ] );
			}
		}
		foreach ( ModelCatalog::secret_keys() as $key ) {
			$settings[ $key ] = Vault::open( $settings[ $key ] ?? '' );
		}
		foreach ( self::constant() as $key => $value ) {
			if ( array_key_exists( $key, self::defaults() ) ) {
				$settings[ $key ] = $value;
			}
		}
		$settings['chat_model'] = ModelCatalog::remap_chat_model( (string) ( $settings['chat_model'] ?? '' ) );

		$this->resolved = $settings;

		return $settings;
	}

	/**
	 * Drop the per-request cache. Call after the stored option changes.
	 */
	public function flush(): void {
		$this->resolved = null;
	}

	public function get( string $key, mixed $default = null ): mixed {
		return $this->all()[ $key ] ?? $default;
	}

	/** Whether wp-config.php sets this value, so the settings screen shows it read-only. */
	public static function locked( string $key ): bool {
		return array_key_exists( $key, self::constant() );
	}

	/** @return list<string> Settings set in wp-config.php. */
	public static function locked_keys(): array {
		return array_values( array_map( 'strval', array_keys( self::constant() ) ) );
	}

	/**
	 * Seals API keys saved before keys were sealed. Runs once, on the upgrade that added sealing.
	 */
	public static function seal_stored_secrets(): void {
		$saved = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$changed = false;
		foreach ( ModelCatalog::secret_keys() as $key ) {
			$value = $saved[ $key ] ?? '';
			if ( is_string( $value ) && '' !== $value && ! Vault::sealed( $value ) ) {
				$saved[ $key ] = Vault::seal( $value );
				$changed       = $saved[ $key ] !== $value || $changed;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION_KEY, $saved, false );
		}
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function update( array $input ): array {
		$sanitized = $this->sanitize( $input );
		update_option( self::OPTION_KEY, $sanitized, false );
		$this->flush();
		return $this->all();
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize( array $input ): array {
		$defaults = self::defaults();
		$output   = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $output ) ) {
			$output = [];
		}
		$locked = self::constant();
		// Values wp-config.php sets are never stored.
		$input = array_diff_key( $input, $locked );

		$string_keys = [ 'llm_provider', 'chat_model', 'embedding_provider', 'embedding_model', 'welcome_message', 'fallback_message', 'launcher_nudge', 'contact_cta_label', 'contact_success_message', 'brand_name' ];
		foreach ( $string_keys as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$output[ $key ] = mb_substr( sanitize_text_field( (string) $input[ $key ] ), 0, 300 );
			}
		}
		if ( isset( $input['contact_notify_email'] ) ) {
			$email                          = sanitize_email( (string) $input['contact_notify_email'] );
			$output['contact_notify_email'] = is_email( $email ) ? $email : '';
		}
		if ( isset( $input['launcher_position'] ) ) {
			$output['launcher_position'] = in_array( $input['launcher_position'], [ 'left', 'center', 'right' ], true ) ? (string) $input['launcher_position'] : 'right';
		}
		// The system prompt keeps its line breaks.
		if ( isset( $input['system_prompt'] ) ) {
			$output['system_prompt'] = mb_substr( sanitize_textarea_field( (string) $input['system_prompt'] ), 0, 4000 );
		}
		if ( isset( $input['task_models'] ) ) {
			$output['task_models'] = Tasks::sanitize( $input['task_models'] );
		}
		if ( isset( $input['response_rules'] ) ) {
			$output['response_rules'] = implode( "\n", ResponseRules::lines( sanitize_textarea_field( (string) $input['response_rules'] ) ) );
		}
		if ( isset( $input['answer_length'] ) ) {
			$output['answer_length'] = in_array( $input['answer_length'], ResponseRules::LENGTHS, true ) ? (string) $input['answer_length'] : 'short';
		}
		if ( isset( $input['topic_scope'] ) ) {
			$output['topic_scope'] = in_array( $input['topic_scope'], ResponseRules::SCOPES, true ) ? (string) $input['topic_scope'] : 'site';
		}

		if ( isset( $input['reasoning_effort'] ) ) {
			$output['reasoning_effort'] = ReasoningMap::sanitize( (string) $input['reasoning_effort'] );
		}

		// An explicit opt-in to erase a stored key. Without it, a blank value is
		// treated as "unchanged" so the masked round-trip cannot wipe a secret —
		// which previously left no way at all to remove one.
		$clear = [];
		if ( isset( $input['clear_secrets'] ) && is_array( $input['clear_secrets'] ) ) {
			$clear = array_map( 'strval', $input['clear_secrets'] );
		}

		$secret_keys = ModelCatalog::secret_keys();
		foreach ( $secret_keys as $key ) {
			if ( in_array( $key, $clear, true ) ) {
				$output[ $key ] = '';
				continue;
			}
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = trim( (string) $input[ $key ] );
			if ( '' === $value || str_contains( $value, '•' ) ) {
				continue;
			}
			if ( 1 === preg_match( '/\s/', $value ) || strlen( $value ) > 300 ) {
				throw new \InvalidArgumentException( 'An API key is one value without spaces.' );
			}
			$output[ $key ] = Vault::seal( $value );
		}

		$bool_keys = [ 'chat_enabled', 'moderation_enabled', 'show_launcher', 'contact_form_enabled', 'ai_thread_titles', 'ask_clarifying', 'suggest_handoff', 'gap_summaries' ];
		foreach ( $bool_keys as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$output[ $key ] = in_array( $input[ $key ], [ true, 1, '1', 'on', 'true' ], true );
			}
		}

		$float_keys = [
			'temperature'                => [ 0.0, 2.0 ],
			'top_p'                      => [ 0.0, 1.0 ],
			'similarity_score_threshold' => [ 0.0, 1.0 ],
		];
		foreach ( $float_keys as $key => [ $min, $max ] ) {
			if ( isset( $input[ $key ] ) ) {
				$output[ $key ] = max( $min, min( $max, (float) $input[ $key ] ) );
			}
		}

		$int_keys = [
			'max_context_chunks'   => [ 1, 20 ],
			'chunk_size_tokens'    => [ 64, 2048 ],
			'chunk_overlap_tokens' => [ 0, 512 ],
			'max_response_tokens'  => [ 64, 4096 ],
			'message_max_chars'    => [ 200, 8000 ],
			'max_turns'            => [ 2, 100 ],
			'daily_token_budget'   => [ 0, 50000000 ],
			'retention_days'       => [ 0, 3650 ],
		];
		foreach ( $int_keys as $key => [ $min, $max ] ) {
			if ( isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ) {
				$output[ $key ] = max( $min, min( $max, (int) $input[ $key ] ) );
			}
		}

		if ( isset( $input['predefined_questions'] ) && is_array( $input['predefined_questions'] ) ) {
			$output['predefined_questions'] = array_slice(
				array_values(
					array_filter(
						array_map( static fn ( $q ): string => mb_substr( sanitize_text_field( (string) $q ), 0, 120 ), $input['predefined_questions'] ),
						static fn ( string $q ): bool => '' !== $q
					)
				),
				0,
				6
			);
		}

		if ( isset( $input['knowledge_hidden_fields'] ) ) {
			$output['knowledge_hidden_fields'] = implode( "\n", array_slice( PostFields::names( (string) $input['knowledge_hidden_fields'] ), 0, 200 ) );
		}
		if ( isset( $input['knowledge_post_types'] ) && is_array( $input['knowledge_post_types'] ) ) {
			$output['knowledge_post_types'] = array_values( array_intersect( array_map( 'strval', $input['knowledge_post_types'] ), array_keys( self::post_types() ) ) );
		}
		if ( isset( $input['launcher_places'] ) && is_array( $input['launcher_places'] ) ) {
			$output['launcher_places'] = array_values( array_intersect( array_map( 'strval', $input['launcher_places'] ), array_keys( Placement::choices() ) ) );
		}
		foreach ( [ 'launcher_paths', 'launcher_exclude' ] as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$lines          = preg_split( '/\R/', sanitize_textarea_field( (string) $input[ $key ] ) ) ?: [];
				$lines          = array_filter( array_map( static fn ( string $line ): string => mb_substr( trim( $line ), 0, 300 ), $lines ), static fn ( string $line ): bool => '' !== $line );
				$output[ $key ] = implode( "\n", array_slice( array_values( array_unique( $lines ) ), 0, 50 ) );
			}
		}

		if ( isset( $input['launcher_devices'] ) && is_array( $input['launcher_devices'] ) ) {
			$devices = [];
			foreach ( [ 'desktop', 'tablet', 'mobile' ] as $device ) {
				// Absent means unchanged-from-default (visible), not "off".
				$devices[ $device ] = array_key_exists( $device, $input['launcher_devices'] )
					? (bool) $input['launcher_devices'][ $device ]
					: true;
			}
			$output['launcher_devices'] = $devices;
		}

		if ( isset( $input['launcher_offset'] ) && is_array( $input['launcher_offset'] ) ) {
			$stored = is_array( $output['launcher_offset'] ?? null ) ? $output['launcher_offset'] : [];
			$offset = [];
			foreach ( $defaults['launcher_offset'] as $edge => $fallback ) {
				// Absent means unchanged, so a partial payload cannot silently
				// reset the three edges it did not mention.
				if ( ! array_key_exists( $edge, $input['launcher_offset'] ) ) {
					$offset[ $edge ] = array_key_exists( $edge, $stored ) ? (int) $stored[ $edge ] : (int) $fallback;
					continue;
				}
				$offset[ $edge ] = max( 0, min( 400, (int) $input['launcher_offset'][ $edge ] ) );
			}
			$output['launcher_offset'] = $offset;
		}

		if ( isset( $input['colors'] ) && is_array( $input['colors'] ) ) {
			$colors = [];
			foreach ( $defaults['colors'] as $color_key => $default_color ) {
				$colors[ $color_key ] = isset( $input['colors'][ $color_key ] )
					? self::sanitize_hex_color( (string) $input['colors'][ $color_key ], $default_color )
					: $default_color;
			}
			$output['colors'] = $colors;
		}

		/**
		 * Filter the sanitized settings before they are returned.
		 *
		 * @param array<string, mixed> $output Sanitized output.
		 * @param array<string, mixed> $input  Raw input.
		 */
		return (array) apply_filters( 'alpha_chat_settings_sanitize', $output, $input );
	}

	/** @return array<string, string> Public post types Chat can learn from, by name => label. */
	public static function post_types(): array {
		$types = [];
		foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name ) {
				$types[ $type->name ] = (string) $type->labels->name;
			}
		}
		return $types;
	}

	/** @return array<string, mixed> Settings from the ALPHA_CHAT_CONFIG constant. */
	private static function constant(): array {
		if ( ! defined( self::CONSTANT ) ) {
			return [];
		}
		$value = constant( self::CONSTANT );
		return is_array( $value ) ? $value : [];
	}

	private static function sanitize_hex_color( string $value, string $fallback ): string {
		$color = sanitize_hex_color( $value );
		return is_string( $color ) ? $color : $fallback;
	}

	/**
	 * Mask a secret for display.
	 *
	 * Fixed width on purpose: a length-proportional mask told anyone who could
	 * read the settings how long the real key is.
	 */
	public static function mask_secret( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		return str_repeat( '•', 16 );
	}

	/**
	 * @param array<string, mixed> $settings
	 *
	 * @return array<string, mixed>
	 */
	public function mask_secrets_for_display( array $settings ): array {
		foreach ( ModelCatalog::secret_keys() as $key ) {
			if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$settings[ $key ] = self::mask_secret( $settings[ $key ] );
			}
		}
		return $settings;
	}

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return (array) apply_filters(
			'alpha_chat_default_settings',
			[
				'llm_provider'               => 'openai',
				'chat_enabled'               => true,
				'show_launcher'              => false,
				'launcher_nudge'             => __( 'Ask anything…', 'alpha-chat' ),
				'launcher_position'          => 'right',
				'launcher_devices'           => [
					'desktop' => true,
					'tablet'  => true,
					'mobile'  => true,
				],
				'launcher_offset'            => [
					'bottom'        => 20,
					'side'          => 20,
					'mobile_bottom' => 20,
					'mobile_side'   => 20,
				],
				'ai_thread_titles'           => true,
				'brand_name'                 => get_bloginfo( 'name' ),
				'contact_form_enabled'       => true,
				'contact_cta_label'          => __( 'Still need help? Email us', 'alpha-chat' ),
				'contact_success_message'    => __( 'Thanks! We\'ll get back to you soon.', 'alpha-chat' ),
				'contact_notify_email'       => (string) get_option( 'admin_email' ),
				'moderation_enabled'         => true,
				'openai_api_key'             => '',
				'anthropic_api_key'          => '',
				'xai_api_key'                => '',
				'deepseek_api_key'           => '',
				'voyage_api_key'             => '',
				'chat_model'                 => 'gpt-6-luna',
				'reasoning_effort'           => ReasoningMap::DEFAULT,
				'embedding_provider'         => 'openai',
				'embedding_model'            => 'text-embedding-3-small',
				'temperature'                => 0.7,
				'top_p'                      => 1.0,
				'max_response_tokens'        => 1600,
				'max_context_chunks'         => 5,
				'chunk_size_tokens'          => 400,
				'chunk_overlap_tokens'       => 50,
				'similarity_score_threshold' => 0.4,
				'welcome_message'            => __( 'Hi! How can I help you today?', 'alpha-chat' ),
				'fallback_message'           => __( "Sorry, I couldn't find an answer for that.", 'alpha-chat' ),
				// Added after the built-in answer rules; the rules already keep answers grounded.
				'system_prompt'              => '',
				'predefined_questions'       => [],
				// How Chat answers.
				'answer_length'              => 'short',
				'topic_scope'                => 'site',
				'ask_clarifying'             => true,
				'suggest_handoff'            => true,
				'response_rules'             => '',
				'task_models'                => Tasks::defaults(),
				// Limits.
				'message_max_chars'          => 2000,
				'max_turns'                  => 30,
				'daily_token_budget'         => 500000,
				'retention_days'             => 180,
				// Knowledge.
				'knowledge_post_types'       => [],
				'knowledge_hidden_fields'    => '',
				// Insights.
				'gap_summaries'              => false,
				// Where the floating launcher shows.
				'launcher_places'            => [ Placement::SITEWIDE ],
				'launcher_paths'             => '',
				'launcher_exclude'           => '',
				'colors'                     => [
					'background'       => '#ffffff',
					'assistant_bubble' => '#eef2ff',
					'user_bubble'      => '#1f2937',
					'accent'           => '#4f46e5',
				],
			]
		);
	}
}
