<?php
/**
 * Signing keys and token minting for OpenID Connect tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Support;

use EditorialOrbit\Vendor\phpseclib3\Crypt\EC;
use EditorialOrbit\Vendor\phpseclib3\Crypt\RSA;

/**
 * One RSA 2048 key and one P-256 key per run (made once: key generation is slow).
 */
final class OidcKeys {

	/**
	 * RSA private key.
	 *
	 * @var RSA\PrivateKey|null
	 */
	private static ?RSA\PrivateKey $rsa = null;

	/**
	 * EC private key.
	 *
	 * @var EC\PrivateKey|null
	 */
	private static ?EC\PrivateKey $ec = null;

	/**
	 * Load the prefixed libraries (the unit suite only has Composer's autoloader).
	 */
	public static function boot(): void {
		if ( ! class_exists( RSA::class ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor-prefixed/autoload.php';
		}
	}

	/**
	 * The RSA key.
	 */
	public static function rsa(): RSA\PrivateKey {
		self::boot();
		if ( null === self::$rsa ) {
			$key = RSA::createKey( 2048 );
			assert( $key instanceof RSA\PrivateKey );
			self::$rsa = $key;
		}

		return self::$rsa;
	}

	/**
	 * The EC key.
	 */
	public static function ec(): EC\PrivateKey {
		self::boot();
		if ( null === self::$ec ) {
			$key = EC::createKey( 'nistp256' );
			assert( $key instanceof EC\PrivateKey );
			self::$ec = $key;
		}

		return self::$ec;
	}

	/**
	 * The public JWK for a key type.
	 *
	 * @param string $kty `RSA` or `EC`.
	 * @param string $kid Key ID.
	 * @return array<string, mixed>
	 */
	public static function jwk( string $kty = 'RSA', string $kid = 'k1' ): array {
		$private    = 'EC' === $kty ? self::ec() : self::rsa();
		$set        = json_decode( (string) $private->getPublicKey()->toString( 'JWK' ), true );
		$jwk        = $set['keys'][0];
		$jwk['kid'] = $kid;
		$jwk['use'] = 'sig';

		return $jwk;
	}

	/**
	 * Mint a signed token.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @param string               $alg    RS256, PS256, ES256, HS256 (with `$secret`) or none.
	 * @param string|null          $kid    Key ID.
	 * @param string               $secret HMAC secret for HS256.
	 */
	public static function token( array $claims, string $alg = 'RS256', ?string $kid = 'k1', string $secret = '' ): string {
		$header = array(
			'alg' => $alg,
			'typ' => 'JWT',
		);
		if ( null !== $kid ) {
			$header['kid'] = $kid;
		}
		$input = self::b64( (string) json_encode( $header ) ) . '.' . self::b64( (string) json_encode( $claims ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test fixture, no WordPress JSON needed.
		switch ( $alg ) {
			case 'none':
				$signature = '';
				break;
			case 'HS256':
				$signature = hash_hmac( 'sha256', $input, $secret, true );
				break;
			case 'ES256':
				$signature = (string) self::ec()->withHash( 'sha256' )->withSignatureFormat( 'IEEE' )->sign( $input );
				break;
			case 'PS256':
				$signature = (string) self::rsa()->withHash( 'sha256' )->withPadding( RSA::SIGNATURE_PSS )->withMGFHash( 'sha256' )->withSaltLength( 32 )->sign( $input );
				break;
			default:
				$signature = (string) self::rsa()->withHash( 'sha256' )->withPadding( RSA::SIGNATURE_PKCS1 )->sign( $input );
		}

		return $input . '.' . self::b64( $signature );
	}

	/**
	 * Base64url.
	 *
	 * @param string $raw Bytes.
	 */
	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url encoding, not obfuscation.
	}
}
