<?php
/**
 * The import routes (rest-api.md §10, EO-IMP-005, EO-IMP-008; M2-T16).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Import\ImportReport;
use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\ImportRunner;
use EditorialOrbit\Modules\Import\ImportRunRepository;
use EditorialOrbit\Modules\Import\ImportService;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Every route needs `eorb_manage_settings` (Application Passwords work; cookie requests need
 * the REST nonce as usual). `GET /import` (the jobs list for Settings › Import) and
 * `POST /import/{id}/run` (import a test run's bundle for real) were added for SCR-IMP-01
 * and SCR-IMP-02 (R442).
 */
final class ImportController extends RestController {

	/**
	 * Capability for every route.
	 */
	public const CAPABILITY = 'eorb_manage_settings';

	/**
	 * Build the controller.
	 *
	 * @param ImportService       $service Imports.
	 * @param ImportRunRepository $runs    Runs.
	 */
	public function __construct( private ImportService $service, private ImportRunRepository $runs ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$auth = array( $this, 'permission' );
		$id   = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/import',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_runs' ),
					'permission_callback' => $auth,
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $auth,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => $auth,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => $auth,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<id>\d+)/chunks/(?P<n>\d+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'chunk' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<id>\d+)/start',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<id>\d+)/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_tested' ),
				'permission_callback' => $auth,
				'args'                => $id,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<id>\d+)/report',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'report' ),
				'permission_callback' => $auth,
				'args'                => $id + array(
					'format' => array(
						'type'    => 'string',
						'enum'    => array( 'json', 'html' ),
						'default' => 'json',
					),
				),
			)
		);

		add_filter( 'rest_pre_serve_request', array( $this, 'serve_html' ), 10, 4 );
	}

	/**
	 * Permission for every route.
	 *
	 * @return true|\WP_Error
	 */
	public function permission() {
		return $this->authorize( self::CAPABILITY );
	}

	/**
	 * `GET /import`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function list_runs( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$per_page = (int) $request->get_param( 'per_page' );
				$page     = (int) $request->get_param( 'page' );
				$items    = array_map( array( $this, 'summary' ), $this->runs->latest( $per_page, ( $page - 1 ) * $per_page ) );

				return $this->with_pagination( rest_ensure_response( $items ), $this->runs->count(), $per_page );
			}
		);
	}

	/**
	 * `POST /import`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$params = $request->get_json_params();
				$params = is_array( $params ) && array() !== $params ? $params : $request->get_params();
				$run    = $this->service->create_upload( $params, get_current_user_id() );

				$response = new WP_REST_Response(
					array(
						'id'              => $run->id,
						'status'          => $run->status,
						'chunks_expected' => $run->chunks_expected,
					),
					201
				);

				return $response;
			}
		);
	}

	/**
	 * `PUT /import/{id}/chunks/{n}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function chunk( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$run      = $this->service->require_run( (int) $request['id'] );
				$received = $this->service->put_chunk( $run, (int) $request['n'], (string) $request->get_body(), (string) $request->get_header( 'X-EO-Chunk-Sha256' ) );

				return array( 'chunks_received' => $received );
			}
		);
	}

	/**
	 * `POST /import/{id}/start`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function start( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$run = $this->service->start( $this->service->require_run( (int) $request['id'] ) );

				return new WP_REST_Response(
					array(
						'id'     => $run->id,
						'status' => ImportRun::VALIDATING,
					),
					202
				);
			}
		);
	}

	/**
	 * `POST /import/{id}/run`: import a finished test run's bundle for real.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function run_tested( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$run = $this->service->import_tested( $this->service->require_run( (int) $request['id'] ), get_current_user_id() );

				return new WP_REST_Response( $this->details( $run ), 202 );
			}
		);
	}

	/**
	 * `GET /import/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function show( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$run = $this->service->nudge( $this->service->require_run( (int) $request['id'] ) );

				return $this->details( $run );
			}
		);
	}

	/**
	 * `DELETE /import/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$this->service->cancel( $this->service->require_run( (int) $request['id'] ) );

				return array( 'cancelled' => true );
			}
		);
	}

	/**
	 * `GET /import/{id}/report`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function report( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$run  = $this->service->require_run( (int) $request['id'] );
				$path = $run->report_path;
				$html = 'html' === $request->get_param( 'format' );
				if ( null === $path || ! is_readable( $path ) ) {
					throw new RestError( 'eorb_not_found', __( 'This import has no report yet.', 'editorialorbit' ), 404 );
				}
				if ( $html ) {
					$file     = dirname( $path ) . '/report.html';
					$response = new WP_REST_Response( is_readable( $file ) ? (string) file_get_contents( $file ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local report.
					$response->header( 'Content-Type', 'text/html; charset=UTF-8' );
					$response->header( 'Content-Disposition', 'attachment; filename="import-' . $run->id . '-report.html"' );
					$response->header( 'X-Robots-Tag', 'noindex' );

					return $response;
				}

				$data     = Json::decode_or( (string) file_get_contents( $path ), array() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local report.
				$response = new WP_REST_Response( $data );
				$response->header( 'Content-Disposition', 'attachment; filename="import-' . $run->id . '-report.json"' );

				return $response;
			}
		);
	}

	/**
	 * `rest_pre_serve_request`: send the HTML report as HTML, not as a JSON string.
	 *
	 * @param mixed           $served  Whether the request was served.
	 * @param mixed           $result  Response.
	 * @param WP_REST_Request $request Request.
	 * @param WP_REST_Server  $server  Server.
	 * @return mixed
	 */
	public function serve_html( $served, $result, $request, $server ) {
		if ( $served || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! $server instanceof WP_REST_Server ) {
			return $served;
		}
		if ( 1 !== preg_match( '#^/' . preg_quote( self::NAMESPACE, '#' ) . '/import/\d+/report$#', $request->get_route() ) || 'html' !== $request->get_param( 'format' ) || 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the report was escaped when it was written (ReportWriter::html()).

		return true;
	}

	/**
	 * One run for the list.
	 *
	 * @param ImportRun $run Run.
	 * @return array<string, mixed>
	 */
	public function summary( ImportRun $run ): array {
		$user   = get_userdata( $run->created_by );
		$totals = $run->totals;
		$sum    = static function ( string $key ) use ( $totals ): int {
			$count = 0;
			foreach ( $totals as $entity => $row ) {
				if ( in_array( $entity, array( 'users', 'label_terms', 'task_links', 'watchers', 'campaign_files' ), true ) ) {
					continue;
				}
				$count += is_array( $row ) ? (int) ( $row[ $key ] ?? 0 ) : 0;
			}
			return $count;
		};

		return array(
			'id'          => $run->id,
			'status'      => $run->status,
			'dry_run'     => $run->dry_run,
			'origin'      => $run->origin,
			'source'      => array(
				'platform' => $run->source_platform,
				'tenant'   => $run->source_tenant,
			),
			'filename'    => (string) ( $run->checkpoint['filename'] ?? '' ),
			'run_by'      => array(
				'id'   => $run->created_by,
				'name' => $user ? $user->display_name : '',
			),
			'created_at'  => Dates::to_iso( $run->created_at ),
			'started_at'  => Dates::to_iso( $run->started_at ),
			'finished_at' => Dates::to_iso( $run->finished_at ),
			'error'       => $run->error,
			'counts'      => array(
				'imported' => $sum( 'created' ) + $sum( 'updated' ),
				'created'  => $sum( 'created' ),
				'updated'  => $sum( 'updated' ),
				'skipped'  => $sum( 'skipped' ),
				'failed'   => $sum( 'failed' ),
			),
		);
	}

	/**
	 * One run in full (rest-api.md §10 `GET /import/{id}` plus the list fields).
	 *
	 * @param ImportRun $run Run.
	 * @return array<string, mixed>
	 */
	public function details( ImportRun $run ): array {
		$state   = ImportReport::load( ImportRunner::state_path( $run ) )->data();
		$preview = array();
		foreach ( (array) ( $state['validation']['errors'] ?? array() ) as $error ) {
			$preview[] = $error;
		}
		foreach ( (array) ( $state['failures'] ?? array() ) as $failure ) {
			$preview[] = $failure;
		}

		$out = $this->summary( $run ) + array(
			'progress'       => (object) $run->progress,
			'totals'         => (object) $run->totals,
			'errors_preview' => array_slice( $preview, 0, 20 ),
			'can_import'     => $run->dry_run && ImportRun::DONE === $run->status && null !== $run->bundle_path && is_file( $run->bundle_path ),
		);
		if ( null !== $run->report_path && is_readable( $run->report_path ) ) {
			$base          = rest_url( self::NAMESPACE . '/import/' . $run->id . '/report' );
			$out['report'] = array(
				'json_url' => add_query_arg( 'format', 'json', $base ),
				'html_url' => add_query_arg( 'format', 'html', $base ),
				'data'     => Json::decode_or( (string) file_get_contents( $run->report_path ), null ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local report.
			);
		}

		return $out;
	}
}
