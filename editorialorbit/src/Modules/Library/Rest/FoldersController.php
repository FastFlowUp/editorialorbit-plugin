<?php
/**
 * `GET|POST /folders`, `PATCH|DELETE /folders/{id}` (rest-api.md §6, EO-LIB-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Folders\FolderService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reading needs `upload_files`; changing needs `eorb_manage_library`.
 */
final class FoldersController extends RestController {

	/**
	 * Build it.
	 *
	 * @param FolderService $folders Folders.
	 */
	public function __construct( private FolderService $folders ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/folders',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => fn() => $this->authorize( 'upload_files' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
					'args'                => array(
						'name'   => array(
							'type'          => 'string',
							'eorb_required' => true,
							'maxLength'     => FolderService::MAX_NAME,
						),
						'parent' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/folders/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
					'args'                => array(
						'name'   => array(
							'type'      => 'string',
							'maxLength' => FolderService::MAX_NAME,
						),
						'parent' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				),
			)
		);
	}

	/**
	 * The folder list, with `X-EO-Unfiled` and `X-EO-Total-Files` headers for the tree.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		unset( $request );
		$folders = $this->folders->tree();
		$filed   = array_sum( array_map( static fn( array $folder ): int => $folder['count'], $folders ) );
		$counts  = wp_count_attachments();
		$total   = 0;
		foreach ( get_object_vars( $counts ) as $status => $count ) {
			if ( 'trash' !== $status ) {
				$total += (int) $count;
			}
		}
		$response = rest_ensure_response( $folders );
		$response->header( 'X-EO-Total-Files', (string) $total );
		$response->header( 'X-EO-Unfiled', (string) max( 0, $total - $filed ) );

		return $response;
	}

	/**
	 * Create.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$response = $this->respond( fn() => $this->folders->create( (string) $request->get_param( 'name' ), (int) $request->get_param( 'parent' ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * Rename or move.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$name   = $request->get_param( 'name' );
		$parent = $request->get_param( 'parent' );

		return $this->respond( fn() => $this->folders->update( (int) $request->get_param( 'id' ), is_string( $name ) ? $name : null, null === $parent ? null : (int) $parent ) );
	}

	/**
	 * Delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		return $this->respond( fn() => $this->folders->delete( (int) $request->get_param( 'id' ) ) );
	}
}
