<?php
/**
 * `/feeds`: custom feeds on Settings › Sites & feeds (rest-api.md §13a).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_manage_integrations` for everything; `GET /feeds` also answers `eorb_view_plan` with
 * `id, name` only, for the destination picker on the Publish tab.
 */
final class FeedsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param CustomFeedRepository $feeds   Feeds.
	 * @param FeedService          $service Service.
	 */
	public function __construct( private CustomFeedRepository $feeds, private FeedService $service ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id   = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$body = array(
			'name'          => array( 'type' => 'string' ),
			'slug'          => array( 'type' => 'string' ),
			'formats'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'selection'     => array( 'type' => 'object' ),
			'item_count'    => array( 'type' => 'integer' ),
			'content_mode'  => array( 'type' => 'string' ),
			'include_image' => array( 'type' => 'boolean' ),
			'extensions'    => array( 'type' => 'object' ),
			'visibility'    => array( 'type' => 'string' ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/feeds',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_feeds' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'search'   => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_feed' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $body,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/feeds/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_feed' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_feed' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id + $body,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_feed' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/feeds/(?P<id>\d+)/regenerate-token',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'regenerate_token' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $id + array(
					'confirm' => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/feeds/(?P<id>\d+)/items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_items' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $id + array(
					'format' => array(
						'type' => 'string',
						'enum' => Feed::FORMATS,
					),
				),
			)
		);
	}

	/**
	 * `eorb_manage_integrations`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_integrations' );
	}

	/**
	 * `eorb_manage_integrations` or `eorb_view_plan` (picker).
	 *
	 * @return true|WP_Error
	 */
	public function can_list() {
		if ( current_user_can( 'eorb_manage_integrations' ) ) {
			return true;
		}

		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `GET /feeds`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_feeds( WP_REST_Request $request ): WP_REST_Response {
		$per    = (int) $request->get_param( 'per_page' );
		$result = $this->feeds->list( (string) $request->get_param( 'search' ), (int) $request->get_param( 'page' ), $per );
		$manage = current_user_can( 'eorb_manage_integrations' );
		$counts = $manage ? $this->feeds->target_counts() : array();
		$out    = array();
		foreach ( $result['feeds'] as $feed ) {
			$out[] = $manage
				? $this->service->shape( $feed, false, null, $counts[ $feed->id ] ?? 0 )
				: array(
					'id'   => $feed->id,
					'name' => $feed->name,
				);
		}

		return $this->with_pagination( rest_ensure_response( $out ), $result['total'], $per );
	}

	/**
	 * `POST /feeds`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_feed( WP_REST_Request $request ) {
		$response = $this->respond(
			function () use ( $request ): array {
				$made = $this->service->create( self::input( $request ), get_current_user_id() );

				return $this->service->shape( $made['feed'], true, $made['token'], 0 );
			}
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /feeds/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_feed( WP_REST_Request $request ) {
		$feed = $this->live( $request );

		return null === $feed ? $this->not_found() : rest_ensure_response( $this->service->shape( $feed, true, null, $this->feeds->target_counts()[ $feed->id ] ?? 0 ) );
	}

	/**
	 * `PATCH /feeds/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_feed( WP_REST_Request $request ) {
		$feed = $this->live( $request );
		if ( null === $feed ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $feed, $request ): array {
				$changed = $this->service->update( $feed, self::input( $request ) );

				return $this->service->shape( $changed['feed'], true, $changed['token'], $this->feeds->target_counts()[ $feed->id ] ?? 0 );
			}
		);
	}

	/**
	 * `DELETE /feeds/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_feed( WP_REST_Request $request ) {
		$feed = $this->live( $request );

		return null === $feed ? $this->not_found() : rest_ensure_response( $this->service->delete( $feed ) );
	}

	/**
	 * `POST /feeds/{id}/regenerate-token`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function regenerate_token( WP_REST_Request $request ) {
		$feed = $this->live( $request );
		if ( null === $feed ) {
			return $this->not_found();
		}
		if ( ! $feed->is_private() ) {
			return $this->error( 'eorb_feed_public', __( 'This feed is public, so it has no private link.', 'editorialorbit' ), 409 );
		}
		if ( true !== $request->get_param( 'confirm' ) ) {
			return $this->error( 'eorb_confirm_required', __( 'Confirm to make a new link.', 'editorialorbit' ), 400 );
		}

		return $this->respond( fn(): array => $this->service->regenerate_token( $feed, get_current_user_id() ) );
	}

	/**
	 * `GET /feeds/{id}/items`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_items( WP_REST_Request $request ) {
		$feed = $this->live( $request );

		return null === $feed ? $this->not_found() : rest_ensure_response( $this->service->items( $feed ) );
	}

	/**
	 * The live feed of a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function live( WP_REST_Request $request ): ?Feed {
		$feed = $this->feeds->find( (int) $request->get_param( 'id' ) );

		return null === $feed || $feed->is_deleted() ? null : $feed;
	}

	/**
	 * The body fields that were sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function input( WP_REST_Request $request ): array {
		$out    = array();
		$params = array_merge( (array) $request->get_body_params(), (array) $request->get_json_params() );
		foreach ( array( 'name', 'slug', 'formats', 'selection', 'item_count', 'content_mode', 'include_image', 'extensions', 'visibility' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$out[ $key ] = $request->get_param( $key );
			}
		}

		return $out;
	}
}
