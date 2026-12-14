<?php
/**
 * Check set-up for Google and Microsoft (rest-api.md §13e; EO-AUTH-010, EO-AUTH-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\SignIn\Oidc\OidcClient;
use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;
use EditorialOrbit\Modules\SignIn\Social\Provider;
use EditorialOrbit\Modules\SignIn\Social\SocialLoginController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /auth/providers/{provider}/check`: reads the discovery document (fresh) and checks the
 * client ID's format (posted or saved). It doesn't try a sign-in.
 */
final class ProvidersController extends RestController {

	/**
	 * Provider buttons.
	 *
	 * @var SocialLoginController
	 */
	private SocialLoginController $social;

	/**
	 * OIDC client.
	 *
	 * @var OidcClient
	 */
	private OidcClient $client;

	/**
	 * Build it.
	 *
	 * @param SocialLoginController $social Provider buttons.
	 * @param OidcClient            $client OIDC client.
	 */
	public function __construct( SocialLoginController $social, OidcClient $client ) {
		parent::__construct();
		$this->social    = $social;
		$this->client    = $client;
		$this->rest_base = 'auth/providers';
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<provider>[a-z]+)/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => fn() => $this->authorize( 'eorb_manage_sign_in' ),
				'args'                => array(
					'client_id' => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
				),
			)
		);
	}

	/**
	 * Run the checks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function check( $request ) {
		$provider = $this->social->provider( (string) $request->get_param( 'provider' ) );
		if ( ! $provider instanceof Provider ) {
			return $this->not_found();
		}
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL && ! ( defined( 'WP_ACCESSIBLE_HOSTS' ) && '' !== WP_ACCESSIBLE_HOSTS ) ) {
			return $this->error( 'eorb_external_requests_disabled', __( 'This site blocks requests to other sites (WP_HTTP_BLOCK_EXTERNAL), so it can\'t reach the provider.', 'editorialorbit' ), 403 );
		}

		$posted    = trim( (string) $request->get_param( 'client_id' ) );
		$client_id = '' === $posted ? $provider->client_id() : $posted;
		$format_ok = self::client_id_ok( $provider->key(), $client_id );

		try {
			$config = $this->client->discovery( $provider, true );
		} catch ( SignInFailure $failure ) {
			/* translators: %s: Google or Microsoft. */
			return $this->error( 'eorb_provider_unreachable', sprintf( __( 'We couldn\'t reach %s. Check the site can make outgoing requests, then try again.', 'editorialorbit' ), $provider->name() ), 502 );
		}

		$fix = '';
		if ( ! $format_ok ) {
			$fix = 'google' === $provider->key()
				? __( 'The client ID should end with .apps.googleusercontent.com.', 'editorialorbit' ) // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- only a hint in an error message about the Google client ID format; nothing is loaded from there.
				: __( 'The application (client) ID should look like 00000000-0000-0000-0000-000000000000.', 'editorialorbit' );
		} elseif ( '' === $provider->client_secret() ) {
			$fix = __( 'Add the client secret and save.', 'editorialorbit' );
		}

		return rest_ensure_response(
			array(
				'ok'                  => $format_ok && '' === $fix,
				'discovery'           => array(
					'issuer'                 => $config['issuer'],
					'authorization_endpoint' => $config['authorization_endpoint'],
					'jwks_uri'               => $config['jwks_uri'],
				),
				'client_id_format_ok' => $format_ok,
				'redirect_uri'        => OidcClient::redirect_uri(),
				'fix'                 => '' === $fix ? null : $fix,
			)
		);
	}

	/**
	 * Client ID format: Google `….apps.googleusercontent.com`, Microsoft a GUID.
	 *
	 * @param string $provider  Provider key.
	 * @param string $client_id Client ID.
	 */
	public static function client_id_ok( string $provider, string $client_id ): bool {
		if ( 'google' === $provider ) {
			return 1 === preg_match( '/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $client_id );
		}

		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $client_id );
	}
}
