<?php
/**
 * `GET|PUT /ai/brand-voice` and `POST /ai/brand-voice/learn` (EO-AI-010, EO-AI-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Rest;

use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\BrandVoice\VoiceLearner;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reading needs `eorb_use_ai`; saving and learning need `eorb_manage_integrations` (TC-AI-010,
 * TC-AI-013e).
 */
final class BrandVoiceController extends AiRestController {

	/**
	 * Build it.
	 *
	 * @param BrandVoiceProfile $profile Profile.
	 * @param VoiceLearner      $learner Learner.
	 */
	public function __construct( private BrandVoiceProfile $profile, private VoiceLearner $learner ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/ai/brand-voice',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->profile->get() ),
					'permission_callback' => fn() => $this->authorize( 'eorb_use_ai' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_manage_integrations' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/brand-voice/learn',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'learn' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_integrations' ),
				'args'                => array(
					'post_ids' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * `PUT /ai/brand-voice`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( $request ) {
		$input = (array) $request->get_json_params();
		if ( array() === $input ) {
			$input = $request->get_body_params();
		}

		return $this->respond( fn(): array => $this->profile->save( $input, get_current_user_id() ) );
	}

	/**
	 * `POST /ai/brand-voice/learn`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function learn( $request ) {
		$ids = array_map( 'intval', (array) $request->get_param( 'post_ids' ) );

		return $this->run_ai( fn(): array => $this->learner->learn( $ids ) );
	}
}
