<?php
/**
 * `/brand-rules/blocked-terms*` and `POST /brand-rules/check` (rest-api.md §2, EO-SET-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesService;
use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsExport;
use EditorialOrbit\Modules\Governance\BrandRules\BrandTermsRepository;
use EditorialOrbit\Modules\Governance\BrandRules\CsvImport;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reading the list needs `eorb_view_plan` (the editor underlines matches for writers);
 * changing it needs `eorb_manage_settings`. The check needs `eorb_view_task` on the task and
 * makes no AI call, so it works with the AI module off (R45b).
 */
final class BlockedTermsController extends RestController {

	/**
	 * Most bytes `POST /brand-rules/check` reads from unsaved content (the AI routes' limit).
	 */
	public const MAX_CONTENT = 400000;

	/**
	 * Build it.
	 *
	 * @param BrandRulesService   $service  Service.
	 * @param CsvImport           $csv      CSV import and export.
	 * @param TaskRepository      $tasks    Tasks.
	 * @param ActivityLogger|null $activity Activity log.
	 * @param ExportService|null  $exports  Exports.
	 */
	public function __construct(
		private BrandRulesService $service,
		private CsvImport $csv,
		private TaskRepository $tasks,
		private ?ActivityLogger $activity = null,
		private ?ExportService $exports = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/blocked-terms',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_terms' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_view_plan' ),
					'args'                => array(
						'search'   => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 191,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 100,
							'minimum' => 1,
							'maximum' => 100,
						),
						'all'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_term' ),
					'permission_callback' => fn() => $this->authorize( 'eorb_manage_settings' ),
					'args'                => array(
						'term'        => array(
							'type'          => 'string',
							'eorb_required' => true,
							'minLength'     => 1,
							'maxLength'     => 191,
						),
						'reason'      => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 255,
						),
						'replacement' => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 191,
						),
						'update'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/blocked-terms/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_term' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_settings' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/blocked-terms/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_settings' ),
				'args'                => array(
					'mode'    => array(
						'type'    => 'string',
						'enum'    => array( 'merge', 'replace' ),
						'default' => 'merge',
					),
					'csv'     => array(
						'type'     => 'string',
						'required' => false,
					),
					'preview' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/blocked-terms/export',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_settings' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'task_id' ) ),
				'args'                => array(
					'task_id' => array(
						'type'          => 'integer',
						'eorb_required' => true,
						'minimum'       => 1,
					),
					'content' => array(
						'type'     => 'object',
						'required' => false,
					),
				),
			)
		);
	}

	/**
	 * `GET /brand-rules/blocked-terms` → `[{id, term, reason, replacement}]`; `all=1` gives
	 * every term in one answer (the editor's underlines).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function list_terms( $request ) {
		$terms = $this->service->terms();
		if ( true === $request->get_param( 'all' ) ) {
			$rows = $terms->all( BrandTermsRepository::BLOCKED );
			return $this->with_pagination( rest_ensure_response( array_map( array( $this, 'shape' ), $rows ) ), count( $rows ), max( 1, count( $rows ) ) );
		}
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = $terms->page( BrandTermsRepository::BLOCKED, (string) $request->get_param( 'search' ), (int) $request->get_param( 'page' ), $per_page );

		return $this->with_pagination( rest_ensure_response( array_map( array( $this, 'shape' ), $page['rows'] ) ), $page['total'], $per_page );
	}

	/**
	 * `POST /brand-rules/blocked-terms` → `201 BlockedTerm`; `409` when the term is there
	 * (send `update: true` to change its reason and replacement).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_term( $request ) {
		$term = sanitize_text_field( (string) $request->get_param( 'term' ) );
		if ( '' === $term ) {
			return $this->invalid_params( array( 'term' => __( 'Enter a word or phrase.', 'editorialorbit' ) ) );
		}
		$terms = $this->service->terms();
		if ( null !== $terms->find_id( BrandTermsRepository::BLOCKED, $term ) && true !== $request->get_param( 'update' ) ) {
			return $this->error( 'eorb_term_exists', __( 'This word is already on the list.', 'editorialorbit' ), 409 );
		}
		$result = $terms->upsert(
			BrandTermsRepository::BLOCKED,
			$term,
			sanitize_text_field( (string) $request->get_param( 'replacement' ) ),
			sanitize_text_field( (string) $request->get_param( 'reason' ) ),
			get_current_user_id()
		);
		$this->log( $result['created'] ? 'brand_rules.term_added' : 'brand_rules.term_updated', array( 'term' => $term ) );
		$row = $terms->find( $result['id'] );

		$response = rest_ensure_response( null !== $row ? $this->shape( $row ) : array() );
		$response->set_status( $result['created'] ? 201 : 200 );

		return $response;
	}

	/**
	 * `DELETE /brand-rules/blocked-terms/{id}` → `{deleted: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_term( $request ) {
		$terms = $this->service->terms();
		$row   = $terms->find( (int) $request->get_param( 'id' ) );
		if ( null === $row || BrandTermsRepository::BLOCKED !== $row['kind'] ) {
			return $this->not_found();
		}
		$terms->delete( $row['id'] );
		$this->log( 'brand_rules.term_removed', array( 'term' => $row['term'] ) );

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `POST /brand-rules/blocked-terms/import` (a `file` upload or `csv` text, `mode`) →
	 * `{added, updated, skipped[]}`; `preview: true` only counts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function import( $request ) {
		$csv   = $request->get_param( 'csv' );
		$files = $request->get_file_params();
		if ( ! is_string( $csv ) && isset( $files['file']['tmp_name'] ) && is_string( $files['file']['tmp_name'] ) && is_uploaded_file( $files['file']['tmp_name'] ) ) {
			if ( (int) ( $files['file']['size'] ?? 0 ) > CsvImport::MAX_BYTES ) {
				return $this->error( 'eorb_csv_too_large', __( 'This file is too large. Import at most 5,000 rows.', 'editorialorbit' ), 413 );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the uploaded temp file.
			$csv = file_get_contents( $files['file']['tmp_name'] );
		}
		if ( ! is_string( $csv ) || '' === trim( $csv ) ) {
			return $this->error( 'eorb_csv_invalid', __( 'Choose a CSV file with a term column.', 'editorialorbit' ), 400 );
		}
		$mode = 'replace' === $request->get_param( 'mode' ) ? 'replace' : 'merge';

		return $this->respond(
			function () use ( $csv, $mode, $request ): array {
				if ( true === $request->get_param( 'preview' ) ) {
					return $this->preview( $csv, $mode );
				}
				$result = $this->csv->import( $csv, $mode, get_current_user_id() );
				$this->log(
					'brand_rules.imported',
					array(
						'mode'    => $mode,
						'added'   => $result['added'],
						'updated' => $result['updated'],
						'skipped' => count( $result['skipped'] ),
					)
				);

				return $result;
			}
		);
	}

	/**
	 * `POST /brand-rules/blocked-terms/export` → `202 {export_id}` (type `brand_terms`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		unset( $request );
		$exports = $this->exports;
		if ( null === $exports ) {
			return $this->error( 'eorb_not_found', __( 'This export isn\'t available.', 'editorialorbit' ), 404 );
		}

		return $this->respond(
			function () use ( $exports ): WP_REST_Response {
				$id       = $exports->request( get_current_user_id(), BrandTermsExport::TYPE, array(), __( 'Brand rules', 'editorialorbit' ) );
				$response = rest_ensure_response( array( 'export_id' => $id ) );
				$response->set_status( 202 );

				return $response;
			}
		);
	}

	/**
	 * Characters in every string of unsaved content, nested arrays included.
	 *
	 * @param array<mixed> $content Content.
	 */
	private static function text_length( array $content ): int {
		$length = 0;
		array_walk_recursive(
			$content,
			static function ( $value ) use ( &$length ): void {
				if ( is_string( $value ) ) {
					$length += strlen( $value );
				}
			}
		);

		return $length;
	}

	/**
	 * `POST /brand-rules/check` → `{matches: [{term, reason, replacement, field, quote, offset}]}`
	 * plus what other areas add through `eorb_brand_rules_check_result` (disclosures).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function check( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'task_id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}
		$content = $request->get_param( 'content' );
		if ( is_array( $content ) && self::text_length( $content ) > self::MAX_CONTENT ) {
			// Each blocked term is one pass over the text: bound the work a writer can ask for (R976).
			return $this->error( 'eorb_content_too_large', __( 'This text is too long to check. Check a shorter part.', 'editorialorbit' ), 413 );
		}
		$result = array( 'matches' => $this->service->check( $task, is_array( $content ) ? $content : null ) );

		/**
		 * Filters the Brand rules check of a task (disclosures add theirs).
		 *
		 * @param array<string, mixed>                         $result `{matches[]}`.
		 * @param \EditorialOrbit\Modules\Plan\Tasks\Task      $task   Task.
		 */
		$result = apply_filters( 'eorb_brand_rules_check_result', $result, $task );

		return rest_ensure_response( $result );
	}

	/**
	 * Count what an import would do.
	 *
	 * @param string $csv  CSV text.
	 * @param string $mode Mode.
	 * @return array{added: int, updated: int, skipped: list<array{row: int, reason: string}>, preview: true}
	 */
	private function preview( string $csv, string $mode ): array {
		$parsed  = CsvImport::parse( $csv );
		$terms   = $this->service->terms();
		$added   = 0;
		$updated = 0;
		$seen    = array();
		foreach ( $parsed['rows'] as $row ) {
			$key = BrandTermsRepository::normalize( $row['term'] );
			if ( isset( $seen[ $key ] ) || ( 'merge' === $mode && null !== $terms->find_id( BrandTermsRepository::BLOCKED, $row['term'] ) ) ) {
				++$updated;
			} else {
				++$added;
			}
			$seen[ $key ] = true;
		}

		return array(
			'added'   => $added,
			'updated' => $updated,
			'skipped' => $parsed['skipped'],
			'preview' => true,
		);
	}

	/**
	 * A term in the REST shape.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public function shape( array $row ): array {
		$user = (int) $row['created_by'] > 0 ? get_userdata( (int) $row['created_by'] ) : false;

		return array(
			'id'          => (int) $row['id'],
			'term'        => (string) $row['term'],
			'reason'      => (string) $row['reason'],
			'replacement' => (string) $row['replacement'],
			'added_by'    => false !== $user ? $user->display_name : '',
			'updated_at'  => (string) $row['updated_at'],
		);
	}

	/**
	 * Log a change.
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $meta   Meta.
	 */
	private function log( string $action, array $meta ): void {
		$this->activity?->log(
			$action,
			'settings',
			0,
			array(
				'actor_id' => get_current_user_id(),
				'meta'     => $meta,
			)
		);
	}
}
