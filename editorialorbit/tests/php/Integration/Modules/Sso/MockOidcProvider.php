<?php
/**
 * An OpenID provider served through `pre_http_request` for integration tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Tests\Support\OidcKeys;

/**
 * Discovery, JWKS and a token endpoint that returns `$claims` signed with the test RSA key.
 * Requests are recorded in `$requests`.
 */
final class MockOidcProvider {

	public const ISSUER = 'https://idp.lumen.test/realms/lumen';
	public const CLIENT = 'editorialorbit';

	/**
	 * Claims of the next ID token.
	 *
	 * @var array<string, mixed>
	 */
	public array $claims = array();

	/**
	 * `issuer` the discovery document claims.
	 *
	 * @var string
	 */
	public string $document_issuer = self::ISSUER;

	/**
	 * Requests seen: [url, args].
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	public array $requests = array();

	/**
	 * The filter callback.
	 *
	 * @var \Closure
	 */
	private \Closure $filter;

	/**
	 * Start serving.
	 */
	public function __construct() {
		OidcKeys::boot();
		$this->filter = function ( $pre, $args, $url ) {
			return $this->answer( (string) $url, (array) $args ) ?? $pre;
		};
		add_filter( 'pre_http_request', $this->filter, 10, 3 );
	}

	/**
	 * Stop serving.
	 */
	public function stop(): void {
		remove_filter( 'pre_http_request', $this->filter, 10 );
	}

	/**
	 * The discovery document.
	 *
	 * @return array<string, mixed>
	 */
	public function document(): array {
		return array(
			'issuer'                                => $this->document_issuer,
			'authorization_endpoint'                => self::ISSUER . '/protocol/openid-connect/auth',
			'token_endpoint'                        => self::ISSUER . '/protocol/openid-connect/token',
			'userinfo_endpoint'                     => self::ISSUER . '/protocol/openid-connect/userinfo',
			'jwks_uri'                              => self::ISSUER . '/protocol/openid-connect/certs',
			'end_session_endpoint'                  => self::ISSUER . '/protocol/openid-connect/logout',
			'id_token_signing_alg_values_supported' => array( 'RS256', 'ES256', 'PS256' ),
		);
	}

	/**
	 * Good ID token claims for a person.
	 *
	 * @param string               $nonce   Nonce from the authorize request.
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	public static function claims_for( string $nonce, array $changes = array() ): array {
		return array_merge(
			array(
				'iss'            => self::ISSUER,
				'aud'            => self::CLIENT,
				'azp'            => self::CLIENT,
				'sub'            => 'kc-maya',
				'exp'            => time() + 300,
				'iat'            => time(),
				'nonce'          => $nonce,
				'sid'            => 'sid-maya-1',
				'email'          => 'maya@lumen.com',
				'email_verified' => true,
				'given_name'     => 'Maya',
				'family_name'    => 'Chen',
				'name'           => 'Maya Chen',
				'groups'         => array( 'lumen-content-team' ),
			),
			$changes
		);
	}

	/**
	 * A logout token.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	public static function logout_token( array $changes = array() ): string {
		$claims = array_merge(
			array(
				'iss'    => self::ISSUER,
				'aud'    => self::CLIENT,
				'iat'    => time(),
				'jti'    => wp_generate_uuid4(),
				'sub'    => 'kc-maya',
				'events' => array( 'http://schemas.openid.net/event/backchannel-logout' => new \stdClass() ),
			),
			$changes
		);

		return OidcKeys::token( array_filter( $claims, static fn( $v ): bool => null !== $v ) );
	}

	/**
	 * Answer a request.
	 *
	 * @param string               $url  Address.
	 * @param array<string, mixed> $args Args.
	 * @return array<string, mixed>|null
	 */
	private function answer( string $url, array $args ): ?array {
		if ( ! str_starts_with( $url, self::ISSUER ) ) {
			return null;
		}
		$this->requests[] = array( $url, $args );
		$path             = substr( $url, strlen( self::ISSUER ) );
		switch ( $path ) {
			case '/.well-known/openid-configuration':
				return self::json( $this->document() );
			case '/protocol/openid-connect/certs':
				return self::json( array( 'keys' => array( OidcKeys::jwk( 'RSA', 'k1' ) ) ) );
			case '/protocol/openid-connect/token':
				return self::json(
					array(
						'access_token' => 'at-1',
						'token_type'   => 'Bearer',
						'id_token'     => OidcKeys::token( $this->claims ),
					)
				);
		}

		return self::json( array( 'error' => 'not_found' ), 404 );
	}

	/**
	 * A JSON response.
	 *
	 * @param array<string, mixed> $body   Body.
	 * @param int                  $status Status.
	 * @return array<string, mixed>
	 */
	private static function json( array $body, int $status = 200 ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => 200 === $status ? 'OK' : 'Not Found',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
