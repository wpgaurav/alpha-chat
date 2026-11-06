<?php
declare(strict_types=1);

namespace AlphaChat\REST;

use AlphaChat\Chat\Tasks;
use AlphaChat\Http\HttpClient;
use AlphaChat\Providers\ModelCatalog;
use AlphaChat\Providers\ModelDirectory;
use AlphaChat\Providers\Tester;
use AlphaChat\Settings\SettingsRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * "Test connection" and "Refresh model lists" on the settings screen.
 */
final class AiController {

	public function __construct(
		private readonly SettingsRepository $settings,
	) {}

	public function register( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/ai/test',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'test' ],
				'permission_callback' => [ SettingsController::class, 'can_manage' ],
				'args'                => [
					'model'     => [
						'type'     => 'string',
						'required' => true,
					],
					'embedding' => [ 'type' => 'string' ],
					'keys'      => [ 'type' => 'object' ],
					'tasks'     => [ 'type' => 'object' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/ai/models/refresh',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'refresh_models' ],
				'permission_callback' => [ SettingsController::class, 'can_manage' ],
			]
		);
	}

	/**
	 * One tiny request to the chosen chat model, the search model, and each task model that
	 * differs, with a key typed in the form or the saved one. Keys are never returned.
	 */
	public function test( WP_REST_Request $request ): WP_REST_Response {
		$typed = $request->get_param( 'keys' );
		$typed = is_array( $typed ) ? $typed : [];
		$key   = function ( string $provider ) use ( $typed ): string {
			$value = isset( $typed[ $provider ] ) && is_string( $typed[ $provider ] ) ? trim( $typed[ $provider ] ) : '';
			if ( '' !== $value && ! str_contains( $value, '•' ) && 1 !== preg_match( '/\s/', $value ) ) {
				return mb_substr( $value, 0, 300 );
			}
			return (string) $this->settings->get( $provider . '_api_key', '' );
		};

		[ $provider, $model ]               = array_pad( explode( '|', (string) $request->get_param( 'model' ), 2 ), 2, '' );
		[ $search_provider, $search_model ] = array_pad( explode( '|', (string) $request->get_param( 'embedding' ), 2 ), 2, '' );
		if ( ! in_array( $provider, Tasks::PROVIDERS, true ) || '' === $model ) {
			return new WP_REST_Response(
				[
					'code'    => 'invalid_model',
					'message' => __( 'Choose a model.', 'alpha-chat' ),
				],
				400
			);
		}

		$tester = new Tester( new HttpClient( 30 ) );
		$search = in_array( $search_provider, [ 'keyword', 'openai', 'voyage' ], true ) && '' !== $search_model
			? $tester->embeddings( $search_provider, $search_model, 'keyword' === $search_provider ? '' : $key( $search_provider ) )
			: null;

		// Task models that differ from the answer model get their own one-line test.
		$tasks  = [];
		$tested = [ $provider . '|' . $model => true ];
		$chosen = $request->get_param( 'tasks' );
		$chosen = is_array( $chosen ) ? $chosen : [];
		$rows   = array_map( static fn ( $value ): array => [ 'model' => is_string( $value ) ? $value : '' ], $chosen );
		foreach ( Tasks::sanitize( $rows ) as $task => $choice ) {
			if ( ! isset( $chosen[ $task ] ) || isset( $tested[ $choice['model'] ] ) || in_array( $choice['model'], [ Tasks::SAME, Tasks::RULES ], true ) ) {
				continue;
			}
			$tested[ $choice['model'] ]     = true;
			[ $task_provider, $task_model ] = explode( '|', $choice['model'], 2 );
			$tasks[]                        = [
				'label'  => Tasks::labels()[ $task ]['label'],
				'result' => $tester->chat( $task_provider, $task_model, $key( $task_provider ) ),
			];
		}

		$response = new WP_REST_Response(
			[
				'chat'   => $tester->chat( $provider, $model, $key( $provider ) ),
				'search' => $search,
				'tasks'  => $tasks,
			]
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** Reads every provider's model list again, with the saved keys. */
	public function refresh_models(): WP_REST_Response {
		ModelDirectory::refresh();
		return new WP_REST_Response(
			[
				'catalog' => ModelCatalog::all(),
				'models'  => ModelDirectory::status(),
			]
		);
	}
}
