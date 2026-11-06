<?php

declare(strict_types=1);

namespace AlphaChat\Providers;

final class ReasoningMap {

	public const DEFAULT = 'low';

	/** @var list<string> */
	public const LEVELS = [ 'off', 'low', 'medium', 'high' ];

	public static function sanitize( string $level ): string {
		$level = strtolower( trim( $level ) );
		return in_array( $level, self::LEVELS, true ) ? $level : self::DEFAULT;
	}

	/**
	 * Map the unified admin level to Chat Completions payload fields.
	 *
	 * @return array<string, mixed>
	 */
	public static function payload( string $provider, string $level, string $model = '' ): array {
		$level = self::sanitize( $level );
		// GPT-6 Astra and Sol start at "low"; only Luna and older models accept "none".
		$none = 1 !== preg_match( '/^gpt-6[\d.]*-(astra|sol)/', strtolower( $model ) );

		return match ( $provider ) {
			'openai'   => [
				'reasoning_effort' => 'off' === $level ? ( $none ? 'none' : 'low' ) : $level,
			],
			'xai'      => [
				'reasoning_effort' => 'off' === $level ? 'low' : $level,
			],
			'deepseek' => 'off' === $level
				? [
					'thinking' => [
						'type' => 'disabled',
					],
				]
				: [
					'thinking'         => [
						'type' => 'enabled',
					],
					'reasoning_effort' => 'low' === $level ? 'low' : 'high',
				],
			'anthropic' => self::anthropic( $level, strtolower( $model ) ),
			default    => [],
		};
	}

	/**
	 * The thinking level a request actually runs at: "off" only where the provider and model can
	 * really switch thinking off. GPT-6 Astra and Sol, xAI, Claude Opus 5.5 and Fable 5.1 keep a
	 * minimum of "low".
	 */
	public static function effective( string $provider, string $level, string $model = '' ): string {
		$level = self::sanitize( $level );
		if ( 'off' !== $level ) {
			return $level;
		}
		$payload  = self::payload( $provider, 'off', $model );
		$thinking = $payload['thinking']['type'] ?? '';
		return match ( true ) {
			'openai' === $provider => 'none' === ( $payload['reasoning_effort'] ?? '' ) ? 'off' : 'low', // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- match arm.
			'xai' === $provider => 'low',
			'anthropic' === $provider => isset( $payload['output_config'] ) && ! in_array( $thinking, [ 'disabled', 'between_tools' ], true )
				? 'low' : 'off',
			default => 'off',
		};
	}

	/**
	 * Output tokens to add on top of the answer for thinking, which every provider counts toward
	 * the request's output cap. Without it, a thinking model can spend the whole cap before it
	 * writes a word.
	 */
	public static function headroom( string $provider, string $level, string $model = '' ): int {
		return match ( self::effective( $provider, $level, $model ) ) {
			'low'    => 768,
			'medium' => 2048,
			'high'   => 4096,
			default  => 0,
		};
	}

	/**
	 * Claude: effort at output_config.effort on models that support it. Claude 5 models think by
	 * default; "off" disables thinking where the model allows it (Haiku 5.5, Sonnet 5, Opus 5),
	 * drops up-front thinking on Sonnet 5.5, and otherwise runs at low effort. Opus and Sonnet
	 * 4.6 to 4.8 think only when asked, so other levels turn on adaptive thinking there.
	 *
	 * @return array<string, mixed>
	 */
	private static function anthropic( string $level, string $model ): array {
		if ( 1 !== preg_match( '/^claude-(haiku|sonnet|opus|fable|mythos)-(\d+)(?:-(\d{1,2}))?(?:-|$)/', $model, $match ) ) {
			return [];
		}
		$family  = $match[1];
		$version = (int) $match[2] + ( isset( $match[3] ) ? (int) $match[3] / 10 : 0 );
		$effort  = [ 'output_config' => [ 'effort' => 'off' === $level ? 'low' : $level ] ];

		if ( $version >= 5 ) {
			if ( 'off' !== $level ) {
				return $effort;
			}
			$off = match ( true ) {
				'haiku' === $family && $version >= 5.5 => 'disabled',
				'sonnet' === $family && $version >= 5.5 => 'between_tools',
				in_array( $family, [ 'sonnet', 'opus' ], true ) && $version < 5.5 => 'disabled',
				default => '',
			};
			return '' === $off ? $effort : [ 'thinking' => [ 'type' => $off ] ] + $effort;
		}
		if ( 'off' === $level ) {
			return [];
		}
		if ( in_array( $family, [ 'opus', 'sonnet' ], true ) && $version >= 4.6 ) {
			return [ 'thinking' => [ 'type' => 'adaptive' ] ] + $effort;
		}
		return 'opus' === $family && $version >= 4.5 ? $effort : [];
	}
}
