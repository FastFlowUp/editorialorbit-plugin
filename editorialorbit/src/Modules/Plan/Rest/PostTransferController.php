<?php
/**
 * Settings › Import & export › Posts (EO-PLAN-042, SCR-SET-20): `GET /posts/transfer`,
 * `POST /posts/export`, `GET|POST /posts/import`, `GET|DELETE /posts/import/{id}`,
 * `POST /posts/import/{id}/preview`, `POST /posts/import/{id}/start` and
 * `GET /posts/import/{id}/report`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Transfer\PostColumns;
use EditorialOrbit\Modules\Plan\Transfer\PostImporter;
use EditorialOrbit\Modules\Plan\Transfer\PostImportService;
use EditorialOrbit\Modules\Plan\Transfer\PostsExport;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_manage_settings`; an import is seen and run only by the person who
 * uploaded it. Exports go through the shared export queue (`GET /exports/{id}` for progress
 * and the download).
 */
final class PostTransferController extends RestController {

	/**
	 * Response header that marks a report download for serve_file().
	 */
	private const FILE_HEADER = 'X-EO-Import-Report';

	/**
	 * Build the controller.
	 *
	 * @param PostColumns       $columns  Columns.
	 * @param PostsExport       $export   The `posts` export type.
	 * @param PostImportService $imports  Imports.
	 * @param PostImporter      $importer Mapping targets.
	 * @param ExportService     $exports  The export queue.
	 * @param ActivityLogger    $activity Activity log.
	 */
	public function __construct(
		private PostColumns $columns,
		private PostsExport $export,
		private PostImportService $imports,
		private PostImporter $importer,
		private ExportService $exports,
		private ActivityLogger $activity
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id = '(?P<id>[a-z0-9]{16})';

		register_rest_route(
			self::NAMESPACE,
			'/posts/transfer',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'options' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/export',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'export' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/import',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_imports' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/import/' . $id,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_import' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_import' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/import/' . $id . '/preview',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/import/' . $id . '/start',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/posts/import/' . $id . '/report',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'report' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		if ( false === has_filter( 'rest_pre_serve_request', array( self::class, 'serve_file' ) ) ) {
			add_filter( 'rest_pre_serve_request', array( self::class, 'serve_file' ), 10, 2 );
		}
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		return $this->authorize( PostsExport::CAPABILITY );
	}

	/**
	 * `GET /posts/transfer`: the columns, mapping targets, post types, statuses, categories
	 * and campaigns the screen offers; with filters, how many posts an export would have.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function options( $request ) {
		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name || ! current_user_can( (string) $type->cap->edit_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
				continue;
			}
			$types[] = array(
				'slug' => $type->name,
				'name' => (string) $type->labels->name,
			);
		}

		$statuses = array();
		foreach ( get_post_stati( array( 'show_in_admin_status_list' => true ), 'objects' ) as $status ) {
			$statuses[] = array(
				'slug' => $status->name,
				'name' => (string) $status->label,
			);
		}

		$categories = array();
		$terms      = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$categories[] = array(
					'id'   => $term->term_id,
					'name' => $term->name,
				);
			}
		}

		$campaigns = array();
		$repo      = $this->columns->campaigns();
		if ( null !== $repo ) {
			foreach ( $repo->all_live() as $campaign ) {
				$campaigns[] = array(
					'id'    => $campaign->id,
					'title' => $campaign->title,
					'ref'   => $campaign->ref(),
				);
			}
		}

		$targets = $this->importer->targets();

		return rest_ensure_response(
			array(
				'columns'    => $this->columns->catalogue(),
				'defaults'   => array_values( array_intersect( PostColumns::DEFAULTS, $this->columns->keys() ) ),
				'targets'    => array_values( array_filter( $this->columns->catalogue(), static fn( array $column ): bool => in_array( $column['key'], $targets, true ) ) ),
				'post_types' => $types,
				'statuses'   => $statuses,
				'categories' => $categories,
				'campaigns'  => $campaigns,
				'count'      => $this->export->count( $this->filters( $request ) ),
				'max_rows'   => \EditorialOrbit\Modules\Plan\Transfer\CsvFile::MAX_ROWS,
				'max_bytes'  => min( PostImportService::MAX_BYTES, (int) wp_max_upload_size() ),
			)
		);
	}

	/**
	 * `POST /posts/export` → `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function export( $request ) {
		$format = $request->get_param( 'format' );
		$format = is_string( $format ) ? $format : 'csv';
		if ( ! in_array( $format, array( 'csv', 'wxr' ), true ) ) {
			return $this->invalid_params( array( 'format' => __( 'Choose CSV or WordPress XML.', 'editorialorbit' ) ) );
		}

		$params            = $this->filters( $request );
		$params['format']  = $format;
		$params['columns'] = $this->columns->clean( $request->get_param( 'columns' ) );
		$count             = $this->export->count( $params );
		if ( 0 === $count ) {
			return $this->error( 'eorb_nothing_to_export', __( 'No posts match these filters.', 'editorialorbit' ), 400 );
		}

		$response = $this->respond(
			function () use ( $params, $count, $format ): array {
				$id = $this->exports->request( get_current_user_id(), PostsExport::TYPE, $params, $this->export->file_name( $params ), ExportService::JOB, array(), 'core' );
				$this->activity->log(
					'post_export.requested',
					'export',
					$id,
					array(
						'meta' => array(
							'format' => $format,
							'count'  => $count,
						),
					)
				);

				return array(
					'export_id' => $id,
					'count'     => $count,
				);
			}
		);
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 202 );
		}

		return $response;
	}

	/**
	 * `GET /posts/import`: the person's imports.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_imports( $request ) {
		return $this->respond( fn(): array => $this->imports->all() );
	}

	/**
	 * `POST /posts/import` (multipart `file`, or `csv` text with `filename`) → `201` the import.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload( $request ) {
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;
		$csv   = $request->get_param( 'csv' );

		if ( is_array( $file ) && isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) && is_uploaded_file( $file['tmp_name'] ) ) {
			$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : 'import.csv';
			if ( ! in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'csv', 'txt' ), true ) ) {
				return $this->error( 'eorb_csv_invalid', __( 'Choose a CSV file (.csv).', 'editorialorbit' ), 415 );
			}
			$source  = $file['tmp_name'];
			$is_text = false;
		} elseif ( is_string( $csv ) && '' !== trim( $csv ) ) {
			$name    = is_string( $request->get_param( 'filename' ) ) ? (string) $request->get_param( 'filename' ) : 'import.csv';
			$source  = $csv;
			$is_text = true;
		} else {
			return $this->error( 'eorb_csv_invalid', __( 'Choose a CSV file to import.', 'editorialorbit' ), 400 );
		}

		$response = $this->respond( fn(): array => $this->imports->upload( $source, $name, $is_text ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `GET /posts/import/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_import( $request ) {
		return $this->respond( fn(): array => $this->imports->get( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * `DELETE /posts/import/{id}`: stop a running import, or delete a finished one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_import( $request ) {
		return $this->respond( fn(): array => $this->imports->cancel( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * `POST /posts/import/{id}/preview` `{mapping[], options{}}`: the dry run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( $request ) {
		return $this->respond( fn(): array => $this->imports->preview( (string) $request->get_param( 'id' ), $request->get_param( 'mapping' ), $request->get_param( 'options' ) ) );
	}

	/**
	 * `POST /posts/import/{id}/start` → `202` the import.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function start( $request ) {
		$response = $this->respond( fn(): array => $this->imports->start( (string) $request->get_param( 'id' ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 202 );
		}

		return $response;
	}

	/**
	 * `GET /posts/import/{id}/report`: the report CSV.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function report( $request ) {
		$result = $this->respond( fn(): array => $this->imports->report( (string) $request->get_param( 'id' ) ) );
		if ( ! $result instanceof WP_REST_Response ) {
			return $result;
		}

		$file     = (array) $result->get_data();
		$response = new WP_REST_Response( array( 'file' => $file['path'] ) );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( (string) $file['name'] ) . '"' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( self::FILE_HEADER, '1' );

		return $response;
	}

	/**
	 * `rest_pre_serve_request`: send the report's bytes instead of JSON.
	 *
	 * @param mixed $served Whether the request has been served.
	 * @param mixed $result The response.
	 * @return mixed
	 */
	public static function serve_file( $served, $result ) {
		if ( $served || ! $result instanceof WP_HTTP_Response ) {
			return $served;
		}
		$headers = $result->get_headers();
		$data    = $result->get_data();
		if ( ! isset( $headers[ self::FILE_HEADER ] ) || ! is_array( $data ) || ! isset( $data['file'] ) || ! is_string( $data['file'] ) || ! is_readable( $data['file'] ) ) {
			return $served;
		}

		readfile( $data['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the report from our own uploads folder.

		return true;
	}

	/**
	 * The export filters of a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function filters( $request ): array {
		$out = array();
		foreach ( array( 'post_type', 'status' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$value = explode( ',', $value );
			}
			if ( is_array( $value ) ) {
				$out[ $key ] = array_values( array_map( 'sanitize_key', array_filter( $value, 'is_string' ) ) );
			}
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				$out[ $key ] = $value;
			}
		}
		foreach ( array( 'category', 'campaign' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$out[ $key ] = (int) $value;
			}
		}

		return $out;
	}
}
