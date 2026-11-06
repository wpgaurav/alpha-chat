<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;

/** WordPress functions the Chat settings, logger and text helpers call, as plain doubles. */
final class WordPressDoubles {

	public static function register(): void {
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		// Core Support seals saved API keys with the site's Vault.
		Functions\when( 'wp_salt' )->justReturn( 'qa-auth-salt' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_post_types' )->justReturn( [] );
		Functions\when( 'get_the_terms' )->justReturn( false );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_registered_meta_keys' )->justReturn( [] );
		// No Advanced Custom Fields groups unless a test sets some up.
		Functions\when( 'acf_get_field_groups' )->justReturn( [] );
		Functions\when( 'wp_json_encode' )->alias( static fn ( mixed $value ): string|false => json_encode( $value ) );
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( string $text, bool $remove_breaks = false ): string {
				$text = strip_tags( $text );
				return trim( $remove_breaks ? (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text );
			}
		);
	}
}
