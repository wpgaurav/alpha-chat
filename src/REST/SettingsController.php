<?php
declare(strict_types=1);

namespace AlphaChat\REST;

use AlphaChat\Chat\Budget;
use AlphaChat\Chat\Gaps;
use AlphaChat\Chat\MessageRepository;
use AlphaChat\Chat\ResponseRules;
use AlphaChat\Chat\Tasks;
use AlphaChat\Database\Schema;
use AlphaChat\Frontend\Placement;
use AlphaChat\KnowledgeBase\Indexer;
use AlphaChat\Providers\ModelCatalog;
use AlphaChat\Providers\ModelDirectory;
use AlphaChat\Providers\ReasoningMap;
use AlphaChat\Scheduler\Recurring;
use AlphaChat\Scheduler\ReindexScheduler;
use AlphaChat\Settings\SettingsRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsController {

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly Indexer $indexer,
		private readonly MessageRepository $messages,
		private readonly ReindexScheduler $scheduler,
	) {}

	public function register( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/settings',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'read' ],
					'permission_callback' => [ self::class, 'can_manage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'write' ],
					'permission_callback' => [ self::class, 'can_manage' ],
					'args'                => [
						'data' => [
							'required'    => true,
							'type'        => 'object',
							'description' => __( 'Settings payload.', 'alpha-chat' ),
						],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/dashboard',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'dashboard' ],
				'permission_callback' => [ self::class, 'can_manage' ],
				'args'                => [
					'days' => [ 'type' => 'integer', 'default' => 14 ],
				],
			]
		);
	}

	public function dashboard( WP_REST_Request $request ): WP_REST_Response {
		$days = max( 1, min( 90, (int) $request->get_param( 'days' ) ) );

		return new WP_REST_Response(
			[
				'stats' => $this->indexer->stats(),
				'queue' => $this->scheduler->queue_counts(),
				'chart' => $this->messages->daily_chart( $days ),
			]
		);
	}

	public function read( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		$raw      = $this->settings->all();
		$settings = $this->settings->mask_secrets_for_display( $raw );

		return new WP_REST_Response(
			[
				'settings' => $settings,
				'stats'    => $this->indexer->stats(),
				'catalog'  => ModelCatalog::all(),
				'runtime'  => self::runtime( $raw ),
				'meta'     => self::meta(),
			]
		);
	}

	/**
	 * Labels and choices the settings screen shows, and what wp-config.php locks.
	 *
	 * @return array<string, mixed>
	 */
	private static function meta(): array {
		$tasks = [];
		foreach ( Tasks::labels() as $id => $task ) {
			$tasks[] = [ 'id' => $id ] + $task;
		}
		return [
			'locked'         => SettingsRepository::locked_keys(),
			'answer_lengths' => self::options( ResponseRules::lengths() ),
			'topic_scopes'   => self::options( ResponseRules::scopes() ),
			'tasks'          => $tasks,
			'reasoning'      => ReasoningMap::LEVELS,
			'placements'     => self::options( Placement::choices() ),
			'post_types'     => self::options( SettingsRepository::post_types() ),
			'models'         => ModelDirectory::status(),
			'budget_today'   => Budget::today(),
			'gap_days'       => Gaps::DAYS,
		];
	}

	/**
	 * @param array<string, string> $choices
	 *
	 * @return list<array{value: string, label: string}>
	 */
	private static function options( array $choices ): array {
		$out = [];
		foreach ( $choices as $value => $label ) {
			$out[] = [
				'value' => (string) $value,
				'label' => $label,
			];
		}
		return $out;
	}

	/**
	 * Facts about the live configuration that the settings values alone hide.
	 *
	 * `moderation_enabled` can be on while no moderation actually runs, because
	 * the only provider is OpenAI's endpoint — an Anthropic-only site would show
	 * a checked box and screen nothing.
	 *
	 * @param array<string, mixed> $settings Unmasked settings.
	 *
	 * @return array{moderation_active: bool, moderation_requires_key: bool}
	 */
	private static function runtime( array $settings ): array {
		$has_openai_key = '' !== trim( (string) ( $settings['openai_api_key'] ?? '' ) );
		$wants          = (bool) ( $settings['moderation_enabled'] ?? true );

		return [
			'moderation_active'       => $wants && $has_openai_key,
			'moderation_requires_key' => $wants && ! $has_openai_key,
		];
	}

	public function write( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$data = $request->get_param( 'data' );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'alpha_chat_invalid_payload', __( 'Invalid payload.', 'alpha-chat' ), [ 'status' => 400 ] );
		}

		$search = fn (): string => $this->settings->get( 'embedding_provider' ) . '|' . $this->settings->get( 'embedding_model' );
		$before = $search();
		$keys   = array_map( fn ( string $key ): string => (string) $this->settings->get( $key, '' ), ModelCatalog::secret_keys() );
		$types  = (array) $this->settings->get( 'knowledge_post_types', [] );

		try {
			$saved = $this->settings->update( $data );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'alpha_chat_invalid_setting', $e->getMessage(), [ 'status' => 422 ] );
		}

		if ( '' !== (string) ( $saved['openai_api_key'] ?? '' ) ) {
			self::clear_api_key_errors();
		}

		$enabled = (bool) ( $saved['chat_enabled'] ?? true );
		// A new search model is learned in the background; search keeps the old passages until then.
		if ( $search() !== $before && Schema::ready() ) {
			$this->scheduler->request_relearn( false, $enabled );
		}
		// New or removed keys change which providers can list their models.
		if ( array_map( fn ( string $key ): string => (string) $this->settings->get( $key, '' ), ModelCatalog::secret_keys() ) !== $keys ) {
			ModelDirectory::refresh();
		}
		// Post types chosen under Knowledge are learned now; the 30-minute check keeps them current.
		if ( $enabled ) {
			foreach ( array_diff( (array) ( $saved['knowledge_post_types'] ?? [] ), $types ) as $type ) {
				$this->scheduler->queue_all( (string) $type );
			}
		}
		if ( empty( $saved['gap_summaries'] ) ) {
			Recurring::clear( Gaps::HOOK );
		}

		return new WP_REST_Response(
			[
				'settings' => $this->settings->mask_secrets_for_display( $saved ),
				'stats'    => $this->indexer->stats(),
				'catalog'  => ModelCatalog::all(),
				'runtime'  => self::runtime( $saved ),
				'meta'     => self::meta(),
			]
		);
	}

	private static function clear_api_key_errors(): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . $wpdb->postmeta . ' WHERE meta_key = %s AND meta_value LIKE %s',
				'_alpha_chat_index_error',
				'%API key%'
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}
}
