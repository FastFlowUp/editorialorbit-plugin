<?php
/**
 * The provider's signing certificates on a SAML connection (EO-SSO-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * At most two provider certificates per connection, so the provider can switch keys without
 * a break (`x509certMulti`). Order is the order they were added: the first one still valid is
 * **In use**, the other valid one **Next**; an expired one is **Expired**.
 *
 * @phpstan-import-type IdpCert from Connection
 */
final class CertificateStore {

	public const LIMIT = 2;

	/**
	 * Read a PEM (or bare base64 DER) certificate.
	 *
	 * @param string $pem Certificate.
	 * @return array{pem: string, fingerprint_sha256: string, not_before: string|null, not_after: string|null}|null
	 */
	public static function parse( string $pem ): ?array {
		$body = trim( preg_replace( '/-----(BEGIN|END) CERTIFICATE-----|\s+/', '', $pem ) ?? '' );
		if ( '' === $body || 1 !== preg_match( '/^[A-Za-z0-9+\/=]+$/', $body ) ) {
			return null;
		}
		$normal = "-----BEGIN CERTIFICATE-----\n" . chunk_split( $body, 64, "\n" ) . "-----END CERTIFICATE-----\n";
		$x509   = openssl_x509_read( $normal );
		if ( false === $x509 ) {
			return null;
		}
		$info = openssl_x509_parse( $x509 );
		$der  = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- certificate body.
		if ( false === $der || ! is_array( $info ) ) {
			return null;
		}

		return array(
			'pem'                => $normal,
			'fingerprint_sha256' => hash( 'sha256', $der ),
			'not_before'         => isset( $info['validFrom_time_t'] ) ? gmdate( 'Y-m-d H:i:s', (int) $info['validFrom_time_t'] ) : null,
			'not_after'          => isset( $info['validTo_time_t'] ) ? gmdate( 'Y-m-d H:i:s', (int) $info['validTo_time_t'] ) : null,
		);
	}

	/**
	 * Whether a certificate has expired.
	 *
	 * @param array<string, mixed> $cert Certificate row.
	 * @param int|null             $now  Clock.
	 */
	public static function expired( array $cert, ?int $now = null ): bool {
		$after = isset( $cert['not_after'] ) && is_string( $cert['not_after'] ) ? strtotime( $cert['not_after'] . ' UTC' ) : false;

		return false !== $after && $after < ( $now ?? time() );
	}

	/**
	 * Certificates for the REST API with their status.
	 *
	 * @param Connection $connection Connection.
	 * @param int|null   $now        Clock.
	 * @return list<array{fingerprint_sha256: string, not_before: string|null, not_after: string|null, source: string, added_at: string, status: string}>
	 */
	public static function for_rest( Connection $connection, ?int $now = null ): array {
		$out    = array();
		$in_use = false;
		foreach ( $connection->idp_certificates() as $cert ) {
			if ( self::expired( $cert, $now ) ) {
				$status = 'expired';
			} elseif ( ! $in_use ) {
				$status = 'in_use';
				$in_use = true;
			} else {
				$status = 'next';
			}
			$out[] = array(
				'fingerprint_sha256' => (string) $cert['fingerprint_sha256'],
				'not_before'         => $cert['not_before'] ?? null,
				'not_after'          => $cert['not_after'] ?? null,
				'source'             => $cert['source'],
				'added_at'           => $cert['added_at'],
				'status'             => $status,
			);
		}

		return $out;
	}

	/**
	 * The certificates list with one more.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $pem        PEM.
	 * @param string     $source     `manual` or `metadata`.
	 * @return array{0: list<array<string, mixed>>, 1: string} New list and the added fingerprint.
	 * @throws RestError `400 eorb_certificate_invalid`, `409 eorb_certificate_limit`.
	 */
	public static function with_added( Connection $connection, string $pem, string $source = 'manual' ): array {
		$parsed = self::parse( $pem );
		if ( null === $parsed ) {
			throw new RestError( 'eorb_certificate_invalid', esc_html__( 'This isn\'t a certificate. Paste the PEM text that starts with -----BEGIN CERTIFICATE-----.', 'editorialorbit' ), 400 );
		}
		$certs = $connection->idp_certificates();
		foreach ( $certs as $cert ) {
			if ( $cert['fingerprint_sha256'] === $parsed['fingerprint_sha256'] ) {
				return array( $certs, $parsed['fingerprint_sha256'] );
			}
		}
		if ( count( $certs ) >= self::LIMIT ) {
			throw new RestError( 'eorb_certificate_limit', esc_html__( 'A connection can keep two certificates. Remove the old one first.', 'editorialorbit' ), 409 );
		}
		$certs[] = $parsed + array(
			'source'   => $source,
			'added_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		return array( $certs, $parsed['fingerprint_sha256'] );
	}

	/**
	 * The certificates list without one.
	 *
	 * @param Connection $connection  Connection.
	 * @param string     $fingerprint SHA-256 fingerprint.
	 * @return list<array<string, mixed>>
	 * @throws RestError `404 eorb_not_found`; `409 eorb_certificate_last` for the last valid one of an active connection.
	 */
	public static function without( Connection $connection, string $fingerprint ): array {
		$fingerprint = strtolower( str_replace( ':', '', $fingerprint ) );
		$certs       = $connection->idp_certificates();
		$kept        = array_values( array_filter( $certs, static fn( array $c ): bool => $c['fingerprint_sha256'] !== $fingerprint ) );
		if ( count( $kept ) === count( $certs ) ) {
			throw new RestError( 'eorb_not_found', esc_html__( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}
		$valid = array_filter( $kept, static fn( array $c ): bool => ! self::expired( $c ) );
		if ( 'active' === $connection->status() && array() === $valid ) {
			throw new RestError( 'eorb_certificate_last', esc_html__( 'This is the last valid certificate. Add the new one before you remove it, or people can\'t sign in.', 'editorialorbit' ), 409 );
		}

		return $kept;
	}
}
