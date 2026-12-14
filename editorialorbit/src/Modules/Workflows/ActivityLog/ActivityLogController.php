<?php
/**
 * `GET /activity-log`, `GET /activity-log/filters` and `POST /activity-log/export` (EO-WF-017).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\ActivityLog;

use EditorialOrbit\Core\Activity\ActivityRetention;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide Activity log for administrators (`eorb_manage_settings` + Pro). Read-only: there
 * is no route that edits or deletes an entry (EO-CORE-007, TC-WF-017f). Without Pro the
 * routes don't exist (`404 rest_no_route`, TC-WF-017e).
 */
final class ActivityLogController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param ActivityLogService $log     The log.
	 * @param ExportService      $exports Exports.
	 */
	public function __construct( private ActivityLogService $log, private ExportService $exports ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/activity-log',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->filter_args() + array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => ActivityLogService::PER_PAGE,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/activity-log/filters',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_filters' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/activity-log/export',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_export' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->filter_args(),
				),
			)
		);
	}

	/**
	 * Signed in (401), then `eorb_manage_settings` (403), then Pro (`403 eorb_requires_pro`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permissions_check( $request ) {
		$allowed = $this->authorize( 'eorb_manage_settings' );
		if ( true !== $allowed ) {
			return $allowed;
		}

		return true;
	}

	/**
	 * Matching entries, newest first, with `X-WP-Total` and `X-WP-TotalPages`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$result   = $this->log->page( self::params( $request ), $page, $per_page );

		return $this->with_pagination( rest_ensure_response( $result['entries'] ), $result['total'], $per_page );
	}

	/**
	 * `{people, types, workflows, campaigns, retention_days}` for the filters and the intro
	 * (R137: `retention_days` is the kept period, `0` = Forever).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_filters( $request ) {
		$options                   = $this->log->options();
		$options['retention_days'] = ActivityRetention::current();

		return rest_ensure_response( $options );
	}

	/**
	 * Queue a CSV of the filtered entries: `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_export( $request ) {
		try {
			$id = $this->exports->request(
				get_current_user_id(),
				ActivityLogExport::TYPE,
				self::params( $request ),
				/* translators: %s: today's date. */
				sprintf( __( 'Activity log, %s', 'editorialorbit' ), wp_date( (string) get_option( 'date_format', 'Y-m-d' ) ) )
			);
		} catch ( RestError $error ) {
			return $error->to_wp_error();
		}

		$response = rest_ensure_response( array( 'export_id' => $id ) );
		$response->set_status( 202 );

		return $response;
	}

	/**
	 * The filter parameters of a request, as stored with an export.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function params( $request ): array {
		$params = array();
		foreach ( array( 'from', 'to', 'user', 'action', 'type', 'workflow', 'campaign', 'q', 'source' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value && '' !== $value && array() !== $value ) {
				$params[ $key ] = $value;
			}
		}

		return $params;
	}

	/**
	 * The filter arguments shared by the list and the export.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function filter_args(): array {
		$date = array(
			'type'              => 'string',
			'maxLength'         => 32,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static function ( $value ) {
				if ( '' === $value || null !== ActivityLogService::date_param( $value, false ) ) {
					return true;
				}
				return new WP_Error( 'rest_invalid_param', __( 'Use a date like 2026-12-04.', 'editorialorbit' ) );
			},
		);

		$ids = static fn( int $minimum ): array => array(
			'type'              => 'array',
			'items'             => array(
				'type'    => 'integer',
				'minimum' => $minimum,
			),
			'maxItems'          => 50,
			'validate_callback' => 'rest_validate_request_arg',
		);

		return array(
			'from'     => array( 'description' => __( 'First day (site time), YYYY-MM-DD.', 'editorialorbit' ) ) + $date,
			'to'       => array( 'description' => __( 'Last day (site time), YYYY-MM-DD.', 'editorialorbit' ) ) + $date,
			'user'     => array( 'description' => __( 'People who made the change; 0 is EditorialOrbit itself.', 'editorialorbit' ) ) + $ids( 0 ),
			'action'   => array(
				'description'       => __( 'Exact actions, e.g. step.approved.', 'editorialorbit' ),
				'type'              => 'array',
				'items'             => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_]+(\.[a-z0-9_]+)+$',
				),
				'maxItems'          => 50,
				'validate_callback' => 'rest_validate_request_arg',
			),
			'type'     => array(
				'description'       => __( 'Event types.', 'editorialorbit' ),
				'type'              => 'array',
				'items'             => array(
					'type' => 'string',
					'enum' => ActivityLogTypes::keys(),
				),
				'validate_callback' => 'rest_validate_request_arg',
			),
			'source'   => array(
				'description'       => __( 'Where changes came from; `agent` is "By agent" (EO-AGT-009).', 'editorialorbit' ),
				'type'              => 'array',
				'items'             => array(
					'type' => 'string',
					'enum' => \EditorialOrbit\Core\Activity\ActivityLogger::SOURCES,
				),
				'maxItems'          => 10,
				'validate_callback' => 'rest_validate_request_arg',
			),
			'workflow' => array( 'description' => __( 'Sets of steps.', 'editorialorbit' ) ) + $ids( 1 ),
			'campaign' => array( 'description' => __( 'Campaigns.', 'editorialorbit' ) ) + $ids( 1 ),
			'q'        => array(
				'description'       => __( 'Text in a task or campaign title, a name or an event.', 'editorialorbit' ),
				'type'              => 'string',
				'maxLength'         => 100,
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}
}
