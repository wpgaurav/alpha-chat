<?php
declare(strict_types=1);

namespace AlphaChat\REST;

use AlphaChat\Chat\ContactRepository;
use AlphaChat\Chat\Handoff;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\ClientIp;
use AlphaChat\Support\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ContactController {

	public function __construct(
		private readonly ContactRepository $contacts,
		private readonly SettingsRepository $settings,
		private readonly Handoff $handoff,
	) {}

	public function register( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/contact',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'create' ],
				// This endpoint sends mail, so it gets the same nonce requirement
				// as the chat routes rather than being open to the whole internet.
				'permission_callback' => [ ChatController::class, 'allow_public' ],
				'args'                => [
					'name'    => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static fn ( $v ): bool => is_string( $v ) && '' !== trim( $v ),
					],
					'email'   => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => static fn ( $v ): bool => is_string( $v ) && is_email( $v ),
					],
					// Optional when the conversation is attached: its transcript says what they need.
					'message' => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					'thread'  => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					// The conversation's token, which proves the transcript is the visitor's own.
					'token'   => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'website' => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/contacts',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'list' ],
				'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
				'args'                => [
					'page'     => [ 'type' => 'integer', 'default' => 1 ],
					'per_page' => [ 'type' => 'integer', 'default' => 20 ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/contacts/(?P<id>\d+)',
			[
				'methods'             => 'DELETE',
				'callback'            => [ $this, 'delete' ],
				'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			]
		);
	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! (bool) $this->settings->get( 'contact_form_enabled', true ) ) {
			return new WP_Error( 'alpha_chat_contact_disabled', __( 'The contact form is disabled.', 'alpha-chat' ), [ 'status' => 403 ] );
		}

		// People never fill the hidden field; bots that do get a polite, empty success.
		if ( '' !== (string) $request->get_param( 'website' ) ) {
			return new WP_REST_Response( [ 'ok' => true, 'id' => 0 ] );
		}

		$too_many = new WP_Error(
			'alpha_chat_rate_limited',
			__( 'Too many submissions. Try again later.', 'alpha-chat' ),
			[ 'status' => 429 ]
		);

		$ip_hash = self::ip_hash( $request );

		[ $limit, $window ] = RateLimiter::limits( 'contact_ip', 5, HOUR_IN_SECONDS );
		if ( RateLimiter::hit( 'contact_' . $ip_hash, $limit, $window ) ) {
			return $too_many;
		}

		// Each submission sends mail, so cap the whole site as well — a per-caller
		// bucket alone turns this into a mail relay for anyone with many clients.
		[ $global_limit, $global_window ] = RateLimiter::limits( 'contact_global', 60, HOUR_IN_SECONDS );
		if ( RateLimiter::hit( 'contact_global', $global_limit, $global_window ) ) {
			return $too_many;
		}

		$user_id = get_current_user_id();
		$name    = mb_substr( (string) $request->get_param( 'name' ), 0, 100 );
		$email   = (string) $request->get_param( 'email' );
		$message = mb_substr( trim( (string) $request->get_param( 'message' ) ), 0, 4000 );
		$thread  = (string) $request->get_param( 'thread' );

		// Only a conversation the visitor proves is theirs travels with the message.
		$owned      = '' === $thread ? null : $this->handoff->owned( $thread, (string) $request->get_param( 'token' ), $user_id );
		$transcript = null === $owned ? '' : $this->handoff->transcript( $owned );
		if ( null === $owned ) {
			$thread = '';
		}
		if ( '' === $message && '' === $transcript ) {
			return new WP_Error( 'alpha_chat_empty_message', __( 'Tell us how we can help.', 'alpha-chat' ), [ 'status' => 422 ] );
		}

		$id = $this->contacts->create(
			[
				'thread_uuid' => $thread,
				'name'        => $name,
				'email'       => $email,
				'message'     => $message,
				'user_id'     => $user_id > 0 ? $user_id : null,
				'user_agent'  => (string) $request->get_header( 'User-Agent' ),
				'ip_hash'     => $ip_hash,
			]
		);

		if ( null !== $owned ) {
			$this->handoff->attach( $owned, $email );
		}

		$this->notify_admin( $id, $name, $email, $message, $thread, $transcript );

		do_action( 'alpha_chat_contact_submitted', $id, $request );

		return new WP_REST_Response( [ 'ok' => true, 'id' => $id ] );
	}

	private function notify_admin( int $id, string $name, string $email, string $message, string $thread, string $transcript = '' ): void {
		$to = (string) $this->settings->get( 'contact_notify_email', '' );
		if ( '' === $to || ! is_email( $to ) ) {
			$to = (string) get_option( 'admin_email' );
		}
		if ( '' === $to ) {
			return;
		}

		$site    = (string) get_bloginfo( 'name' );
		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] New chat inquiry', 'alpha-chat' ),
			$site
		);

		$lines = [
			/* translators: %s: contact name */
			sprintf( __( 'Name: %s', 'alpha-chat' ), $name ),
			/* translators: %s: contact email address */
			sprintf( __( 'Email: %s', 'alpha-chat' ), $email ),
			'',
			__( 'Message:', 'alpha-chat' ),
			'' !== $message ? $message : __( '(The visitor asked for a person without a note.)', 'alpha-chat' ),
			'',
		];
		if ( '' !== $transcript ) {
			$lines[] = __( 'Chat transcript:', 'alpha-chat' );
			$lines[] = $transcript;
			$lines[] = '';
		}
		$lines = [
			...$lines,
			'—',
			/* translators: %s: conversation thread identifier */
			sprintf( __( 'Thread: %s', 'alpha-chat' ), '' === $thread ? __( '(none)', 'alpha-chat' ) : $thread ),
			/* translators: %s: WordPress admin URL */
			sprintf( __( 'Admin: %s', 'alpha-chat' ), admin_url( 'admin.php?page=alpha-chat#contacts' ) ),
		];

		$headers = [
			'Content-Type: text/plain; charset=UTF-8',
			// Angle brackets and commas would split or corrupt the address list.
			'Reply-To: ' . sprintf( '%s <%s>', str_replace( [ '<', '>', ',', ';', '"' ], ' ', $name ), $email ),
		];

		wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}

	public function list( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );

		return new WP_REST_Response( $this->contacts->list( $page, $per_page ) );
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response {
		$id = (int) $request->get_param( 'id' );
		return new WP_REST_Response( [ 'deleted' => $this->contacts->delete( $id ) ] );
	}

	private static function ip_hash( WP_REST_Request $request ): string {
		unset( $request );

		$ip = ClientIp::get();

		return '' === $ip ? '' : hash( 'sha256', $ip . '|' . wp_salt( 'auth' ) );
	}
}
