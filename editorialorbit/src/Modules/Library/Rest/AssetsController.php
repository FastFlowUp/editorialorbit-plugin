<?php
/**
 * `POST /assets/move`, `GET|PATCH /assets/{id}`, `POST /assets/archive|restore` (rest-api.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Archive\ArchiveService;
use EditorialOrbit\Modules\Library\AssetLabels;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Folders\FolderService;
use EditorialOrbit\Modules\Library\Rights\RightsService;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * One asset's Library details (EO-LIB-003, 005, 006, 007, 009, EO-STO-005).
 */
final class AssetsController extends RestController {

	/**
	 * Rights fields of PATCH.
	 */
	private const RIGHTS_FIELDS = array( 'rights_type', 'credit', 'source_url', 'license_notes', 'expires_on' );

	/**
	 * Build it.
	 *
	 * @param FolderService       $folders Folders.
	 * @param AssetMetaRepository $assets  Asset meta.
	 * @param AssetLabels         $labels  Labels.
	 * @param RightsService       $rights  Rights.
	 * @param UsageRepository     $usage   Usage.
	 * @param ArchiveService      $archive Archive.
	 */
	public function __construct(
		private FolderService $folders,
		private AssetMetaRepository $assets,
		private AssetLabels $labels,
		private RightsService $rights,
		private UsageRepository $usage,
		private ArchiveService $archive
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$ids = array(
			'type'          => 'array',
			'eorb_required' => true,
			'maxItems'      => FolderService::MAX_MOVE,
			'items'         => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/assets/move',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'move' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				'args'                => array(
					'ids'       => $ids,
					'folder_id' => array(
						'type'          => 'integer',
						'minimum'       => 0,
						'eorb_required' => true,
					),
				),
			)
		);

		foreach ( array( 'archive', 'restore' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/assets/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $action ),
					'permission_callback' => fn() => $this->authorize( 'eorb_archive_assets' ),
					'args'                => array( 'ids' => $ids ),
				)
			);
		}

		register_rest_route(
			self::NAMESPACE,
			'/assets/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( 'upload_files', 'read_post', (int) $request->get_param( 'id' ) ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_permission' ),
					'args'                => array(
						'rights_type'   => array( 'type' => array( 'string', 'null' ) ),
						'credit'        => array( 'type' => 'string' ),
						'source_url'    => array( 'type' => 'string' ),
						'license_notes' => array( 'type' => 'string' ),
						'expires_on'    => array( 'type' => array( 'string', 'null' ) ),
						'labels'        => array( 'type' => 'object' ),
					),
				),
			)
		);
	}

	/**
	 * `POST /assets/move`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function move( $request ) {
		return $this->respond( fn() => $this->folders->move( array_map( 'intval', (array) $request->get_param( 'ids' ) ), (int) $request->get_param( 'folder_id' ) ) );
	}

	/**
	 * `POST /assets/archive`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function archive( $request ) {
		return rest_ensure_response( array( 'archived' => $this->archive->archive( array_map( 'intval', (array) $request->get_param( 'ids' ) ), get_current_user_id() ) ) );
	}

	/**
	 * `POST /assets/restore`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function restore( $request ) {
		return rest_ensure_response( array( 'restored' => $this->archive->restore( array_map( 'intval', (array) $request->get_param( 'ids' ) ), get_current_user_id() ) ) );
	}

	/**
	 * PATCH: rights need `eorb_manage_library`, labels need `edit_post` on the file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function update_permission( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$allowed = $this->authorize( 'upload_files', 'read_post', $id );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : $request->get_params(); // @phpstan-ignore ternary.elseUnreachable
		if ( array() !== array_intersect( self::RIGHTS_FIELDS, array_keys( $params ) ) && ! current_user_can( 'eorb_manage_library' ) ) {
			return $this->forbidden();
		}
		if ( array_key_exists( 'labels', $params ) && ! current_user_can( 'edit_post', $id ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * `GET /assets/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$post = get_post( (int) $request->get_param( 'id' ) );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->prepare_asset( $post ) );
	}

	/**
	 * `PATCH /assets/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$post = get_post( (int) $request->get_param( 'id' ) );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return $this->not_found();
		}

		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array(); // @phpstan-ignore ternary.elseUnreachable

		return $this->respond(
			function () use ( $post, $params ): array {
				$rights = array_intersect_key( $params, array_flip( self::RIGHTS_FIELDS ) );
				if ( array() !== $rights ) {
					$this->rights->update( $post->ID, $rights );
				}
				if ( isset( $params['labels'] ) && is_array( $params['labels'] ) ) {
					$this->labels->set( $post->ID, $params['labels'] );
				}

				return $this->prepare_asset( $post );
			}
		);
	}

	/**
	 * The asset shape.
	 *
	 * @param WP_Post $post Attachment.
	 * @return array<string, mixed>
	 */
	public function prepare_asset( WP_Post $post ): array {
		$row       = $this->assets->find( $post->ID );
		$folder_id = $this->folders->folder_of( $post->ID );
		$sha256    = null === $row ? null : $row['sha256'];

		$duplicates = null === $sha256 ? array() : $this->assets->with_hash( (string) $sha256, $post->ID );
		$usage      = array();
		foreach ( $this->usage->posts_using( $post->ID ) as $use ) {
			$used_in = get_post( $use['post_id'] );
			if ( ! $used_in instanceof WP_Post || ! current_user_can( 'read_post', $used_in->ID ) ) {
				continue;
			}
			$usage[] = array(
				'post_id'      => $used_in->ID,
				'title'        => (string) get_the_title( $used_in ),
				'status'       => $used_in->post_status,
				'status_label' => self::status_label( $used_in->post_status ),
				'edit_url'     => current_user_can( 'edit_post', $used_in->ID ) ? (string) get_edit_post_link( $used_in->ID, 'raw' ) : (string) get_permalink( $used_in ),
				'context'      => $use['context'],
			);
		}

		$shape = array(
			'id'             => $post->ID,
			'title'          => (string) get_the_title( $post ),
			'folder'         => 0 === $folder_id ? null : array(
				'id'   => $folder_id,
				'path' => $this->folders->path( $folder_id ),
			),
			'labels'         => $this->labels->labels_of( $post->ID ),
			'missing_labels' => null !== $row && 1 === (int) $row['missing_labels'],
			'rights'         => $this->rights->shape( $row ),
			'sha256'         => $sha256,
			'duplicates'     => $duplicates,
			'usage'          => $usage,
			'usage_count'    => count( $usage ),
			'archived_at'    => null === $row ? null : Dates::to_iso( null === $row['archived_at'] ? null : (string) $row['archived_at'] ),
			'can'            => array(
				'manage'  => current_user_can( 'eorb_manage_library' ),
				'archive' => current_user_can( 'eorb_archive_assets' ),
				'edit'    => current_user_can( 'edit_post', $post->ID ),
				'delete'  => current_user_can( 'delete_post', $post->ID ),
			),
		);

		$offload   = 'EditorialOrbit\\Modules\\Storage\\Offload\\OffloadService';
		$container = Plugin::instance()->container();
		if ( $container->has( $offload ) && current_user_can( 'upload_files' ) ) {
			$shape['offload'] = $container->get( $offload )->shape( $row );
		}

		return $shape;
	}

	/**
	 * A post status's label.
	 *
	 * @param string $status Status slug.
	 */
	private static function status_label( string $status ): string {
		$object = get_post_status_object( $status );

		return null !== $object && is_string( $object->label ) ? $object->label : $status;
	}
}
