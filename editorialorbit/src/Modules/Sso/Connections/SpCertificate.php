<?php
/**
 * The site's own SAML certificate: signs requests and decrypts assertions (EO-SSO-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Support\Keys;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * RSA 3072, valid 5 years, private key encrypted (`eo1:`) in `sp_certificates`. States:
 * `current` (in use) and `next` (made, published in our metadata, not yet in use). **Switch**
 * makes `next` current and drops the old one.
 */
final class SpCertificate {

	public const BITS          = 3072;
	public const DAYS          = 1825;
	public const STATE_CURRENT = 'current';
	public const STATE_NEXT    = 'next';

	/**
	 * Make a key pair and a self-signed certificate.
	 *
	 * @param string $common_name Subject CN (the site's host).
	 * @return array{fingerprint_sha256: string, pem: string, private_key: string, not_after: string|null, state: string}
	 * @throws RuntimeException When OpenSSL can't make one, or keys can't be stored safely.
	 */
	public static function generate( string $common_name ): array {
		$config = array(
			'private_key_bits' => self::BITS,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
			'digest_alg'       => 'sha256',
		);
		$key    = openssl_pkey_new( $config );
		if ( false === $key ) {
			throw new RuntimeException( 'eorb_sp_key_failed' );
		}
		$csr = openssl_csr_new( array( 'commonName' => substr( '' !== $common_name ? $common_name : 'editorialorbit', 0, 64 ) ), $key, $config );
		if ( false === $csr ) {
			throw new RuntimeException( 'eorb_sp_key_failed' );
		}
		$x509 = openssl_csr_sign( $csr, null, $key, self::DAYS, $config, random_int( 1, PHP_INT_MAX ) );
		if ( false === $x509 || ! openssl_x509_export( $x509, $pem ) || ! openssl_pkey_export( $key, $private ) ) {
			throw new RuntimeException( 'eorb_sp_key_failed' );
		}
		$parsed = CertificateStore::parse( (string) $pem );
		if ( null === $parsed ) {
			throw new RuntimeException( 'eorb_sp_key_failed' );
		}

		return array(
			'fingerprint_sha256' => $parsed['fingerprint_sha256'],
			'pem'                => $parsed['pem'],
			'private_key'        => Keys::encrypt( (string) $private ),
			'not_after'          => $parsed['not_after'],
			'state'              => self::STATE_CURRENT,
		);
	}

	/**
	 * The certificate in a state, or null.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $state      `current` or `next`.
	 * @return array<string, mixed>|null
	 */
	public static function in_state( Connection $connection, string $state ): ?array {
		foreach ( $connection->sp_certificates() as $cert ) {
			if ( $cert['state'] === $state ) {
				return $cert;
			}
		}

		return null;
	}

	/**
	 * The connection with a current certificate (made and saved on first need).
	 *
	 * @param Connection           $connection Connection.
	 * @param ConnectionRepository $repository Where it's stored.
	 */
	public static function ensure( Connection $connection, ?ConnectionRepository $repository = null ): Connection {
		if ( null !== self::in_state( $connection, self::STATE_CURRENT ) ) {
			return $connection;
		}
		$certs        = $connection->sp_certificates();
		$certs[]      = self::generate( self::host() );
		$repository ??= new ConnectionRepository( 'network' === $connection->scope() );
		$repository->update( $connection->id(), array( 'sp_certificates' => $certs ) );

		return $connection->with( array( 'sp_certificates' => $certs ) );
	}

	/**
	 * Make the next certificate, or switch to it.
	 *
	 * @param Connection           $connection Connection.
	 * @param string               $action     `create_next` or `switch`.
	 * @param ConnectionRepository $repository Where it's stored.
	 * @return Connection The changed connection.
	 * @throws RestError `409 eorb_sp_certificate_nothing_to_switch`.
	 */
	public static function change( Connection $connection, string $action, ConnectionRepository $repository ): Connection {
		$connection = self::ensure( $connection, $repository );
		$certs      = $connection->sp_certificates();
		if ( 'create_next' === $action ) {
			$certs         = array_values( array_filter( $certs, static fn( array $c ): bool => self::STATE_NEXT !== $c['state'] ) );
			$next          = self::generate( self::host() );
			$next['state'] = self::STATE_NEXT;
			$certs[]       = $next;
		} else {
			if ( null === self::in_state( $connection, self::STATE_NEXT ) ) {
				throw new RestError( 'eorb_sp_certificate_nothing_to_switch', esc_html__( 'Make a new certificate first.', 'editorialorbit' ), 409 );
			}
			$certs             = array_values( array_filter( $certs, static fn( array $c ): bool => self::STATE_NEXT === $c['state'] ) );
			$certs[0]['state'] = self::STATE_CURRENT;
		}
		$repository->update( $connection->id(), array( 'sp_certificates' => $certs ) );

		return $connection->with( array( 'sp_certificates' => $certs ) );
	}

	/**
	 * `{current, next}` for the REST API (no private keys).
	 *
	 * @param Connection $connection Connection.
	 * @return array{current: array{fingerprint: string, not_after: string|null}|null, next: array{fingerprint: string, not_after: string|null}|null}
	 */
	public static function for_rest( Connection $connection ): array {
		$view = static function ( ?array $cert ): ?array {
			return null === $cert ? null : array(
				'fingerprint' => (string) ( $cert['fingerprint_sha256'] ?? '' ),
				'not_after'   => $cert['not_after'] ?? null,
			);
		};

		return array(
			'current' => $view( self::in_state( $connection, self::STATE_CURRENT ) ),
			'next'    => $view( self::in_state( $connection, self::STATE_NEXT ) ),
		);
	}

	/**
	 * The site's host name.
	 */
	private static function host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) ? $host : 'editorialorbit';
	}
}
