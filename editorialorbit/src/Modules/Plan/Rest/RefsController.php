<?php
/**
 * `GET /refs/{ref}`: open a `TSK-` or `CPN-` reference (EO-PLAN-032).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Refs\RefResolver;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Needs `eorb_view_plan` plus the object's view capability (`eorb_view_task` or
 * `eorb_view_campaign`). A reference that doesn't exist, or that the user can't see, answers
 * `404 eorb_not_found`; campaign references resolve only when the module's campaign lookup is bound.
 */
final class RefsController extends RestController {

	/**
	 * Task storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the controller.
	 *
	 * @param TaskRepository $tasks Task storage.
	 */
	public function __construct( TaskRepository $tasks ) {
		parent::__construct();
		$this->tasks = $tasks;
	}

	/**
	 * Register the route. The reference is checked in the callback, after the permission
	 * check, so a signed-out call always answers 401.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/refs/(?P<ref>[A-Za-z0-9-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`; the object check happens in the callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `GET /refs/{ref}` → `{type, id, url}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$raw      = (string) $request->get_param( 'ref' );
		$resolved = ( new RefResolver( $this->tasks ) )->resolve( $raw );

		if ( null !== $resolved ) {
			return rest_ensure_response( $resolved );
		}

		return $this->error( 'eorb_not_found', RefResolver::not_found_message( $raw ), 404 );
	}
}
