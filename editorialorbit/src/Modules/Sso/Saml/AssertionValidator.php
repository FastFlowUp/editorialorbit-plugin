<?php
/**
 * Validates a SAML Response and reads the person from its signed assertion (EO-SSO-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use DOMDocument;
use DOMElement;
use DOMXPath;
use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Identity\Attributes;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Vendor\OneLogin\Saml2\Response;
use EditorialOrbit\Vendor\OneLogin\Saml2\Utils;
use EditorialOrbit\Vendor\OneLogin\Saml2\ValidationError;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API names.

/**
 * The php-saml library in strict mode does the heavy lifting (schema, one assertion, signed elements and
 * their references, which defeats signature wrapping, signature over a known certificate,
 * InResponseTo, issuer, audience). On top of it, this class:
 * - refuses SHA-1 signatures and digests (php-saml 4 still accepts them);
 * - refuses oversized keys before the library reads them (GHSA-c6f7-963g-57x7: the xmlseclibs
 *   release that limits them needs PHP 8.3);
 * - compares Destination and the bearer Recipient with this connection's ACS address exactly;
 * - applies the connection's clock skew (default 120 s) to the assertion's time window;
 * - tells `certificate_expired` apart from `signature_invalid`;
 * - reads attributes only from the validated assertion.
 *
 * For test sign-in every check is run and reported even when an earlier one fails.
 *
 * @phpstan-type Check array{key: string, ok: bool, label: string, detail: string, fix: string}
 * @phpstan-type Result array{ok: bool, reason: string, attributes: Attributes|null, checks: list<Check>, assertion_id: string, not_on_or_after: int, in_response_to: string}
 */
class AssertionValidator {

	public const GROUPS_LINK = 'http://schemas.microsoft.com/claims/groups.link';

	private const NS_SAMLP = 'urn:oasis:names:tc:SAML:2.0:protocol';
	private const NS_SAML  = 'urn:oasis:names:tc:SAML:2.0:assertion';
	private const NS_DS    = 'http://www.w3.org/2000/09/xmldsig#';

	/**
	 * Longest base64 key number (16,384 bits) and certificate in a response, and how many of them.
	 */
	private const MAX_KEY_NUMBER  = 2800;
	private const MAX_CERTIFICATE = 24000;
	private const MAX_KEYS        = 20;

	/**
	 * Signature-related php-saml error codes.
	 */
	private const SIGNATURE_CODES = array(
		ValidationError::WRONG_SIGNED_ELEMENT,
		ValidationError::ID_NOT_FOUND_IN_SIGNED_ELEMENT,
		ValidationError::DUPLICATED_ID_IN_SIGNED_ELEMENTS,
		ValidationError::INVALID_SIGNED_ELEMENT,
		ValidationError::DUPLICATED_REFERENCE_IN_SIGNED_ELEMENTS,
		ValidationError::UNEXPECTED_SIGNED_ELEMENTS,
		ValidationError::WRONG_NUMBER_OF_SIGNATURES_IN_RESPONSE,
		ValidationError::WRONG_NUMBER_OF_SIGNATURES_IN_ASSERTION,
		ValidationError::NO_SIGNED_MESSAGE,
		ValidationError::NO_SIGNED_ASSERTION,
		ValidationError::NO_SIGNATURE_FOUND,
		ValidationError::INVALID_SIGNATURE,
		ValidationError::WRONG_NUMBER_OF_SIGNATURES,
		ValidationError::UNEXPECTED_REFERENCE,
		ValidationError::INVALID_XML_FORMAT,
		ValidationError::WRONG_NUMBER_OF_ASSERTIONS,
	);

	/**
	 * Validate an encoded SAMLResponse.
	 *
	 * @param Connection  $connection Connection (with a current SP certificate).
	 * @param string      $encoded    Base64 SAMLResponse from the POST.
	 * @param string|null $request_id The request it must answer; null for provider-started sign-in.
	 * @param int|null    $now        Clock (tests).
	 * @return Result
	 */
	public function validate( Connection $connection, string $encoded, ?string $request_id, ?int $now = null ): array {
		$now    = $now ?? time();
		$skew   = max( 0, min( 600, (int) $connection->option( 'clock_skew_s' ) ) );
		$checks = array();

		$xml = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SAML HTTP-POST binding.
		$dom = false === $xml || strlen( $xml ) > 1048576 ? null : self::load( $xml );
		if ( null === $dom ) {
			$checks[] = SignInFinisher::check( 'answered', false, __( 'Provider answered', 'editorialorbit' ), __( 'The answer wasn\'t a SAML response.', 'editorialorbit' ), __( 'Check the sign-in address you copied into your provider.', 'editorialorbit' ) );
			return self::result( false, 'idp_error', $checks );
		}

		if ( self::has_oversized_keys( $dom ) ) {
			$checks[] = SignInFinisher::check( 'answered', false, __( 'Provider answered', 'editorialorbit' ), __( 'The answer holds a key that\'s too large to check.', 'editorialorbit' ), __( 'In your provider, sign with an RSA key of 2048 to 4096 bits.', 'editorialorbit' ) );
			return self::result( false, 'signature_invalid', $checks );
		}

		$report = $this->report( $connection, $dom, $now, $skew );
		$checks = $report['checks'];

		if ( ! $report['status_ok'] ) {
			return self::result( false, 'idp_error', $checks, '', 0, $report['in_response_to'] );
		}
		if ( $report['sha1'] ) {
			return self::result( false, 'signature_invalid', $checks, '', 0, $report['in_response_to'] );
		}

		$verdict = $this->library( $connection, $encoded, $request_id, false );
		if ( null !== $verdict['reason'] && 'signature_invalid' === $verdict['reason'] && $this->has_expired_certs( $connection ) ) {
			$retry = $this->library( $connection, $encoded, $request_id, true );
			if ( null === $retry['reason'] ) {
				return self::result( false, 'certificate_expired', $checks, '', 0, $report['in_response_to'] );
			}
		}
		if ( null !== $verdict['reason'] || null === $verdict['response'] ) {
			return self::result( false, (string) $verdict['reason'], $checks, '', 0, $report['in_response_to'] );
		}

		/**
		 * Validated response.
		 *
		 * @var Response $response
		 */
		$response  = $verdict['response'];
		$validated = $response->getXMLDocument();
		$strict    = $this->strict_checks( $connection, $validated, $now, $skew );
		if ( null !== $strict ) {
			return self::result( false, $strict, $checks, '', 0, $report['in_response_to'] );
		}

		$assertion_id = (string) $response->getAssertionId();
		$noa          = (int) $response->getAssertionNotOnOrAfter();
		$noa          = $noa > 0 ? $noa : $now + 300;

		return self::result( true, '', $checks, $assertion_id, $noa, $report['in_response_to'], $this->attributes( $connection, $response ) );
	}

	/**
	 * The InResponseTo of an encoded response, read without trusting it (to find the request).
	 *
	 * @param string $encoded Base64 SAMLResponse.
	 */
	public static function peek_in_response_to( string $encoded ): string {
		$xml = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SAML HTTP-POST binding.
		$dom = false === $xml ? null : self::load( $xml );

		return null === $dom || null === $dom->documentElement ? '' : $dom->documentElement->getAttribute( 'InResponseTo' );
	}

	/**
	 * Whether a response says the provider couldn't sign the person in without a prompt
	 * (status `NoPassive` at any level), read without trusting it: it only decides that a
	 * passive start (EO-SSO-018) falls back to the login screen quietly.
	 *
	 * @param string $encoded Base64 SAMLResponse.
	 */
	public static function peek_no_passive( string $encoded ): bool {
		$xml = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SAML HTTP-POST binding.
		$dom = false === $xml ? null : self::load( $xml );
		if ( null === $dom ) {
			return false;
		}
		foreach ( self::nodes( self::xpath( $dom ), '/samlp:Response/samlp:Status//samlp:StatusCode' ) as $code ) {
			if ( $code instanceof DOMElement && 'urn:oasis:names:tc:SAML:2.0:status:NoPassive' === $code->getAttribute( 'Value' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a response carries keys or certificates no provider sends: reading them costs
	 * seconds of CPU before any signature is checked.
	 *
	 * @param DOMDocument $dom Response.
	 */
	public static function has_oversized_keys( DOMDocument $dom ): bool {
		$xpath = self::xpath( $dom );
		$nodes = self::nodes( $xpath, "//*[local-name()='Modulus' or local-name()='Exponent' or local-name()='PublicKey' or local-name()='X509Certificate']" );
		if ( count( $nodes ) > self::MAX_KEYS ) {
			return true;
		}
		foreach ( $nodes as $node ) {
			$length = strlen( (string) preg_replace( '/\s+/', '', (string) $node->textContent ) );
			if ( $length > ( 'X509Certificate' === $node->localName ? self::MAX_CERTIFICATE : self::MAX_KEY_NUMBER ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run php-saml.
	 *
	 * @param Connection  $connection      Connection.
	 * @param string      $encoded         SAMLResponse.
	 * @param string|null $request_id      Expected InResponseTo.
	 * @param bool        $include_expired Trust expired certificates too.
	 * @return array{reason: string|null, response: Response|null}
	 */
	private function library( Connection $connection, string $encoded, ?string $request_id, bool $include_expired ): array {
		try {
			$settings = SamlSettingsFactory::build( $connection, $include_expired );

			return UrlContext::run(
				Endpoints::acs_url( $connection ),
				static function () use ( $settings, $encoded, $request_id ): array {
					$response = new Response( $settings, $encoded );
					if ( $response->isValid( $request_id ) ) {
						return array(
							'reason'   => null,
							'response' => $response,
						);
					}

					return array(
						'reason'   => self::reason_for( $response->getErrorException() ),
						'response' => null,
					);
				}
			);
		} catch ( Throwable $error ) {
			return array(
				'reason'   => self::reason_for( $error ),
				'response' => null,
			);
		}
	}

	/**
	 * Map a php-saml error to a fixed reason code (EO-SSO-014).
	 *
	 * @param Throwable|null $error Error.
	 */
	public static function reason_for( ?Throwable $error ): string {
		if ( ! $error instanceof ValidationError ) {
			// Structure problems found while checking signatures (wrapping, bad references).
			return null === $error ? 'idp_error' : 'signature_invalid';
		}
		$code = (int) $error->getCode();
		if ( in_array( $code, self::SIGNATURE_CODES, true ) ) {
			return 'signature_invalid';
		}
		switch ( $code ) {
			case ValidationError::ASSERTION_EXPIRED:
			case ValidationError::ASSERTION_TOO_EARLY:
			case ValidationError::SESSION_EXPIRED:
			case ValidationError::RESPONSE_EXPIRED:
				return 'response_expired';
			case ValidationError::WRONG_AUDIENCE:
			case ValidationError::WRONG_DESTINATION:
			case ValidationError::EMPTY_DESTINATION:
			case ValidationError::MISSING_DESTINATION:
			case ValidationError::WRONG_ISSUER:
			case ValidationError::WRONG_SUBJECTCONFIRMATION:
				return 'audience_mismatch';
			case ValidationError::WRONG_INRESPONSETO:
				return 'state_mismatch';
			default:
				return 'idp_error';
		}
	}

	/**
	 * Our checks after php-saml: exact Destination and Recipient, time window with our skew.
	 *
	 * @param Connection  $connection Connection.
	 * @param DOMDocument $dom        Validated document.
	 * @param int         $now        Clock.
	 * @param int         $skew       Skew.
	 * @return string|null Reason, or null when fine.
	 */
	private function strict_checks( Connection $connection, DOMDocument $dom, int $now, int $skew ): ?string {
		$acs   = Endpoints::acs_url( $connection );
		$root  = $dom->documentElement;
		$xpath = self::xpath( $dom );
		if ( null === $root || $root->getAttribute( 'Destination' ) !== $acs ) {
			return 'audience_mismatch';
		}
		$audiences = array();
		foreach ( self::nodes( $xpath, '/samlp:Response/saml:Assertion/saml:Conditions/saml:AudienceRestriction/saml:Audience' ) as $node ) {
			$audiences[] = trim( (string) $node->textContent );
		}
		if ( ! in_array( Endpoints::entity_id( $connection ), $audiences, true ) ) {
			return 'audience_mismatch';
		}
		$recipient_ok = false;
		foreach ( self::nodes( $xpath, '/samlp:Response/saml:Assertion/saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData' ) as $node ) {
			if ( $node instanceof DOMElement && ( ! $node->hasAttribute( 'Recipient' ) || $node->getAttribute( 'Recipient' ) === $acs ) ) {
				$recipient_ok = true;
			}
		}
		if ( ! $recipient_ok ) {
			return 'audience_mismatch';
		}
		foreach ( self::nodes( $xpath, '/samlp:Response/saml:Assertion/saml:Conditions' ) as $node ) {
			if ( ! $node instanceof DOMElement ) {
				continue;
			}
			if ( $node->hasAttribute( 'NotBefore' ) && Utils::parseSAML2Time( $node->getAttribute( 'NotBefore' ) ) > $now + $skew ) {
				return 'response_expired';
			}
			if ( $node->hasAttribute( 'NotOnOrAfter' ) && Utils::parseSAML2Time( $node->getAttribute( 'NotOnOrAfter' ) ) + $skew <= $now ) {
				return 'response_expired';
			}
		}

		return null;
	}

	/**
	 * Read the person from the validated response.
	 *
	 * @param Connection $connection Connection.
	 * @param Response   $response   Validated response.
	 */
	private function attributes( Connection $connection, Response $response ): Attributes {
		$all     = (array) $response->getAttributes();
		$first   = static function ( string $name ) use ( $all ): string {
			if ( '' === $name || ! isset( $all[ $name ] ) ) {
				return '';
			}
			$values = (array) $all[ $name ];

			return isset( $values[0] ) && is_scalar( $values[0] ) ? trim( (string) $values[0] ) : '';
		};
		$name_id = (string) $response->getNameId();
		$format  = (string) $response->getNameIdFormat();
		$link    = (string) $connection->option( 'link_attribute' );

		$external = ( '' === $link || 'NameID' === $link ) ? $name_id : $first( $link );
		$email    = $first( $connection->attribute( 'email' ) );
		if ( '' === $email && str_contains( $name_id, '@' ) ) {
			$email = $name_id;
		}

		$group_attr = $connection->attribute( 'groups' );
		$groups     = '' !== $group_attr && isset( $all[ $group_attr ] ) ? array_map( 'strval', (array) $all[ $group_attr ] ) : array();

		$raw = array();
		foreach ( $all as $name => $values ) {
			$raw[ (string) $name ] = array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', (array) $values );
		}
		$raw['NameID'] = array( $name_id );

		return new Attributes(
			array(
				'external_id'     => $external,
				'email'           => $email,
				'email_verified'  => true,
				'first_name'      => $first( $connection->attribute( 'first_name' ) ),
				'last_name'       => $first( $connection->attribute( 'last_name' ) ),
				'display_name'    => $first( $connection->attribute( 'display_name' ) ),
				'groups'          => $groups,
				'groups_overage'  => isset( $all[ self::GROUPS_LINK ] ),
				'groups_received' => '' !== $group_attr && isset( $all[ $group_attr ] ),
				'session'         => array(
					'session_index'  => (string) $response->getSessionIndex(),
					'name_id'        => $name_id,
					'name_id_format' => $format,
				),
				'raw'             => $raw,
			)
		);
	}

	/**
	 * The test sign-in checklist, read from the (not yet trusted) document: each line is checked
	 * on its own so the admin sees every problem at once.
	 *
	 * @param Connection  $connection Connection.
	 * @param DOMDocument $dom        Document.
	 * @param int         $now        Clock.
	 * @param int         $skew       Skew.
	 * @return array{checks: list<Check>, status_ok: bool, sha1: bool, in_response_to: string}
	 */
	private function report( Connection $connection, DOMDocument $dom, int $now, int $skew ): array {
		$xpath  = self::xpath( $dom );
		$root   = $dom->documentElement;
		$checks = array();

		$status    = '';
		$status_el = self::nodes( $xpath, '/samlp:Response/samlp:Status/samlp:StatusCode' );
		if ( isset( $status_el[0] ) && $status_el[0] instanceof DOMElement ) {
			$status = $status_el[0]->getAttribute( 'Value' );
		}
		$status_ok = 'urn:oasis:names:tc:SAML:2.0:status:Success' === $status;
		$checks[]  = SignInFinisher::check(
			'answered',
			$status_ok,
			__( 'Provider answered', 'editorialorbit' ),
			$status_ok ? __( 'Sign-in succeeded at the provider.', 'editorialorbit' ) : (string) preg_replace( '/^.*:/', '', $status ),
			__( 'Check the person is assigned to the app in your provider.', 'editorialorbit' )
		);

		$sha1 = false;
		foreach ( self::nodes( $xpath, '//ds:SignatureMethod | //ds:DigestMethod' ) as $node ) {
			if ( $node instanceof DOMElement && 1 === preg_match( '/sha1$/i', $node->getAttribute( 'Algorithm' ) ) ) {
				$sha1 = true;
			}
		}

		$fingerprint = '';
		if ( ! $sha1 ) {
			foreach ( $connection->idp_certificates() as $cert ) {
				foreach ( array( Utils::RESPONSE_SIGNATURE_XPATH, Utils::ASSERTION_SIGNATURE_XPATH ) as $path ) {
					try {
						if ( Utils::query( $dom, $path )->length > 0 && Utils::validateSign( $dom, (string) $cert['pem'], null, 'sha1', $path ) ) {
							$fingerprint = (string) $cert['fingerprint_sha256'];
							break 2;
						}
					} catch ( Throwable $error ) {
						unset( $error );
					}
				}
			}
		}
		$checks[] = SignInFinisher::check(
			'signature',
			'' !== $fingerprint,
			__( 'Signed with a known certificate', 'editorialorbit' ),
			$sha1 ? __( 'Signed with SHA-1, which isn\'t safe any more.', 'editorialorbit' ) : implode( ':', str_split( strtoupper( $fingerprint ), 2 ) ),
			$sha1 ? __( 'In your provider, sign with SHA-256.', 'editorialorbit' ) : __( 'Read the metadata again, or add the provider\'s current certificate.', 'editorialorbit' )
		);

		$acs       = Endpoints::acs_url( $connection );
		$audiences = array_map( static fn( $n ): string => trim( (string) $n->textContent ), self::nodes( $xpath, '//saml:Assertion/saml:Conditions/saml:AudienceRestriction/saml:Audience' ) );
		$addressed = null !== $root && $root->getAttribute( 'Destination' ) === $acs && in_array( Endpoints::entity_id( $connection ), $audiences, true );
		$checks[]  = SignInFinisher::check(
			'addressed',
			$addressed,
			__( 'Addressed to this site', 'editorialorbit' ),
			$addressed ? '' : __( 'The answer was meant for another address or entity ID.', 'editorialorbit' ),
			__( 'Copy the Entity ID and sign-in address from step 2 into your provider again.', 'editorialorbit' )
		);

		$issued = null === $root ? 0 : (int) Utils::parseSAML2Time( ( '' !== $root->getAttribute( 'IssueInstant' ) ? $root->getAttribute( 'IssueInstant' ) : gmdate( 'Y-m-d\TH:i:s\Z', $now ) ) );
		$diff   = $now - $issued;
		$clock  = abs( $diff ) <= max( $skew, 300 );
		foreach ( self::nodes( $xpath, '//saml:Assertion/saml:Conditions' ) as $node ) {
			if ( $node instanceof DOMElement && $node->hasAttribute( 'NotOnOrAfter' ) && Utils::parseSAML2Time( $node->getAttribute( 'NotOnOrAfter' ) ) + $skew <= $now ) {
				$clock = false;
			}
		}
		$checks[] = SignInFinisher::check(
			'clock',
			$clock,
			__( 'Clocks agree', 'editorialorbit' ),
			/* translators: %d: seconds. */
			sprintf( __( 'Difference: %d seconds', 'editorialorbit' ), $diff ),
			__( 'Check the time on this server and at your provider.', 'editorialorbit' )
		);

		return array(
			'checks'         => $checks,
			'status_ok'      => $status_ok,
			'sha1'           => $sha1,
			'in_response_to' => null === $root ? '' : $root->getAttribute( 'InResponseTo' ),
		);
	}

	/**
	 * Whether the connection holds expired provider certificates.
	 *
	 * @param Connection $connection Connection.
	 */
	private function has_expired_certs( Connection $connection ): bool {
		foreach ( $connection->idp_certificates() as $cert ) {
			if ( CertificateStore::expired( $cert ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse XML safely (no DOCTYPE, no network).
	 *
	 * @param string $xml XML.
	 */
	private static function load( string $xml ): ?DOMDocument {
		if ( 1 === preg_match( '/<!DOCTYPE|<!ENTITY/i', $xml ) ) {
			return null;
		}
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok       = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $ok && null === $dom->doctype && null !== $dom->documentElement ? $dom : null;
	}

	/**
	 * XPath with SAML namespaces.
	 *
	 * @param DOMDocument $dom Document.
	 */
	private static function xpath( DOMDocument $dom ): DOMXPath {
		$xpath = new DOMXPath( $dom );
		$xpath->registerNamespace( 'samlp', self::NS_SAMLP );
		$xpath->registerNamespace( 'saml', self::NS_SAML );
		$xpath->registerNamespace( 'ds', self::NS_DS );

		return $xpath;
	}

	/**
	 * Nodes for a query.
	 *
	 * @param DOMXPath $xpath XPath.
	 * @param string   $query Query.
	 * @return list<\DOMNode>
	 */
	private static function nodes( DOMXPath $xpath, string $query ): array {
		$list = $xpath->query( $query );
		$out  = array();
		foreach ( false === $list ? array() : $list as $node ) {
			$out[] = $node;
		}

		return $out;
	}

	/**
	 * A result.
	 *
	 * @param bool              $ok             Valid.
	 * @param string            $reason         Reason.
	 * @param array<int, Check> $checks       Checks.
	 * @param string            $assertion_id   Assertion ID.
	 * @param int               $noa            NotOnOrAfter.
	 * @param string            $in_response_to InResponseTo.
	 * @param Attributes|null   $attributes     Attributes.
	 * @return Result
	 */
	private static function result( bool $ok, string $reason, array $checks, string $assertion_id = '', int $noa = 0, string $in_response_to = '', ?Attributes $attributes = null ): array {
		return array(
			'ok'              => $ok,
			'reason'          => $reason,
			'attributes'      => $attributes,
			'checks'          => $checks,
			'assertion_id'    => $assertion_id,
			'not_on_or_after' => $noa,
			'in_response_to'  => $in_response_to,
		);
	}
}
