<?php
/**
 * Approval record routes (EO-WF-038; rest-api.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use Closure;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * - `GET /tasks/{id}/approval-record?format=pdf|csv&include[]=` streams the file (and logs
 *   `approval_record.exported`); `format=json` returns the record for the dialog's preview,
 *   without logging (R479).
 * - `POST /activity/approval-records` queues the bulk export → `202 {export_id}`.
 * - `GET /activity/approval-records` lists the person's bulk exports still on offer.
 *
 * One task needs `eorb_view_activity` and `eorb_view_task` on it; bulk exports need
 * `eorb_manage_settings`.
 */
final class ApprovalRecordController extends RestController {

	private const FILE_HEADER = 'X-EO-Approval-Record';

	/**
	 * Build the controller.
	 *
	 * @param ApprovalRecordService    $service Service.
	 * @param ApprovalRecordBuilder    $builder Builder.
	 * @param ApprovalRecordRepository $records Reads.
	 * @param ExportService            $exports Exports.
	 * @param Closure                  $task    `fn( int $id ): ?Task`.
	 */
	public function __construct(
		private ApprovalRecordService $service,
		private ApprovalRecordBuilder $builder,
		private ApprovalRecordRepository $records,
		private ExportService $exports,
		private Closure $task
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/approval-record',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_record' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'format'  => array(
							'type'          => 'string',
							'eorb_required' => true,
							'enum'          => array( 'pdf', 'csv', 'json' ),
						),
						'include' => array(
							'type'    => 'array',
							'items'   => array(
								'type' => 'string',
								'enum' => ApprovalRecordBuilder::INCLUDES,
							),
							'default' => array(),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/activity/approval-records',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_exports' ),
					'permission_callback' => array( $this, 'can_bulk' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_export' ),
					'permission_callback' => array( $this, 'can_bulk' ),
				),
			)
		);
	}

	/**
	 * `eorb_view_activity` and `eorb_view_task` on the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_view( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}
		$id = (int) $request->get_param( 'id' );
		if ( ! current_user_can( 'eorb_view_task', $id ) || ! current_user_can( 'eorb_view_activity' ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @return true|WP_Error
	 */
	public function can_bulk() {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `GET /tasks/{id}/approval-record`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_record( $request ) {
		$task = ( $this->task )( (int) $request->get_param( 'id' ) );
		if ( ! $task instanceof Task ) {
			return $this->not_found();
		}
		$format  = (string) $request->get_param( 'format' );
		$include = array_values( array_map( 'strval', (array) $request->get_param( 'include' ) ) );

		if ( 'json' === $format ) {
			return rest_ensure_response( $this->builder->build( $task, $include, get_current_user_id(), time() ) );
		}

		return $this->respond(
			function () use ( $task, $format, $include ): WP_REST_Response {
				$file     = $this->service->export_one( $task, $format, $include, get_current_user_id() );
				$response = new WP_REST_Response( array( 'bytes' => $file['bytes'] ) );
				$response->header( 'Content-Type', $file['type'] );
				$response->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( $file['filename'] ) . '"' );
				$response->header( 'X-Content-Type-Options', 'nosniff' );
				$response->header( 'Cache-Control', 'private, no-store' );
				$response->header( self::FILE_HEADER, '1' );

				return $response;
			}
		);
	}

	/**
	 * `POST /activity/approval-records` → `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_export( $request ) {
		$json  = $request->get_json_params();
		$input = is_array( $json ) ? $json : $request->get_params(); // @phpstan-ignore ternary.elseUnreachable

		return $this->respond(
			function () use ( $input ): WP_REST_Response {
				$id       = $this->service->request_bulk( $input, get_current_user_id() );
				$response = new WP_REST_Response( array( 'export_id' => $id ) );
				$response->set_status( 202 );

				return $response;
			}
		);
	}

	/**
	 * `GET /activity/approval-records` → the person's exports still on offer.
	 *
	 * @return WP_REST_Response
	 */
	public function list_exports() {
		$out = array();
		foreach ( $this->records->export_ids( get_current_user_id() ) as $id ) {
			$export = $this->exports->find( $id );
			if ( null !== $export ) {
				$out[] = $this->exports->shape( $export ) + array( 'created_at' => \EditorialOrbit\Support\Dates::to_iso( $export['created_at'] ) );
			}
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `rest_pre_serve_request`: send the file's bytes instead of JSON.
	 *
	 * @param mixed $served Served already.
	 * @param mixed $result Response.
	 * @return mixed
	 */
	public static function serve_file( $served, $result ) {
		if ( $served || ! $result instanceof WP_HTTP_Response ) {
			return $served;
		}
		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( ! isset( $headers[ self::FILE_HEADER ] ) || ! is_array( $data ) || ! is_string( $data['bytes'] ?? null ) ) {
			return $served;
		}

		echo $data['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a PDF or CSV file sent as an attachment with nosniff.

		return true;
	}
}
