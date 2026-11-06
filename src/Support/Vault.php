<?php
declare(strict_types=1);

namespace AlphaChat\Support;

/**
 * Site-bound encryption for API keys saved in the database. A sealed value becomes unreadable if
 * the site's authentication salts change; the key then has to be entered again.
 */
final class Vault {

	private const PREFIX = 'vault:v1:';

	/** The sealed value, or the plain value when this PHP has no sodium. */
	public static function seal( string $plain ): string {
		if ( '' === $plain || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Authenticated ciphertext in an option.
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * The plain value. A value saved before keys were sealed is returned as it is; a sealed value
	 * that can no longer be decrypted gives ''.
	 */
	public static function open( mixed $stored ): string {
		if ( ! is_string( $stored ) ) {
			return '';
		}
		if ( ! self::sealed( $stored ) ) {
			return $stored;
		}
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authenticated ciphertext, never code.
		$bytes = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( ! is_string( $bytes ) || strlen( $bytes ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::key(),
			);
		} catch ( \Throwable ) {
			return '';
		}
		return is_string( $plain ) ? $plain : '';
	}

	public static function sealed( mixed $stored ): bool {
		return is_string( $stored ) && str_starts_with( $stored, self::PREFIX );
	}

	private static function key(): string {
		return hash_hmac( 'sha256', 'alpha-chat-vault:' . get_current_blog_id(), wp_salt( 'auth' ), true );
	}
}
