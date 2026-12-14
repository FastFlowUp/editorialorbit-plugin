<?php
/**
 * ID token checks (M6-T07, TC-SSO-003c).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Oidc\IdTokenValidator;
use EditorialOrbit\Modules\Sso\Oidc\OidcError;
use EditorialOrbit\Tests\Support\OidcKeys;
use EditorialOrbit\Tests\Unit\TestCase;

defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.

/**
 * EO-SSO-003.
 */
final class IdTokenValidatorTest extends TestCase {

	private const ISSUER = 'https://idp.lumen.test/realms/lumen';
	private const CLIENT = 'editorialorbit';
	private const NOW    = 1765000000;

	/**
	 * The cache.
	 *
	 * @var MemoryJwks
	 */
	private MemoryJwks $jwks;

	/**
	 * Set up.
	 */
	protected function set_up(): void {
		parent::set_up();
		OidcKeys::boot();
		$this->jwks            = new MemoryJwks();
		$this->jwks->documents = array( array( 'keys' => array( OidcKeys::jwk( 'RSA', 'k1' ), OidcKeys::jwk( 'EC', 'e1' ) ) ) );
	}

	/**
	 * Good claims.
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	private function claims( array $changes = array() ): array {
		return array_merge(
			array(
				'iss'   => self::ISSUER,
				'aud'   => self::CLIENT,
				'sub'   => 'kc-maya',
				'exp'   => self::NOW + 300,
				'iat'   => self::NOW - 5,
				'nonce' => 'n-123',
				'email' => 'maya@lumen.com',
			),
			$changes
		);
	}

	/**
	 * Validate.
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>
	 */
	private function validate( string $token ): array {
		return ( new IdTokenValidator( $this->jwks ) )->validate(
			$token,
			array(
				'issuer'   => self::ISSUER,
				'jwks_uri' => 'https://idp.lumen.test/certs',
			),
			self::CLIENT,
			'n-123',
			120,
			self::NOW
		);
	}

	/**
	 * The reason a token is refused.
	 *
	 * @param string $token Token.
	 */
	private function reason( string $token ): string {
		try {
			$this->validate( $token );
		} catch ( OidcError $error ) {
			return $error->reason;
		}

		return 'accepted';
	}

	/**
	 * RS256, PS256 and ES256 tokens from known keys pass.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_allowed_algorithms_pass(): void {
		$this->assertSame( 'kc-maya', $this->validate( OidcKeys::token( $this->claims() ) )['sub'] );
		$this->assertSame( 'kc-maya', $this->validate( OidcKeys::token( $this->claims(), 'PS256' ) )['sub'] );
		$this->assertSame( 'kc-maya', $this->validate( OidcKeys::token( $this->claims(), 'ES256', 'e1' ) )['sub'] );
	}

	/**
	 * `none` and HS256 signed with the client secret are refused.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_none_and_hmac_refused(): void {
		$this->assertSame( 'signature_invalid', $this->reason( OidcKeys::token( $this->claims(), 'none' ) ) );
		$this->assertSame( 'signature_invalid', $this->reason( OidcKeys::token( $this->claims(), 'HS256', 'k1', 'client-secret' ) ) );
	}

	/**
	 * A tampered payload fails the signature.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_tampered_token_refused(): void {
		$parts    = explode( '.', OidcKeys::token( $this->claims() ) );
		$parts[1] = rtrim( strtr( base64_encode( (string) json_encode( $this->claims( array( 'sub' => 'kc-admin' ) ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- base64url encoding, not obfuscation.

		$this->assertSame( 'signature_invalid', $this->reason( implode( '.', $parts ) ) );
	}

	/**
	 * An unknown kid re-reads the JWKS exactly once, and not again within 5 minutes.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_unknown_kid_refetches_once(): void {
		$this->validate( OidcKeys::token( $this->claims() ) );
		$this->assertSame( 1, $this->jwks->fetches );

		$this->assertSame( 'signature_invalid', $this->reason( OidcKeys::token( $this->claims(), 'RS256', 'rotated' ) ) );
		$this->assertSame( 2, $this->jwks->fetches );

		$this->assertSame( 'signature_invalid', $this->reason( OidcKeys::token( $this->claims(), 'RS256', 'rotated' ) ) );
		$this->assertSame( 2, $this->jwks->fetches, 'No second refetch within 5 minutes.' );
	}

	/**
	 * A key the provider rotated in is found by the refetch.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_rotated_key_found_after_refetch(): void {
		$this->jwks->documents[] = array( 'keys' => array( OidcKeys::jwk( 'RSA', 'k2' ) ) );
		$this->validate( OidcKeys::token( $this->claims() ) );

		$this->assertSame( 'kc-maya', $this->validate( OidcKeys::token( $this->claims(), 'RS256', 'k2' ) )['sub'] );
	}

	/**
	 * Wrong issuer, audience, azp, expired, future iat and nonce are refused.
	 *
	 * @covers TC-SSO-003c
	 */
	public function test_claims_refused(): void {
		$this->assertSame( 'audience_mismatch', $this->reason( OidcKeys::token( $this->claims( array( 'iss' => 'https://evil.example/' ) ) ) ) );
		$this->assertSame( 'audience_mismatch', $this->reason( OidcKeys::token( $this->claims( array( 'aud' => 'other-app' ) ) ) ) );
		$this->assertSame( 'audience_mismatch', $this->reason( OidcKeys::token( $this->claims( array( 'azp' => 'other-app' ) ) ) ) );
		$this->assertSame( 'audience_mismatch', $this->reason( OidcKeys::token( $this->claims( array( 'aud' => array( self::CLIENT, 'other-app' ) ) ) ) ) );
		$this->assertSame( 'response_expired', $this->reason( OidcKeys::token( $this->claims( array( 'exp' => self::NOW - 121 ) ) ) ) );
		$this->assertSame( 'response_expired', $this->reason( OidcKeys::token( $this->claims( array( 'iat' => self::NOW + 600 ) ) ) ) );
		$this->assertSame( 'state_mismatch', $this->reason( OidcKeys::token( $this->claims( array( 'nonce' => 'other' ) ) ) ) );
		$this->assertSame( 'accepted', $this->reason( OidcKeys::token( $this->claims( array( 'exp' => self::NOW - 60 ) ) ) ), '120 s skew allowed.' );
	}

	/**
	 * Logout tokens need the back-channel event and no nonce.
	 *
	 * @covers TC-SSO-009d
	 */
	public function test_logout_token_rules(): void {
		$validator = new IdTokenValidator( $this->jwks );
		$config    = array(
			'issuer'   => self::ISSUER,
			'jwks_uri' => 'https://idp.lumen.test/certs',
		);
		$good      = array(
			'iss'    => self::ISSUER,
			'aud'    => self::CLIENT,
			'iat'    => self::NOW,
			'jti'    => 'j1',
			'sub'    => 'kc-maya',
			'events' => array( IdTokenValidator::BACKCHANNEL_EVENT => new \stdClass() ),
		);
		$this->assertSame( 'kc-maya', $validator->validate_logout( OidcKeys::token( $good ), $config, self::CLIENT, 120, self::NOW )['sub'] );

		foreach ( array(
			array_diff_key( $good, array( 'events' => 1 ) ),
			array_merge( $good, array( 'nonce' => 'x' ) ),
			array_diff_key( $good, array( 'sub' => 1 ) ),
		) as $bad ) {
			try {
				$validator->validate_logout( OidcKeys::token( $bad ), $config, self::CLIENT, 120, self::NOW );
				$this->fail( 'Refused logout token accepted.' );
			} catch ( OidcError $error ) {
				$this->assertSame( 'idp_error', $error->reason );
			}
		}
	}
}
