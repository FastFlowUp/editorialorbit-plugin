<?php
/**
 * `editorialorbit/v1/cloud/reports` (M8-T20, EO-CLD-029; rest-api.md §13c, R681).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Cloud\CloudReports;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * For administrators (`manage_options`):
 *
 * | Route | What |
 * |---|---|
 * | `GET /cloud/reports?choices=1` | `{google, available, choices?: {properties, sites}}` |
 * | `PUT /cloud/reports {ga4_property?, gsc_site?}` | Choose what the cloud pulls |
 * | `POST /cloud/reports/connect` | `{url}`: send the browser through Google's consent at the cloud |
 * | `DELETE /cloud/reports` | Disconnect Google at the cloud (revoked at once) |
 */
final class ReportsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param CloudReports $reports Reports.
	 */
	public function __construct( private CloudReports $reports ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = fn() => $this->authorize( 'manage_options' );
		register_rest_route(
			self::NAMESPACE,
			'/cloud/reports',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->answer( $this->reports->status( (bool) $request->get_param( 'choices' ) ) ),
					'permission_callback' => $admin,
					'args'                => array( 'choices' => array( 'type' => 'boolean' ) ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'choose' ),
					'permission_callback' => $admin,
					'args'                => array(
						'ga4_property' => array( 'type' => array( 'string', 'null' ) ),
						'gsc_site'     => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn() => $this->answer( $this->reports->disconnect() ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/cloud/reports/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'connect' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * `PUT /cloud/reports`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function choose( WP_REST_Request $request ) {
		$choice = array();
		foreach ( array( 'ga4_property', 'gsc_site' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$value          = $request->get_param( $key );
				$choice[ $key ] = is_string( $value ) && '' !== $value ? sanitize_text_field( $value ) : null;
			}
		}

		return $this->answer( $this->reports->choose( $choice ) );
	}

	/**
	 * `POST /cloud/reports/connect`: Google's consent comes back to the Cloud settings.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect() {
		$url = $this->reports->connect_url( admin_url( 'admin.php?page=eorb-settings&tab=cloud' ) );

		return $url instanceof WP_Error ? $url : rest_ensure_response( array( 'url' => $url ) );
	}

	/**
	 * An answer or the error.
	 *
	 * @param array<string, mixed>|WP_Error $out Out.
	 * @return WP_REST_Response|WP_Error
	 */
	private function answer( $out ) {
		return $out instanceof WP_Error ? $out : rest_ensure_response( $out );
	}
}
