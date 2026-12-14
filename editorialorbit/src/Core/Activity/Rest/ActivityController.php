<?php
/**
 * `GET /activity`: one object's history, newest first (EO-CORE-008). There is no write route.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity\Rest;

use EditorialOrbit\Core\Activity\ActivityAccess;
use EditorialOrbit\Core\Activity\ActivityLabels;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Entries are append-only (EO-CORE-007): only GET is registered, so PATCH, PUT and DELETE
 * on `/activity` and any `/activity/{id}` answer `404 rest_no_route`.
 *
 * @phpstan-import-type ActivityRow from ActivityRepository
 */
final class ActivityController extends RestController {

	/**
	 * Object types `GET /activity` accepts (M1-T13).
	 *
	 * @var list<string>
	 */
	public const OBJECT_TYPES = array( 'task', 'campaign', 'content', 'template', 'team', 'brief' );

	/**
	 * Storage.
	 *
	 * @var ActivityRepository
	 */
	private ActivityRepository $repository;

	/**
	 * Per-object rules.
	 *
	 * @var ActivityAccess
	 */
	private ActivityAccess $access;

	/**
	 * Action labels.
	 *
	 * @var ActivityLabels
	 */
	private ActivityLabels $labels;

	/**
	 * Build the controller.
	 *
	 * @param ActivityRepository $repository Storage.
	 * @param ActivityAccess     $access     Per-object rules.
	 * @param ActivityLabels     $labels     Action labels.
	 */
	public function __construct( ActivityRepository $repository, ActivityAccess $access, ActivityLabels $labels ) {
		parent::__construct();
		$this->repository = $repository;
		$this->access     = $access;
		$this->labels     = $labels;
	}

	/**
	 * Register `GET /activity`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/activity',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					// object_type and object_id are required; they are checked in the permission
					// callback, after the capability, so a signed-out call still answers 401.
					'args'                => array(
						'object_type' => array(
							'description'       => __( 'Type of the object whose history to read.', 'editorialorbit' ),
							'type'              => 'string',
							'enum'              => self::OBJECT_TYPES,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'object_id'   => array(
							'description'       => __( 'ID of the object.', 'editorialorbit' ),
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'page'        => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page'    => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_activity`, then the object's rule: `404 eorb_not_found` both when it doesn't
	 * exist and when the user may not read its history, so the answer never reveals that the
	 * object exists (security.md §1, R300, TC-CORE-008c).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_view_activity' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$object_type = (string) $request->get_param( 'object_type' );
		$object_id   = (int) $request->get_param( 'object_id' );

		$missing = array();
		if ( ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			$missing['object_type'] = __( 'Choose what to show the history of.', 'editorialorbit' );
		}
		if ( $object_id <= 0 ) {
			$missing['object_id'] = __( 'Choose which one to show the history of.', 'editorialorbit' );
		}
		if ( array() !== $missing ) {
			return $this->invalid_params( $missing );
		}

		$result = $this->access->check( get_current_user_id(), $object_type, $object_id );

		return true === $result ? true : $this->not_found();
	}

	/**
	 * One page of entries with `X-WP-Total` and `X-WP-TotalPages`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$object_type = (string) $request->get_param( 'object_type' );
		$object_id   = (int) $request->get_param( 'object_id' );
		$page        = max( 1, (int) $request->get_param( 'page' ) );
		$per_page    = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );

		$rows  = $this->repository->for_object( $object_type, $object_id, $page, $per_page );
		$total = $this->repository->count_for_object( $object_type, $object_id );

		$response = rest_ensure_response( array_map( array( $this, 'prepare_entry' ), $rows ) );

		return $this->with_pagination( $response, $total, $per_page );
	}

	/**
	 * The public shape of one entry.
	 *
	 * @param array $row Stored row.
	 * @phpstan-param ActivityRow $row
	 * @return array<string, mixed>
	 */
	public function prepare_entry( array $row ): array {
		return array(
			'id'         => $row['id'],
			'action'     => $row['action'],
			'label'      => $this->labels->label( $row['action'] ),
			'actor'      => self::actor( $row['actor_id'], $row['actor_label'] ),
			'source'     => $row['source'],
			'before'     => Json::decode_or( $row['before_value'], null ),
			'after'      => Json::decode_or( $row['after_value'], null ),
			'meta'       => Json::decode_or( $row['meta'], null ),
			'created_at' => Dates::to_iso( $row['created_at'] ),
		);
	}

	/**
	 * `{id, name, avatar}` for a person, `{label}` for the system (actor 0, EO-CORE-007).
	 * `actor_label` wins when set (agents, imported users, "Deleted user").
	 *
	 * @param int         $actor_id    Actor user ID.
	 * @param string|null $actor_label Stored label.
	 * @return array<string, int|string>
	 */
	private static function actor( int $actor_id, ?string $actor_label ): array {
		if ( $actor_id <= 0 ) {
			return array( 'label' => $actor_label ?? __( 'System', 'editorialorbit' ) );
		}

		$user = get_userdata( $actor_id );
		if ( ! $user instanceof WP_User ) {
			return array(
				'id'     => $actor_id,
				'name'   => $actor_label ?? __( 'Deleted user', 'editorialorbit' ),
				'avatar' => '',
			);
		}

		return array(
			'id'     => $actor_id,
			'name'   => $actor_label ?? (string) $user->display_name,
			'avatar' => (string) get_avatar_url( $actor_id, array( 'size' => 48 ) ),
		);
	}
}
