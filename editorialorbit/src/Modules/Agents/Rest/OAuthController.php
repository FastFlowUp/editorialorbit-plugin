<?php
/**
 * `POST /oauth/register`, `/oauth/token`, `/oauth/revoke` (rest-api.md §13c, EO-AGT-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use EditorialOrbit\Modules\Agents\Auth\AgentAuthenticator;
use EditorialOrbit\Modules\Agents\OAuth\AuthorizationServer;
use EditorialOrbit\Modules\Agents\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Public by design (OAuth): no cookies or nonces. Refused while agent access is off
 * (`403 eorb_agents_off`), `404` while OAuth is switched off, `403 eorb_agents_https_required`
 * on a plain-http address. Registration is limited to 10 an hour per IP.
 */
final class OAuthController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param AuthorizationServer $server   OAuth.
	 * @param AgentsSettings      $settings Settings.
	 * @param RateLimiter         $limiter  Limits.
	 */
	public function __construct( private AuthorizationServer $server, private AgentsSettings $settings, private RateLimiter $limiter ) {
		parent::__construct();
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		foreach ( array(
			'/oauth/register' => 'register',
			'/oauth/token'    => 'token',
			'/oauth/revoke'   => 'revoke',
		) as $path => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				$path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'open_check' ),
				)
			);
		}
	}

	/**
	 * Public routes: open while agent access and OAuth are on, over https.
	 *
	 * @return true|WP_Error
	 */
	public function open_check() {
		if ( $this->settings->is_off() ) {
			return $this->error( 'eorb_agents_off', __( 'Agent access is turned off on this site.', 'editorialorbit' ), 403 );
		}
		if ( ! $this->settings->auth()['oauth'] ) {
			return $this->error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'editorialorbit' ), 404 );
		}
		if ( ! AgentAuthenticator::secure() ) {
			return $this->error( 'eorb_agents_https_required', __( 'Agents need a secure (https) address to connect.', 'editorialorbit' ), 403 );
		}

		return true;
	}

	/**
	 * Dynamic client registration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function register( WP_REST_Request $request ): WP_REST_Response {
		if ( ! $this->limiter->registration_allowed( AgentAuthenticator::ip() ) ) {
			return self::out( AuthorizationServer::oauth_error( 'slow_down', 'Too many registrations. Try again later.', 429 ) );
		}

		return self::out( $this->server->register( $request->get_params() ) );
	}

	/**
	 * Tokens.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function token( WP_REST_Request $request ): WP_REST_Response {
		return self::out( $this->server->token( $request->get_params() ) );
	}

	/**
	 * Revocation: always 200.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response {
		$this->server->revoke( $request->get_params() );

		return self::out(
			array(
				'status' => 200,
				'body'   => array(),
			)
		);
	}

	/**
	 * The response, never cached.
	 *
	 * @param array{status: int, body: array<string, mixed>} $result Result.
	 */
	private static function out( array $result ): WP_REST_Response {
		$response = new WP_REST_Response( array() === $result['body'] ? new \stdClass() : $result['body'], $result['status'] );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}
}
