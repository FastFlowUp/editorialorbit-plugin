<?php
/**
 * Campaign comments, files and following (EO-PLAN-028, EO-PLAN-036, M1-T105):
 * `GET|POST /campaigns/{id}/comments`, `GET|POST /campaigns/{id}/attachments`,
 * `DELETE /campaigns/{id}/attachments/{attachment_row_id}`, `PUT|DELETE /campaigns/{id}/watch`.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignExtras;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions (rest-api.md §3 Plan Pro). Every route first needs `eorb_view_plan` and
 * `eorb_view_campaign` on the campaign; a campaign the user can't see, or a deleted one,
 * answers `404 eorb_not_found`. Then:
 * - comments, reading files and following: nothing more (campaign members comment);
 * - adding files: `eorb_manage_campaigns` + `upload_files`, removing them `eorb_manage_campaigns`,
 *   else `403 rest_forbidden` (TC-PLAN-028c).
 * Body fields are checked in the callbacks, after the permission check. Comments reuse the
 * free plugin's CommentsController with `object_type = campaign`; files its AttachmentService.
 */
final class CampaignExtrasController extends RestController {

	/**
	 * Campaign storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Comment routes of the free plugin (list_for(), create_for()).
	 *
	 * @var CommentsController
	 */
	private CommentsController $comments;

	/**
	 * Attachment rules of the free plugin.
	 *
	 * @var AttachmentService
	 */
	private AttachmentService $attachments;

	/**
	 * Following.
	 *
	 * @var CampaignExtras
	 */
	private CampaignExtras $extras;

	/**
	 * Build the controller.
	 *
	 * @param CampaignRepository $campaigns   Campaign storage.
	 * @param CommentsController $comments    Comment routes.
	 * @param AttachmentService  $attachments Attachment rules.
	 * @param CampaignExtras     $extras      Following.
	 */
	public function __construct( CampaignRepository $campaigns, CommentsController $comments, AttachmentService $attachments, CampaignExtras $extras ) {
		parent::__construct();
		$this->campaigns   = $campaigns;
		$this->comments    = $comments;
		$this->attachments = $attachments;
		$this->extras      = $extras;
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
			'/campaigns/(?P<id>\d+)/comments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_comments' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg + array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => CommentsController::MAX_PER_PAGE,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_comment' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg + array(
						'body'      => array( 'type' => 'string' ),
						'parent_id' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)/attachments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_attachments' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_attachment' ),
					'permission_callback' => array( $this, 'upload_permissions_check' ),
					'args'                => $id_arg + array(
						'attachment_ids' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)/attachments/(?P<attachment_row_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_attachment' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg + array(
						'attachment_row_id' => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/campaigns/(?P<id>\d+)/watch',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'watch' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unwatch' ),
					'permission_callback' => array( $this, 'view_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` + `eorb_view_campaign`; 404 for a campaign the user can't see.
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
	 * Visible, then `eorb_manage_campaigns` + `upload_files`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function upload_permissions_check( $request ) {
		$allowed = $this->manage_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'upload_files' ) ? true : $this->forbidden();
	}

	/**
	 * `GET /campaigns/{id}/comments` → `[Comment]` (threads, as task comments).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_comments( $request ) {
		$id = $this->campaign_id( $request );

		return null === $id ? $this->not_found() : $this->comments->list_for( 'campaign', $id, $request );
	}

	/**
	 * `POST /campaigns/{id}/comments` → `201 Comment`. Campaign comments have no tags.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_comment( $request ) {
		$id = $this->campaign_id( $request );
		if ( null === $id ) {
			return $this->not_found();
		}
		$request->set_param( 'tag', '' );

		return $this->comments->create_for( 'campaign', $id, $request );
	}

	/**
	 * `GET /campaigns/{id}/attachments` → `[Attachment]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_attachments( $request ) {
		$id = $this->campaign_id( $request );

		return null === $id ? $this->not_found() : rest_ensure_response( $this->extras->attachments( $id ) );
	}

	/**
	 * `POST /campaigns/{id}/attachments` (`attachment_ids` or a multipart `file`) →
	 * `201 [Attachment]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_attachment( $request ) {
		$id = $this->campaign_id( $request );
		if ( null === $id ) {
			return $this->not_found();
		}

		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		$ids   = $request->get_param( 'attachment_ids' );

		if ( null === $file && ( ! is_array( $ids ) || array() === $ids ) ) {
			return $this->invalid_params( array( 'file' => __( 'Upload a file or choose one from the Media Library.', 'editorialorbit' ) ) );
		}

		$response = $this->respond(
			fn(): array => null !== $file
				? $this->attachments->upload( CampaignExtras::OBJECT_TYPE, $id, $file )
				: $this->attachments->attach_existing( CampaignExtras::OBJECT_TYPE, $id, array_map( 'intval', (array) $ids ) )
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `DELETE /campaigns/{id}/attachments/{attachment_row_id}` → `{deleted: true}` (media kept).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_attachment( $request ) {
		$id = $this->campaign_id( $request );
		if ( null === $id || ! $this->attachments->remove( CampaignExtras::OBJECT_TYPE, $id, (int) $request->get_param( 'attachment_row_id' ) ) ) {
			return $this->not_found();
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `PUT /campaigns/{id}/watch` → `{watching: true, watcher_count}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function watch( $request ) {
		$id = $this->campaign_id( $request );

		return null === $id ? $this->not_found() : rest_ensure_response( $this->extras->watch( $id, get_current_user_id() ) );
	}

	/**
	 * `DELETE /campaigns/{id}/watch` → `{watching: false, watcher_count}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function unwatch( $request ) {
		$id = $this->campaign_id( $request );

		return null === $id ? $this->not_found() : rest_ensure_response( $this->extras->unwatch( $id, get_current_user_id() ) );
	}

	/**
	 * The ID of the live campaign the request names, or null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function campaign_id( WP_REST_Request $request ): ?int {
		$campaign = $this->campaigns->get( (int) $request->get_param( 'id' ) );

		return null === $campaign ? null : $campaign->id;
	}
}
