<?php
/**
 * SAML sign-in, metadata, certificates and Single Logout end to end in WordPress
 * (M6-T04, M6-T05, M6-T06, M6-T13).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Jobs\CertificateExpiryJob;
use EditorialOrbit\Modules\Sso\Jobs\MetadataRefreshJob;
use EditorialOrbit\Modules\Sso\Login\LoginErrors;
use EditorialOrbit\Modules\Sso\Login\RelayState;
use EditorialOrbit\Modules\Sso\Saml\LoginController;
use EditorialOrbit\Modules\Sso\Saml\LogoutController;
use EditorialOrbit\Modules\Sso\Saml\SpMetadata;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use EditorialOrbit\Tests\Support\Sso\SamlIdp;
use EditorialOrbit\Vendor\RobRichards\XMLSecLibs\XMLSecurityKey;
use WP_Session_Tokens;

/**
 * EO-SSO-001, EO-SSO-002, EO-SSO-009 (SAML), EO-SSO-014.
 */
final class SamlSignInTest extends SsoTestCase {

	/**
	 * The provider.
	 *
	 * @var SamlIdp
	 */
	private SamlIdp $idp;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->idp = new SamlIdp();
		delete_option( CertificateExpiryJob::OPTION );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * An active SAML connection trusting the test provider.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function saml_connection( array $data = array() ): int {
		return $this->connection(
			array_merge(
				array(
					'idp_entity_id'    => SamlIdp::ENTITY_ID,
					'idp_sso_url'      => SamlIdp::SSO_URL,
					'idp_slo_url'      => SamlIdp::SLO_URL,
					'idp_certificates' => array( $this->cert_row( $this->idp->cert ) ),
				),
				$data
			)
		);
	}

	/**
	 * A stored certificate row.
	 *
	 * @param string               $pem     PEM.
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	private function cert_row( string $pem, array $changes = array() ): array {
		return array_merge(
			(array) CertificateStore::parse( $pem ),
			array(
				'source'   => 'manual',
				'added_at' => '2026-12-01 00:00:00',
			),
			$changes
		);
	}

	/**
	 * Start sign-in; return the request ID and RelayState.
	 *
	 * @param int $id Connection.
	 * @return array{0: string, 1: string}
	 */
	private function start( int $id ): array {
		$connection = ( new ConnectionRepository() )->find( $id );
		$url        = $this->container()->get( LoginController::class )->start_url( $connection, array( 'r' => admin_url( 'admin.php?page=eorb-home' ) ) );
		$this->assertStringStartsWith( SamlIdp::SSO_URL, $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$xml = gzinflate( base64_decode( (string) $query['SAMLRequest'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test.
		$this->assertSame( 1, preg_match( '/ID="([^"]+)"/', (string) $xml, $m ) );

		return array( $m[1], (string) $query['RelayState'] );
	}

	/**
	 * Response options for maya.
	 *
	 * @param int                  $id      Connection.
	 * @param array<string, mixed> $changes Changes.
	 * @return array<string, mixed>
	 */
	private function options( int $id, array $changes = array() ): array {
		$connection = ( new ConnectionRepository() )->find( $id );

		return array_merge(
			array(
				'destination' => Endpoints::acs_url( $connection ),
				'recipient'   => Endpoints::acs_url( $connection ),
				'audience'    => Endpoints::entity_id( $connection ),
				'name_id'     => 'kc-maya',
				'attributes'  => array(
					'email'     => array( 'maya@lumen.com' ),
					'firstName' => array( 'Maya' ),
					'lastName'  => array( 'Chen' ),
				),
			),
			$changes
		);
	}

	/**
	 * Post a response to the ACS.
	 *
	 * @param string $encoded SAMLResponse.
	 * @param string $relay   RelayState.
	 */
	private function post( string $encoded, string $relay ): void {
		try {
			$this->container()->get( LoginController::class )->handle( 'lumen', $encoded, $relay );
			$this->fail( 'The ACS must end with a response.' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
	}

	/**
	 * The failure reason the login page would show.
	 */
	private function reason(): ?string {
		parse_str( (string) wp_parse_url( $this->responder->location, PHP_URL_QUERY ), $args );

		return isset( $args['eorb_sso_error'] ) ? LoginErrors::reason_for( (string) $args['eorb_sso_error'] ) : null;
	}

	/**
	 * Activity actions written.
	 *
	 * @return list<string>
	 */
	private function actions(): array {
		global $wpdb;

		return array_map( 'strval', (array) $wpdb->get_col( "SELECT action FROM {$wpdb->prefix}eorb_activity ORDER BY id" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
	}

	/**
	 * Notifications of a type.
	 *
	 * @param string $type    Event type.
	 * @param int    $user_id Recipient.
	 */
	private function notifications( string $type, int $user_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}eorb_notifications WHERE event_type = %s AND user_id = %d", $type, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
	}

	/**
	 * A provider's answer that it can't sign the person in without a prompt.
	 *
	 * @param string $in_response_to Request ID ('' to leave it out, as Keycloak does).
	 */
	private function no_passive( string $in_response_to ): string {
		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_np1" Version="2.0" IssueInstant="' . gmdate( 'Y-m-d\TH:i:s\Z' ) . '"' . ( '' === $in_response_to ? '' : ' InResponseTo="' . $in_response_to . '"' ) . '>'
			. '<saml:Issuer>' . SamlIdp::ENTITY_ID . '</saml:Issuer>'
			. '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Responder"><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:NoPassive"/></samlp:StatusCode></samlp:Status>'
			. '</samlp:Response>';

		return base64_encode( $xml ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SAML HTTP-POST binding.
	}

	/**
	 * A passive start (Instances link) asks for `IsPassive`; `NoPassive` back means the normal
	 * login screen, quietly: no error, nothing logged. Without the passive flag the same
	 * answer is a refused sign-in.
	 *
	 * @covers TC-SSO-018b
	 * @covers TC-SSO-018c
	 */
	public function test_passive_start(): void {
		$id         = $this->saml_connection();
		$connection = ( new ConnectionRepository() )->find( $id );
		$home       = admin_url( 'admin.php?page=eorb-home' );
		$url        = $this->container()->get( LoginController::class )->start_url(
			$connection,
			array(
				'r' => $home,
				'p' => 1,
			)
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$xml = (string) gzinflate( base64_decode( (string) $query['SAMLRequest'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test.
		$this->assertStringContainsString( 'IsPassive="true"', $xml );
		$this->assertSame( 1, preg_match( '/ID="([^"]+)"/', $xml, $m ) );

		$this->post( $this->no_passive( $m[1] ), (string) $query['RelayState'] );
		$this->assertSame( wp_login_url( $home ), $this->responder->location );
		$this->assertNull( $this->reason() );
		$this->assertNotContains( 'sso.login_failed', $this->actions() );

		// Keycloak's NoPassive answer has no InResponseTo: the signed RelayState is enough.
		$this->post( $this->no_passive( '' ), (string) $query['RelayState'] );
		$this->assertSame( wp_login_url( $home ), $this->responder->location );
		$this->assertNotContains( 'sso.login_failed', $this->actions() );

		[ $request_id, $relay ] = $this->start( $id );
		$this->post( $this->no_passive( $request_id ), $relay );
		$this->assertNotNull( $this->reason(), 'A normal start that comes back NoPassive is a refused sign-in.' );
		$this->assertContains( 'sso.login_failed', $this->actions() );
	}

	/**
	 * Full sign-in, then a replay of the same response is refused.
	 *
	 * @covers TC-SSO-001c
	 */
	public function test_sign_in_and_replay(): void {
		$id                  = $this->saml_connection();
		[ $request, $relay ] = $this->start( $id );
		$encoded             = $this->idp->response( $this->options( $id, array( 'in_response_to' => $request ) ) );

		$this->post( $encoded, $relay );

		$maya = get_user_by( 'email', 'maya@lumen.com' );
		$this->assertNotFalse( $maya );
		$this->assertSame( $maya->ID, get_current_user_id() );
		$this->assertSame( admin_url( 'admin.php?page=eorb-home' ), $this->responder->location );
		$this->assertSame( $maya->ID, ( new IdentityLinkRepository() )->find_user( $id, 'kc-maya' )['local_id'] ?? 0 );
		$this->assertContains( 'sso.login', $this->actions() );

		wp_set_current_user( 0 );
		$this->post( $encoded, $relay );

		$this->assertSame( 'replayed', $this->reason() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertContains( 'sso.login_failed', $this->actions() );
	}

	/**
	 * A RelayState from another request, or none, doesn't sign anyone in.
	 *
	 * @covers TC-SSO-001c
	 */
	public function test_forged_relay_refused(): void {
		$id           = $this->saml_connection();
		[ $request ]  = $this->start( $id );
		$forged_relay = RelayState::encode( array( 'c' => 'lumen' ) );

		$this->post( $this->idp->response( $this->options( $id, array( 'in_response_to' => $request ) ) ), $forged_relay );

		$this->assertSame( 'state_mismatch', $this->reason() );
	}

	/**
	 * Provider-started sign-in: refused by default, accepted once when allowed.
	 *
	 * @covers TC-SSO-001g
	 */
	public function test_idp_initiated(): void {
		$id      = $this->saml_connection();
		$encoded = $this->idp->response( $this->options( $id ) );

		$this->post( $encoded, '' );
		$this->assertSame( 'state_mismatch', $this->reason() );

		( new ConnectionRepository() )->update( $id, array( 'options' => array( 'allow_idp_initiated' => true ) ) );
		$this->post( $encoded, '' );
		$this->assertSame( get_user_by( 'email', 'maya@lumen.com' )->ID ?? -1, get_current_user_id() );

		wp_set_current_user( 0 );
		$this->post( $encoded, '' );
		$this->assertSame( 'replayed', $this->reason() );
	}

	/**
	 * A response signed with a stored but expired certificate.
	 *
	 * @covers TC-SSO-002e
	 */
	public function test_expired_certificate(): void {
		$id                  = $this->saml_connection( array( 'idp_certificates' => array( $this->cert_row( $this->idp->cert, array( 'not_after' => '2026-01-01 00:00:00' ) ) ) ) );
		[ $request, $relay ] = $this->start( $id );

		$this->post( $this->idp->response( $this->options( $id, array( 'in_response_to' => $request ) ) ), $relay );

		$this->assertSame( 'certificate_expired', $this->reason() );
		global $wpdb;
		$meta = (string) $wpdb->get_var( "SELECT meta FROM {$wpdb->prefix}eorb_activity WHERE action = 'sso.login_failed' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
		$this->assertStringContainsString( 'certificate_expired', $meta );
	}

	/**
	 * Add the next certificate; sign-in works with the new key; a third is refused.
	 *
	 * @covers TC-SSO-002
	 * @covers TC-SSO-002c
	 */
	public function test_certificate_rotation(): void {
		$id   = $this->saml_connection();
		$next = new SamlIdp( 'next' );
		$this->sign_in( 'administrator' );

		$added = $this->call( 'POST', "/sso/connections/{$id}/certificates", array( 'pem' => $next->cert ) );
		$this->assertSame( 200, $added->get_status() );
		$this->assertSame( array( 'in_use', 'next' ), array_column( $added->get_data()['certificates'], 'status' ) );
		$this->assertContains( 'sso.certificate_added', $this->actions() );

		$third = $this->call( 'POST', "/sso/connections/{$id}/certificates", array( 'pem' => ( new SamlIdp( 'third' ) )->cert ) );
		$this->assertSame( 409, $third->get_status() );
		$this->assertSame( 'eorb_certificate_limit', $third->get_data()['code'] );

		wp_set_current_user( 0 );
		[ $request, $relay ] = $this->start( $id );
		$this->post( $next->response( $this->options( $id, array( 'in_response_to' => $request ) ) ), $relay );
		$this->assertSame( get_user_by( 'email', 'maya@lumen.com' )->ID ?? -1, get_current_user_id() );
	}

	/**
	 * Metadata with a DOCTYPE, an external entity or two entities is refused; nothing is saved
	 * or fetched.
	 *
	 * @covers TC-SSO-001b
	 */
	public function test_bad_metadata_refused(): void {
		$id      = $this->saml_connection( array( 'idp_entity_id' => 'before' ) );
		$fetches = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$fetches ) {
				++$fetches;
				return new \WP_Error( 'blocked', 'no' );
			}
		);
		$this->sign_in( 'administrator' );
		$good = $this->idp->metadata();
		$bad  = array(
			'<?xml version="1.0"?><!DOCTYPE x [<!ELEMENT x ANY>]>' . substr( $good, strlen( '<?xml version="1.0"?>' ) ),
			'<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "https://evil.example/x">]><x>&e;</x>',
			'<md:EntitiesDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata">' . substr( $good, strlen( '<?xml version="1.0"?>' ) ) . substr( $good, strlen( '<?xml version="1.0"?>' ) ) . '</md:EntitiesDescriptor>',
		);
		foreach ( $bad as $xml ) {
			$response = $this->call( 'POST', "/sso/connections/{$id}/metadata", array( 'xml' => $xml ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'eorb_metadata_invalid', $response->get_data()['code'] );
		}

		$this->assertSame( 'before', ( new ConnectionRepository() )->find( $id )->str( 'idp_entity_id' ) );
		$this->assertSame( 0, $fetches );

		$ok = $this->call( 'POST', "/sso/connections/{$id}/metadata", array( 'xml' => $good ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( SamlIdp::SSO_URL, $ok->get_data()['sso_url'] );
		$this->assertCount( 1, $ok->get_data()['certificates'] );
	}

	/**
	 * Daily refresh applies a changed document; three failures in a row notify once.
	 *
	 * @covers TC-SSO-001e
	 */
	public function test_metadata_refresh(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id    = $this->saml_connection( array( 'metadata_url' => 'https://idp.eo.test/metadata' ) );
		$next  = new SamlIdp( 'next' );
		$body  = $next->metadata( SamlIdp::ENTITY_ID, 'https://idp.eo.test/new-sso' );
		add_filter(
			'pre_http_request',
			static function () use ( &$body ) {
				return null === $body ? new \WP_Error( 'down', 'down' ) : array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);
		$job = $this->container()->get( MetadataRefreshJob::class );

		$job->run();

		$connection = ( new ConnectionRepository() )->find( $id );
		$this->assertSame( 'https://idp.eo.test/new-sso', $connection->str( 'idp_sso_url' ) );
		$this->assertContains( CertificateStore::parse( $next->cert )['fingerprint_sha256'] ?? '', array_column( $connection->idp_certificates(), 'fingerprint_sha256' ) );
		$this->assertContains( 'sso.metadata_refreshed', $this->actions() );

		$body = null;
		$job->run();
		$job->run();
		$this->assertSame( 0, $this->notifications( 'sso_metadata_failed', $admin ) );
		$job->run();
		$job->run();
		$this->assertSame( 1, $this->notifications( 'sso_metadata_failed', $admin ) );
		$this->assertSame( 'https://idp.eo.test/new-sso', ( new ConnectionRepository() )->find( $id )->str( 'idp_sso_url' ), 'Last good values are kept.' );
	}

	/**
	 * One notice at 30 days and one at 7 days per certificate; none on re-runs.
	 *
	 * @covers TC-SSO-002b
	 */
	public function test_expiry_notices(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->saml_connection( array( 'idp_certificates' => array( $this->cert_row( $this->idp->cert, array( 'not_after' => '2027-06-30 00:00:00' ) ) ) ) );
		$expiry = (int) strtotime( '2027-06-30 00:00:00 UTC' );
		$job    = $this->container()->get( CertificateExpiryJob::class );

		$this->assertSame( 1, $job->run( $expiry - 29 * DAY_IN_SECONDS ) );
		$this->assertSame( 0, $job->run( $expiry - 28 * DAY_IN_SECONDS ) );
		$this->assertSame( 1, $job->run( $expiry - 6 * DAY_IN_SECONDS ) );
		$this->assertSame( 0, $job->run( $expiry - 5 * DAY_IN_SECONDS ) );
		$this->assertSame( 2, $this->notifications( 'sso_certificate_expiring', $admin ) );
	}

	/**
	 * The site's certificate rotation: both in metadata while rotating, only the new one after.
	 *
	 * @covers TC-SSO-002d
	 */
	public function test_site_certificate_rotation(): void {
		$id = $this->saml_connection();
		$this->sign_in( 'administrator' );

		$next = $this->call( 'POST', "/sso/connections/{$id}/sp-certificate", array( 'action' => 'create_next' ) )->get_data();
		$this->assertNotNull( $next['next'] );
		$both = SpMetadata::xml( ( new ConnectionRepository() )->find( $id ) );
		$this->assertGreaterThanOrEqual( 2, count( array_unique( $this->certs_in( $both ) ) ) );

		$switched = $this->call( 'POST', "/sso/connections/{$id}/sp-certificate", array( 'action' => 'switch' ) )->get_data();
		$this->assertSame( $next['next']['fingerprint'], $switched['current']['fingerprint'] );
		$this->assertNull( $switched['next'] );
		$this->assertCount( 1, array_unique( $this->certs_in( SpMetadata::xml( ( new ConnectionRepository() )->find( $id ) ) ) ) );
		$this->assertContains( 'sso.sp_certificate_switched', $this->actions() );
		$this->assertSame( 409, $this->call( 'POST', "/sso/connections/{$id}/sp-certificate", array( 'action' => 'switch' ) )->get_status() );
	}

	/**
	 * Test sign-in through SAML: every check reported, no cookie, status Tested.
	 *
	 * @covers TC-SSO-015
	 * @covers TC-SSO-015d
	 */
	public function test_test_sign_in(): void {
		$admin   = $this->sign_in( 'administrator' );
		$id      = $this->saml_connection( array( 'status' => 'draft' ) );
		$test_id = $this->container()->get( TestResultStore::class )->start( $admin, $id );
		$url     = $this->container()->get( LoginController::class )->start_url( ( new ConnectionRepository() )->find( $id ), array( 't' => $test_id ), true );
		$this->assertStringContainsString( 'ForceAuthn', (string) gzinflate( base64_decode( (string) $this->query_arg( $url, 'SAMLRequest' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test.
		$request = (string) preg_replace( '/^.*ID="([^"]+)".*$/s', '$1', (string) gzinflate( base64_decode( (string) $this->query_arg( $url, 'SAMLRequest' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test.

		$this->post( $this->idp->response( $this->options( $id, array( 'in_response_to' => $request ) ) ), (string) $this->query_arg( $url, 'RelayState' ) );

		$this->assertSame( $admin, get_current_user_id(), 'The admin stays signed in as themselves.' );
		$result = $this->container()->get( TestResultStore::class )->get( $test_id, $admin );
		$this->assertTrue( $result['passed'] ?? false );
		$this->assertSame( array( 'answered', 'signature', 'addressed', 'clock', 'email', 'groups' ), array_column( $result['checks'], 'key' ) );
		$this->assertSame( 'create', $result['would']['action'] );
		$this->assertSame( 'tested', ( new ConnectionRepository() )->find( $id )->status() );
		$this->assertStringNotContainsString( 'Signature', (string) wp_json_encode( $result ) );
		$this->assertFalse( get_user_by( 'email', 'maya@lumen.com' ), 'Nothing is written by a test.' );
	}

	/**
	 * A query argument of a URL.
	 *
	 * @param string $url  URL.
	 * @param string $name Name.
	 */
	private function query_arg( string $url, string $name ): ?string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return isset( $query[ $name ] ) ? (string) $query[ $name ] : null;
	}

	/**
	 * Certificates in metadata XML.
	 *
	 * @param string $xml XML.
	 * @return list<string>
	 */
	private function certs_in( string $xml ): array {
		preg_match_all( '#<ds:X509Certificate>([^<]+)</ds:X509Certificate>#', $xml, $m );

		return array_map( static fn( string $c ): string => (string) preg_replace( '/\s+/', '', $c ), $m[1] );
	}

	/**
	 * A provider-started LogoutRequest ends every session of the person; unsigned is refused.
	 *
	 * @covers TC-SSO-009d
	 */
	public function test_provider_logout(): void {
		$id                  = $this->saml_connection();
		[ $request, $relay ] = $this->start( $id );
		$this->post( $this->idp->response( $this->options( $id, array( 'in_response_to' => $request ) ) ), $relay );
		$maya = get_current_user_id();
		WP_Session_Tokens::get_instance( $maya )->create( time() + 3600 );
		$this->assertGreaterThanOrEqual( 2, count( WP_Session_Tokens::get_instance( $maya )->get_all() ) );
		$connection = ( new ConnectionRepository() )->find( $id );

		$_GET = $this->logout_request( Endpoints::slo_url( $connection ), false );
		try {
			$this->container()->get( LogoutController::class )->handle( 'lumen' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
		$this->assertSame( 400, $this->responder->status );
		$this->assertNotEmpty( WP_Session_Tokens::get_instance( $maya )->get_all() );

		$_GET = $this->logout_request( Endpoints::slo_url( $connection ), true );
		try {
			$this->container()->get( LogoutController::class )->handle( 'lumen' );
		} catch ( ResponseSent $sent ) {
			unset( $sent );
		}
		$this->assertStringStartsWith( SamlIdp::SLO_URL, $this->responder->location );
		$this->assertStringContainsString( 'SAMLResponse=', $this->responder->location );
		$this->assertSame( array(), WP_Session_Tokens::get_instance( $maya )->get_all() );
		$this->assertContains( 'sso.logout', $this->actions() );
	}

	/**
	 * A LogoutRequest from the provider, as `$_GET`.
	 *
	 * @param string $destination Our SLS address.
	 * @param bool   $signed      Whether to sign it.
	 * @return array<string, string>
	 */
	private function logout_request( string $destination, bool $signed ): array {
		$xml     = '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_lr' . bin2hex( random_bytes( 8 ) ) . '" Version="2.0" IssueInstant="' . gmdate( 'Y-m-d\TH:i:s\Z' ) . '" Destination="' . htmlspecialchars( $destination, ENT_XML1 ) . '">'
			. '<saml:Issuer>' . SamlIdp::ENTITY_ID . '</saml:Issuer><saml:NameID Format="urn:oasis:names:tc:SAML:2.0:nameid-format:persistent">kc-maya</saml:NameID><samlp:SessionIndex>_s1</samlp:SessionIndex></samlp:LogoutRequest>';
		$encoded = base64_encode( (string) gzdeflate( $xml ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test.
		$get     = array( 'SAMLRequest' => $encoded );
		if ( $signed ) {
			$get['SigAlg'] = XMLSecurityKey::RSA_SHA256;
			$key           = new XMLSecurityKey( XMLSecurityKey::RSA_SHA256, array( 'type' => 'private' ) );
			$key->loadKey( $this->idp->key, false );
			$get['Signature'] = base64_encode( $key->signData( 'SAMLRequest=' . rawurlencode( $encoded ) . '&SigAlg=' . rawurlencode( $get['SigAlg'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test.
		}

		return $get;
	}
}
