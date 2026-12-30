<?php
/**
 * Template routes (EO-PLAN-029, rest-api.md "Campaigns").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Reading needs `eorb_view_plan`; saving, changing, duplicating and deleting need
 * `eorb_manage_campaigns` (capabilities.md, TC-PLAN-029d). Permission callbacks run before
 * any field is checked: fields carry no schema rules and are checked in the callbacks. A
 * template the person can't see ("Only me" of someone else, or deleted) answers
 * `404 eorb_not_found`. The routes exist only while `plan_pro` is loaded (otherwise `404
 * rest_no_route`).
 */
final class TemplatesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param TemplateService         $service   Rules.
	 * @param WorkflowRepository|null $workflows Sets of steps, for their names.
	 */
	public function __construct( private TemplateService $service, private ?WorkflowRepository $workflows = null ) {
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
			'/templates',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'type' => array( 'description' => __( 'campaign or task; both when left out.', 'editorialorbit' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => array(
						'type'             => array( 'description' => __( 'campaign or task.', 'editorialorbit' ) ),
						'name'             => array( 'description' => __( 'Name, 1 to 191 characters, unique per type.', 'editorialorbit' ) ),
						'description'      => array( 'description' => __( 'Shown in the Start from template picker.', 'editorialorbit' ) ),
						'from_campaign_id' => array( 'description' => __( 'Save this campaign as a template.', 'editorialorbit' ) ),
						'from_task_id'     => array( 'description' => __( 'Save this task as a template.', 'editorialorbit' ) ),
						'payload'          => array( 'description' => __( 'What the template creates, when not saved from a campaign or task.', 'editorialorbit' ) ),
						'include'          => array( 'description' => __( '{tasks, brief, fields, assignees, sub_campaigns} booleans.', 'editorialorbit' ) ),
						'dates'            => array( 'description' => __( 'relative (default) or none.', 'editorialorbit' ) ),
						'visibility'       => array( 'description' => __( 'everyone (default) or me.', 'editorialorbit' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/templates/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'read_item_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'write_item_permissions_check' ),
					'args'                => $id_arg + array(
						'name'        => array( 'description' => __( 'New name.', 'editorialorbit' ) ),
						'description' => array( 'description' => __( 'New description.', 'editorialorbit' ) ),
						'payload'     => array( 'description' => __( 'What the template creates.', 'editorialorbit' ) ),
						'visibility'  => array( 'description' => __( 'everyone or me.', 'editorialorbit' ) ),
						'dates'       => array( 'description' => __( 'relative or none.', 'editorialorbit' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'write_item_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/templates/(?P<id>\d+)/duplicate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate_item' ),
					'permission_callback' => array( $this, 'write_item_permissions_check' ),
					'args'                => $id_arg + array(
						'name' => array( 'description' => __( 'Name of the copy; "<name> (copy)" when left out.', 'editorialorbit' ) ),
					),
				),
			)
		);

		// The Undo after Delete (SCR-PLAN-14, M1-T110).
		register_rest_route(
			self::NAMESPACE,
			'/templates/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore_item' ),
					'permission_callback' => array( $this, 'restore_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * List: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Save: `eorb_manage_campaigns`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function write_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_campaigns' );
	}

	/**
	 * One template: `eorb_view_plan`, and the template visible to the person (404 otherwise).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_item_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_plan' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return null === $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() ) ? $this->not_found() : true;
	}

	/**
	 * Change, duplicate, delete: `eorb_manage_campaigns`, and the template visible (404).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function write_item_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_manage_campaigns' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return null === $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() ) ? $this->not_found() : true;
	}

	/**
	 * Restore: `eorb_manage_campaigns`, and a deleted template the person could see (404).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function restore_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_manage_campaigns' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return null === $this->service->restorable( (int) $request->get_param( 'id' ), get_current_user_id() ) ? $this->not_found() : true;
	}

	/**
	 * `GET /templates`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$type = $request->get_param( 'type' );
		if ( null !== $type && '' !== $type && ! in_array( $type, Template::TYPES, true ) ) {
			return $this->invalid_params( array( 'type' => __( 'Choose campaign or task.', 'editorialorbit' ) ) );
		}

		$list = $this->service->list_for( is_string( $type ) && '' !== $type ? $type : null, get_current_user_id() );
		$out  = array();
		foreach ( $list['templates'] as $template ) {
			$out[] = $this->shape( $template, $list['usage'][ $template->id ] ?? 0 );
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `POST /templates` → `201 Template` (with `payload`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$input = array();
		foreach ( array( 'type', 'name', 'description', 'from_campaign_id', 'from_task_id', 'payload', 'include', 'dates', 'visibility' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		$response = $this->respond( fn(): array => $this->shape( $this->service->create( $input, get_current_user_id() ), 0, true ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /templates/{id}` → Template with `payload`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$template = $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() );
		if ( null === $template ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->shape( $template, $this->service->usage_of( $template ), true ) );
	}

	/**
	 * `PATCH /templates/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$template = $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() );
		if ( null === $template ) {
			return $this->not_found();
		}

		$input = array();
		foreach ( array( 'name', 'description', 'payload', 'visibility', 'dates' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $this->respond(
			function () use ( $template, $input ): array {
				$updated = $this->service->update( $template, $input );

				return $this->shape( $updated, $this->service->usage_of( $updated ), true );
			}
		);
	}

	/**
	 * `POST /templates/{id}/duplicate` → `201 Template`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_item( $request ) {
		$template = $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() );
		if ( null === $template ) {
			return $this->not_found();
		}

		$response = $this->respond( fn(): array => $this->shape( $this->service->duplicate( $template, $request->get_param( 'name' ), get_current_user_id() ), 0, true ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `DELETE /templates/{id}` → `{deleted: true}` (soft; records made from it are unchanged).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$template = $this->service->visible( (int) $request->get_param( 'id' ), get_current_user_id() );
		if ( null === $template ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $template ): array {
				$this->service->delete( $template );

				return array(
					'deleted' => true,
					'id'      => $template->id,
				);
			}
		);
	}

	/**
	 * `POST /templates/{id}/restore` → Template (the Undo after Delete; `409
	 * eorb_template_name_taken` when its name was taken meanwhile).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_item( $request ) {
		$template = $this->service->restorable( (int) $request->get_param( 'id' ), get_current_user_id() );
		if ( null === $template ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $template ): array {
				$restored = $this->service->restore( $template );

				return $this->shape( $restored, $this->service->usage_of( $restored ) );
			}
		);
	}

	/**
	 * The REST shape.
	 *
	 * @param Template $template     Template.
	 * @param int      $used         Times used.
	 * @param bool     $with_payload Add `payload`.
	 * @return array<string, mixed>
	 */
	public function shape( Template $template, int $used, bool $with_payload = false ): array {
		$summary   = TemplatePayload::summary( $template->payload );
		$workflows = array();
		foreach ( $summary['workflow_ids'] as $workflow_id ) {
			$workflow    = null === $this->workflows ? null : $this->workflows->find( $workflow_id );
			$workflows[] = array(
				'id'   => $workflow_id,
				'name' => null === $workflow ? null : $workflow->name,
			);
		}
		$author = get_userdata( $template->created_by );

		$data = array(
			'id'              => $template->id,
			'type'            => $template->type,
			'name'            => $template->name,
			'description'     => $template->description,
			'visibility'      => $template->visibility(),
			'dates'           => TemplatePayload::DATES_NONE === ( $template->payload['dates'] ?? null ) ? TemplatePayload::DATES_NONE : TemplatePayload::DATES_RELATIVE,
			'summary'         => array(
				'campaigns' => $summary['campaigns'],
				'tasks'     => $summary['tasks'],
				'brief'     => $summary['brief'],
				'workflows' => $workflows,
			),
			'used'            => $used,
			'created_by'      => $template->created_by,
			'created_by_name' => $author instanceof WP_User ? $author->display_name : '',
			'created_at'      => Dates::to_iso( $template->created_at ),
			'updated_at'      => Dates::to_iso( $template->updated_at ),
			'can'             => array(
				'edit' => current_user_can( 'eorb_manage_campaigns' ),
				'use'  => Template::TYPE_CAMPAIGN === $template->type ? current_user_can( 'eorb_manage_campaigns' ) : current_user_can( 'eorb_create_tasks' ),
			),
		);

		if ( $with_payload ) {
			$data['payload'] = $template->payload;
		}

		return $data;
	}
}
