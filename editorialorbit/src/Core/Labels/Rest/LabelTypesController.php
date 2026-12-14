<?php
/**
 * Label types routes: list, add, change, delete (EO-SET-006, EO-LIB-003, EO-FEED-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels\Rest;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes `GET|POST /label-types` and `PATCH|DELETE /label-types/{id}` (rest-api.md §2). Reads need
 * `eorb_view_plan` (task pages, Plan filters); writes need `eorb_manage_settings`.
 *
 * The codebase.md layout puts this controller in Core/Settings/Rest/; it lives with the labels until
 * that folder is free to change (M1-T20).
 */
final class LabelTypesController extends RestController {

	/**
	 * Fields a write may carry.
	 *
	 * @var list<string>
	 */
	private const WRITE_FIELDS = array(
		'name',
		'slug',
		'map_taxonomy',
		'single_value',
		'required',
		'required_at_upload',
		'helper_text',
		'object_types',
		'is_public',
		'include_in_feeds',
		'show_by_default',
	);

	/**
	 * The registry.
	 *
	 * @var LabelTypeRegistry
	 */
	private LabelTypeRegistry $registry;

	/**
	 * Build the controller.
	 *
	 * @param LabelTypeRegistry $registry The registry.
	 */
	public function __construct( LabelTypeRegistry $registry ) {
		parent::__construct();
		$this->registry = $registry;
	}

	/**
	 * Register the routes. Required fields are checked in the callbacks, after the
	 * permission check, so a signed-out call always answers 401.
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
			'/label-types',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'object_type' => array(
							'description'       => __( 'Only label types for this post type, `task` or `campaign`.', 'editorialorbit' ),
							'type'              => 'string',
							'maxLength'         => 20,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $this->write_args( true ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/label-types/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + $this->write_args( false ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * Reads: `eorb_view_plan`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * Writes: `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function write_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `GET /label-types`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$object_type = (string) $request->get_param( 'object_type' );
		$types       = $this->registry->all( $object_type );

		return rest_ensure_response( array_map( fn( LabelType $type ): array => $this->prepare_type( $type ), $types ) );
	}

	/**
	 * `POST /label-types` → `201` label type.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$input = $this->input( $request );

		$response = $this->respond( fn(): array => $this->prepare_type( $this->registry->create( $input ) ) );

		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `PATCH /label-types/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$id    = (int) $request->get_param( 'id' );
		$input = $this->input( $request );

		return $this->respond( fn(): array => $this->prepare_type( $this->registry->update( $id, $input ) ) );
	}

	/**
	 * `DELETE /label-types/{id}` → `{deleted: true, terms_kept: int}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$id = (int) $request->get_param( 'id' );

		return $this->respond(
			fn(): array => array(
				'deleted'    => true,
				'terms_kept' => $this->registry->delete( $id ),
			)
		);
	}

	/**
	 * The response shape (rest-api.md `GET /label-types`).
	 *
	 * @param LabelType $type Label type.
	 * @return array<string, mixed>
	 */
	public function prepare_type( LabelType $type ): array {
		return array(
			'id'                 => $type->id,
			'slug'               => $type->slug,
			'name'               => $type->name,
			'taxonomy'           => $type->taxonomy,
			'is_mapped'          => $type->is_mapped,
			'single_value'       => $type->single_value,
			'required'           => $type->required,
			'required_at_upload' => $type->required_at_upload,
			'helper_text'        => $type->helper_text,
			'object_types'       => $type->object_types,
			'is_public'          => $type->is_public,
			'include_in_feeds'   => $type->include_in_feeds,
			'show_by_default'    => $type->show_by_default,
			'rest_base'          => $this->registry->rest_base( $type ),
		);
	}

	/**
	 * The write fields present in the request (JSON body, form body or query).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function input( WP_REST_Request $request ): array {
		$input = array();

		foreach ( self::WRITE_FIELDS as $field ) {
			if ( $request->has_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field );
			}
		}

		return $input;
	}

	/**
	 * Argument schema for POST (and PATCH). Types only: required fields and the rules are
	 * checked by LabelTypeRegistry after the permission check.
	 *
	 * @param bool $creating Whether this is POST.
	 * @return array<string, array<string, mixed>>
	 */
	private function write_args( bool $creating ): array {
		$flag = array( 'type' => 'boolean' );

		$args = array(
			'name'               => array(
				'description' => __( 'Name, 1 to 100 characters.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'slug'               => array(
				'description' => __( 'Slug, 1 to 23 lower-case letters, numbers or underscores. Can\'t change later.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'map_taxonomy'       => array(
				'description' => __( 'Use this existing taxonomy instead of creating one. Can\'t change later.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'single_value'       => $flag,
			'required'           => $flag,
			'required_at_upload' => $flag,
			'helper_text'        => array(
				'description' => __( 'Helper text, up to 255 characters.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'object_types'       => array(
				'description' => __( 'Post types (Media included), `task` and `campaign`.', 'editorialorbit' ),
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
			),
			'is_public'          => $flag,
			'include_in_feeds'   => $flag,
			'show_by_default'    => array(
				'description' => __( 'Always show the label type on the task Details tab, chosen or not.', 'editorialorbit' ),
				'type'        => 'boolean',
			),
		);

		if ( ! $creating ) {
			foreach ( array( 'slug', 'map_taxonomy' ) as $fixed ) {
				$args[ $fixed ]['description'] = __( 'Can\'t be changed; send the current value or leave it out.', 'editorialorbit' );
			}
		}

		return $args;
	}
}
