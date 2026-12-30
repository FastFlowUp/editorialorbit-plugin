<?php
/**
 * Reads a SAML provider's metadata from a URL or pasted XML (EO-SSO-001, sso.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

use DOMDocument;
use DOMElement;
use DOMXPath;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API names.

/**
 * Fetches over HTTPS with `wp_safe_remote_get` (no internal addresses), 10 s, 1 MB; refuses a
 * DOCTYPE or entity (no XXE), parses with LIBXML_NONET, and needs exactly one
 * `EntityDescriptor` with an IdP role.
 *
 * @phpstan-type Parsed array{entity_id: string, sso_url: string, slo_url: string, certificates: list<array{pem: string, fingerprint_sha256: string, not_before: string|null, not_after: string|null}>, name_id_formats: list<string>, hash: string}
 */
class MetadataReader {

	public const MAX_BYTES = 1048576;
	public const TIMEOUT   = 10;

	private const NS_MD    = 'urn:oasis:names:tc:SAML:2.0:metadata';
	private const NS_DS    = 'http://www.w3.org/2000/09/xmldsig#';
	private const REDIRECT = 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect';
	private const POST     = 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST';

	/**
	 * Fetch a metadata URL.
	 *
	 * @param string $url Address (https).
	 * @return string The XML.
	 * @throws RestError `400 eorb_metadata_invalid` for a non-HTTPS address; `502 eorb_metadata_unreachable`.
	 */
	public function fetch( string $url ): string {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			throw new RestError( 'eorb_metadata_invalid', esc_html__( 'Use an address that starts with https://.', 'editorialorbit' ), 400 );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BYTES + 1,
				'headers'             => array( 'Accept' => 'application/samlmetadata+xml, application/xml, text/xml' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new RestError( 'eorb_metadata_unreachable', esc_html__( 'We couldn\'t read the metadata address. Check it opens in a browser, then try again.', 'editorialorbit' ), 502 );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			throw new RestError( 'eorb_metadata_invalid', esc_html__( 'This file isn\'t valid provider metadata. Download it again from your provider.', 'editorialorbit' ), 400 );
		}

		return $body;
	}

	/**
	 * Parse metadata XML.
	 *
	 * @param string $xml XML.
	 * @return Parsed
	 * @throws RestError `400 eorb_metadata_invalid`.
	 */
	public function parse( string $xml ): array {
		$invalid = new RestError( 'eorb_metadata_invalid', esc_html__( 'This file isn\'t valid provider metadata. Download it again from your provider.', 'editorialorbit' ), 400 );
		if ( '' === trim( $xml ) || strlen( $xml ) > self::MAX_BYTES || 1 === preg_match( '/<!DOCTYPE|<!ENTITY/i', $xml ) ) {
			throw $invalid;
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || null !== $dom->doctype ) {
			throw $invalid;
		}

		$xpath = new DOMXPath( $dom );
		$xpath->registerNamespace( 'md', self::NS_MD );
		$xpath->registerNamespace( 'ds', self::NS_DS );
		$entities = $xpath->query( '//md:EntityDescriptor' );
		if ( false === $entities || 1 !== $entities->length ) {
			throw $invalid;
		}
		$entity = $entities->item( 0 );
		if ( ! $entity instanceof DOMElement ) {
			throw $invalid;
		}
		// The entity ID is compared exactly with each response, so one that isn't plain text is
		// refused instead of being changed.
		$entity_id = sanitize_text_field( $entity->getAttribute( 'entityID' ) );
		if ( '' === $entity_id || $entity_id !== $entity->getAttribute( 'entityID' ) ) {
			throw $invalid;
		}
		$idp = $xpath->query( 'md:IDPSSODescriptor', $entity );
		if ( false === $idp || 0 === $idp->length ) {
			throw $invalid;
		}
		$role = $idp->item( 0 );

		$sso_url = $this->service( $xpath, $role, 'md:SingleSignOnService' );
		if ( '' === $sso_url ) {
			throw $invalid;
		}

		$certs = array();
		$nodes = $xpath->query( 'md:KeyDescriptor[not(@use) or @use="signing"]//ds:X509Certificate', $role );
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			$parsed = CertificateStore::parse( (string) $node->textContent );
			if ( null === $parsed || isset( $certs[ $parsed['fingerprint_sha256'] ] ) ) {
				continue;
			}
			$certs[ $parsed['fingerprint_sha256'] ] = $parsed;
		}
		if ( array() === $certs ) {
			throw $invalid;
		}

		$formats = array();
		$nodes   = $xpath->query( 'md:NameIDFormat', $role );
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			$formats[] = sanitize_text_field( (string) $node->textContent );
		}

		return array(
			'entity_id'       => $entity_id,
			'sso_url'         => $sso_url,
			'slo_url'         => $this->service( $xpath, $role, 'md:SingleLogoutService' ),
			'certificates'    => array_slice( array_values( $certs ), 0, CertificateStore::LIMIT ),
			'name_id_formats' => array_values( array_filter( $formats ) ),
			'hash'            => hash( 'sha256', $xml ),
		);
	}

	/**
	 * The HTTP-Redirect (else HTTP-POST) location of a service.
	 *
	 * @param DOMXPath $xpath XPath.
	 * @param mixed    $role  IDPSSODescriptor.
	 * @param string   $name  Element.
	 */
	private function service( DOMXPath $xpath, $role, string $name ): string {
		foreach ( array( self::REDIRECT, self::POST ) as $binding ) {
			$nodes = $xpath->query( $name . '[@Binding="' . $binding . '"]', $role );
			if ( false !== $nodes && $nodes->length > 0 && $nodes->item( 0 ) instanceof DOMElement ) {
				$location = esc_url_raw( trim( $nodes->item( 0 )->getAttribute( 'Location' ) ), array( 'http', 'https' ) );
				if ( 1 === preg_match( '#^https?://#i', $location ) ) {
					return $location;
				}
			}
		}

		return '';
	}

	/**
	 * Columns to save for parsed metadata. Manual certificates stay; metadata ones are replaced.
	 *
	 * @param Connection $connection Connection.
	 * @param array      $parsed     Metadata.
	 * @phpstan-param Parsed $parsed
	 * @param string     $url        Metadata URL ('' for pasted XML).
	 * @return array<string, mixed>
	 */
	public static function columns( Connection $connection, array $parsed, string $url = '' ): array {
		$now   = gmdate( 'Y-m-d H:i:s' );
		$certs = array();
		$known = array();
		foreach ( $parsed['certificates'] as $cert ) {
			$known[ $cert['fingerprint_sha256'] ] = true;
		}
		foreach ( $connection->idp_certificates() as $cert ) {
			if ( 'manual' === $cert['source'] && ! isset( $known[ $cert['fingerprint_sha256'] ] ) ) {
				$certs[] = $cert;
			}
		}
		$existing = array();
		foreach ( $connection->idp_certificates() as $cert ) {
			$existing[ $cert['fingerprint_sha256'] ] = $cert;
		}
		foreach ( $parsed['certificates'] as $cert ) {
			$certs[] = $cert + array(
				'source'   => 'metadata',
				'added_at' => (string) ( $existing[ $cert['fingerprint_sha256'] ]['added_at'] ?? $now ),
			);
		}
		// Newest certificates win when more than two are known.
		$certs = array_slice( $certs, -CertificateStore::LIMIT );

		$columns = array(
			'idp_entity_id'         => $parsed['entity_id'],
			'idp_sso_url'           => $parsed['sso_url'],
			'idp_slo_url'           => $parsed['slo_url'],
			'idp_certificates'      => $certs,
			'metadata_hash'         => $parsed['hash'],
			'metadata_refreshed_at' => $now,
			'metadata_failures'     => 0,
		);
		if ( '' !== $url ) {
			$columns['metadata_url'] = $url;
		}

		return $columns;
	}
}
