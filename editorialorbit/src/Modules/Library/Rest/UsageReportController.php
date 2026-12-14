<?php
/**
 * `GET /usage-report`, `POST /usage-report/export` (rest-api.md §6, EO-LIB-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rest;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Library\Usage\UsageReport;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Both need `eorb_manage_library`. The export runs in the background (`eorb_export_csv`, type
 * `asset_usage`) and is downloaded through `GET /exports/{id}/file`.
 */
final class UsageReportController extends RestController {

	/**
	 * Build it.
	 *
	 * @param UsageReport   $report  Report.
	 * @param ExportService $exports Exports.
	 */
	public function __construct( private UsageReport $report, private ExportService $exports ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$filters = array(
			'orderby'       => array(
				'type'    => 'string',
				'enum'    => UsageReport::ORDERBY,
				'default' => 'use_count',
			),
			'order'         => array(
				'type'    => 'string',
				'enum'    => array( 'asc', 'desc' ),
				'default' => 'desc',
			),
			'unused_months' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 120,
			),
			'folder'        => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'expired'       => array( 'type' => 'boolean' ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/usage-report',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				'args'                => $filters + array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 50,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/usage-report/export',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_library' ),
				'args'                => $filters,
			)
		);
	}

	/**
	 * Rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = (int) $request->get_param( 'per_page' );
		$found    = $this->report->page( $this->filters( $request ), (int) $request->get_param( 'page' ), $per_page );

		return $this->with_pagination( rest_ensure_response( $found['rows'] ), $found['total'], $per_page );
	}

	/**
	 * `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		$response = $this->respond( fn() => array( 'export_id' => $this->exports->request( get_current_user_id(), 'asset_usage', $this->filters( $request ), __( 'Where files are used', 'editorialorbit' ) ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 202 );
		}

		return $response;
	}

	/**
	 * Filter params present in the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function filters( $request ): array {
		$out = array();
		foreach ( array( 'orderby', 'order', 'unused_months', 'folder', 'expired' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$out[ $key ] = $request->get_param( $key );
			}
		}

		return $out;
	}
}
