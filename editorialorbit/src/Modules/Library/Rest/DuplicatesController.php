<?php
/**
 * `GET /duplicates`, `POST /duplicates/{sha256}/merge`, `POST /duplicates/resolve-upload` (EO-LIB-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Duplicates\DuplicateService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Listing and merging need `eorb_manage_library`; the upload decision needs `upload_files`.
 */
final class DuplicatesController extends RestController {

	/**
	 * Build it.
	 *
	 * @param DuplicateService    $duplicates Duplicates.
	 * @param AssetMetaRepository $assets     Asset meta.
	 */
	public function __construct( private DuplicateService $duplicates, private AssetMetaRepository $assets ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/duplicates',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/duplicates/(?P<sha256>[a-f0-9]{64})/merge',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'merge' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				'args'                => array(
					'keep_id' => array(
						'type'          => 'integer',
						'eorb_required' => true,
						'minimum'       => 1,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/duplicates/resolve-upload',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resolve_upload' ),
				'permission_callback' => fn() => $this->authorize( 'upload_files' ),
				'args'                => array(
					'new_id'      => array(
						'type'          => 'integer',
						'eorb_required' => true,
						'minimum'       => 1,
					),
					'existing_id' => array(
						'type'          => 'integer',
						'eorb_required' => true,
						'minimum'       => 1,
					),
					'action'      => array(
						'type'          => 'string',
						'eorb_required' => true,
						'enum'          => array( 'use_existing', 'keep_both' ),
					),
				),
			)
		);
	}

	/**
	 * Groups, plus `X-EO-Hashed` / `X-EO-Hash-Total` for the back-fill banner.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = (int) $request->get_param( 'per_page' );
		$found    = $this->duplicates->groups( (int) $request->get_param( 'page' ), $per_page );
		$progress = $this->assets->hash_progress();
		$response = $this->with_pagination( rest_ensure_response( $found['groups'] ), $found['total'], $per_page );
		$response->header( 'X-EO-Hashed', (string) $progress['hashed'] );
		$response->header( 'X-EO-Hash-Total', (string) $progress['total'] );

		return $response;
	}

	/**
	 * Merge a group.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function merge( $request ) {
		return $this->respond( fn() => $this->duplicates->merge( (string) $request->get_param( 'sha256' ), (int) $request->get_param( 'keep_id' ) ) );
	}

	/**
	 * Use existing or keep both.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function resolve_upload( $request ) {
		return $this->respond( fn() => $this->duplicates->resolve_upload( (int) $request->get_param( 'new_id' ), (int) $request->get_param( 'existing_id' ), (string) $request->get_param( 'action' ) ) );
	}
}
