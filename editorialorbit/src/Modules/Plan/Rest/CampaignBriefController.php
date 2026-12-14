<?php
/**
 * The campaign brief (EO-BRF-008, M1-T107): `GET|PUT /campaigns/{id}/brief`.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefService;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions (rest-api.md Plan Pro, R198): both routes first need `eorb_view_plan` and
 * `eorb_view_campaign`; a hidden or deleted campaign answers `404 eorb_not_found`. `PUT` then
 * needs `eorb_manage_campaigns`, else `403 rest_forbidden` (TC-BRF-008g). The body is checked
 * in the callback, after the permission check. The routes exist only while Pro's `plan_pro`
 * and the free Briefs module are on, so Free answers `404 rest_no_route`.
 *
 * `GET` answers the brief, or `404 eorb_no_brief` with `data.templates` (the templates a brief
 * can start from) and `data.can_edit`, so the Brief tab can offer "Add brief" in one call.
 */
final class CampaignBriefController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param CampaignRepository   $campaigns Campaign storage.
	 * @param CampaignBriefService $briefs    Campaign brief rules.
	 */
	public function __construct( private CampaignRepository $campaigns, private CampaignBriefService $briefs ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)/brief',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					// No schema types: the body is checked in update_item(), after the permission check.
					'args'                => $id_arg + array(
						'kind'                   => array( 'description' => __( 'structured (from a template) or document (written or uploaded).', 'editorialorbit' ) ),
						'template_key'           => array( 'description' => __( 'Brief template (structured).', 'editorialorbit' ) ),
						'sections'               => array( 'description' => __( 'Section values by key (structured).', 'editorialorbit' ) ),
						'links'                  => array( 'description' => __( 'Reference links [{url, label}] (structured).', 'editorialorbit' ) ),
						'document_html'          => array( 'description' => __( 'The written brief (document).', 'editorialorbit' ) ),
						'document_attachment_id' => array( 'description' => __( 'An uploaded PDF or DOCX in the Media Library (document).', 'editorialorbit' ) ),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` + `eorb_view_campaign` (404 when hidden).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function view_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_CAMPAIGN, (int) $request->get_param( 'id' ) );
	}

	/**
	 * Visible, then `eorb_manage_campaigns`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function manage_permissions_check( $request ) {
		$visible = $this->view_permissions_check( $request );
		if ( true !== $visible ) {
			return $visible;
		}

		return current_user_can( 'eorb_manage_campaigns' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /campaigns/{id}/brief`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		$brief = $this->briefs->find( $campaign->id );
		if ( null === $brief ) {
			return new WP_Error(
				'eorb_no_brief',
				__( 'This campaign has no brief yet.', 'editorialorbit' ),
				array(
					'status'    => 404,
					'templates' => $this->briefs->templates(),
					'can_edit'  => current_user_can( 'eorb_manage_campaigns' ),
				)
			);
		}

		return rest_ensure_response( $this->briefs->prepare( $brief ) );
	}

	/**
	 * `PUT /campaigns/{id}/brief` → the brief (`201` when added).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );
		if ( null === $campaign ) {
			return $this->not_found();
		}

		$input = array();
		foreach ( array( 'kind', 'template_key', 'sections', 'links', 'document_html', 'document_attachment_id' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		$created  = false;
		$response = $this->respond(
			function () use ( $campaign, $input, &$created ): array {
				$result  = $this->briefs->save( $campaign, $input, get_current_user_id() );
				$created = $result['created'];

				return $this->briefs->prepare( $result['brief'] );
			}
		);
		if ( $created && $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}
}
