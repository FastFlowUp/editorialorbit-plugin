<?php
/**
 * `POST editorialorbit/v1/cloud/intake` (M9-T03, EO-CLD-033; rest-api.md §13c, cloud.md §10.13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Cloud\CloudIntake;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The cloud hands a task from another system to this site. Registered only while the site is
 * connected and an administrator turned Tasks from other systems on (opt-in); the permission callback
 * accepts only a request signed EO1 with a pinned cloud key (primary or next, R643), fresh
 * and not replayed. The answer is signed EO1R with this site's key, so the cloud knows the
 * site itself answered.
 */
final class IntakeController extends RestController {

	public const ROUTE = '/editorialorbit/v1/cloud/intake';

	/**
	 * Build the controller.
	 *
	 * @param CloudIntake   $intake   Intake.
	 * @param CloudSettings $settings Settings.
	 */
	public function __construct( private CloudIntake $intake, private CloudSettings $settings ) {
		parent::__construct();
	}

	/**
	 * Register the route, only when intake is on here.
	 */
	public function register_routes(): void {
		if ( ! $this->intake->accepts() ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE,
			'/cloud/intake',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => array( $this, 'verify_cloud' ),
			)
		);
	}

	/**
	 * Permission: signed by a pinned cloud key, intake still on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function verify_cloud( WP_REST_Request $request ) {
		$pinned = $this->settings->cloud_keys();
		if ( array() === $pinned || null === $this->settings->keys() || ! $this->intake->accepts() ) {
			return new WP_Error( 'eorb_connector_unpaired', __( 'This site doesn’t accept tasks from other systems.', 'editorialorbit' ), array( 'status' => 401 ) );
		}
		$verifier = new Verifier( static fn( string $id ): ?string => $pinned[ $id ] ?? null, new NonceStore() );
		$result   = $verifier->verify_request( $request->get_method(), $request->get_route(), $request->get_query_params(), (string) $request->get_body(), $request->get_headers() );
		if ( $result instanceof SignatureError ) {
			return new WP_Error( $result->code, $result->message, array( 'status' => $result->status ) );
		}
		$request->set_param( '_eorb_nonce', $result->nonce );

		return true;
	}

	/**
	 * Create or update the task; answer signed with the site key.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function receive( WP_REST_Request $request ): WP_REST_Response {
		$body   = json_decode( (string) $request->get_body(), true );
		$answer = $this->intake->receive( is_array( $body ) ? $body : array() );

		$response = new WP_REST_Response( $answer['body'], $answer['status'] );
		$keys     = $this->settings->keys();
		$nonce    = (string) $request->get_param( '_eorb_nonce' );
		if ( null !== $keys && '' !== $nonce ) {
			$headers = ( new Signer( $keys ) )->sign_response( $answer['status'], self::ROUTE, $nonce, CloudController::body( $response ) );
			foreach ( $headers as $name => $value ) {
				$response->header( $name, $value );
			}
		}
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * `rest_pre_serve_request`: print exactly the signed body.
	 *
	 * @param mixed $served  Whether served.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function serve( $served, $result, $request ) {
		if ( true === $served || ! $result instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request || self::ROUTE !== $request->get_route() ) {
			return $served;
		}
		if ( ! isset( $result->get_headers()['X-EO-Signature'] ) ) {
			return $served;
		}
		echo CloudController::body( $result ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the JSON body of a REST answer, exactly as signed.

		return true;
	}
}
