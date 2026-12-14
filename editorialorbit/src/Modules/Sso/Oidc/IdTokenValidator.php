<?php
/**
 * Checks ID tokens and back-channel logout tokens (OIDC Core 1.0 §3.1.3.7, Back-Channel Logout 1.0 §2.6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Vendor\phpseclib3\Crypt\EC;
use EditorialOrbit\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use EditorialOrbit\Vendor\phpseclib3\Crypt\RSA;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Only RS256, PS256 and ES256 signatures from a key in the provider's JWKS are accepted:
 * never `none`, never HS* (a client secret is not a signing key here). Then `iss` exact,
 * `aud` contains the client ID, `azp` = client ID when present or when there are several
 * audiences, `exp` / `iat` / `nbf` within the clock skew, and the `nonce` we sent.
 */
class IdTokenValidator {

	public const ALGORITHMS = array( 'RS256', 'PS256', 'ES256' );

	public const BACKCHANNEL_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

	/**
	 * Signing keys.
	 *
	 * @var JwksCache
	 */
	private JwksCache $jwks;

	/**
	 * Build.
	 *
	 * @param JwksCache $jwks Signing keys.
	 */
	public function __construct( JwksCache $jwks ) {
		$this->jwks = $jwks;
	}

	/**
	 * Validate an ID token and return its claims.
	 *
	 * @param string               $token     Compact JWS.
	 * @param array<string, mixed> $config    Discovery document (`issuer`, `jwks_uri`).
	 * @param string               $client_id Client ID.
	 * @param string               $nonce     Nonce we sent.
	 * @param int                  $skew      Allowed clock skew in seconds.
	 * @param int|null             $now       Clock (tests).
	 * @return array<string, mixed>
	 * @throws OidcError With the reason and the failed check.
	 */
	public function validate( string $token, array $config, string $client_id, string $nonce, int $skew = 120, ?int $now = null ): array {
		$now    = $now ?? time();
		$jwt    = $this->verified( $token, $config );
		$claims = $jwt->claims;

		$this->check_issuer_audience( $claims, $config, $client_id );

		if ( ! isset( $claims['exp'] ) || ! is_numeric( $claims['exp'] ) || (int) $claims['exp'] + $skew < $now ) {
			throw new OidcError( 'response_expired', 'clock', 'exp' );
		}
		if ( ! isset( $claims['iat'] ) || ! is_numeric( $claims['iat'] ) || (int) $claims['iat'] - $skew > $now ) {
			throw new OidcError( 'response_expired', 'clock', 'iat' );
		}
		if ( isset( $claims['nbf'] ) && is_numeric( $claims['nbf'] ) && (int) $claims['nbf'] - $skew > $now ) {
			throw new OidcError( 'response_expired', 'clock', 'nbf' );
		}
		if ( '' === $nonce || ! isset( $claims['nonce'] ) || ! is_string( $claims['nonce'] ) || ! hash_equals( $nonce, $claims['nonce'] ) ) {
			throw new OidcError( 'state_mismatch', 'answered', 'nonce' );
		}
		if ( ! isset( $claims['sub'] ) || ! is_string( $claims['sub'] ) || '' === $claims['sub'] ) {
			throw new OidcError( 'idp_error', 'answered', 'sub' );
		}

		return $claims;
	}

	/**
	 * Validate a back-channel logout token and return its claims.
	 *
	 * @param string               $token     Compact JWS.
	 * @param array<string, mixed> $config    Discovery document.
	 * @param string               $client_id Client ID.
	 * @param int                  $skew      Clock skew.
	 * @param int|null             $now       Clock (tests).
	 * @return array<string, mixed>
	 * @throws OidcError When refused.
	 */
	public function validate_logout( string $token, array $config, string $client_id, int $skew = 120, ?int $now = null ): array {
		$now    = $now ?? time();
		$jwt    = $this->verified( $token, $config );
		$claims = $jwt->claims;

		$this->check_issuer_audience( $claims, $config, $client_id );

		if ( ! isset( $claims['iat'] ) || ! is_numeric( $claims['iat'] ) || abs( (int) $claims['iat'] - $now ) > max( $skew, 300 ) ) {
			throw new OidcError( 'response_expired', 'clock', 'iat' );
		}
		if ( isset( $claims['exp'] ) && is_numeric( $claims['exp'] ) && (int) $claims['exp'] + $skew < $now ) {
			throw new OidcError( 'response_expired', 'clock', 'exp' );
		}
		$events = $claims['events'] ?? null;
		if ( ! is_array( $events ) || ! array_key_exists( self::BACKCHANNEL_EVENT, $events ) ) {
			throw new OidcError( 'idp_error', 'answered', 'events' );
		}
		if ( array_key_exists( 'nonce', $claims ) ) {
			throw new OidcError( 'idp_error', 'answered', 'nonce' );
		}
		$sub = isset( $claims['sub'] ) && is_string( $claims['sub'] ) ? $claims['sub'] : '';
		$sid = isset( $claims['sid'] ) && is_string( $claims['sid'] ) ? $claims['sid'] : '';
		if ( '' === $sub && '' === $sid ) {
			throw new OidcError( 'idp_error', 'answered', 'sub or sid' );
		}

		return $claims;
	}

	/**
	 * Parse and check the signature.
	 *
	 * @param string               $token  Token.
	 * @param array<string, mixed> $config Discovery document.
	 * @throws OidcError `signature_invalid`.
	 */
	private function verified( string $token, array $config ): Jwt {
		$jwt = Jwt::parse( $token );
		$alg = isset( $jwt->header['alg'] ) && is_string( $jwt->header['alg'] ) ? $jwt->header['alg'] : '';
		if ( ! in_array( $alg, self::ALGORITHMS, true ) ) {
			throw new OidcError( 'signature_invalid', 'signed', 'alg not allowed' );
		}
		$kid = isset( $jwt->header['kid'] ) && is_string( $jwt->header['kid'] ) ? $jwt->header['kid'] : null;
		$jwk = $this->jwks->key( (string) ( $config['jwks_uri'] ?? '' ), $kid );
		if ( null === $jwk ) {
			throw new OidcError( 'signature_invalid', 'signed', 'unknown kid' );
		}
		if ( isset( $jwk['alg'] ) && is_string( $jwk['alg'] ) && $jwk['alg'] !== $alg ) {
			throw new OidcError( 'signature_invalid', 'signed', 'alg differs from key' );
		}
		if ( ! self::verify( $alg, $jwk, $jwt->signing_input, $jwt->signature ) ) {
			throw new OidcError( 'signature_invalid', 'signed', 'signature' );
		}

		return $jwt;
	}

	/**
	 * `iss`, `aud`, `azp`.
	 *
	 * @param array<string, mixed> $claims    Claims.
	 * @param array<string, mixed> $config    Discovery document.
	 * @param string               $client_id Client ID.
	 * @throws OidcError `audience_mismatch`.
	 */
	private function check_issuer_audience( array $claims, array $config, string $client_id ): void {
		if ( ! isset( $claims['iss'] ) || ! is_string( $claims['iss'] ) || (string) ( $config['issuer'] ?? '' ) !== $claims['iss'] ) {
			throw new OidcError( 'audience_mismatch', 'addressed', 'iss' );
		}
		$aud = $claims['aud'] ?? null;
		$aud = is_string( $aud ) ? array( $aud ) : ( is_array( $aud ) ? array_map( 'strval', $aud ) : array() );
		if ( '' === $client_id || ! in_array( $client_id, $aud, true ) ) {
			throw new OidcError( 'audience_mismatch', 'addressed', 'aud' );
		}
		$azp = $claims['azp'] ?? null;
		if ( ( null !== $azp || count( $aud ) > 1 ) && $client_id !== $azp ) {
			throw new OidcError( 'audience_mismatch', 'addressed', 'azp' );
		}
	}

	/**
	 * Check a JOSE signature with phpseclib.
	 *
	 * @param string               $alg       RS256, PS256 or ES256.
	 * @param array<string, mixed> $jwk       Key.
	 * @param string               $input     Signed bytes.
	 * @param string               $signature Signature.
	 */
	public static function verify( string $alg, array $jwk, string $input, string $signature ): bool {
		$expected_kty = 'ES256' === $alg ? 'EC' : 'RSA';
		if ( ( $jwk['kty'] ?? '' ) !== $expected_kty || '' === $signature ) {
			return false;
		}
		$public = array_intersect_key( $jwk, array_flip( array( 'kty', 'n', 'e', 'crv', 'x', 'y' ) ) );
		try {
			$key = PublicKeyLoader::loadPublicKey( (string) json_encode( $public ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs before WordPress in unit tests; plain key data.
			if ( 'ES256' === $alg ) {
				if ( ! $key instanceof EC\PublicKey || 'P-256' !== ( $jwk['crv'] ?? '' ) || 64 !== strlen( $signature ) ) {
					return false;
				}
				return (bool) $key->withHash( 'sha256' )->withSignatureFormat( 'IEEE' )->verify( $input, $signature );
			}
			if ( ! $key instanceof RSA\PublicKey || $key->getLength() < 2048 ) {
				return false;
			}
			$key = $key->withHash( 'sha256' );
			$key = 'PS256' === $alg
				? $key->withPadding( RSA::SIGNATURE_PSS )->withMGFHash( 'sha256' )->withSaltLength( 32 )
				: $key->withPadding( RSA::SIGNATURE_PKCS1 );

			return (bool) $key->verify( $input, $signature );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}
