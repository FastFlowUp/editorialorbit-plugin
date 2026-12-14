<?php
/**
 * The php-saml settings for a connection: strict, signed, SHA-256 (sso.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Connections\SpCertificate;
use EditorialOrbit\Modules\Sso\Support\Keys;
use EditorialOrbit\Vendor\OneLogin\Saml2\Settings;
use EditorialOrbit\Vendor\RobRichards\XMLSecLibs\XMLSecurityDSig;
use EditorialOrbit\Vendor\RobRichards\XMLSecLibs\XMLSecurityKey;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the settings array php-saml expects. Strict mode is always on; at least one of
 * "assertions signed" or "messages signed" is required (assertions when both are off).
 */
final class SamlSettingsFactory {

	/**
	 * The settings array.
	 *
	 * @param Connection $connection       Connection (with a current SP certificate).
	 * @param bool       $include_expired  Also trust expired provider certificates (to tell `certificate_expired` apart).
	 * @param bool       $logout           Settings for Single Logout (messages must be signed).
	 * @return array<string, mixed>
	 */
	public static function settings( Connection $connection, bool $include_expired = false, bool $logout = false ): array {
		$current = SpCertificate::in_state( $connection, SpCertificate::STATE_CURRENT );
		$next    = SpCertificate::in_state( $connection, SpCertificate::STATE_NEXT );
		$key     = null === $current ? null : Keys::decrypt( (string) ( $current['private_key'] ?? '' ) );

		$idp_certs = array();
		foreach ( $connection->idp_certificates() as $cert ) {
			if ( $include_expired || ! CertificateStore::expired( $cert ) ) {
				$idp_certs[] = (string) $cert['pem'];
			}
		}

		$messages   = (bool) $connection->option( 'want_messages_signed' );
		$assertions = (bool) $connection->option( 'want_assertions_signed' ) || ! $messages;
		$can_sign   = null !== $key && '' !== $key;

		$sp = array(
			'entityId'                 => Endpoints::entity_id( $connection ),
			'assertionConsumerService' => array(
				'url'     => Endpoints::acs_url( $connection ),
				'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
			),
			'singleLogoutService'      => array(
				'url'     => Endpoints::slo_url( $connection ),
				'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
			),
			'NameIDFormat'             => (string) $connection->option( 'name_id_format' ),
			'x509cert'                 => null === $current ? '' : (string) $current['pem'],
			'privateKey'               => $can_sign ? $key : '',
		);
		if ( null !== $next ) {
			$sp['x509certNew'] = (string) $next['pem'];
		}

		return array(
			'strict'   => true,
			'debug'    => false,
			'sp'       => $sp,
			'idp'      => array(
				'entityId'            => $connection->str( 'idp_entity_id' ),
				'singleSignOnService' => array(
					'url'     => $connection->str( 'idp_sso_url' ),
					'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
				),
				'singleLogoutService' => array(
					'url'     => $connection->str( 'idp_slo_url' ),
					'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
				),
				'x509cert'            => $idp_certs[0] ?? '',
				'x509certMulti'       => array(
					'signing'    => $idp_certs,
					'encryption' => array_slice( $idp_certs, 0, 1 ),
				),
			),
			'security' => array(
				'authnRequestsSigned'      => $can_sign && (bool) $connection->option( 'sign_requests' ),
				'logoutRequestSigned'      => $can_sign,
				'logoutResponseSigned'     => $can_sign,
				'wantMessagesSigned'       => $logout ? true : $messages,
				'wantAssertionsSigned'     => $assertions,
				'wantAssertionsEncrypted'  => (bool) $connection->option( 'want_assertions_encrypted' ),
				'wantNameId'               => true,
				'wantXMLValidation'        => true,
				'requestedAuthnContext'    => false,
				'requireDestination'       => true,
				'rejectUnsolicitedResponsesWithInResponseTo' => true,
				'allowRepeatAttributeName' => true,
				'lowercaseUrlencoding'     => (bool) $connection->option( 'lowercase_urlencoding' ),
				'signatureAlgorithm'       => XMLSecurityKey::RSA_SHA256,
				'digestAlgorithm'          => XMLSecurityDSig::SHA256,
				'encryption_algorithm'     => XMLSecurityKey::AES256_GCM,
				'allowRSA15KeyTransport'   => false,
				'allowCBCEncryption'       => true,
			),
		);
	}

	/**
	 * A php-saml Settings object.
	 *
	 * @param Connection $connection      Connection.
	 * @param bool       $include_expired Also trust expired provider certificates.
	 * @param bool       $logout          Single Logout settings.
	 */
	public static function build( Connection $connection, bool $include_expired = false, bool $logout = false ): Settings {
		return new Settings( self::settings( $connection, $include_expired, $logout ) );
	}

	/**
	 * Settings for our metadata only (no provider data needed).
	 *
	 * @param Connection $connection Connection.
	 */
	public static function for_metadata( Connection $connection ): Settings {
		return new Settings( self::settings( $connection ), true );
	}
}
