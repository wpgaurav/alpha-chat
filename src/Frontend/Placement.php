<?php

declare(strict_types=1);

namespace AlphaChat\Frontend;

use AlphaChat\Settings\SettingsRepository;

/**
 * Where the floating chat button appears: every page, or chosen areas (the home page, the blog,
 * single posts of a type), plus extra addresses, and addresses where it never appears.
 */
final class Placement {

	public const SITEWIDE = 'sitewide';

	/** @return array<string, string> Area key => label. */
	public static function choices(): array {
		$choices = [
			self::SITEWIDE => __( 'Every page', 'alpha-chat' ),
			'blog'         => __( 'Blog and archives', 'alpha-chat' ),
			'front'        => __( 'Home page', 'alpha-chat' ),
		];
		foreach ( SettingsRepository::post_types() as $name => $label ) {
			$choices[ 'type:' . $name ] = $label;
		}
		return $choices;
	}

	/**
	 * @param list<string> $places Area keys from choices().
	 * @param string $include Extra addresses, one per line.
	 * @param string $exclude Addresses where the button never shows, one per line.
	 */
	public static function matches( array $places, string $include, string $exclude, string $path ): bool {
		if ( self::listed( $exclude, $path ) ) {
			return false;
		}
		if ( in_array( self::SITEWIDE, $places, true ) || self::listed( $include, $path ) ) {
			return true;
		}
		foreach ( $places as $place ) {
			if ( self::in_area( $place ) ) {
				return true;
			}
		}
		return false;
	}

	/** The current request's path, such as /docs/core-forms/. */
	public static function path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}

	/**
	 * Whether $path matches a line: an exact path, or a path ending in * for everything that starts
	 * with it. Full addresses work too; only their path is compared.
	 */
	public static function listed( string $lines, string $path ): bool {
		$path = self::normalize( $path );
		foreach ( preg_split( '/\R/', $lines ) ?: [] as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$wildcard = str_ends_with( $line, '*' );
			$pattern  = $wildcard ? rtrim( substr( $line, 0, -1 ) ) : $line;
			if ( str_contains( $pattern, '://' ) ) {
				$pattern = (string) wp_parse_url( $pattern, PHP_URL_PATH );
			}
			$pattern = '/' . ltrim( $pattern, '/' );
			if ( $wildcard ? str_starts_with( $path, strtolower( $pattern ) ) : self::normalize( $pattern ) === $path ) {
				return true;
			}
		}
		return false;
	}

	private static function in_area( string $place ): bool {
		return match ( true ) {
			'front' === $place => is_front_page(),
			'blog' === $place => is_home() || is_archive() || is_search(),
			str_starts_with( $place, 'type:' ) => is_singular( substr( $place, 5 ) ),
			default => false,
		};
	}

	private static function normalize( string $path ): string {
		return strtolower( trailingslashit( '/' . ltrim( $path, '/' ) ) );
	}
}
