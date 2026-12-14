<?php
/**
 * `/storage/*` routes (rest-api.md §7): test, status, bulk offload, errors, retry, resume, copy back.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\Jobs\BulkOffloadJob;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\Offload\OffloadService;
use EditorialOrbit\Modules\Storage\StorageService;
use EditorialOrbit\Support\Dates;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_manage_integrations`; they exist only while the `storage` module is on.
 */
final class StorageController extends RestController {

	/**
	 * Build it.
	 *
	 * @param StorageService      $storage   Settings and state.
	 * @param AssetMetaRepository $assets    Asset meta.
	 * @param OffloadService      $offload   Offload.
	 * @param BulkOffloadJob      $bulk      Bulk offload.
	 * @param CopyBackJob         $copy_back Copy back.
	 */
	public function __construct(
		private StorageService $storage,
		private AssetMetaRepository $assets,
		private OffloadService $offload,
		private BulkOffloadJob $bulk,
		private CopyBackJob $copy_back
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$permission = fn() => $this->authorize( 'eorb_manage_integrations' );
		$actions    = array(
			'action' => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array( 'start', 'pause', 'resume', 'cancel' ),
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/storage/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $permission,
				'args'                => array( 'values' => array( 'type' => 'object' ) ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/storage/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/storage/bulk-offload',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk' ),
				'permission_callback' => $permission,
				'args'                => $actions,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/storage/errors',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'errors' ),
				'permission_callback' => $permission,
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
			'/storage/errors/(?P<attachment_id>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/storage/resume',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resume' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/storage/copy-back',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'copy_back' ),
				'permission_callback' => $permission,
				'args'                => $actions,
			)
		);
	}

	/**
	 * `POST /storage/test`: 200 with failures in `steps` (never 502); unsaved values that saving
	 * would refuse are `400 rest_invalid_param` (R976).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function test( $request ) {
		$values = $request->get_param( 'values' );
		$values = is_array( $values ) ? $values : array();
		try {
			StorageService::checked_overrides( $values );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'rest_invalid_param', $e->getMessage(), 400 );
		}

		return rest_ensure_response( $this->storage->test( $values ) );
	}

	/**
	 * `GET /storage/status`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function status( $request ) {
		unset( $request );

		return rest_ensure_response( $this->status_data() );
	}

	/**
	 * The status shape (also in the settings screen's boot data).
	 *
	 * @return array<string, mixed>
	 */
	public function status_data(): array {
		$state  = StorageService::state();
		$test   = is_array( $state['last_test'] ?? null ) ? $state['last_test'] : null;
		$config = $this->storage->config();

		return array(
			'configured'      => $config->is_complete(),
			'keys_unreadable' => $config->secret_unavailable,
			'offload_enabled' => (bool) $this->storage->setting( 'offload_enabled' ),
			'paused'          => ! empty( $state['paused'] ),
			'paused_reason'   => empty( $state['paused'] ) ? null : ( $state['paused_reason'] ?? null ),
			'last_test'       => null === $test ? null : array(
				'at'     => gmdate( 'c', (int) ( $test['at'] ?? 0 ) ),
				'passed' => ! empty( $test['passed'] ),
			),
			'totals'          => $this->assets->storage_totals(),
			'errors'          => $this->assets->errors( OffloadService::MAX_ATTEMPTS, 1, 0 )['total'],
			'bulk'            => $this->bulk->status(),
			'copy_back'       => $this->copy_back->status(),
		);
	}

	/**
	 * `POST /storage/bulk-offload`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function bulk( $request ) {
		$action = (string) $request->get_param( 'action' );
		if ( in_array( $action, array( 'start', 'resume' ), true ) && ! StorageService::test_passed() ) {
			return $this->test_required();
		}

		return rest_ensure_response( array( 'bulk' => $this->bulk->act( $action ) ) );
	}

	/**
	 * `GET /storage/errors`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function errors( $request ) {
		$per_page = (int) $request->get_param( 'per_page' );
		$found    = $this->assets->errors( OffloadService::MAX_ATTEMPTS, $per_page, ( (int) $request->get_param( 'page' ) - 1 ) * $per_page );
		$rows     = array_map(
			static fn( array $row ): array => array(
				'attachment_id' => (int) $row['attachment_id'],
				'title'         => (string) get_the_title( (int) $row['attachment_id'] ),
				'code'          => $row['last_error_code'],
				'message'       => $row['last_error'],
				'attempts'      => (int) $row['attempts'],
				'error_at'      => Dates::to_iso( null === $row['error_at'] ? null : (string) $row['error_at'] ),
			),
			$found['rows']
		);

		return $this->with_pagination( rest_ensure_response( $rows ), $found['total'], $per_page );
	}

	/**
	 * `POST /storage/errors/{attachment_id}/retry`: offload again now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function retry( $request ) {
		$id  = (int) $request->get_param( 'attachment_id' );
		$row = $this->assets->find( $id );
		if ( 'attachment' !== get_post_type( $id ) || null === $row ) {
			return $this->not_found();
		}

		$state = $this->offload->offload( $id, 1 );

		return rest_ensure_response(
			array(
				'queued' => true,
				'state'  => $state,
			)
		);
	}

	/**
	 * `POST /storage/resume`: needs a passing test after the pause.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function resume( $request ) {
		unset( $request );
		if ( ! $this->storage->resume_allowed() ) {
			return $this->test_required();
		}

		$this->storage->unpause();
		foreach ( $this->assets->in_state( 'paused' ) as $id ) {
			$this->offload->queue( $id );
		}

		return rest_ensure_response( array( 'paused' => false ) );
	}

	/**
	 * `POST /storage/copy-back`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function copy_back( $request ) {
		return rest_ensure_response( array( 'copy_back' => $this->copy_back->act( (string) $request->get_param( 'action' ) ) ) );
	}

	/**
	 * `409 eorb_test_required`.
	 */
	private function test_required(): \WP_Error {
		return $this->error( 'eorb_test_required', __( 'Run Test connection first.', 'editorialorbit' ), 409 );
	}
}
