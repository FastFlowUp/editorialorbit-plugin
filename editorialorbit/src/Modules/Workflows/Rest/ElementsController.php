<?php
/**
 * `GET /editor/shortcodes`, `GET /editor/blocks`, `POST /tasks/{id}/content/render`
 * (M9-T02, EO-WF-047, EO-WF-048).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RequiredArgs;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementCatalog;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementPreview;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The Write tab's shortcode and block lists (`eorb_view_plan` + `edit_posts`) and the server
 * preview of one shortcode or block (the content's edit rights: `eorb_edit_task` and
 * `edit_post` on the linked post). Registered with or without the Workflows module, like the
 * other editor routes (R815).
 */
final class ElementsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param ElementCatalog $catalog Shortcodes and blocks.
	 * @param ElementPreview $preview Server preview.
	 * @param TaskRepository $tasks   Tasks.
	 */
	public function __construct( private ElementCatalog $catalog, private ElementPreview $preview, private TaskRepository $tasks ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/editor/shortcodes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->catalog->shortcodes() ),
					'permission_callback' => array( $this, 'list_permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/editor/blocks',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => rest_ensure_response( $this->catalog->blocks() ),
					'permission_callback' => array( $this, 'list_permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/render',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'render' ),
					'permission_callback' => array( $this, 'render_permissions_check' ),
					'args'                => array(
						'id'     => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'markup' => array(
							'type'            => 'string',
							RequiredArgs::KEY => true,
							'maxLength'       => ElementPreview::MAX_BYTES,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` and `edit_posts`.
	 *
	 * @return true|WP_Error
	 */
	public function list_permissions_check() {
		$allowed = $this->authorize( 'eorb_view_plan' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return current_user_can( 'edit_posts' ) ? true : $this->forbidden();
	}

	/**
	 * Viewer of the task + the content's edit rights.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function render_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return ContentService::can_edit( $task, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `POST /tasks/{id}/content/render` → `{html, styles[], css}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function render( $request ) {
		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->preview->render( (string) $request->get_param( 'markup' ), $task->post_id ) );
	}
}
