<?php
/**
 * The OpenID Connect relying party for Continue with Google and Microsoft (auth.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Oidc;

use EditorialOrbit\Modules\Sso\Oidc\Http;
use EditorialOrbit\Modules\Sso\Oidc\IdTokenValidator;
use EditorialOrbit\Modules\Sso\Oidc\JwksCache;
use EditorialOrbit\Modules\Sso\Oidc\Jwt;
use EditorialOrbit\Modules\SignIn\Social\Provider;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed codes or go out as JSON; the pages escape what they show.

/**
 * Discovery (cached 24 h), the authorization code flow with PKCE S256, the token request and the
 * ID token checks: RS256 only, `kid` from the JWKS (re-read once per unknown `kid`, at most every
 * 5 minutes), the provider's issuer rule, `aud` (and `azp`), `exp`/`iat` ±120 s and `nonce`.
 * It uses the HTTP, JWT and JWKS helpers of the single sign-on module (R500), so there is one
 * implementation of those checks in the plugin. Tokens and codes are never logged.
 */
class OidcClient {

	/**
	 * Discovery cache (seconds).
	 */
	public const DISCOVERY_TTL = DAY_IN_SECONDS;

	/**
	 * Clock skew allowed (seconds).
	 */
	public const SKEW = 120;

	/**
	 * HTTP helper.
	 *
	 * @var Http
	 */
	private Http $http;

	/**
	 * JWKS cache.
	 *
	 * @var JwksCache
	 */
	private JwksCache $jwks;

	/**
	 * Returns the current Unix time.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Build it.
	 *
	 * @param Http|null      $http  HTTP helper.
	 * @param JwksCache|null $jwks  JWKS cache.
	 * @param \Closure|null  $clock Returns the current Unix time.
	 * @phpstan-param (\Closure(): int)|null $clock
	 */
	public function __construct( ?Http $http = null, ?JwksCache $jwks = null, ?\Closure $clock = null ) {
		$this->http  = $http ?? new Http();
		$this->jwks  = $jwks ?? new JwksCache( $this->http );
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * The provider's discovery document (cached).
	 *
	 * @param Provider $provider Provider.
	 * @param bool     $fresh    Skip the cache (Check set-up).
	 * @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string, issuer: string}
	 * @throws SignInFailure `provider_error` when it can't be read.
	 */
	public function discovery( Provider $provider, bool $fresh = false ): array {
		$url = $provider->discovery_url();
		$key = 'eorb_auth_disco_' . md5( $url );
		$doc = $fresh ? null : get_transient( $key );
		if ( ! is_array( $doc ) ) {
			$doc = $this->http->get_json( $url );
			if ( null === $doc ) {
				throw new SignInFailure( 'provider_error', 'provider_error', array(), 'discovery unreadable' );
			}
		}

		$url_of = static function ( string $field ) use ( $doc ): string {
			$value = isset( $doc[ $field ] ) && is_string( $doc[ $field ] ) ? esc_url_raw( $doc[ $field ], array( 'http', 'https' ) ) : '';
			if ( ! Http::allowed_url( $value ) ) {
				throw new SignInFailure( 'provider_error', 'provider_error', array(), 'discovery missing ' . $field );
			}
			return $value;
		};
		$config = array(
			'authorization_endpoint' => $url_of( 'authorization_endpoint' ),
			'token_endpoint'         => $url_of( 'token_endpoint' ),
			'jwks_uri'               => $url_of( 'jwks_uri' ),
			'issuer'                 => isset( $doc['issuer'] ) && is_string( $doc['issuer'] ) ? sanitize_text_field( $doc['issuer'] ) : '', // Not a URL sanitiser: Entra's shared issuer holds `{tenantid}`.
		);

		set_transient( $key, $config, self::DISCOVERY_TTL );

		return $config;
	}

	/**
	 * The authorize address.
	 *
	 * @param Provider $provider  Provider.
	 * @param string   $state     State.
	 * @param string   $nonce     Nonce.
	 * @param string   $challenge PKCE challenge (S256).
	 * @param string   $login_hint Email hint, or ''.
	 * @throws SignInFailure When discovery fails.
	 */
	public function authorize_url( Provider $provider, string $state, string $nonce, string $challenge, string $login_hint = '' ): string {
		$config = $this->discovery( $provider );
		$args   = array_merge(
			array(
				'response_type'         => 'code',
				'client_id'             => $provider->client_id(),
				'redirect_uri'          => self::redirect_uri(),
				'scope'                 => 'openid email profile',
				'state'                 => $state,
				'nonce'                 => $nonce,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'prompt'                => 'select_account',
			),
			$provider->authorize_params()
		);
		if ( '' !== $login_hint ) {
			$args['login_hint'] = $login_hint;
		}

		return $config['authorization_endpoint'] . ( str_contains( $config['authorization_endpoint'], '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Swap the code for tokens and check the ID token; returns its claims.
	 *
	 * @param Provider $provider Provider.
	 * @param string   $code     Authorization code.
	 * @param string   $verifier PKCE verifier.
	 * @param string   $nonce    Expected nonce.
	 * @return array<string, mixed>
	 * @throws SignInFailure With a fixed reason.
	 */
	public function finish( Provider $provider, string $code, string $verifier, string $nonce ): array {
		$config   = $this->discovery( $provider );
		$response = $this->http->post_form(
			$config['token_endpoint'],
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => $provider->client_id(),
				'client_secret' => $provider->client_secret(),
				'code_verifier' => $verifier,
			)
		);
		$body     = is_array( $response['body'] ) ? $response['body'] : array();
		if ( 200 !== $response['status'] || ! isset( $body['id_token'] ) || ! is_string( $body['id_token'] ) ) {
			$error = isset( $body['error_description'] ) && is_string( $body['error_description'] ) ? $body['error_description'] : ( isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : '' );
			throw $provider->map_error( isset( $body['error'] ) && is_string( $body['error'] ) ? $body['error'] : 'token_error', $error );
		}

		return $this->validate( $provider, $body['id_token'], $config['jwks_uri'], $nonce );
	}

	/**
	 * Check an ID token (TC-AUTH-010b): RS256 against the JWKS, issuer, audience, times and nonce.
	 *
	 * @param Provider $provider Provider.
	 * @param string   $token    ID token.
	 * @param string   $jwks_uri JWKS address.
	 * @param string   $nonce    Expected nonce.
	 * @return array<string, mixed>
	 * @throws SignInFailure `provider_error` (signature, issuer, audience, time), `state_mismatch` (nonce).
	 */
	public function validate( Provider $provider, string $token, string $jwks_uri, string $nonce ): array {
		try {
			$jwt = Jwt::parse( $token );
		} catch ( Throwable $error ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'token malformed' );
		}

		$alg = isset( $jwt->header['alg'] ) && is_string( $jwt->header['alg'] ) ? $jwt->header['alg'] : '';
		if ( 'RS256' !== $alg ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'alg not allowed' );
		}
		$kid = isset( $jwt->header['kid'] ) && is_string( $jwt->header['kid'] ) ? $jwt->header['kid'] : null;
		$jwk = $this->jwks->key( $jwks_uri, $kid );
		if ( null === $jwk || ! IdTokenValidator::verify( 'RS256', $jwk, $jwt->signing_input, $jwt->signature ) ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), null === $jwk ? 'unknown kid' : 'signature' );
		}

		$claims = $jwt->claims;
		$now    = ( $this->clock )();

		if ( ! $provider->issuer_ok( $claims ) ) {
			throw new SignInFailure( $provider->issuer_reason( $claims ), 'provider_error', array(), 'iss' );
		}
		$aud = $claims['aud'] ?? null;
		$aud = is_string( $aud ) ? array( $aud ) : ( is_array( $aud ) ? array_map( 'strval', $aud ) : array() );
		if ( ! in_array( $provider->client_id(), $aud, true ) ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'aud' );
		}
		if ( isset( $claims['azp'] ) && $provider->client_id() !== $claims['azp'] ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'azp' );
		}
		if ( ! isset( $claims['exp'] ) || ! is_numeric( $claims['exp'] ) || (int) $claims['exp'] + self::SKEW < $now ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'exp' );
		}
		if ( ! isset( $claims['iat'] ) || ! is_numeric( $claims['iat'] ) || (int) $claims['iat'] - self::SKEW > $now ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'iat' );
		}
		if ( '' === $nonce || ! isset( $claims['nonce'] ) || ! is_string( $claims['nonce'] ) || ! hash_equals( $nonce, $claims['nonce'] ) ) {
			throw new SignInFailure( 'state_mismatch', 'state_mismatch', array(), 'nonce' );
		}
		if ( '' === $provider->stable_id( $claims ) ) {
			throw new SignInFailure( 'provider_error', 'provider_error', array(), 'sub' );
		}

		return $claims;
	}

	/**
	 * The one redirect address both providers use.
	 */
	public static function redirect_uri(): string {
		return add_query_arg( 'action', 'eorb_auth_return', wp_login_url() );
	}
}
