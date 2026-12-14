<?php
/**
 * Comments routes: `GET|POST /tasks/{id}/comments`, `PATCH|DELETE /comments/{id}` (EO-WF-007),
 * `POST /comments/{id}/resolve|reopen` (EO-WF-025).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Comments\Comment;
use EditorialOrbit\Modules\Plan\Comments\CommentService;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Permission rules (rest-api.md §3): task routes need `eorb_view_plan` + `eorb_view_task`;
 * comment routes need to view the comment's object (else `404`), then the author or
 * `eorb_delete_comments` rules in CommentService; resolve and reopen need `eorb_edit_task` on the
 * comment's task (CommentService::can_resolve()). Campaign comment routes (EO-PLAN-028) reuse
 * list_for() and create_for() with `object_type = campaign`.
 */
final class CommentsController extends RestController {

	public const MAX_PER_PAGE = 100;

	/**
	 * Comment rules.
	 *
	 * @var CommentService
	 */
	private CommentService $service;

	/**
	 * Build the controller.
	 *
	 * @param CommentService $service Comment rules.
	 */
	public function __construct( CommentService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	/**
	 * Register the routes. Required fields are checked in the callbacks, after the permission
	 * check, so a signed-out call always answers 401.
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
			'/tasks/(?P<id>\d+)/comments',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_task_comments' ),
					'permission_callback' => array( $this, 'task_permissions_check' ),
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
							'maximum' => self::MAX_PER_PAGE,
						),
						'tag'      => array(
							'type' => 'string',
							'enum' => CommentService::TAGS,
						),
						'anchored' => array( 'type' => 'boolean' ),
						'resolved' => array( 'type' => 'boolean' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_task_comment' ),
					'permission_callback' => array( $this, 'task_permissions_check' ),
					'args'                => $id_arg + array(
						'body'      => array( 'type' => 'string' ),
						'parent_id' => array( 'type' => array( 'integer', 'null' ) ),
						'tag'       => array(
							'type' => 'string',
							'enum' => CommentService::TAGS,
						),
						'anchor'    => array(
							'type'       => array( 'object', 'null' ),
							'properties' => array(
								'mark_id' => array( 'type' => 'string' ),
								'quote'   => array( 'type' => 'string' ),
								'version' => array( 'type' => 'integer' ),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/comments/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'comment_permissions_check' ),
					'args'                => $id_arg + array(
						'body' => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'comment_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		foreach ( array( 'resolve', 'reopen' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/comments/(?P<id>\d+)/' . $action,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $action . '_item' ),
						'permission_callback' => array( $this, 'comment_permissions_check' ),
						'args'                => $id_arg,
					),
				)
			);
		}
	}

	/**
	 * `eorb_view_plan` + `eorb_view_task` on the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function task_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
	}

	/**
	 * Signed in and able to view the comment's object; else 401 or 404.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function comment_permissions_check( $request ) {
		// Signed out: 401; no access to Plan at all: 403, before revealing whether the comment exists.
		$allowed = $this->authorize( 'eorb_view_plan' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$comment = $this->service->find( (int) $request['id'] );
		if ( null === $comment || $comment->is_deleted() || ! $this->service->can_view( get_current_user_id(), $comment->object_type, $comment->object_id ) ) {
			return $this->not_found();
		}

		return true;
	}

	/**
	 * `GET /tasks/{id}/comments`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_task_comments( $request ) {
		return $this->list_for( 'task', (int) $request['id'], $request );
	}

	/**
	 * `POST /tasks/{id}/comments`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_task_comment( $request ) {
		return $this->create_for( 'task', (int) $request['id'], $request );
	}

	/**
	 * List threads of an object (shared with campaign comments).
	 *
	 * @param string          $object_type `task` or `campaign`.
	 * @param int             $object_id   Object ID.
	 * @param WP_REST_Request $request     Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_for( string $object_type, int $object_id, $request ) {
		return $this->respond(
			function () use ( $object_type, $object_id, $request ): WP_REST_Response {
				$per_page = min( self::MAX_PER_PAGE, max( 1, (int) ( $request['per_page'] ?? 50 ) ) );
				$filters  = array(
					'tag'      => null === $request['tag'] ? null : (string) $request['tag'],
					'anchored' => null === $request['anchored'] ? null : (bool) $request['anchored'],
					'resolved' => null === $request['resolved'] ? null : (bool) $request['resolved'],
				);

				$result   = $this->service->threads( $object_type, $object_id, $filters, max( 1, (int) ( $request['page'] ?? 1 ) ), $per_page );
				$user_id  = get_current_user_id();
				$response = rest_ensure_response( $this->prepare_threads( $result['threads'], $user_id ) );

				return $this->with_pagination( $response, $result['total'], $per_page );
			}
		);
	}

	/**
	 * Post a comment on an object (shared with campaign comments).
	 *
	 * @param string          $object_type `task` or `campaign`.
	 * @param int             $object_id   Object ID.
	 * @param WP_REST_Request $request     Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_for( string $object_type, int $object_id, $request ) {
		return $this->respond(
			function () use ( $object_type, $object_id, $request ): WP_REST_Response {
				$user_id = get_current_user_id();
				$comment = $this->service->create(
					$object_type,
					$object_id,
					array(
						'body'      => $request['body'],
						'parent_id' => $request['parent_id'],
						'tag'       => $request['tag'] ?? '',
						'anchor'    => $request['anchor'],
					),
					$user_id
				);

				$response = rest_ensure_response( $this->prepare_comment( $comment, $user_id, true ) );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * `PATCH /comments/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$user_id = get_current_user_id();
				$comment = $this->service->find( (int) $request['id'] );
				if ( null === $comment ) {
					return array();
				}

				return $this->prepare_comment( $this->service->update( $comment, $request['body'], $user_id ), $user_id, true );
			}
		);
	}

	/**
	 * `DELETE /comments/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$comment = $this->service->find( (int) $request['id'] );
				if ( null !== $comment ) {
					$this->service->delete( $comment, get_current_user_id() );
				}

				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * `POST /comments/{id}/resolve` (EO-WF-025).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function resolve_item( $request ) {
		return $this->change_resolved( $request, true );
	}

	/**
	 * `POST /comments/{id}/reopen` (EO-WF-025).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reopen_item( $request ) {
		return $this->change_resolved( $request, false );
	}

	/**
	 * Resolve or reopen; answers `{id, resolved_at, resolved_by}`.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param bool            $resolved Resolve (true) or reopen.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	private function change_resolved( $request, bool $resolved ) {
		return $this->respond(
			function () use ( $request, $resolved ): array {
				$user_id = get_current_user_id();
				$comment = $this->service->find( (int) $request['id'] );
				if ( null === $comment ) {
					return array();
				}

				$comment = $resolved ? $this->service->resolve( $comment, $user_id ) : $this->service->reopen( $comment, $user_id );

				return array(
					'id'          => $comment->id,
					'resolved_at' => Dates::to_iso( $comment->resolved_at ),
					'resolved_by' => self::person( $comment->resolved_by ),
				);
			}
		);
	}

	/**
	 * Threads as REST data: each top-level comment with `replies[]`.
	 *
	 * @param list<array{comment: Comment, replies: list<Comment>}> $threads Threads.
	 * @param int                                                   $user_id Viewer.
	 * @return list<array<string, mixed>>
	 */
	public function prepare_threads( array $threads, int $user_id ): array {
		$data = array();
		foreach ( $threads as $thread ) {
			$item            = $this->prepare_comment( $thread['comment'], $user_id, false );
			$item['replies'] = array_map( fn( Comment $reply ): array => $this->prepare_comment( $reply, $user_id, false ), $thread['replies'] );
			$data[]          = $item;
		}

		return $data;
	}

	/**
	 * The Comment shape (rest-api.md): `{id, parent_id, author, body, body_html, kind, tag,
	 * mentions[], anchor, resolved_at, resolved_by, edited_at, created_at, deleted,
	 * can:{edit, delete, resolve}}`, plus `replies[]` on top-level comments when `$with_replies`.
	 * `anchor` is `{mark_id, quote, version}` for comments anchored to text (EO-WF-025), else null.
	 *
	 * @param Comment $comment      Comment.
	 * @param int     $user_id      Viewer.
	 * @param bool    $with_replies Load and add replies for a top-level comment.
	 * @return array<string, mixed>
	 */
	public function prepare_comment( Comment $comment, int $user_id, bool $with_replies ): array {
		$deleted = $comment->is_deleted();
		$data    = array(
			'id'          => $comment->id,
			'parent_id'   => $comment->parent_id,
			'author'      => $deleted ? null : self::author( $comment ),
			'body'        => $deleted ? '' : $comment->body,
			'body_html'   => $this->service->body_html( $comment ),
			'by_agent'    => 'agent' === $comment->origin,
			'agent_name'  => 'agent' === $comment->origin ? $comment->author_label : null,
			'kind'        => $comment->kind,
			'tag'         => $comment->tag,
			'mentions'    => $deleted ? array() : $comment->mentions,
			'anchor'      => $comment->anchor_data(),
			'resolved_at' => Dates::to_iso( $comment->resolved_at ),
			'resolved_by' => self::person( $comment->resolved_by ),
			'edited_at'   => Dates::to_iso( $comment->edited_at ),
			'created_at'  => Dates::to_iso( $comment->created_at ),
			'deleted'     => $deleted,
			'can'         => array(
				'edit'    => $this->service->can_edit( $comment, $user_id ),
				'delete'  => $this->service->can_delete( $comment, $user_id ),
				'resolve' => $this->service->can_resolve( $comment, $user_id ),
			),
		);

		if ( $with_replies && ! $comment->is_reply() ) {
			$data['replies'] = array_map( fn( Comment $reply ): array => $this->prepare_comment( $reply, $user_id, false ), $this->service->replies_of( $comment ) );
		}

		return $data;
	}

	/**
	 * `{id, name}` of an account, or null.
	 *
	 * @param int|null $user_id User.
	 * @return array{id: int, name: string}|null
	 */
	private static function person( ?int $user_id ): ?array {
		$user = null === $user_id ? false : get_userdata( $user_id );

		return $user instanceof WP_User ? array(
			'id'   => $user->ID,
			'name' => $user->display_name,
		) : null;
	}

	/**
	 * `{id, name, avatar}` for an account, or `{label}` (imported or erased author).
	 *
	 * @param Comment $comment Comment.
	 * @return array<string, mixed>
	 */
	private static function author( Comment $comment ): array {
		$user = $comment->author_id > 0 ? get_userdata( $comment->author_id ) : false;
		if ( $user instanceof WP_User ) {
			return array(
				'id'     => $user->ID,
				'name'   => $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID ),
			);
		}

		return array( 'label' => $comment->author_label ?? __( 'Deleted user', 'editorialorbit' ) );
	}
}
