<?php
/**
 * SAML response validation against forged, wrapped and stale responses (M6-T04).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sso\Saml;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Saml\AssertionValidator;
use EditorialOrbit\Tests\Support\Sso\SamlIdp;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SSO-001: only signed responses, from a known certificate, addressed to this site, inside
 * their time window and answering our request are accepted; attributes come only from the
 * signed assertion.
 */
final class AssertionValidatorTest extends TestCase {

	private const ACS    = 'https://lumen.test/wp-login.php?action=eorb_saml_acs&connection=lumen';
	private const ENTITY = 'https://lumen.test/eorb-sso/lumen';

	/**
	 * The provider.
	 *
	 * @var SamlIdp
	 */
	private SamlIdp $idp;

	/**
	 * Set up.
	 */
	protected function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 6 ) . '/vendor-prefixed/autoload.php';
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://lumen.test' . $path );
		Functions\when( 'wp_login_url' )->justReturn( 'https://lumen.test/wp-login.php' );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $component = -1 ) => parse_url( $url, $component ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- the stub.
		$this->idp = new SamlIdp();
	}

	/**
	 * The connection, trusting the given certificates.
	 *
	 * @param array<int, string> $pems Certificates.
	 */
	private function connection( array $pems ): Connection {
		$certs = array();
		foreach ( $pems as $pem ) {
			$certs[] = (array) CertificateStore::parse( $pem ) + array(
				'source'   => 'manual',
				'added_at' => '2026-12-01 00:00:00',
			);
		}

		return new Connection(
			array(
				'id'               => 1,
				'slug'             => 'lumen',
				'name'             => 'Lumen SSO',
				'protocol'         => 'saml',
				'status'           => 'active',
				'idp_entity_id'    => SamlIdp::ENTITY_ID,
				'idp_sso_url'      => SamlIdp::SSO_URL,
				'idp_certificates' => $certs,
				'attribute_map'    => array(
					'email'  => 'email',
					'groups' => 'groups',
				),
			)
		);
	}

	/**
	 * A good response's options.
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	private function options( array $changes = array() ): array {
		return array_merge(
			array(
				'destination'    => self::ACS,
				'recipient'      => self::ACS,
				'audience'       => self::ENTITY,
				'in_response_to' => '_req1',
				'name_id'        => 'kc-maya',
				'attributes'     => array(
					'email'  => array( 'maya@lumen.com' ),
					'groups' => array( 'lumen-content-team' ),
				),
			),
			$changes
		);
	}

	/**
	 * Validate a response.
	 *
	 * @param array<string, mixed> $changes Option changes.
	 * @param string|null          $request Request ID.
	 * @param Connection|null      $c       Connection.
	 * @return array<string, mixed>
	 */
	private function check( array $changes = array(), ?string $request = '_req1', ?Connection $c = null ): array {
		return ( new AssertionValidator() )->validate( $c ?? $this->connection( array( $this->idp->cert ) ), $this->idp->response( $this->options( $changes ) ), $request );
	}

	/**
	 * A good response is accepted and read.
	 *
	 * @covers TC-SSO-001d
	 */
	public function test_valid_response_is_read(): void {
		$result = $this->check();

		$this->assertTrue( $result['ok'], $result['reason'] );
		$this->assertSame( 'kc-maya', $result['attributes']->external_id );
		$this->assertSame( 'maya@lumen.com', $result['attributes']->email );
		$this->assertSame( array( 'lumen-content-team' ), $result['attributes']->groups );
		$this->assertSame( '_s1', $result['attributes']->session['session_index'] );
		$this->assertTrue( $result['checks'][1]['ok'] );
	}

	/**
	 * A response signed only on the message is refused while assertions must be signed (default).
	 *
	 * @covers TC-SSO-001d
	 */
	public function test_message_signature_alone_refused_by_default(): void {
		$this->assertSame( 'signature_invalid', $this->check( array( 'sign' => 'response' ) )['reason'] );
	}

	/**
	 * Keys far larger than any provider uses are refused before the library reads them.
	 *
	 * @covers TC-SSO-001h
	 */
	public function test_oversized_keys_are_refused(): void {
		$wrap = static fn( string $inner ): string => '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol"><ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:KeyInfo>' . $inner . '</ds:KeyInfo></ds:Signature></samlp:Response>';
		$rsa  = static fn( int $size ): string => '<ds:KeyValue><ds:RSAKeyValue><ds:Modulus>' . str_repeat( 'A', $size ) . '</ds:Modulus><ds:Exponent>AQAB</ds:Exponent></ds:RSAKeyValue></ds:KeyValue>';

		$result = ( new AssertionValidator() )->validate( $this->connection( array( $this->idp->cert ) ), base64_encode( $wrap( $rsa( 100000 ) ) ), '_req1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SAML binding.
		$this->assertSame( 'signature_invalid', $result['reason'] );
		$this->assertCount( 1, $result['checks'], 'Stopped before the signature was looked at.' );

		foreach ( array(
			array( $rsa( 684 ), false ),
			array( str_repeat( $rsa( 684 ), 30 ), true ),
			array( '<ds:X509Data><ds:X509Certificate>' . str_repeat( 'A', 30000 ) . '</ds:X509Certificate></ds:X509Data>', true ),
		) as list( $inner, $refused ) ) {
			$dom = new \DOMDocument();
			$dom->loadXML( $wrap( $inner ) );
			$this->assertSame( $refused, AssertionValidator::has_oversized_keys( $dom ) );
		}
	}

	/**
	 * Every forged or stale case gets its fixed reason.
	 *
	 * @covers TC-SSO-001d
	 * @dataProvider rejected
	 *
	 * @param array<string, mixed> $changes Changes.
	 * @param string               $reason  Expected reason.
	 */
	public function test_rejected( array $changes, string $reason ): void {
		$result = $this->check( $changes );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertNull( $result['attributes'], 'Nothing is read from a rejected response.' );
	}

	/**
	 * Cases.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function rejected(): array {
		return array(
			'unsigned'            => array( array( 'sign' => 'none' ), 'signature_invalid' ),
			'sha1'                => array( array( 'alg' => 'sha1' ), 'signature_invalid' ),
			'expired'             => array(
				array(
					'not_before'      => time() - 900,
					'not_on_or_after' => time() - 300,
					'issue_instant'   => time() - 900,
				),
				'response_expired',
			),
			'wrong audience'      => array( array( 'audience' => 'https://other.test/eorb-sso/x' ), 'audience_mismatch' ),
			'wrong destination'   => array( array( 'destination' => 'https://other.test/wp-login.php?action=eorb_saml_acs&connection=lumen' ), 'audience_mismatch' ),
			'unknown request'     => array( array( 'in_response_to' => '_other' ), 'state_mismatch' ),
			'provider error'      => array( array( 'status' => 'urn:oasis:names:tc:SAML:2.0:status:Responder' ), 'idp_error' ),
			'xsw 1 sibling'       => array( array( 'xsw' => 1 ), 'signature_invalid' ),
			'xsw 2 object'        => array( array( 'xsw' => 2 ), 'signature_invalid' ),
			'xsw 3 changed'       => array( array( 'xsw' => 3 ), 'signature_invalid' ),
			'xsw 4 extensions'    => array( array( 'xsw' => 4 ), 'signature_invalid' ),
			'xsw 5 before'        => array( array( 'xsw' => 5 ), 'signature_invalid' ),
			'xsw 6 moved sig'     => array( array( 'xsw' => 6 ), 'signature_invalid' ),
			'xsw 7 wrapper'       => array( array( 'xsw' => 7 ), 'signature_invalid' ),
			'xsw 8 object'        => array( array( 'xsw' => 8 ), 'signature_invalid' ),
			'xsw 7 signed answer' => array(
				array(
					'xsw'  => 7,
					'sign' => 'both',
				),
				'signature_invalid',
			),
			'xsw 3 signed answer' => array(
				array(
					'xsw'  => 3,
					'sign' => 'both',
				),
				'signature_invalid',
			),
		);
	}

	/**
	 * A signature from a certificate we don't know is refused.
	 *
	 * @covers TC-SSO-001d
	 */
	public function test_unknown_certificate(): void {
		$other  = new SamlIdp( 'rogue' );
		$result = $this->check( array(), '_req1', $this->connection( array( $other->cert ) ) );

		$this->assertSame( 'signature_invalid', $result['reason'] );
		$this->assertFalse( $result['checks'][1]['ok'] );
	}

	/**
	 * Either of two certificates is accepted (rotation).
	 *
	 * @covers TC-SSO-002
	 */
	public function test_second_certificate_accepted(): void {
		$other = new SamlIdp( 'next' );

		$this->assertTrue( $this->check( array(), '_req1', $this->connection( array( $other->cert, $this->idp->cert ) ) )['ok'] );
	}

	/**
	 * Unsolicited responses validate without a request ID; one with InResponseTo doesn't.
	 *
	 * @covers TC-SSO-001g
	 */
	public function test_unsolicited(): void {
		$this->assertTrue( $this->check( array( 'in_response_to' => null ), null )['ok'] );
		$this->assertSame( 'state_mismatch', $this->check( array(), null )['reason'] );
	}

	/**
	 * Entra's groups overage marker is noticed.
	 *
	 * @covers TC-SSO-004c
	 */
	public function test_entra_overage(): void {
		$result = $this->check(
			array(
				'attributes' => array(
					'email'                         => array( 'maya@lumen.com' ),
					AssertionValidator::GROUPS_LINK => array( 'https://graph.windows.net/x/users/y/getMemberObjects' ),
				),
			)
		);

		$this->assertTrue( $result['ok'] );
		$this->assertTrue( $result['attributes']->groups_overage );
		$this->assertSame( array(), $result['attributes']->groups );
	}
}
