<?php
/**
 * Builds the authorization request and exchanges the code (authorization code flow + PKCE).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Support\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * Client authentication is `client_secret_post` (default) or `client_secret_basic`
 * (`options.token_auth`); the secret is decrypted only for the token request and never logged.
 */
class ClientFactory {

	/**
	 * HTTP client.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * Build.
	 *
	 * @param Http $http HTTP client.
	 */
	public function __construct( Http $http ) {
		$this->http = $http;
	}

	/**
	 * The provider's authorize address for a new sign-in.
	 *
	 * @param Connection            $connection  Connection.
	 * @param array<string, mixed>  $config      Discovery document.
	 * @param array<string, string> $state      From StateStore::create().
	 * @param bool                  $force_authn Ask the person to sign in again (test sign-in).
	 * @param string                $login_hint  Work email from Sign in with SSO (EO-AUTH-021).
	 * @param bool                  $passive     `prompt=none`: only when the person is already signed in there (EO-SSO-018).
	 */
	public function authorize_url( Connection $connection, array $config, array $state, bool $force_authn = false, string $login_hint = '', bool $passive = false ): string {
		$scopes = trim( $connection->str( 'oidc_scopes' ) );
		$params = array(
			'response_type'         => 'code',
			'client_id'             => $connection->str( 'oidc_client_id' ),
			'redirect_uri'          => Endpoints::redirect_uri(),
			'scope'                 => '' !== $scopes ? $scopes : 'openid email profile',
			'state'                 => $state['state'],
			'nonce'                 => $state['nonce'],
			'code_challenge'        => $state['challenge'],
			'code_challenge_method' => 'S256',
		);
		if ( ! str_contains( ' ' . $params['scope'] . ' ', ' openid ' ) ) {
			$params['scope'] = 'openid ' . $params['scope'];
		}
		if ( $force_authn ) {
			$params['prompt'] = 'login';
		} elseif ( $passive ) {
			$params['prompt'] = 'none';
		}
		if ( '' !== $login_hint ) {
			$params['login_hint'] = $login_hint;
		}
		$endpoint = (string) ( $config['authorization_endpoint'] ?? '' );

		return $endpoint . ( str_contains( $endpoint, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchange the code for tokens.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $config     Discovery document.
	 * @param string               $code       Authorization code.
	 * @param string               $verifier   PKCE verifier.
	 * @return string The ID token.
	 * @throws OidcError `idp_error` when the provider refuses or answers without an ID token.
	 */
	public function exchange( Connection $connection, array $config, string $code, string $verifier ): string {
		$client_id = $connection->str( 'oidc_client_id' );
		$secret    = Keys::decrypt( $connection->str( 'oidc_client_secret' ) );
		$body      = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => Endpoints::redirect_uri(),
			'code_verifier' => $verifier,
		);
		$headers   = array();
		if ( 'client_secret_basic' === $connection->option( 'token_auth' ) && null !== $secret ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( rawurlencode( $client_id ) . ':' . rawurlencode( $secret ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic (RFC 6749 §2.3.1).
		} else {
			$body['client_id'] = $client_id;
			if ( null !== $secret ) {
				$body['client_secret'] = $secret;
			}
		}

		$answer = $this->http->post_form( (string) ( $config['token_endpoint'] ?? '' ), $body, $headers );
		$tokens = $answer['body'];
		if ( 200 !== $answer['status'] || ! is_array( $tokens ) || ! isset( $tokens['id_token'] ) || ! is_string( $tokens['id_token'] ) ) {
			throw new OidcError( 'idp_error', 'answered', 'token endpoint ' . (int) $answer['status'] );
		}

		return $tokens['id_token'];
	}
}
