<?php
/**
 * `GET /notifications`, `POST /notifications/{id}/read`, `POST /notifications/read-all` (EO-CORE-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications\Rest;

use EditorialOrbit\Core\Notifications\EmailRenderer;
use EditorialOrbit\Core\Notifications\EventTypes;
use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Any signed-in user, for their own notifications only; someone else's answers 404
 * (rest-api.md §2). Feeds the bell drawer (R40c).
 *
 * @phpstan-import-type Row from NotificationRepository
 */
final class NotificationsController extends RestController {

	/**
	 * Storage.
	 *
	 * @var NotificationRepository
	 */
	private NotificationRepository $repository;

	/**
	 * Fills the copy.
	 *
	 * @var EmailRenderer
	 */
	private EmailRenderer $renderer;

	/**
	 * Build the controller.
	 *
	 * @param NotificationRepository $repository Storage.
	 * @param EmailRenderer          $renderer   Fills the copy.
	 */
	public function __construct( NotificationRepository $repository, EmailRenderer $renderer ) {
		parent::__construct();
		$this->repository = $repository;
		$this->renderer   = $renderer;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/notifications',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'status'   => array(
							'type'    => 'string',
							'enum'    => array( 'unread', 'all' ),
							'default' => 'all',
						),
						'type'     => array(
							'type'    => 'string',
							'enum'    => array( 'all', 'mentions' ),
							'default' => 'all',
						),
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page' => array(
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

		register_rest_route(
			self::NAMESPACE,
			'/notifications/(?P<id>\d+)/read',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_read' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'id' => array(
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
			'/notifications/read-all',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'mark_all_read' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Signed in.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_login();
	}

	/**
	 * Signed in; ownership is checked in the callback (404 for someone else's).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->require_login();
	}

	/**
	 * The user's notifications, newest first (`type=mentions`: only `mentioned` and
	 * `comment_reply`, the drawer's Mentions tab, R139), with `X-EO-Unread`, `X-WP-Total`, `X-WP-TotalPages`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$user_id     = get_current_user_id();
		$unread_only = 'unread' === $request->get_param( 'status' );
		$page        = max( 1, (int) $request->get_param( 'page' ) );
		$per_page    = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
		$events      = 'mentions' === $request->get_param( 'type' ) ? EventTypes::MENTIONS : array();

		$items = array();
		foreach ( $this->repository->for_user( $user_id, $unread_only, $page, $per_page, $events ) as $row ) {
			$items[] = $this->prepare( $row );
		}

		/**
		 * The page of drawer items before it is sent: modules add what Core doesn't know,
		 * such as the Plan module's `campaign` tag (R883). Keep every item and its keys.
		 *
		 * @param list<array<string, mixed>> $items Items, newest first.
		 */
		$filtered = apply_filters( 'eorb_notification_rest_items', $items );
		if ( is_array( $filtered ) && count( $filtered ) === count( $items ) ) {
			$items = array_values( $filtered );
		}

		$response = rest_ensure_response( $items );
		$response = $this->with_pagination( $response, $this->repository->count_for_user( $user_id, $unread_only, $events ), $per_page );
		$response->header( 'X-EO-Unread', (string) $this->repository->unread_count( $user_id ) );

		return $response;
	}

	/**
	 * Mark one read: `{id, read_at}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_read( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$user_id = get_current_user_id();

		$row = $this->repository->find( $id );
		if ( null === $row || $row['user_id'] !== $user_id ) {
			return $this->not_found();
		}

		$this->repository->mark_read( $id, $user_id );
		$row = $this->repository->find( $id );

		return rest_ensure_response(
			array(
				'id'      => $id,
				'read_at' => Dates::to_iso( null === $row ? null : $row['read_at'] ),
			)
		);
	}

	/**
	 * Mark all read: `{unread: 0}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function mark_all_read( $request ) {
		$user_id = get_current_user_id();
		$this->repository->mark_all_read( $user_id );

		return rest_ensure_response( array( 'unread' => $this->repository->unread_count( $user_id ) ) );
	}

	/**
	 * `{id, event_type, title, link, actor, task_id, task_title, ref, heading, campaign, read_at, created_at}`.
	 * `heading` (`TSK-41 · Pricing explainer`, `CPN-3 · Launch week`, or null) is the row's task
	 * line in the drawer; `ref` is the reference alone (notifications.md §2, R172, R883).
	 * `campaign` (`{id, ref, title, color, url}` or null) is filled by the Plan module through
	 * `eorb_notification_rest_items`.
	 *
	 * @param array $row Notification.
	 * @phpstan-param Row $row
	 * @return array<string, mixed>
	 */
	private function prepare( array $row ): array {
		$type  = EventTypes::get( $row['event_type'] );
		$vars  = $this->renderer->vars( $row );
		$actor = $row['actor_id'] > 0 ? get_userdata( $row['actor_id'] ) : false;

		return array(
			'id'         => $row['id'],
			'event_type' => $row['event_type'],
			'title'      => null === $type ? '' : EventTypes::fill( $type['in_app'], $vars ),
			'link'       => $vars['link'],
			'actor'      => false === $actor ? null : array(
				'id'     => (int) $actor->ID,
				'name'   => (string) $actor->display_name,
				'avatar' => (string) get_avatar_url( (int) $actor->ID, array( 'size' => 48 ) ),
			),
			'task_id'    => $row['task_id'],
			'task_title' => $vars['task'],
			'ref'        => '' === $vars['ref'] ? null : $vars['ref'],
			'heading'    => EmailRenderer::heading( $vars ),
			'campaign'   => null,
			'read_at'    => Dates::to_iso( $row['read_at'] ),
			'created_at' => Dates::to_iso( $row['created_at'] ),
		);
	}
}
