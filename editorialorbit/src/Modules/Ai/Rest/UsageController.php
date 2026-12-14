<?php
/**
 * `GET /ai/usage` and `POST /ai/usage/export` (EO-AI-007, EO-AI-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Rest;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Modules\Ai\SpendGuard;
use EditorialOrbit\Modules\Ai\UsageExport;
use EditorialOrbit\Modules\Ai\UsageRepository;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_manage_integrations` only (TC-AI-008e).
 */
final class UsageController extends AiRestController {

	/**
	 * Build it.
	 *
	 * @param UsageRepository    $usage   Usage log.
	 * @param SpendGuard         $guard   Guard (the cap).
	 * @param ExportService|null $exports Exports.
	 */
	public function __construct( private UsageRepository $usage, private SpendGuard $guard, private ?ExportService $exports = null ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$month = array(
			'type'    => 'string',
			'pattern' => '^\d{4}-\d{2}$',
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/usage',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'usage' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_integrations' ),
				'args'                => array( 'month' => $month ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/usage/export',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_integrations' ),
				'args'                => array( 'month' => $month ),
			)
		);
	}

	/**
	 * `{month, cap: {type, value, used, pct}, by_feature[], by_user[], recent[]}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response
	 */
	public function usage( $request ) {
		$month   = is_string( $request->get_param( 'month' ) ) ? $request->get_param( 'month' ) : $this->guard->month();
		$by_user = array();
		foreach ( $this->usage->grouped( $month, 'user_id' ) as $row ) {
			$user      = (int) $row['key'] > 0 ? get_userdata( (int) $row['key'] ) : false;
			$by_user[] = array(
				'user_id' => (int) $row['key'],
				'name'    => false !== $user ? $user->display_name : __( 'System', 'editorialorbit' ),
			) + array_diff_key( $row, array( 'key' => true ) );
		}
		$by_feature = array_map(
			static fn( array $row ): array => array( 'feature' => $row['key'] ) + array_diff_key( $row, array( 'key' => true ) ),
			$this->usage->grouped( $month, 'feature' )
		);
		$recent     = array_map(
			static function ( array $row ): array {
				$user = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : false;
				return array(
					'id'            => (int) $row['id'],
					'created_at'    => (string) $row['created_at'],
					'user'          => false !== $user ? $user->display_name : '',
					'feature'       => (string) $row['feature'],
					'provider'      => (string) $row['provider'],
					'model'         => (string) $row['model'],
					'input_tokens'  => (int) $row['input_tokens'],
					'output_tokens' => (int) $row['output_tokens'],
					'cost_usd'      => round( (float) $row['cost_usd'], 6 ),
					'status'        => (string) $row['status'],
					'error_code'    => $row['error_code'],
					'post_id'       => null !== $row['post_id'] ? (int) $row['post_id'] : null,
					'task_id'       => null !== $row['task_id'] ? (int) $row['task_id'] : null,
				);
			},
			$this->usage->rows( $month, 100 )
		);

		return rest_ensure_response(
			array(
				'month'      => $month,
				'cap'        => $this->guard->cap( $month ),
				'by_feature' => $by_feature,
				'by_user'    => $by_user,
				'recent'     => $recent,
			)
		);
	}

	/**
	 * `202 {export_id}` (the file is offered on the screen; random URL, kept 24 hours).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		$exports = $this->exports;
		if ( null === $exports ) {
			return $this->error( 'eorb_not_found', __( 'This export isn\'t available.', 'editorialorbit' ), 404 );
		}
		$month = is_string( $request->get_param( 'month' ) ) ? $request->get_param( 'month' ) : $this->guard->month();

		return $this->respond(
			function () use ( $month, $exports ): \WP_REST_Response {
				/* translators: %s: month, e.g. 2026-09. */
				$id       = $exports->request( get_current_user_id(), UsageExport::TYPE, array( 'month' => $month ), sprintf( __( 'AI usage %s', 'editorialorbit' ), $month ) );
				$response = rest_ensure_response( array( 'export_id' => $id ) );
				$response->set_status( 202 );

				return $response;
			}
		);
	}
}
