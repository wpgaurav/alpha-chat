<?php

declare(strict_types=1);

namespace AlphaChat\Chat;

use AlphaChat\Providers\ReasoningMap;

/**
 * The jobs Chat gives a model, each with its own model and thinking level. Answers use the main
 * Chat model and thinking level; follow-up questions, conversation titles, summaries of questions
 * Chat could not answer can use the same model or another one, and follow-ups the built-in rules
 * with no model at all.
 */
final class Tasks {

	public const ANSWERS   = 'answers';
	public const FOLLOWUPS = 'followups';
	public const TITLES    = 'titles';
	public const GAPS      = 'gaps';

	/** Use the answer model. */
	public const SAME = 'same';
	/** No model call: follow-ups run on the built-in rules, titles use the first words of the question. */
	public const RULES = 'rules';

	public const PROVIDERS = [ 'openai', 'anthropic', 'xai', 'deepseek' ];

	/** @return array<string, array{model: string, reasoning: string}> Defaults for the tasks besides answers. */
	public static function defaults(): array {
		return [
			self::FOLLOWUPS => [ 'model' => self::RULES, 'reasoning' => 'off' ],
			self::TITLES    => [ 'model' => self::SAME, 'reasoning' => 'off' ],
			self::GAPS      => [ 'model' => self::SAME, 'reasoning' => 'low' ],
		];
	}

	/** @return array<string, array{label: string, hint: string}> */
	public static function labels(): array {
		return [
			self::ANSWERS   => [ 'label' => __( 'Answers', 'alpha-chat' ), 'hint' => __( 'Replies to visitors.', 'alpha-chat' ) ],
			self::FOLLOWUPS => [ 'label' => __( 'Follow-up questions', 'alpha-chat' ), 'hint' => __( 'Turns "what about teams?" into a full search, so the right pages are found.', 'alpha-chat' ) ],
			self::TITLES    => [ 'label' => __( 'Conversation titles', 'alpha-chat' ), 'hint' => __( 'Names each conversation in the admin.', 'alpha-chat' ) ],
			self::GAPS      => [ 'label' => __( 'Unanswered question summaries', 'alpha-chat' ), 'hint' => __( 'Groups what Chat could not answer into topics, each with a page to write.', 'alpha-chat' ) ],
		];
	}

	/**
	 * The provider, model and thinking level a task runs on, or null when it runs on no model
	 * (follow-ups on the built-in rules).
	 *
	 * @param array<string, mixed> $settings Chat settings.
	 * @return array{provider: string, model: string, reasoning: string}|null
	 */
	public static function resolve( array $settings, string $task ): ?array {
		$answers = [
			'provider'  => (string) ( $settings['llm_provider'] ?? 'openai' ),
			'model'     => (string) ( $settings['chat_model'] ?? '' ),
			'reasoning' => ReasoningMap::sanitize( (string) ( $settings['reasoning_effort'] ?? ReasoningMap::DEFAULT ) ),
		];
		if ( self::ANSWERS === $task ) {
			return $answers;
		}
		$defaults = self::defaults();
		if ( ! isset( $defaults[ $task ] ) ) {
			return $answers;
		}
		$saved     = is_array( $settings['task_models'][ $task ] ?? null ) ? $settings['task_models'][ $task ] : [];
		$choice    = (string) ( $saved['model'] ?? $defaults[ $task ]['model'] );
		$reasoning = ReasoningMap::sanitize( (string) ( $saved['reasoning'] ?? $defaults[ $task ]['reasoning'] ) );
		if ( self::RULES === $choice ) {
			return self::FOLLOWUPS === $task ? null : [ 'reasoning' => $reasoning ] + $answers;
		}
		[$provider, $model] = array_pad( explode( '|', $choice, 2 ), 2, '' );
		if ( ! in_array( $provider, self::PROVIDERS, true ) || '' === $model ) {
			return [ 'reasoning' => $reasoning ] + $answers;
		}
		return [ 'provider' => $provider, 'model' => $model, 'reasoning' => $reasoning ];
	}

	/**
	 * Stored task choices: known tasks only, a model as "provider|model", "same", or "rules" (no
	 * model), and a known thinking level.
	 *
	 * @return array<string, array{model: string, reasoning: string}>
	 */
	public static function sanitize( mixed $input ): array {
		$out = [];
		foreach ( self::defaults() as $task => $default ) {
			$row             = is_array( $input ) && is_array( $input[ $task ] ?? null ) ? $input[ $task ] : [];
			$model           = sanitize_text_field( (string) ( $row['model'] ?? $default['model'] ) );
			[$provider, $id] = array_pad( explode( '|', $model, 2 ), 2, '' );
			$valid           = self::SAME === $model || self::RULES === $model
				|| ( in_array( $provider, self::PROVIDERS, true ) && preg_match( '/^[A-Za-z0-9._:\/-]{1,120}$/', $id ) === 1 );
			$out[ $task ]    = [
				'model'     => $valid ? $model : $default['model'],
				'reasoning' => ReasoningMap::sanitize( (string) ( $row['reasoning'] ?? $default['reasoning'] ) ),
			];
		}
		return $out;
	}
}
