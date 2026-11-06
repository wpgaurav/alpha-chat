<?php
declare(strict_types=1);

namespace AlphaChat\REST;

use AlphaChat\Chat\Budget;
use AlphaChat\Chat\ChatService;
use AlphaChat\Chat\ThreadRepository;
use AlphaChat\Database\Schema;
use AlphaChat\Providers\ModelCatalog;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\ClientIp;
use AlphaChat\Support\RateLimiter;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ChatController {

	public function __construct(
		private readonly ChatService $chat,
		private readonly SettingsRepository $settings,
		private readonly ThreadRepository $threads,
	) {}

	public function register( string $namespace ): void {
		$args = [
			'message'      => [
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'validate_callback' => static fn ( $v ): bool => is_string( $v ) && '' !== trim( $v ),
			],
			'thread'       => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			'origin_url'   => [
				'type'              => 'string',
				'sanitize_callback' => 'esc_url_raw',
			],
			'origin_title' => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			// The conversation's token, issued with the first reply. Only its hash is stored.
			'token'        => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
			// A field people never see or fill; bots that fill it get an empty answer.
			'website'      => [
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			],
		];

		register_rest_route(
			$namespace,
			'/chat',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'send' ],
				'permission_callback' => [ self::class, 'allow_public' ],
				'args'                => $args,
			]
		);

		register_rest_route(
			$namespace,
			'/chat/stream',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'stream' ],
				'permission_callback' => [ self::class, 'allow_public' ],
				'args'                => $args,
			]
		);
	}

	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$guard = $this->guard( $request );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		if ( self::is_bot( $request ) ) {
			return new WP_REST_Response( [ 'reply' => '', 'sources' => [] ] );
		}

		[ $token, $args ] = $this->chat_args( $request );
		try {
			$result = self::finish( $this->chat->send( ...$args ), $token );
		} catch ( Throwable $e ) {
			// 503, not 502: a CDN in front of the site replaces a 502 body with
			// its own error page, so the actual reason ("API key is not
			// configured") never reaches the widget or the site owner.
			return new WP_Error( 'alpha_chat_failed', $e->getMessage(), [ 'status' => 503 ] );
		}

		return new WP_REST_Response( $result );
	}

	public function stream( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$guard = $this->guard( $request );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		if ( headers_sent() || self::is_bot( $request ) ) {
			return $this->send( $request );
		}

		self::send_sse_headers();
		// A visitor who closes the page mid-answer has still been charged for it: the answer is
		// finished, saved and counted against the daily budget, just no longer sent.
		ignore_user_abort( true );

		// Proxies and PHP-FPM often close an idle connection well before a slow
		// model emits its first token. A comment line is a no-op to the client
		// but keeps the socket warm.
		self::sse_comment( 'open' );

		try {
			[ $token, [ $message, $thread, $session, $user, $origin, $origin_title ] ] = $this->chat_args( $request );
			$result = $this->chat->send_streaming(
				$message,
				$thread,
				$session,
				$user,
				$origin,
				static function ( string $delta ): void {
					self::sse_event( 'delta', [ 'text' => $delta ] );
				},
				$origin_title
			);
			self::sse_event( 'done', self::finish( $result, $token ) );
		} catch ( Throwable $e ) {
			self::sse_event( 'error', [ 'message' => $e->getMessage() ] );
		}

		// PHP runs registered shutdown functions on exit, so WordPress's
		// shutdown_action_hook still fires here and the object cache still closes.
		// Do not call do_action( 'shutdown' ) by hand — it would run twice.
		exit;
	}

	public static function allow_public( WP_REST_Request $request ): bool {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}

		return self::verify_frontend_nonce( $nonce );
	}

	public static function verify_frontend_nonce( string $nonce ): bool {
		// WordPress REST cookie auth already requires a wp_rest nonce in X-WP-Nonce.
		// A custom action here caused "Cookie check failed" before this callback ran.
		return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
	}

	private function guard( WP_REST_Request $request ): WP_Error|null {
		if ( ! (bool) $this->settings->get( 'chat_enabled', true ) ) {
			return new WP_Error( 'alpha_chat_disabled', __( 'Chat is disabled.', 'alpha-chat' ), [ 'status' => 403 ] );
		}
		if ( ! $this->ready() ) {
			return new WP_Error( 'alpha_chat_unavailable', __( 'Chat is not available right now.', 'alpha-chat' ), [ 'status' => 503 ] );
		}

		$message = trim( (string) $request->get_param( 'message' ) );
		$max     = (int) $this->settings->get( 'message_max_chars', 2000 );
		if ( mb_strlen( $message ) > $max ) {
			/* translators: %d: maximum number of characters. */
			return new WP_Error( 'alpha_chat_message_too_long', sprintf( __( 'Keep messages under %d characters.', 'alpha-chat' ), $max ), [ 'status' => 422 ] );
		}

		$too_many = new WP_Error(
			'alpha_chat_rate_limited',
			__( 'Too many requests. Please slow down.', 'alpha-chat' ),
			[ 'status' => 429 ]
		);

		$session_hash = self::session_hash( $request );

		[ $limit, $window ] = RateLimiter::limits( 'chat_session', 20, 60 );
		if ( RateLimiter::hit( 'chat_' . $session_hash, $limit, $window ) ) {
			return $too_many;
		}

		// A fresh token per message would dodge the session bucket, so the address has one too.
		[ $ip_limit, $ip_window ] = RateLimiter::limits( 'chat_ip', 60, 600 );
		if ( RateLimiter::hit( 'chat_ip_' . ClientIp::get(), $ip_limit, $ip_window ) ) {
			return $too_many;
		}

		// A site-wide ceiling that no per-caller identifier can partition. This is
		// the backstop that caps provider spend if the per-session bucket is ever
		// split by a forged header or a fleet of distinct clients.
		[ $global_limit, $global_window ] = RateLimiter::limits( 'chat_global', 240, 60 );
		if ( RateLimiter::hit( 'chat_global', $global_limit, $global_window ) ) {
			return $too_many;
		}

		$uuid = (string) $request->get_param( 'thread' );
		if ( '' !== $uuid ) {
			$thread = $this->threads->find_by_uuid( $uuid );
			if ( null !== $thread && (int) $thread['message_count'] >= 2 * (int) $this->settings->get( 'max_turns', 30 ) ) {
				return new WP_Error( 'alpha_chat_conversation_full', __( 'This conversation is long. Start a new one, or contact us and a person will help.', 'alpha-chat' ), [ 'status' => 409 ] );
			}
		}

		if ( Budget::exhausted( (int) $this->settings->get( 'daily_token_budget', 0 ) ) ) {
			return new WP_Error( 'alpha_chat_budget_spent', __( 'The assistant is resting for today. Contact us and a person will reply.', 'alpha-chat' ), [ 'status' => 503 ] );
		}

		return null;
	}

	/** Chat is on, its tables exist and the answer model's provider has a key. */
	private function ready(): bool {
		if ( ! Schema::ready() ) {
			return false;
		}
		/**
		 * Filter whether Chat can answer. Return true when a custom LLM provider
		 * (alpha_chat_pre_llm_provider) needs no built-in key.
		 *
		 * @param bool|null $ready Null to check the built-in provider's key.
		 */
		$ready = apply_filters( 'alpha_chat_ready', null );
		if ( is_bool( $ready ) ) {
			return $ready;
		}
		$provider = (string) $this->settings->get( 'llm_provider', 'openai' );
		foreach ( ModelCatalog::all()['providers'] as $entry ) {
			if ( $entry['id'] === $provider ) {
				return '' === $entry['secret_key'] || '' !== (string) $this->settings->get( $entry['secret_key'], '' );
			}
		}
		return false;
	}

	/** People never fill the hidden field. */
	private static function is_bot( WP_REST_Request $request ): bool {
		return '' !== (string) $request->get_param( 'website' );
	}

	/**
	 * The reply as the widget gets it: with the conversation's token, without token usage.
	 *
	 * @param array<string, mixed> $result
	 *
	 * @return array<string, mixed>
	 */
	private static function finish( array $result, string $token ): array {
		unset( $result['usage'] );
		return $result + [ 'token' => $token ];
	}

	/**
	 * The conversation's token and the arguments for ChatService. A caller without a valid token
	 * gets a new token and a new conversation.
	 *
	 * @return array{0: string, 1: array{0: string, 1: ?string, 2: string, 3: ?int, 4: string, 5: string}}
	 */
	private function chat_args( WP_REST_Request $request ): array {
		[ $thread, $token ] = self::identity( (string) $request->get_param( 'thread' ), (string) $request->get_param( 'token' ) );
		$session_hash       = hash( 'sha256', $token );

		$message      = trim( (string) $request->get_param( 'message' ) );
		$user_id      = get_current_user_id();
		$origin_url   = mb_substr( (string) $request->get_param( 'origin_url' ), 0, 500 );
		$origin_title = mb_substr( (string) $request->get_param( 'origin_title' ), 0, 200 );

		return [
			$token,
			[
				$message,
				$thread,
				$session_hash,
				$user_id > 0 ? $user_id : null,
				$origin_url,
				$origin_title,
			],
		];
	}

	/**
	 * @return array{0: ?string, 1: string} The conversation to continue, if a token came with it, and the token.
	 */
	public static function identity( string $uuid, string $token ): array {
		$token = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $token ) );
		if ( 64 === strlen( $token ) && 1 === preg_match( '/^[0-9a-f-]{36}$/D', $uuid ) ) {
			return [ $uuid, $token ];
		}
		return [ null, bin2hex( random_bytes( 32 ) ) ];
	}

	private static function send_sse_headers(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		if ( function_exists( 'apache_setenv' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_apache_setenv -- required to disable proxy buffering.
			apache_setenv( 'no-gzip', '1' );
		}
		if ( '1' === (string) ini_get( 'zlib.output_compression' ) ) {
			ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		header( 'Content-Type: text/event-stream; charset=UTF-8' );
		header( 'Cache-Control: no-cache, no-transform' );
		header( 'X-Accel-Buffering: no' );
		header( 'Connection: keep-alive' );
	}

	/**
	 * Emit an SSE comment line. Clients ignore it; proxies see traffic.
	 */
	public static function sse_comment( string $note ): void {
		echo ': ' . $note . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE wire format.
		if ( function_exists( 'flush' ) ) {
			flush();
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function sse_event( string $event, array $data ): void {
		$json = wp_json_encode( $data );
		if ( false === $json ) {
			return;
		}

		echo 'event: ' . $event . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE wire format.
		echo 'data: ' . $json . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON payload.
		if ( function_exists( 'flush' ) ) {
			flush();
		}
	}

	/** The rate-limit bucket: the conversation's token when it has one, else the address. */
	private static function session_hash( WP_REST_Request $request ): string {
		$token = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $request->get_param( 'token' ) ) );
		if ( 64 === strlen( $token ) ) {
			return hash( 'sha256', $token );
		}
		return hash( 'sha256', ClientIp::get() . '|' . wp_salt( 'auth' ) );
	}

	/**
	 * Fixed-window rate limiter.
	 *
	 * @deprecated 0.3.0 Use AlphaChat\Support\RateLimiter::hit() instead.
	 */
	public static function is_rate_limited( string $key, int $limit, int $window_seconds ): bool {
		return RateLimiter::hit( $key, $limit, $window_seconds );
	}
}
