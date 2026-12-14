<?php
/**
 * A test SAML identity provider: makes its own key and certificate and signs responses.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Support\Sso;

use DOMDocument;
use DOMXPath;
use EditorialOrbit\Vendor\RobRichards\XMLSecLibs\XMLSecurityDSig;
use EditorialOrbit\Vendor\RobRichards\XMLSecLibs\XMLSecurityKey;
use RuntimeException;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API names.

/**
 * Builds SAML 2.0 Responses the way Okta or Keycloak would, signed with SHA-256 (or SHA-1 on
 * request), plus signature-wrapping (XSW) variants (see wrap()). The key
 * is generated per process: no private key is committed.
 */
final class SamlIdp {

	public const ENTITY_ID = 'https://idp.eo.test/realms/lumen';
	public const SSO_URL   = 'https://idp.eo.test/realms/lumen/protocol/saml';
	public const SLO_URL   = 'https://idp.eo.test/realms/lumen/protocol/saml/logout';

	/**
	 * Private key PEM.
	 *
	 * @var string
	 */
	public string $key;

	/**
	 * Certificate PEM.
	 *
	 * @var string
	 */
	public string $cert;

	/**
	 * Keys made in this process, by label.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private static array $made = array();

	/**
	 * Build (or reuse) a provider key.
	 *
	 * @param string $label Key label: different labels give different keys.
	 * @throws RuntimeException When OpenSSL can't make a key.
	 */
	public function __construct( string $label = 'idp' ) {
		if ( ! isset( self::$made[ $label ] ) ) {
			$config = array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'digest_alg'       => 'sha256',
			);
			$key    = openssl_pkey_new( $config );
			$csr    = false === $key ? false : openssl_csr_new( array( 'commonName' => 'idp-' . $label ), $key, $config );
			$x509   = false === $csr || true === $csr ? false : openssl_csr_sign( $csr, null, $key, 365, $config );
			if ( false === $x509 || ! openssl_x509_export( $x509, $cert ) || ! openssl_pkey_export( $key, $private ) ) {
				throw new RuntimeException( 'OpenSSL could not make a test key.' );
			}
			self::$made[ $label ] = array( (string) $private, (string) $cert );
		}
		[ $this->key, $this->cert ] = self::$made[ $label ];
	}

	/**
	 * Metadata XML for this provider.
	 *
	 * @param string $entity_id Entity ID.
	 * @param string $sso_url   Sign-in address.
	 */
	public function metadata( string $entity_id = self::ENTITY_ID, string $sso_url = self::SSO_URL ): string {
		$body = trim( preg_replace( '/-----[^-]+-----|\s+/', '', $this->cert ) ?? '' );

		return '<?xml version="1.0"?><md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="' . $entity_id . '">'
			. '<md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
			. '<md:KeyDescriptor use="signing"><ds:KeyInfo xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:X509Data><ds:X509Certificate>' . $body . '</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>'
			. '<md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="' . self::SLO_URL . '"/>'
			. '<md:NameIDFormat>urn:oasis:names:tc:SAML:2.0:nameid-format:persistent</md:NameIDFormat>'
			. '<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="' . $sso_url . '"/>'
			. '</md:IDPSSODescriptor></md:EntityDescriptor>';
	}

	/**
	 * A Response, base64-encoded as the HTTP-POST binding sends it.
	 *
	 * Options: `destination`, `audience`, `recipient`, `in_response_to` (null = unsolicited),
	 * `name_id`, `attributes` (name => list), `issuer`, `status`, `sign` (`assertion`,
	 * `response`, `both`, `none`), `alg` (`sha256`, `sha1`), `assertion_id`, `not_before`,
	 * `not_on_or_after` (Unix times), `issue_instant`, `session_index`, `xsw` (variant 1–8).
	 *
	 * @param array<string, mixed> $o Options.
	 */
	public function response( array $o ): string {
		return base64_encode( $this->response_xml( $o ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SAML binding.
	}

	/**
	 * The Response XML.
	 *
	 * @param array<string, mixed> $o Options.
	 */
	public function response_xml( array $o ): string {
		$now          = time();
		$issuer       = (string) ( $o['issuer'] ?? self::ENTITY_ID );
		$assertion_id = (string) ( $o['assertion_id'] ?? '_a' . bin2hex( random_bytes( 10 ) ) );
		$response_id  = '_r' . bin2hex( random_bytes( 10 ) );
		$instant      = gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $o['issue_instant'] ?? $now ) );
		$not_before   = gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $o['not_before'] ?? $now - 30 ) );
		$not_after    = gmdate( 'Y-m-d\TH:i:s\Z', (int) ( $o['not_on_or_after'] ?? $now + 300 ) );
		$irt          = isset( $o['in_response_to'] ) ? ' InResponseTo="' . $o['in_response_to'] . '"' : '';
		$status       = (string) ( $o['status'] ?? 'urn:oasis:names:tc:SAML:2.0:status:Success' );
		$name_id      = (string) ( $o['name_id'] ?? 'kc-maya' );
		$sign         = (string) ( $o['sign'] ?? 'assertion' );
		$alg          = 'sha1' === ( $o['alg'] ?? 'sha256' ) ? array( XMLSecurityKey::RSA_SHA1, XMLSecurityDSig::SHA1 ) : array( XMLSecurityKey::RSA_SHA256, XMLSecurityDSig::SHA256 );

		$attrs = '';
		foreach ( (array) ( $o['attributes'] ?? array() ) as $name => $values ) {
			$attrs .= '<saml:Attribute Name="' . htmlspecialchars( (string) $name, ENT_XML1 ) . '">';
			foreach ( (array) $values as $value ) {
				$attrs .= '<saml:AttributeValue xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:type="xs:string">' . htmlspecialchars( (string) $value, ENT_XML1 ) . '</saml:AttributeValue>';
			}
			$attrs .= '</saml:Attribute>';
		}

		$assertion = '<saml:Assertion xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="' . $assertion_id . '" Version="2.0" IssueInstant="' . $instant . '">'
			. '<saml:Issuer>' . $issuer . '</saml:Issuer>'
			. '<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">' . htmlspecialchars( $name_id, ENT_XML1 ) . '</saml:NameID>'
			. '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"><saml:SubjectConfirmationData NotOnOrAfter="' . $not_after . '" Recipient="' . htmlspecialchars( (string) $o['recipient'], ENT_XML1 ) . '"' . $irt . '/></saml:SubjectConfirmation></saml:Subject>'
			. '<saml:Conditions NotBefore="' . $not_before . '" NotOnOrAfter="' . $not_after . '"><saml:AudienceRestriction><saml:Audience>' . htmlspecialchars( (string) $o['audience'], ENT_XML1 ) . '</saml:Audience></saml:AudienceRestriction></saml:Conditions>'
			. '<saml:AuthnStatement AuthnInstant="' . $instant . '" SessionIndex="' . (string) ( $o['session_index'] ?? '_s1' ) . '"><saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:PasswordProtectedTransport</saml:AuthnContextClassRef></saml:AuthnContext></saml:AuthnStatement>'
			. ( '' !== $attrs ? '<saml:AttributeStatement>' . $attrs . '</saml:AttributeStatement>' : '' )
			. '</saml:Assertion>';

		if ( in_array( $sign, array( 'assertion', 'both' ), true ) ) {
			$assertion = $this->strip_declaration( $this->sign( $assertion, $alg ) );
		}

		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="' . $response_id . '" Version="2.0" IssueInstant="' . $instant . '" Destination="' . htmlspecialchars( (string) $o['destination'], ENT_XML1 ) . '"' . $irt . '>'
			. '<saml:Issuer>' . $issuer . '</saml:Issuer>'
			. '<samlp:Status><samlp:StatusCode Value="' . $status . '"/></samlp:Status>'
			. $assertion
			. '</samlp:Response>';

		if ( in_array( $sign, array( 'response', 'both' ), true ) ) {
			$xml = $this->sign( $xml, $alg );
		}

		if ( isset( $o['xsw'] ) ) {
			$xml = $this->wrap( $xml, (int) $o['xsw'], (string) ( $o['evil_name_id'] ?? 'kc-attacker' ) );
		}

		return $xml;
	}

	/**
	 * Signature-wrapping variants of a signed response (an attacker changes who signs in).
	 *
	 * 1 evil assertion added next to the signed one; 2 signed assertion moved into the
	 * signature's Object, evil copy (same ID) in its place; 3 NameID changed inside the signed
	 * assertion; 4 evil assertion inside samlp:Extensions; 5 evil assertion before the signed one;
	 * 6 the signed assertion's signature moved onto an evil copy; 7 evil assertion that wraps the
	 * signed one as a child (the signed one keeps its signature); 8 the signature moved onto an evil
	 * copy, with the original assertion (signature removed) inside the signature's Object.
	 *
	 * @param string $xml     Signed response XML.
	 * @param int    $variant Variant.
	 * @param string $evil    Attacker's NameID.
	 */
	private function wrap( string $xml, int $variant, string $evil ): string {
		$dom = new DOMDocument();
		$dom->loadXML( $xml );
		$xp = new DOMXPath( $dom );
		$xp->registerNamespace( 'saml', 'urn:oasis:names:tc:SAML:2.0:assertion' );
		$xp->registerNamespace( 'samlp', 'urn:oasis:names:tc:SAML:2.0:protocol' );
		$xp->registerNamespace( 'ds', 'http://www.w3.org/2000/09/xmldsig#' );
		$assertion = $xp->query( '//saml:Assertion' )->item( 0 );
		$copy      = $assertion->cloneNode( true );
		foreach ( ( new DOMXPath( $dom ) )->query( './/*[local-name()="Signature"]', $copy ) as $sig ) {
			$sig->parentNode->removeChild( $sig );
		}
		foreach ( ( new DOMXPath( $dom ) )->query( './/*[local-name()="NameID"]', $copy ) as $nid ) {
			$nid->nodeValue = $evil;
		}
		$root = $dom->documentElement;

		switch ( $variant ) {
			case 1:
				$root->appendChild( $copy );
				break;
			case 2:
				$sig    = $xp->query( 'ds:Signature', $assertion )->item( 0 );
				$object = $dom->createElementNS( 'http://www.w3.org/2000/09/xmldsig#', 'ds:Object' );
				$root->replaceChild( $copy, $assertion );
				$object->appendChild( $assertion );
				$sig->parentNode->removeChild( $sig );
				$copy->appendChild( $sig );
				$sig->appendChild( $object );
				break;
			case 3:
				$xp->query( './/saml:NameID', $assertion )->item( 0 )->nodeValue = $evil;
				break;
			case 4:
				$ext = $dom->createElementNS( 'urn:oasis:names:tc:SAML:2.0:protocol', 'samlp:Extensions' );
				$ext->appendChild( $copy );
				$root->insertBefore( $ext, $xp->query( 'samlp:Status', $root )->item( 0 ) );
				break;
			case 5:
				$root->insertBefore( $copy, $assertion );
				break;
			case 6:
				$sig = $xp->query( 'ds:Signature', $assertion )->item( 0 );
				$copy->insertBefore( $sig->cloneNode( true ), $copy->firstChild->nextSibling );
				$root->replaceChild( $copy, $assertion );
				break;
			case 7:
				$root->replaceChild( $copy, $assertion );
				$copy->appendChild( $assertion );
				break;
			case 8:
				$sig = $xp->query( 'ds:Signature', $assertion )->item( 0 );
				$sig->parentNode->removeChild( $sig );
				$object = $dom->createElementNS( 'http://www.w3.org/2000/09/xmldsig#', 'ds:Object' );
				$object->appendChild( $assertion );
				$sig->appendChild( $object );
				$copy->insertBefore( $sig, $copy->firstChild->nextSibling );
				$root->appendChild( $copy );
				break;
		}

		return $dom->saveXML();
	}

	/**
	 * Sign the root element (enveloped, exclusive C14N), keeping its ID, after its Issuer.
	 *
	 * @param string                      $xml XML.
	 * @param array{0: string, 1: string} $alg Signature and digest algorithms.
	 */
	public function sign( string $xml, array $alg ): string {
		$dom = new DOMDocument();
		$dom->loadXML( $xml );
		$root = $dom->documentElement;
		$key  = new XMLSecurityKey( $alg[0], array( 'type' => 'private' ) );
		$key->loadKey( $this->key, false );
		$dsig = new XMLSecurityDSig();
		$dsig->setCanonicalMethod( XMLSecurityDSig::EXC_C14N );
		$dsig->addReference(
			$root,
			$alg[1],
			array( 'http://www.w3.org/2000/09/xmldsig#enveloped-signature', XMLSecurityDSig::EXC_C14N ),
			array(
				'id_name'   => 'ID',
				'overwrite' => false,
			)
		);
		$dsig->sign( $key );
		$dsig->add509Cert( $this->cert, true );
		$issuer = null;
		foreach ( $root->childNodes as $child ) {
			if ( 'Issuer' === $child->localName ) {
				$issuer = $child;
				break;
			}
		}
		$dsig->insertSignature( $root, null === $issuer ? $root->firstChild : $issuer->nextSibling );

		return (string) $dom->saveXML();
	}

	/**
	 * Drop the XML declaration so the element can be embedded.
	 *
	 * @param string $xml XML.
	 */
	private function strip_declaration( string $xml ): string {
		return (string) preg_replace( '/^<\?xml[^>]*\?>\s*/', '', $xml );
	}
}
