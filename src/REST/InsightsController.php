<?php
declare(strict_types=1);

namespace AlphaChat\REST;

use AlphaChat\Chat\Budget;
use AlphaChat\Chat\Gaps;
use AlphaChat\Settings\SettingsRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Questions Chat could not answer, their AI summary, and today's token use.
 */
final class InsightsController {

	public function __construct(
		private readonly Gaps $gaps,
		private readonly SettingsRepository $settings,
	) {}

	public function register( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/insights',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'read' ],
				'permission_callback' => [ SettingsController::class, 'can_manage' ],
			]
		);

		register_rest_route(
			$namespace,
			'/insights/summarize',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'summarize' ],
				'permission_callback' => [ SettingsController::class, 'can_manage' ],
			]
		);
	}

	public function read( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		return new WP_REST_Response( $this->payload() );
	}

	public function summarize(): WP_REST_Response {
		$ok = $this->gaps->summarize();
		// A failed summary is not a failed request: its reason is saved and shown with the rest.
		return new WP_REST_Response( [ 'ok' => $ok ] + $this->payload() );
	}

	/** @return array<string, mixed> */
	private function payload(): array {
		return [
			'days'      => Gaps::DAYS,
			'questions' => array_slice( Gaps::questions(), 0, 100 ),
			'summary'   => Gaps::latest(),
			'enabled'   => (bool) $this->settings->get( 'gap_summaries', false ),
			'budget'    => [
				'used'  => Budget::today(),
				'limit' => (int) $this->settings->get( 'daily_token_budget', 0 ),
			],
		];
	}
}
