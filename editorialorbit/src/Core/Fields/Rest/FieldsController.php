<?php
/**
 * Custom field routes: list, add, change, delete (EO-SET-007, SCR-SET-03, SCR-SET-11).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\PostMetaFields;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|POST /fields`, `PATCH|DELETE /fields/{id}` and `GET /fields/existing` (rest-api.md §2). Reads need
 * `eorb_view_plan` (task page Details, Plan) and list active fields; `context=edit` (Settings)
 * needs `eorb_manage_settings` and adds turned-off fields and `value_count`. Writes need
 * `eorb_manage_settings`.
 */
final class FieldsController extends RestController {

	/**
	 * Fields a write may carry.
	 *
	 * @var list<string>
	 */
	private const WRITE_FIELDS = array(
		'key',
		'label',
		'type',
		'helper_text',
		'char_limit',
		'choices',
		'targets',
		'show_in_filters',
		'show_by_default',
		'group_label',
		'acf_field_key',
		'include_in_feeds',
		'is_active',
		'source',
	);

	/**
	 * Definitions.
	 *
	 * @var FieldRepository
	 */
	private FieldRepository $fields;

	/**
	 * Writes.
	 *
	 * @var FieldService
	 */
	private FieldService $service;

	/**
	 * Values (counts, meta keys).
	 *
	 * @var FieldValues
	 */
	private FieldValues $values;

	/**
	 * Custom fields that can be adopted.
	 *
	 * @var PostMetaFields
	 */
	private PostMetaFields $post_meta;

	/**
	 * Build the controller.
	 *
	 * @param FieldRepository $fields    Definitions.
	 * @param FieldService    $service   Writes.
	 * @param FieldValues     $values    Values.
	 * @param PostMetaFields  $post_meta Custom fields to adopt.
	 */
	public function __construct( FieldRepository $fields, FieldService $service, FieldValues $values, PostMetaFields $post_meta ) {
		parent::__construct();
		$this->fields    = $fields;
		$this->service   = $service;
		$this->values    = $values;
		$this->post_meta = $post_meta;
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
			'/fields',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'context'     => array(
							'type'    => 'string',
							'enum'    => array( 'view', 'edit' ),
							'default' => 'view',
						),
						'object_type' => array(
							'description' => __( 'Only fields used on `task` or `campaign`.', 'editorialorbit' ),
							'type'        => 'string',
							'enum'        => array( 'task', 'campaign' ),
						),
						'post_type'   => array(
							'description'       => __( 'With object_type=task: only fields used on this post type.', 'editorialorbit' ),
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
					'args'                => self::write_args(),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/fields/existing',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_existing' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => array(
						'post_types' => array(
							'description' => __( 'Post types to look in.', 'editorialorbit' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array( 'post' ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/fields/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'write_permissions_check' ),
					'args'                => $id_arg + self::write_args(),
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
	 * Reads: `eorb_view_plan`; `context=edit` needs `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function read_permissions_check( $request ) {
		return 'edit' === $request->get_param( 'context' ) ? $this->authorize( 'eorb_manage_settings' ) : $this->authorize( 'eorb_view_plan' );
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
	 * `GET /fields`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$edit        = 'edit' === $request->get_param( 'context' );
		$object_type = (string) $request->get_param( 'object_type' );
		$post_type   = (string) $request->get_param( 'post_type' );
		$counts      = $edit ? $this->values->counts() : array();

		$out = array();
		foreach ( $this->fields->all() as $field ) {
			if ( ! $edit && ! $field->is_active ) {
				continue;
			}
			if ( 'campaign' === $object_type && ! $field->campaigns ) {
				continue;
			}
			if ( 'task' === $object_type && ( array() === $field->post_types || ( '' !== $post_type && ! $field->on_post_type( $post_type ) ) ) ) {
				continue;
			}

			$data = self::prepare_field( $field ) + array( 'meta_key' => $this->values->meta_key( $field ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a response field, not a query.
			if ( $edit ) {
				$data['value_count'] = $counts[ $field->id ] ?? 0;
			}
			$out[] = $data;
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `POST /fields` → `201` field.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$input    = $this->input( $request );
		$response = $this->respond(
			function () use ( $input ): array {
				$field = $this->service->create( $input );

				return self::prepare_field( $field ) + array(
					'meta_key'    => $this->values->meta_key( $field ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a response field, not a query.
					'value_count' => $this->values->counts()[ $field->id ] ?? 0,
				);
			}
		);

		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `PATCH /fields/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$id    = (int) $request->get_param( 'id' );
		$input = $this->input( $request );

		return $this->respond(
			function () use ( $id, $input ): array {
				$field = $this->service->update( $id, $input );

				return self::prepare_field( $field ) + array(
					'meta_key'    => $this->values->meta_key( $field ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a response field, not a query.
					'value_count' => $this->values->counts()[ $field->id ] ?? 0,
				);
			}
		);
	}

	/**
	 * `DELETE /fields/{id}` → `{deleted: true, values_removed: int}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$id = (int) $request->get_param( 'id' );

		return $this->respond(
			fn(): array => array(
				'deleted'        => true,
				'values_removed' => $this->service->delete( $id ),
			)
		);
	}

	/**
	 * `GET /fields/existing`: custom fields already on the post types, and ACF fields.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_existing( $request ) {
		$asked   = $request->get_param( 'post_types' );
		$allowed = FieldService::allowed_post_types();
		$types   = array_values( array_intersect( is_array( $asked ) ? array_map( 'strval', $asked ) : array(), $allowed ) );
		if ( array() === $types ) {
			return new WP_Error( 'rest_invalid_param', __( 'Choose post types that exist on this site.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response( $this->post_meta->candidates( $types ) );
	}

	/**
	 * The Field shape (rest-api.md `GET /fields`).
	 *
	 * @param Field $field Field.
	 * @return array<string, mixed>
	 */
	public static function prepare_field( Field $field ): array {
		return array(
			'id'               => $field->id,
			'key'              => $field->key,
			'label'            => $field->label,
			'type'             => $field->type,
			'helper_text'      => $field->helper_text,
			'char_limit'       => $field->char_limit,
			'choices'          => $field->choices,
			'targets'          => array(
				'post_types' => $field->post_types,
				'campaigns'  => $field->campaigns,
			),
			'show_in_filters'  => $field->show_in_filters,
			'show_by_default'  => $field->show_by_default,
			'group_label'      => $field->group_label,
			'acf_field_key'    => $field->acf_field_key,
			'include_in_feeds' => $field->include_in_feeds,
			'is_active'        => $field->is_active,
			'position'         => $field->position,
			'source'           => $field->source,
		);
	}

	/**
	 * The write fields present in the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function input( WP_REST_Request $request ): array {
		$input = array();
		foreach ( self::WRITE_FIELDS as $name ) {
			if ( $request->has_param( $name ) ) {
				$input[ $name ] = $request->get_param( $name );
			}
		}

		return $input;
	}

	/**
	 * Argument schema for POST and PATCH. Types only: required fields and the rules are
	 * checked by FieldService after the permission check.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function write_args(): array {
		$flag    = array( 'type' => 'boolean' );
		$strings = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);

		return array(
			'key'              => array(
				'description' => __( 'Key, and the custom field the value is kept in on the post: 1 to 64 lower-case letters, numbers or underscores (an adopted one may start with an underscore), unique. Can\'t change later.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'label'            => array(
				'description' => __( 'Name, 1 to 100 characters.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'type'             => array(
				'description' => __( 'Field type.', 'editorialorbit' ),
				'type'        => 'string',
			),
			'helper_text'      => array( 'type' => 'string' ),
			'char_limit'       => array( 'type' => array( 'integer', 'null' ) ),
			'choices'          => $strings,
			'targets'          => array( 'type' => 'object' ),
			'show_in_filters'  => $strings,
			'show_by_default'  => array(
				'description' => __( 'Always show the field on the task Details tab, filled or not.', 'editorialorbit' ),
				'type'        => 'boolean',
			),
			'group_label'      => array( 'type' => 'string' ),
			'acf_field_key'    => array( 'type' => array( 'string', 'null' ) ),
			'include_in_feeds' => $flag,
			'is_active'        => $flag,
			'source'           => array(
				'description' => __( 'POST only: `new` (default), `meta` (adopt a custom field already on the posts) or `acf` (adopt an ACF field; key, type and choices come from ACF).', 'editorialorbit' ),
				'type'        => 'string',
			),
		);
	}
}
