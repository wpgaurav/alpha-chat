<?php

declare(strict_types=1);

namespace AlphaChat\Providers;

/**
 * Live model lists. With a provider's API key saved, its /models endpoint is read once a day (and
 * right after the key changes), and the model menu shows the newest version with up to three
 * previous versions, every tier of each. Providers without a key, or whose list cannot be read,
 * keep the built-in list in ModelCatalog.
 */
final class ModelDirectory {

	public const OPTION = 'alpha_chat_models';
	public const HOOK   = 'alpha_chat_models_refresh';
	/** The newest version plus up to three previous ones. */
	public const VERSIONS = 4;

	private const ENDPOINTS = [
		'openai'    => 'https://api.openai.com/v1/models',
		'anthropic' => 'https://api.anthropic.com/v1/models?limit=1000',
		'xai'       => 'https://api.x.ai/v1/models',
		'deepseek'  => 'https://api.deepseek.com/models',
	];
	private const PREFIXES  = [ 'openai' => 'gpt-', 'anthropic' => 'claude', 'xai' => 'grok', 'deepseek' => 'deepseek' ];
	/** Models that are not for chat: speech, images, embeddings, search, coding agents and the like. */
	private const NOT_CHAT = '/(embed|tts|whisper|dall-e|image|audio|realtime|transcribe|moderation|search|instruct|codex|computer-use|vision|babbage|davinci|deep-research|sora|video|-latest$|^gpt-oss)/';

	public static function register(): void {
		add_action(
			self::HOOK,
			static function (): void {
				self::refresh();
			}
		);
		\AlphaChat\Scheduler\Recurring::ensure( self::HOOK, DAY_IN_SECONDS );
	}

	/** @return list<array{id: string, label: string}>|null The live list for a provider, or null to use the built-in one. */
	public static function models( string $provider ): ?array {
		$stored = get_option( self::OPTION, [] );
		$models = is_array( $stored ) && isset( $stored[ $provider ]['models'] ) && is_array( $stored[ $provider ]['models'] ) ? $stored[ $provider ]['models'] : [];
		$list   = [];
		foreach ( $models as $model ) {
			if ( is_array( $model ) && is_string( $model['id'] ?? null ) && is_string( $model['label'] ?? null ) ) {
				$list[] = [ 'id' => $model['id'], 'label' => $model['label'] ];
			}
		}
		return [] !== $list ? $list : null;
	}

	/** @return array{checked: int, errors: array<string, string>} When the lists were last read, and what failed. */
	public static function status(): array {
		$stored  = get_option( self::OPTION, [] );
		$checked = 0;
		$errors  = [];
		foreach ( is_array( $stored ) ? $stored : [] as $provider => $entry ) {
			if ( is_array( $entry ) ) {
				$checked = max( $checked, (int) ( $entry['checked'] ?? 0 ) );
				if ( is_string( $entry['error'] ?? null ) && '' !== $entry['error'] ) {
					$errors[ (string) $provider ] = $entry['error'];
				}
			}
		}
		return [ 'checked' => $checked, 'errors' => $errors ];
	}

	/**
	 * Reads every provider that has a key. A failed read keeps the previous list.
	 *
	 * @param array<string, string>|null $keys Provider => API key; read from Chat settings when null.
	 */
	public static function refresh( ?array $keys = null ): void {
		if ( null === $keys ) {
			$settings = new \AlphaChat\Settings\SettingsRepository();
			$keys     = [];
			foreach ( array_keys( self::ENDPOINTS ) as $provider ) {
				$keys[ $provider ] = (string) $settings->get( $provider . '_api_key', '' );
			}
		}
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		foreach ( self::ENDPOINTS as $provider => $endpoint ) {
			$key = $keys[ $provider ] ?? '';
			if ( '' === $key ) {
				unset( $stored[ $provider ] );
				continue;
			}
			$previous = is_array( $stored[ $provider ] ?? null ) ? $stored[ $provider ] : [];
			try {
				$models              = self::pick( $provider, self::fetch( $provider, $endpoint, $key ) );
				$stored[ $provider ] = [ 'models' => $models, 'checked' => time(), 'error' => [] === $models ? __( 'No chat models were listed.', 'alpha-chat' ) : '' ];
			} catch ( \RuntimeException $exception ) {
				$stored[ $provider ] = [ 'models' => $previous['models'] ?? [], 'checked' => time(), 'error' => $exception->getMessage() ];
			}
		}
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * Chat models to offer: dated snapshots and non-chat models dropped, then every model whose
	 * version is one of the newest four versions, newest first.
	 *
	 * @param list<array{id: string, label?: string, created?: int}> $raw
	 * @return list<array{id: string, label: string}>
	 */
	public static function pick( string $provider, array $raw ): array {
		$prefix     = self::PREFIXES[ $provider ] ?? '';
		$candidates = [];
		foreach ( $raw as $model ) {
			$id = strtolower( trim( $model['id'] ) );
			if ( '' === $id || ( '' !== $prefix && ! str_starts_with( $id, $prefix ) ) || preg_match( self::NOT_CHAT, $id ) === 1 ) {
				continue;
			}
			$snapshot = preg_match( '/-(\d{8}|\d{4}-\d{2}-\d{2}|\d{4})$/', $id ) === 1;
			$base     = (string) preg_replace( '/-(\d{8}|\d{4}-\d{2}-\d{2}|\d{4})$/', '', $id );
			// An undated alias wins over its dated snapshots; among snapshots, the newest wins.
			$current = $candidates[ $base ] ?? null;
			if ( null !== $current && ( false === $current['snapshot'] || ( $snapshot && $current['created'] >= (int) ( $model['created'] ?? 0 ) ) ) ) {
				continue;
			}
			$label = trim( (string) ( $model['label'] ?? '' ) );
			// Aliases such as deepseek-flash carry their version only in the name ("DeepSeek-V4.1-Flash").
			$version = self::version( $base );
			if ( '' === $version && '' !== $label ) {
				$version = self::version( strtolower( (string) preg_replace( '/[\s_]+/', '-', $label ) ) );
			}
			if ( '' !== $label && ! str_contains( $label, ' ' ) ) {
				$label = str_replace( '-', ' ', $label );
			}
			$candidates[ $base ] = [ 'id' => $model['id'], 'base' => $base, 'snapshot' => $snapshot, 'version' => $version, 'label' => $label, 'created' => (int) ( $model['created'] ?? 0 ) ];
		}
		$versions = array_values( array_unique( array_filter( array_column( $candidates, 'version' ), static fn ( string $version ): bool => '' !== $version ) ) );
		usort( $versions, static fn ( string $a, string $b ): int => version_compare( $b, $a ) );
		$keep   = array_slice( $versions, 0, self::VERSIONS );
		$chosen = [] !== $keep ? array_filter( $candidates, static fn ( array $model ): bool => in_array( $model['version'], $keep, true ) ) : $candidates;
		usort(
			$chosen,
			static fn ( array $a, array $b ): int => [ version_compare( '' !== $b['version'] ? $b['version'] : '0', '' !== $a['version'] ? $a['version'] : '0' ), $b['created'], $a['base'] ]
			<=> [ 0, $a['created'], $b['base'] ]
		);
		$list = [];
		foreach ( array_slice( $chosen, 0, 24 ) as $model ) {
			$label  = '' !== $model['label'] ? $model['label'] : self::label( $provider, $model['base'] );
			$list[] = [ 'id' => $model['id'], 'label' => $label . ( [] !== $keep && $model['version'] === $keep[0] ? ' · ' . __( 'latest', 'alpha-chat' ) : '' ) ];
		}
		return $list;
	}

	/** "4.6" from claude-sonnet-4-6, gpt-4.6-mini, grok-4-1-fast or deepseek-v4-flash; empty when there is none. */
	public static function version( string $id ): string {
		return preg_match( '/-v?(\d+)(?:[.\-](\d{1,2}))?(?=-|$)/', $id, $match ) === 1 ? $match[1] . ( isset( $match[2] ) ? '.' . $match[2] : '' ) : '';
	}

	/** A readable name: GPT-5.6 Luna, Grok 4.1 Fast, DeepSeek V4 Flash. */
	public static function label( string $provider, string $id ): string {
		$version = self::version( $id );
		$rest    = '' !== $version ? (string) preg_replace( '/-v?\d+(?:[.\-]\d{1,2})?(?=-|$)/', '', $id, 1 ) : $id;
		$words   = array_map(
			static fn ( string $word ): string => match ( $word ) {
			'gpt' => 'GPT',
			'grok' => 'Grok',
			'deepseek' => 'DeepSeek',
			'claude' => 'Claude',
			default => ucfirst( $word ),
			},
			array_values( array_filter( explode( '-', $rest ) ) )
		);
		if ( '' === $version ) {
			return implode( ' ', $words );
		}
		$brand  = array_shift( $words ) ?? '';
		$number = ( preg_match( '/-v\d/', $id ) === 1 ? 'V' : '' ) . $version;
		return trim( ( 'openai' === $provider ? $brand . '-' . $number : $brand . ' ' . $number ) . ' ' . implode( ' ', $words ) );
	}

	/**
	 * @return list<array{id: string, label?: string, created?: int}>
	 * @throws \RuntimeException When the list cannot be read.
	 */
	private static function fetch( string $provider, string $endpoint, string $key ): array {
		$headers  = 'anthropic' === $provider ? [ 'x-api-key' => $key, 'anthropic-version' => '2023-06-01' ] : [ 'Authorization' => 'Bearer ' . $key ];
		$response = wp_remote_get( $endpoint, [ 'timeout' => 15, 'headers' => $headers + [ 'Accept' => 'application/json' ] ] );
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shown escaped by the settings screen.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'The model list answered with HTTP %d.', 'alpha-chat' ), $code );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shown escaped by the settings screen.
			throw new \RuntimeException( 401 === $code ? __( 'The API key was refused.', 'alpha-chat' ) : $message );
		}
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$data   = is_array( $body ) && is_array( $body['data'] ?? null ) ? $body['data'] : [];
		$models = [];
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['id'] ?? null ) ) {
				continue;
			}
			$created  = isset( $row['created'] ) ? (int) $row['created'] : ( is_string( $row['created_at'] ?? null ) ? (int) strtotime( $row['created_at'] ) : 0 );
			$label    = is_string( $row['display_name'] ?? null ) ? $row['display_name'] : ( is_string( $row['name'] ?? null ) ? $row['name'] : '' );
			$models[] = [ 'id' => $row['id'], 'label' => $label, 'created' => $created ];
		}
		return $models;
	}
}
