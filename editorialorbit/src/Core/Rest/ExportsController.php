<?php
/**
 * `GET /exports/{id}` and `GET /exports/{id}/file` (rest-api.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Support\Json;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Only the person who asked for an export sees it, while they still have its type's
 * capability. Someone with no export capability at all gets `403`; for anyone else a
 * missing or someone else's export is `404`, so IDs don't leak. The file route streams the
 * CSV with `Content-Disposition: attachment`; an expired file answers `410`.
 *
 * @phpstan-import-type ExportRow from ExportRepository
 */
final class ExportsController extends RestController {

	/**
	 * Response header that marks a file response for serve_file().
	 */
	private const FILE_HEADER = 'X-EO-Export-File';

	/**
	 * Seconds a queued batch may wait for Action Scheduler before a poll runs it.
	 */
	public const NUDGE_AFTER = 5;

	/**
	 * Build the controller.
	 *
	 * @param ExportService $exports Exports.
	 * @param ExportCsvJob  $job     Writes a batch.
	 * @param JobScheduler  $jobs    Pending job actions.
	 */
	public function __construct( private ExportService $exports, private ExportCsvJob $job, private JobScheduler $jobs ) {
		parent::__construct();
	}

	/**
	 * Register the routes and the file streamer.
	 */
	public function register_routes(): void {
		$id = array(
			'id' => array(
				'description'       => __( 'Export ID.', 'editorialorbit' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/exports/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/exports/(?P<id>\d+)/file',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_file' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id,
				),
			)
		);

		if ( false === has_filter( 'rest_pre_serve_request', array( $this, 'serve_file' ) ) ) {
			add_filter( 'rest_pre_serve_request', array( $this, 'serve_file' ), 10, 2 );
		}
	}

	/**
	 * Signed in, then: no export capability at all is `403`; not the owner (or a type that is
	 * no longer available, or a missing export) is `404`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		$user_id = get_current_user_id();
		$capable = false;
		foreach ( array_unique( $this->exports->capabilities() ) as $cap ) {
			if ( user_can( $user_id, $cap ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- export type capabilities.
				$capable = true;
				break;
			}
		}
		if ( ! $capable ) {
			return $this->forbidden();
		}

		$export = $this->exports->find( (int) $request->get_param( 'id' ) );

		return null !== $export && $this->exports->can_access( $user_id, $export ) ? true : $this->not_found();
	}

	/**
	 * `{id, type, name, status, row_count, download_url, expires_at, error}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$id     = (int) $request->get_param( 'id' );
		$export = $this->exports->find( $id );
		if ( null === $export ) {
			return $this->not_found();
		}

		if ( ExportRepository::STATUS_QUEUED === $export['status'] && $this->nudge( $id ) ) {
			$export = $this->exports->find( $id ) ?? $export;
		}

		return rest_ensure_response( $this->exports->shape( $export ) );
	}

	/**
	 * When the next batch has waited more than NUDGE_AFTER seconds (WP-Cron doesn't run on
	 * every site, and loopback requests fail on some hosts), run it now, while the person
	 * waits on the screen. The job's lock keeps it from running twice at once.
	 *
	 * @param int $id Export ID.
	 * @return bool Whether a batch ran.
	 */
	private function nudge( int $id ): bool {
		$overdue = false;
		foreach ( $this->jobs->pending( ExportService::JOB, array( 'export_id' => $id ) ) as $action ) {
			if ( $action['timestamp'] <= time() - self::NUDGE_AFTER ) {
				$overdue = true;
			}
		}
		if ( ! $overdue ) {
			return false;
		}

		$this->jobs->unschedule_matching( ExportService::JOB, array( 'export_id' => $id ) );
		$this->job->run( array( 'export_id' => $id ) );

		return true;
	}

	/**
	 * The file, as an attachment. `410 eorb_export_expired` once it has been deleted;
	 * `404` while it is still being written or after it failed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_file( $request ) {
		$export = $this->exports->find( (int) $request->get_param( 'id' ) );
		if ( null === $export ) {
			return $this->not_found();
		}

		if ( $this->exports->is_expired( $export ) ) {
			return $this->error( 'eorb_export_expired', __( 'This download has expired. Export the CSV again.', 'editorialorbit' ), 410 );
		}

		$path = ExportRepository::STATUS_DONE === $export['status'] && null !== $export['file_path']
			? $this->exports->path( $export['file_path'] )
			: null;
		if ( null === $path || ! is_readable( $path ) ) {
			return $this->not_found();
		}

		$type     = $this->exports->type( $export['type'] );
		$params   = Json::decode_or( $export['params'], array() );
		$filename = null === $type ? 'export.csv' : $type->file_name( is_array( $params ) ? $params : array() );

		$response     = new WP_REST_Response( array( 'file' => $path ) );
		$content_type = 'text/csv; charset=utf-8';
		if ( str_ends_with( $path, '.zip' ) ) {
			$content_type = 'application/zip';
		} elseif ( str_ends_with( $path, '.xml' ) ) {
			$content_type = 'application/xml; charset=utf-8';
		}
		$response->header( 'Content-Type', $content_type );
		$response->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( self::FILE_HEADER, '1' );

		return $response;
	}

	/**
	 * `rest_pre_serve_request`: send a file response's bytes instead of JSON.
	 *
	 * @param mixed $served Whether the request has been served.
	 * @param mixed $result The response.
	 * @return mixed
	 */
	public function serve_file( $served, $result ) {
		if ( $served || ! $result instanceof WP_HTTP_Response ) {
			return $served;
		}

		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( ! isset( $headers[ self::FILE_HEADER ] ) || ! is_array( $data ) || ! isset( $data['file'] ) || ! is_string( $data['file'] ) || ! is_readable( $data['file'] ) ) {
			return $served;
		}

		readfile( $data['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the export from our own uploads folder.

		return true;
	}
}
