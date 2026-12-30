<?php
/**
 * `GET /tasks/filters`: what the Plan filter bar offers (EO-PLAN-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Term;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Needs `eorb_view_plan`. Core fills statuses, post types, users and categories; label types,
 * workflows, sites and campaigns are added by the modules that own them through
 * `eorb_task_filters` (an empty list until then). Users are `{id, name, avatar}`, never emails.
 */
final class TaskFiltersController extends RestController {

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Post link (gated post types).
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Build the controller.
	 *
	 * @param StatusRegistry $statuses Status list.
	 * @param PostLinker     $linker   Post link.
	 */
	public function __construct( StatusRegistry $statuses, PostLinker $linker ) {
		parent::__construct();
		$this->statuses = $statuses;
		$this->linker   = $linker;
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/filters',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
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
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `GET /tasks/filters`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$statuses = array_map(
			static fn( array $status ): array => array(
				'slug'    => $status['slug'],
				'label'   => $status['label'],
				'color'   => $status['color'],
				'derived' => $status['derived'],
			),
			$this->statuses->all()
		);

		$post_types = array();
		foreach ( $this->linker->task_post_types() as $type ) {
			$object       = get_post_type_object( $type );
			$post_types[] = array(
				'slug'  => $type,
				'label' => null === $object ? $type : (string) $object->labels->singular_name,
			);
		}

		$users = array_map(
			static fn( WP_User $user ): array => array(
				'id'     => $user->ID,
				'name'   => $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID ),
			),
			get_users(
				array(
					'capability' => 'eorb_view_plan',
					'orderby'    => 'display_name',
					'number'     => 500,
				)
			)
		);

		$terms      = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		$categories = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$categories[] = array(
					'id'     => $term->term_id,
					'name'   => $term->name,
					'parent' => $term->parent,
				);
			}
		}

		$filters = array(
			'statuses'    => $statuses,
			'post_types'  => $post_types,
			'users'       => array_values( $users ),
			'label_types' => array(),
			'categories'  => $categories,
			'workflows'   => array(),
		);

		/**
		 * Filters what the Plan filter bar offers (label types, workflows, sites, campaigns, custom fields).
		 *
		 * @param array $filters Filters.
		 */
		return rest_ensure_response( (array) apply_filters( 'eorb_task_filters', $filters ) );
	}
}
