<?php
/**
 * Splits and decodes a compact JWS (RFC 7515) without trusting it.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

defined( 'ABSPATH' ) || exit;

/**
 * Parsing only: IdTokenValidator decides whether the token is trusted.
 */
final class Jwt {

	/**
	 * Header.
	 *
	 * @var array<string, mixed>
	 */
	public array $header;

	/**
	 * Claims.
	 *
	 * @var array<string, mixed>
	 */
	public array $claims;

	/**
	 * `header.payload`, the signed bytes.
	 *
	 * @var string
	 */
	public string $signing_input;

	/**
	 * Raw signature bytes.
	 *
	 * @var string
	 */
	public string $signature;

	/**
	 * Build.
	 *
	 * @param array<string, mixed> $header        Header.
	 * @param array<string, mixed> $claims        Claims.
	 * @param string               $signing_input Signed bytes.
	 * @param string               $signature     Signature.
	 */
	private function __construct( array $header, array $claims, string $signing_input, string $signature ) {
		$this->header        = $header;
		$this->claims        = $claims;
		$this->signing_input = $signing_input;
		$this->signature     = $signature;
	}

	/**
	 * Parse a token.
	 *
	 * @param string $token Compact JWS.
	 * @throws OidcError `idp_error` when it isn't a JWS.
	 */
	public static function parse( string $token ): self {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) || strlen( $token ) > 65536 ) {
			throw new OidcError( 'idp_error', 'answered', 'Not a compact JWS.' );
		}
		$header    = json_decode( self::b64_decode( $parts[0] ), true );
		$claims    = json_decode( self::b64_decode( $parts[1] ), true );
		$signature = self::b64_decode( $parts[2] );
		if ( ! is_array( $header ) || ! is_array( $claims ) ) {
			throw new OidcError( 'idp_error', 'answered', 'Unreadable JWS.' );
		}

		return new self( $header, $claims, $parts[0] . '.' . $parts[1], $signature );
	}

	/**
	 * Base64url encode without padding.
	 *
	 * @param string $raw Bytes.
	 */
	public static function b64_encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JOSE encoding.
	}

	/**
	 * Base64url decode ('' when broken).
	 *
	 * @param string $value Encoded.
	 */
	public static function b64_decode( string $value ): string {
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JOSE encoding.

		return false === $decoded ? '' : $decoded;
	}
}
