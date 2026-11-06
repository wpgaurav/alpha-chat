<?php

declare(strict_types=1);

namespace AlphaChat\Chat;

/**
 * A daily ceiling on AI tokens (prompt plus reply), so a busy or abused widget cannot run up an
 * unbounded bill. Counted per UTC day. When the day's budget is spent, Chat stops calling the
 * provider and offers a ticket instead.
 */
final class Budget {

	public const OPTION = 'alpha_chat_usage';

	public static function exhausted( int $budget ): bool {
		return $budget > 0 && self::today() >= $budget;
	}

	/** @param array<string, mixed> $usage Provider usage, with prompt/input and completion/output token counts. */
	public static function add( array $usage ): void {
		$tokens = 0;
		foreach ( [ 'total_tokens' ] as $key ) {
			$tokens = (int) ( $usage[ $key ] ?? 0 );
		}
		if ( 0 === $tokens ) {
			foreach ( [ 'prompt_tokens', 'completion_tokens', 'input_tokens', 'output_tokens' ] as $key ) {
				$tokens += (int) ( $usage[ $key ] ?? 0 );
			}
		}
		if ( $tokens <= 0 ) {
			return;
		}
		// The value cached when this request started is a model call old; other answers finished
		// meanwhile, and adding to it would drop their tokens.
		wp_cache_delete( self::OPTION, 'options' );
		update_option( self::OPTION, [ 'date' => gmdate( 'Y-m-d' ), 'tokens' => self::today() + $tokens ], false );
	}

	public static function today(): int {
		$usage = get_option( self::OPTION, [] );
		return is_array( $usage ) && ( $usage['date'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) ( $usage['tokens'] ?? 0 ) : 0;
	}
}
