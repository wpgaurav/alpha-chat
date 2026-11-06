<?php
declare(strict_types=1);

namespace AlphaChat\Frontend;

use AlphaChat\REST\RouteRegistrar;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\AssetManifest;

final class WidgetLoader {

	public const SCRIPT_HANDLE = 'alpha-chat-widget';

	private bool $localized = false;

	public function __construct(
		private readonly SettingsRepository $settings,
	) {}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue' ] );
		add_shortcode( 'alpha_chat', [ $this, 'shortcode' ] );
	}

	public function shortcode( mixed $atts = [] ): string {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return '';
		}
		$this->enqueue_assets();
		return '<div class="alpha-chat-block"><div class="alpha-chat-block__mount" data-alpha-chat-embed></div></div>';
	}

	public function maybe_enqueue(): void {
		if ( ! $this->should_display() ) {
			return;
		}

		$this->enqueue_assets();

		add_action( 'wp_footer', [ $this, 'render_mount' ] );
	}

	/**
	 * Enqueue the widget script + styles and localize client data.
	 * Safe to call multiple times — wp_enqueue_script dedupes by handle.
	 */
	public function enqueue_assets(): void {
		$handle = self::SCRIPT_HANDLE;
		$asset  = AssetManifest::load( 'build/widget/index.asset.php' );

		wp_enqueue_script(
			$handle,
			ALPHA_CHAT_URL . 'build/widget/index.js',
			$asset['dependencies'],
			$asset['version'],
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);

		wp_set_script_translations( $handle, 'alpha-chat' );

		if ( wp_script_is( $handle, 'done' ) || $this->localized ) {
			return;
		}

		$settings = $this->settings->all();
		$position = in_array( $settings['launcher_position'] ?? 'right', [ 'left', 'center', 'right' ], true )
			? $settings['launcher_position']
			: 'right';

		wp_localize_script(
			$handle,
			'alphaChatClient',
			[
				'restUrl'               => esc_url_raw( rest_url( RouteRegistrar::NAMESPACE ) ),
				'restRoute'             => esc_url_raw(
					add_query_arg(
						'rest_route',
						'/' . RouteRegistrar::NAMESPACE,
						home_url( '/' )
					)
				),
				'nonce'                 => wp_create_nonce( 'wp_rest' ),
				'welcomeMessage'        => (string) $settings['welcome_message'],
				'fallbackMessage'       => (string) $settings['fallback_message'],
				'predefinedQuestions'   => (array) $settings['predefined_questions'],
				'colors'                => (array) $settings['colors'],
				'launcherNudge'         => (string) ( $settings['launcher_nudge'] ?? '' ),
				'launcherPosition'      => $position,
				'launcherDevices'       => self::devices( $settings['launcher_devices'] ?? [] ),
				'launcherOffset'        => self::offset( $settings['launcher_offset'] ?? [] ),
				'brandName'             => (string) ( $settings['brand_name'] ?? get_bloginfo( 'name' ) ),
				'contactFormEnabled'    => (bool) ( $settings['contact_form_enabled'] ?? true ),
				'contactCtaLabel'       => (string) ( $settings['contact_cta_label'] ?? '' ),
				'contactSuccessMessage' => (string) ( $settings['contact_success_message'] ?? '' ),
				'messageMaxChars'       => (int) ( $settings['message_max_chars'] ?? 2000 ),
				'strings'               => [
					'send'           => __( 'Send', 'alpha-chat' ),
					'typing'         => __( 'Typing…', 'alpha-chat' ),
					'reset'          => __( 'New conversation', 'alpha-chat' ),
					'input'          => __( 'Type your message…', 'alpha-chat' ),
					'nameLabel'      => __( 'Your name', 'alpha-chat' ),
					'emailLabel'     => __( 'Your email', 'alpha-chat' ),
					'messageLabel'   => __( 'How can we help?', 'alpha-chat' ),
					'cancel'         => __( 'Cancel', 'alpha-chat' ),
					'submit'         => __( 'Send', 'alpha-chat' ),
					'noteLabel'      => __( 'Anything to add? (optional)', 'alpha-chat' ),
					'transcriptNote' => __( 'Your conversation is sent with your message.', 'alpha-chat' ),
					'close'          => __( 'Close', 'alpha-chat' ),
					'dialogLabel'    => __( 'Chat', 'alpha-chat' ),
				],
			]
		);

		$this->localized = true;
	}

	/**
	 * Normalise the per-device launcher settings for the client.
	 *
	 * @param mixed $value Stored setting.
	 *
	 * @return array{desktop: bool, tablet: bool, mobile: bool}
	 */
	private static function devices( mixed $value ): array {
		$stored = is_array( $value ) ? $value : [];

		return [
			'desktop' => ! array_key_exists( 'desktop', $stored ) || (bool) $stored['desktop'],
			'tablet'  => ! array_key_exists( 'tablet', $stored ) || (bool) $stored['tablet'],
			'mobile'  => ! array_key_exists( 'mobile', $stored ) || (bool) $stored['mobile'],
		];
	}

	/**
	 * Normalise the launcher offset for the client.
	 *
	 * Kept in pixels rather than a free-form CSS length so a bad value cannot
	 * inject anything into the inline style the widget writes.
	 *
	 * @param mixed $value Stored setting.
	 *
	 * @return array{bottom: int, side: int, mobile_bottom: int, mobile_side: int}
	 */
	private static function offset( mixed $value ): array {
		$stored   = is_array( $value ) ? $value : [];
		$defaults = SettingsRepository::defaults()['launcher_offset'];
		$offset   = [];

		foreach ( $defaults as $edge => $fallback ) {
			$offset[ $edge ] = array_key_exists( $edge, $stored )
				? max( 0, min( 400, (int) $stored[ $edge ] ) )
				: (int) $fallback;
		}

		/**
		 * @var array{bottom: int, side: int, mobile_bottom: int, mobile_side: int} $offset
		 */
		return $offset;
	}

	public function render_mount(): void {
		echo '<div id="alpha-chat-widget-root" data-alpha-chat-root></div>';
	}

	private function should_display(): bool {
		if ( is_admin() ) {
			return false;
		}

		if ( ! (bool) $this->settings->get( 'chat_enabled', true ) ) {
			return false;
		}

		$default = (bool) $this->settings->get( 'show_launcher', false )
			&& Placement::matches(
				array_values( array_map( 'strval', (array) $this->settings->get( 'launcher_places', [ Placement::SITEWIDE ] ) ) ),
				(string) $this->settings->get( 'launcher_paths', '' ),
				(string) $this->settings->get( 'launcher_exclude', '' ),
				Placement::path()
			);

		/**
		 * Filter whether to render the floating Alpha Chat widget on the current request.
		 *
		 * @param bool $default True if the launcher is on and this page is one of its places.
		 */
		return (bool) apply_filters( 'alpha_chat_display_widget', $default );
	}
}
