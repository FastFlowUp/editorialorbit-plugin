<?php
/**
 * `GET|PUT /brief-templates` (rest-api.md §5, EO-BRF-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Brief templates for Settings › Templates › Brief templates (SCR-BRF-03). Reading needs
 * `eorb_view_plan`; saving the whole list needs `eorb_manage_workflows` and is logged as
 * `settings.saved` (tab `templates`). The body is checked after the permission, so a
 * signed-out or unauthorised request gets 401 or 403 before any 400.
 */
final class BriefTemplatesController extends RestController {

	/**
	 * Templates.
	 *
	 * @var BriefTemplates
	 */
	private BriefTemplates $templates;

	/**
	 * History.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the controller.
	 *
	 * @param BriefTemplates $templates Templates.
	 * @param ActivityLogger $activity  History.
	 */
	public function __construct( BriefTemplates $templates, ActivityLogger $activity ) {
		parent::__construct();
		$this->templates = $templates;
		$this->activity  = $activity;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/brief-templates',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_items' ),
					'permission_callback' => array( $this, 'update_items_permissions_check' ),
					// `templates` is validated by BriefTemplates::save() after the permission check.
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `eorb_manage_workflows` (TC-BRF-003f).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_items_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_manage_workflows' );
	}

	/**
	 * `GET /brief-templates`: every template, the built-in "Standard brief" first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		unset( $request );

		return rest_ensure_response( $this->templates->all() );
	}

	/**
	 * `PUT /brief-templates` with `templates`: replaces the list (`standard` must stay).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_items( $request ) {
		$sent = $request->get_param( 'templates' );

		return $this->respond(
			function () use ( $sent ): array {
				$before = $this->templates->all();
				$after  = $this->templates->save( $sent );

				if ( $before !== $after ) {
					$this->activity->log(
						'settings.saved',
						'settings',
						0,
						array(
							'before' => array( 'brief_templates' => $before ),
							'after'  => array( 'brief_templates' => $after ),
							'meta'   => array(
								'tab'  => 'templates',
								'keys' => array( 'brief_templates' ),
							),
						)
					);

					/** This action is documented in hooks.md §1.5. */
					do_action( 'eorb_settings_saved', 'templates', array( 'brief_templates' ), get_current_user_id() );
				}

				return $after;
			}
		);
	}
}
