<?php
/**
 * The redirects routes (rest-api.md §2c, EO-CORE-022, M9-T04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects\Rest;

use EditorialOrbit\Core\Redirects\OtherPlugins;
use EditorialOrbit\Core\Redirects\Redirect;
use EditorialOrbit\Core\Redirects\RedirectImporter;
use EditorialOrbit\Core\Redirects\RedirectImportJob;
use EditorialOrbit\Core\Redirects\RedirectsCsv;
use EditorialOrbit\Core\Redirects\RedirectService;
use EditorialOrbit\Core\Rest\RequiredArgs;
use EditorialOrbit\Core\Rest\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_manage_redirects` (Administrators and Editors by default); changing
 * the hosts redirects may send people to also needs `eorb_manage_settings` (R907).
 */
final class RedirectsController extends RestController {

	public const CAPABILITY = 'eorb_manage_redirects';

	/**
	 * Build it.
	 *
	 * @param RedirectService   $service  Redirects.
	 * @param RedirectImporter  $importer Imports.
	 * @param OtherPlugins      $others   Other redirect plugins.
	 * @param RedirectImportJob $background Large imports in the background.
	 */
	public function __construct( private RedirectService $service, private RedirectImporter $importer, private OtherPlugins $others, private RedirectImportJob $background ) {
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
				'minimum'  => 1,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/redirects',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					'permission_callback' => $auth,
					'args'                => array(
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'status'   => array(
							'type' => 'string',
							'enum' => array( '', 'enabled', 'disabled', 'attention' ),
						),
						'type'     => array(
							'type' => 'string',
							'enum' => array( '', '301', '302', '307', '410' ),
						),
						'origin'   => array(
							'type' => 'string',
							'enum' => array( '', 'auto', 'manual' ),
						),
						'orderby'  => array(
							'type'    => 'string',
							'enum'    => array( 'created_at', 'hits', 'last_hit_at', 'source' ),
							'default' => 'created_at',
						),
						'order'    => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'desc',
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $auth,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $auth,
					'args'                => $id,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $auth,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $auth,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk' ),
				'permission_callback' => $auth,
				'args'                => array(
					'ids'    => array(
						'type'            => 'array',
						'items'           => array( 'type' => 'integer' ),
						RequiredArgs::KEY => true,
						'minItems'        => 1,
						'maxItems'        => 500,
					),
					'action' => array(
						'type'            => 'string',
						'enum'            => array( 'enable', 'disable', 'delete' ),
						RequiredArgs::KEY => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import' ),
				'permission_callback' => $auth,
				'args'                => array(
					'csv'     => array(
						'type'            => 'string',
						RequiredArgs::KEY => true,
					),
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/import/(?P<source>redirection|rank_math)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_plugin' ),
				'permission_callback' => $auth,
				'args'                => array(
					'dry_run' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/import/(?P<job_id>[A-Za-z0-9]{20})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'import_progress' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/redirects/settings',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => $auth,
				'args'                => array(
					'auto_redirects' => array( 'type' => 'boolean' ),
					'allowed_hosts'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * Permission for every route.
	 *
	 * @return true|WP_Error
	 */
	public function permission() {
		return $this->authorize( self::CAPABILITY );
	}

	/**
	 * `GET /redirects`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_items( $request ) {
		$this->service_ready();
		$per_page = (int) $request->get_param( 'per_page' );
		$result   = $this->service->repository()->search(
			array(
				'search' => (string) $request->get_param( 'search' ),
				'status' => (string) $request->get_param( 'status' ),
				'type'   => (string) $request->get_param( 'type' ),
				'origin' => (string) $request->get_param( 'origin' ),
			),
			(int) $request->get_param( 'page' ),
			$per_page,
			(string) $request->get_param( 'orderby' ),
			(string) $request->get_param( 'order' )
		);

		$response = rest_ensure_response( array_map( array( $this->service, 'shape' ), $result['items'] ) );

		return $this->with_pagination( $response, $result['total'], $per_page );
	}

	/**
	 * `GET /redirects/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$this->service_ready();
		$row = $this->service->repository()->find( (int) $request->get_param( 'id' ) );

		return null === $row ? $this->not_found() : rest_ensure_response( $this->service->shape( $row ) );
	}

	/**
	 * `POST /redirects`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$response = $this->respond( fn(): array => $this->service->shape( $this->service->create( self::input( $request ), get_current_user_id() ) ) );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
		}

		return $response;
	}

	/**
	 * `PATCH /redirects/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return $this->respond( fn(): array => $this->service->shape( $this->service->update( (int) $request->get_param( 'id' ), self::input( $request ), get_current_user_id() ) ) );
	}

	/**
	 * `DELETE /redirects/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$this->service_ready();
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->service->repository()->find( $id ) ) {
			return $this->not_found();
		}
		$this->service->delete( array( $id ) );

		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * `POST /redirects/bulk`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function bulk( $request ) {
		$this->service_ready();
		$ids    = array_values( array_map( 'intval', (array) $request->get_param( 'ids' ) ) );
		$action = (string) $request->get_param( 'action' );

		$changed = 'delete' === $action
			? $this->service->delete( $ids )
			: $this->service->set_enabled( $ids, 'enable' === $action );

		return rest_ensure_response(
			array(
				'action'  => $action,
				'changed' => $changed,
			)
		);
	}

	/**
	 * `GET /redirects/export`: the CSV text and a file name.
	 *
	 * @return WP_REST_Response
	 */
	public function export() {
		$this->service_ready();

		return rest_ensure_response(
			array(
				'file_name' => RedirectsCsv::file_name(),
				'csv'       => RedirectsCsv::export( $this->service ),
			)
		);
	}

	/**
	 * `POST /redirects/import`: check (dry run) or import CSV text. A real import of more than
	 * RedirectImportJob::THRESHOLD rows answers `202 {job_id, state, total, done}` and runs in
	 * the background.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( $request ) {
		$this->service_ready();
		$csv = (string) $request->get_param( 'csv' );

		return $this->respond(
			fn() => $this->run_import( RedirectsCsv::parse( $csv ), (bool) $request->get_param( 'dry_run' ), 'csv', $csv )
		);
	}

	/**
	 * `POST /redirects/import/{source}`: check or import another plugin's redirects (a large
	 * import runs in the background, as for a CSV file).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_plugin( $request ) {
		$this->service_ready();
		$source = (string) $request->get_param( 'source' );
		$rows   = $this->others->rows( $source );
		if ( array() === $rows ) {
			return $this->error( 'eorb_redirects_nothing_to_import', __( 'There are no redirects to import from this plugin.', 'editorialorbit' ), 404 );
		}

		return $this->respond( fn() => $this->run_import( $rows, (bool) $request->get_param( 'dry_run' ), $source, '' ) );
	}

	/**
	 * `GET /redirects/import/{job_id}`: a background import's progress, with the report once it
	 * ends. Anyone who may manage redirects may follow it; a late batch runs now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_progress( $request ) {
		$this->service_ready();
		$job_id = (string) $request->get_param( 'job_id' );

		return $this->respond( fn(): array => $this->background->progress( $job_id ) );
	}

	/**
	 * A dry run, a small import now, or a large one in the background (202).
	 *
	 * @param list<array{row: int, input: array<string, mixed>, error?: string}> $rows    Rows.
	 * @param bool                                                               $dry_run Check only.
	 * @param string                                                             $origin  `csv`, `redirection` or `rank_math`.
	 * @param string                                                             $csv     The CSV text (`csv` only).
	 * @return array<string, mixed>|WP_REST_Response
	 */
	private function run_import( array $rows, bool $dry_run, string $origin, string $csv ) {
		if ( $dry_run ) {
			return $this->importer->run( $rows, true, get_current_user_id(), $origin );
		}

		$this->background->ensure_idle();
		if ( ! RedirectImportJob::in_background( count( $rows ) ) ) {
			return $this->importer->run( $rows, false, get_current_user_id(), $origin );
		}

		$response = rest_ensure_response( $this->background->start( $origin, count( $rows ), $csv, get_current_user_id() ) );
		$response->set_status( 202 );

		return $response;
	}

	/**
	 * `GET /redirects/overview`: counts, settings and other redirect plugins, for the screen.
	 *
	 * @return WP_REST_Response
	 */
	public function overview() {
		$this->service_ready();

		return rest_ensure_response( $this->overview_data() );
	}

	/**
	 * `PUT /redirects/settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_settings( $request ) {
		$values = array();
		foreach ( array( 'auto_redirects', 'allowed_hosts' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		if ( isset( $values['allowed_hosts'] ) && ! current_user_can( 'eorb_manage_settings' ) ) {
			return $this->error( 'eorb_redirects_hosts_admin_only', __( 'Only an administrator can change which other sites redirects may send people to.', 'editorialorbit' ), 403 );
		}

		return $this->respond(
			function () use ( $values ): array {
				$before = $this->service->settings()->get();
				$after  = $this->service->settings()->save( $values );
				if ( $before !== $after ) {
					$this->service->log_summary(
						'redirects.settings_saved',
						array(
							'before' => $before,
							'after'  => $after,
						)
					);
				}

				return $this->overview_data();
			}
		);
	}

	/**
	 * The overview body.
	 *
	 * @return array<string, mixed>
	 */
	private function overview_data(): array {
		return array(
			'counts'         => $this->service->repository()->counts(),
			'settings'       => $this->service->settings()->get(),
			'can_edit_hosts' => current_user_can( 'eorb_manage_settings' ),
			'other_plugins'  => $this->others->detect(),
			'home'           => home_url( '/' ),
			'status_codes'   => Redirect::STATUS_CODES,
			'import'         => $this->background->current(),
		);
	}

	/**
	 * The redirect fields of a request body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function input( $request ): array {
		$input = array();
		foreach ( array( 'source', 'target_type', 'target_url', 'target_post_id', 'status_code', 'ignore_query', 'ignore_slash', 'enabled', 'note' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$input[ $key ] = $value;
			}
		}

		return $input;
	}

	/**
	 * Make sure the table exists before an admin read (a site updated without an admin page
	 * load yet).
	 */
	private function service_ready(): void {
		$this->service->schema_ready();
	}
}
