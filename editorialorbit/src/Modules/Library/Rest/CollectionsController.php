<?php
/**
 * Collections routes (rest-api.md §6, EO-LIB-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Collections\CollectionRepository;
use EditorialOrbit\Modules\Library\Collections\CollectionService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reading and downloading need `upload_files`; changes need `eorb_manage_collections`.
 */
final class CollectionsController extends RestController {

	/**
	 * Build it.
	 *
	 * @param CollectionService    $service     Collections.
	 * @param CollectionRepository $collections Rows.
	 */
	public function __construct( private CollectionService $service, private CollectionRepository $collections ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$read  = fn() => $this->authorize( 'upload_files' );
		$write = fn() => $this->authorize( 'eorb_manage_collections' );

		register_rest_route(
			self::NAMESPACE,
			'/collections',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $read,
					'args'                => array(
						'campaign_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'search'      => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'        => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 50,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $write,
					'args'                => array(
						'name'        => array(
							'type'          => 'string',
							'eorb_required' => true,
							'minLength'     => 1,
							'maxLength'     => 191,
						),
						'description' => array( 'type' => 'string' ),
						'campaign_id' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/collections/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $write,
					'args'                => array(
						'name'        => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 191,
						),
						'description' => array( 'type' => 'string' ),
						'campaign_id' => array( 'type' => array( 'integer', 'null' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/collections/(?P<id>\d+)/items',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'put_items' ),
				'permission_callback' => $write,
				'args'                => array(
					'items' => array(
						'type'          => 'array',
						'eorb_required' => true,
						'items'         => array( 'type' => 'integer' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/collections/(?P<id>\d+)/download',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'download' ),
				'permission_callback' => $read,
			)
		);
	}

	/**
	 * `GET /collections`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$campaign = $request->get_param( 'campaign_id' );
		$per_page = (int) $request->get_param( 'per_page' );
		if ( null !== $campaign && ! CollectionService::campaign_visible( (int) $campaign ) ) {
			return $this->with_pagination( rest_ensure_response( array() ), 0, $per_page );
		}
		$found    = $this->collections->search( null === $campaign ? null : (int) $campaign, (string) $request->get_param( 'search' ), (int) $request->get_param( 'page' ), $per_page );
		$response = rest_ensure_response( array_map( fn( array $row ): array => $this->service->shape( $row ), $found['rows'] ) );

		return $this->with_pagination( $response, $found['total'], $per_page );
	}

	/**
	 * `POST /collections`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$response = $this->respond( fn() => $this->service->shape( $this->service->create( $this->input( $request ), get_current_user_id() ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /collections/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$row = $this->collections->find( (int) $request->get_param( 'id' ) );

		return null === $row ? $this->not_found() : rest_ensure_response( $this->service->shape( $row, true ) );
	}

	/**
	 * `PATCH /collections/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$id  = (int) $request->get_param( 'id' );
		$row = $this->collections->find( $id );
		if ( null === $row ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $id, $row, $request ): array {
				$fields = $this->service->clean( $this->input( $request ), false );
				if ( array_key_exists( 'campaign_id', $fields ) && null === $fields['campaign_id'] && ! CollectionService::campaign_visible( $row['campaign_id'] ) ) {
					unset( $fields['campaign_id'] ); // The person was shown "no campaign"; saving must not unlink the hidden one.
				}
				$this->collections->update( $id, $fields );

				return $this->service->shape( $this->service->row( $id ), true );
			}
		);
	}

	/**
	 * `DELETE /collections/{id}`: the files stay.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->collections->find( $id ) ) {
			return $this->not_found();
		}
		$this->collections->delete( $id );

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `PUT /collections/{id}/items`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function put_items( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->collections->find( $id ) ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $id, $request ): array {
				$this->service->set_items( $id, (array) $request->get_param( 'items' ), get_current_user_id() );

				return $this->service->shape( $this->service->row( $id ), true );
			}
		);
	}

	/**
	 * `POST /collections/{id}/download`: `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function download( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->collections->find( $id ) ) {
			return $this->not_found();
		}

		$response = $this->respond( fn() => array( 'export_id' => $this->service->request_zip( $id, get_current_user_id() ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 202 );
		}

		return $response;
	}

	/**
	 * Body fields of a create or update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function input( $request ): array {
		$input = array();
		foreach ( array( 'name', 'description', 'campaign_id' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $input;
	}
}
