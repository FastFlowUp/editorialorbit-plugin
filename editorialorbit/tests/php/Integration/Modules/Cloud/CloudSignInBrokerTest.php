<?php
/**
 * Continue with Google and Microsoft through the EditorialOrbit Cloud broker (M8-T22, EO-CLD-031).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\CloudServiceProvider;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Modules\SignIn\Oidc\StateStore;
use EditorialOrbit\Modules\SignIn\Social\SocialLoginController;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Tests\Integration\Modules\SignIn\SignInMethodsTestCase;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use WP_REST_Request;

/**
 * The site has no Google or Microsoft app of its own; the mock cloud hands out start addresses,
 * and the tests sign assertions with the mock cloud's key exactly as the broker does.
 */
final class CloudSignInBrokerTest extends SignInMethodsTestCase {

	/**
	 * The mock cloud.
	 *
	 * @var MockCloud
	 */
	private MockCloud $cloud;

	/**
	 * The last session the site asked for.
	 *
	 * @var array<string, mixed>
	 */
	private array $session = array();

	/**
	 * Set up: connected to the cloud, Google and Microsoft on without the site's own apps.
	 */
	public function set_up(): void {
		parent::set_up();
		CloudServiceProvider::uninstall();
		$this->container()->get( CloudSettings::class )->flush();
		$this->cloud = new MockCloud();
		$this->cloud->install();
		$this->cloud->routes['POST /v1/sign-in/sessions'] = function ( array $body ): array {
			$this->session = $body;
			return array( 201, array( 'url' => MockCloud::API . '/v1/oauth/start?t=broker-token-0123456789' ) );
		};

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/editorialorbit/v1/cloud/connect' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'code' => MockCloud::code() ) ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->container()->get( CloudSettings::class )->flush();
		wp_set_current_user( 0 );

		$this->settings(
			array(
				'methods.google'     => true,
				'methods.microsoft'  => true,
				'microsoft.audience' => 'organizations',
				'allowed_domains'    => array( 'lumen.com' ),
			)
		);
		add_filter( 'eorb_auth_microsoft_issuer', static fn() => 'https://login.microsoftonline.com/{tid}/v2.0' );
		$_GET = array();
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$_GET = array();
		$this->cloud->uninstall();
		CloudServiceProvider::uninstall();
		$this->container()->get( CloudSettings::class )->flush();
		parent::tear_down();
	}

	/**
	 * The controller.
	 */
	private function controller(): SocialLoginController {
		return $this->container()->get( SocialLoginController::class );
	}

	/**
	 * Start a brokered sign-in as a browser would.
	 *
	 * @param string $provider Provider.
	 * @return array{state: string, nonce: string, cookie: string, url: string}
	 */
	private function start_broker( string $provider ): array {
		$_GET = array(
			'provider' => $provider,
			'intent'   => 'sign_in',
		);
		$url  = $this->halted( fn() => $this->controller()->start() );
		$_GET = array();

		return array(
			'state'  => (string) ( $this->session['state'] ?? '' ),
			'nonce'  => (string) ( $this->session['nonce'] ?? '' ),
			'cookie' => Cookies::$sent[ StateStore::COOKIE ] ?? '',
			'url'    => $url,
		);
	}

	/**
	 * An assertion as the broker signs it.
	 *
	 * @param array<string, mixed> $claims Claims over the defaults.
	 * @param KeyPair|null         $key    Signing key (the cloud's by default).
	 */
	private function assertion( array $claims, ?KeyPair $key = null ): string {
		$key    = $key ?? $this->cloud->keys;
		$now    = time();
		$claims = array_merge(
			array(
				'iss'      => MockCloud::API,
				'aud'      => $this->container()->get( CloudSettings::class )->site_uuid(),
				'iat'      => $now,
				'nbf'      => $now - 5,
				'exp'      => $now + 60,
				'jti'      => wp_generate_uuid4(),
				'nonce'    => $this->session['nonce'] ?? '',
				'provider' => 'google',
			),
			$claims
		);
		$input  = Base64Url::encode(
			(string) wp_json_encode(
				array(
					'alg' => 'EdDSA',
					'typ' => 'JWT',
					'kid' => $key->id(),
				)
			)
		) . '.' . Base64Url::encode( (string) wp_json_encode( $claims ) );

		return $input . '.' . Base64Url::encode( sodium_crypto_sign_detached( $input, $key->secret_key ) );
	}

	/**
	 * Google's claims as the broker passes them on.
	 *
	 * @param string $sub   Stable ID.
	 * @param string $email Email.
	 * @return array<string, mixed>
	 */
	private static function google_idp( string $sub, string $email ): array {
		return array(
			'iss'            => 'https://accounts.google.com',
			'sub'            => $sub,
			'email'          => $email,
			'email_verified' => true,
			'name'           => 'Maya Chen',
		);
	}

	/**
	 * Come back from the broker.
	 *
	 * @param array<string, string> $flow      From start_broker().
	 * @param string                $assertion Assertion.
	 * @param string                $error     Error.
	 */
	private function back( array $flow, string $assertion, string $error = '' ): string {
		return $this->halted( fn() => $this->controller()->handle_broker_return( $flow['state'], $assertion, $error, $flow['cookie'] ) );
	}

	/**
	 * The message code on the sign-in page.
	 *
	 * @param string $url Redirect.
	 */
	private static function message( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['eorb_auth_msg'] ?? '' );
	}

	/**
	 * Step 1 signs in with the site's allowed domains and role rules; a replay and an assertion
	 * signed by another key are refused.
	 *
	 * @covers TC-CLD-031
	 */
	public function test_broker_sign_in_replay_and_foreign_key(): void {
		$maya = self::factory()->user->create_and_get(
			array(
				'role'       => 'author',
				'user_email' => 'maya@lumen.com',
			)
		);
		$flow = $this->start_broker( 'google' );
		$this->assertSame( 'broker-token-0123456789', wp_parse_args( (string) wp_parse_url( $flow['url'], PHP_URL_QUERY ) )['t'] );
		$this->assertSame( 'google', $this->session['provider'] );
		$this->assertStringContainsString( 'action=eorb_auth_return', (string) $this->session['return_url'] );
		$this->assertTrue( $this->cloud->requests_to( '/v1/sign-in/sessions' )[0]['verified'] );

		// 1. Signs in, linking by the trusted email inside the allowed domain.
		$good = $this->assertion(
			array(
				'sub' => 'g-maya',
				'idp' => self::google_idp( 'g-maya', 'maya@lumen.com' ),
			)
		);
		$to   = $this->back( $flow, $good );
		$this->assertSame( $maya->ID, get_current_user_id(), $to );
		wp_set_current_user( 0 );

		// 2. The same assertion again, even with a fresh state, is refused.
		$again = $this->start_broker( 'google' );
		$this->assertSame( 'state_mismatch', self::message( $this->back( $again, $good ) ) );
		$this->assertSame( 0, get_current_user_id() );

		// The assertion id is single-use even with the right nonce (defence in depth).
		$sign_in = $this->container()->get( \EditorialOrbit\Modules\Cloud\CloudSignIn::class );
		$once    = $this->assertion(
			array(
				'nonce' => 'fixed-nonce-0123456789',
				'idp'   => self::google_idp( 'g-maya', 'maya@lumen.com' ),
			)
		);
		$this->assertIsArray( $sign_in->verify( $once, 'fixed-nonce-0123456789', 'google' ) );
		$replay = $sign_in->verify( $once, 'fixed-nonce-0123456789', 'google' );
		$this->assertInstanceOf( \WP_Error::class, $replay );
		$this->assertSame( 'replay', $replay->get_error_message() );

		// 3. Signed by another key.
		$flow3  = $this->start_broker( 'google' );
		$forged = $this->assertion( array( 'idp' => self::google_idp( 'g-maya', 'maya@lumen.com' ) ), KeyPair::generate() );
		$this->assertSame( 'provider_error', self::message( $this->back( $flow3, $forged ) ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Expired, for another site, with another nonce or provider, or outside the allowed domains:
	 * refused, nothing created.
	 *
	 * @covers TC-CLD-031
	 */
	public function test_broker_claims_are_checked(): void {
		$idp   = self::google_idp( 'g-new', 'new@lumen.com' );
		$cases = array(
			'expired'      => array( 'exp' => time() - 120 ),
			'another site' => array( 'aud' => wp_generate_uuid4() ),
			'nonce'        => array( 'nonce' => 'another-nonce-0123456789' ),
			'provider'     => array( 'provider' => 'microsoft' ),
			'issuer'       => array( 'iss' => 'https://evil.test' ),
		);
		foreach ( $cases as $label => $claims ) {
			$flow = $this->start_broker( 'google' );
			$to   = $this->back( $flow, $this->assertion( array_merge( array( 'idp' => $idp ), $claims ) ) );
			$this->assertContains( self::message( $to ), array( 'provider_error', 'state_mismatch' ), $label );
			$this->assertFalse( get_user_by( 'email', 'new@lumen.com' ), $label );
		}

		// Outside the allowed domains: the site's own rule refuses.
		$flow = $this->start_broker( 'google' );
		$to   = $this->back( $flow, $this->assertion( array( 'idp' => self::google_idp( 'g-out', 'out@elsewhere.com' ) ) ) );
		$this->assertNotSame( '', self::message( $to ) );
		$this->assertFalse( get_user_by( 'email', 'out@elsewhere.com' ) );

		// Cancelled at the provider.
		$flow = $this->start_broker( 'google' );
		$this->assertSame( 'cancelled', self::message( $this->back( $flow, '', 'access_denied' ) ) );
	}

	/**
	 * Microsoft through the broker: `tid:oid`, and the site's tenant rule (organisations only)
	 * still refuses personal accounts.
	 *
	 * @covers TC-CLD-031
	 */
	public function test_microsoft_through_the_broker(): void {
		$kim  = self::factory()->user->create_and_get( array( 'user_email' => 'kim@lumen.com' ) );
		$tid  = 'aaaaaaaa-0000-0000-0000-000000000001';
		$flow = $this->start_broker( 'microsoft' );
		$to   = $this->back(
			$flow,
			$this->assertion(
				array(
					'provider' => 'microsoft',
					'idp'      => array(
						'iss'      => 'https://login.microsoftonline.com/' . $tid . '/v2.0',
						'tid'      => $tid,
						'oid'      => 'oid-kim',
						'email'    => 'kim@lumen.com',
						'xms_edov' => true,
					),
				)
			)
		);
		$this->assertSame( $kim->ID, get_current_user_id(), $to );
		wp_set_current_user( 0 );

		$personal = '9188040d-6c67-4c5b-b112-36a304b66dad';
		$flow     = $this->start_broker( 'microsoft' );
		$to       = $this->back(
			$flow,
			$this->assertion(
				array(
					'provider' => 'microsoft',
					'idp'      => array(
						'iss'   => 'https://login.microsoftonline.com/' . $personal . '/v2.0',
						'tid'   => $personal,
						'oid'   => 'oid-pat',
						'email' => 'pat@lumen.com',
					),
				)
			)
		);
		$this->assertNotSame( '', self::message( $to ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * The cloud can't open an account that manages the site, even one linked before, and an
	 * administrator can't link Google through it.
	 *
	 * @covers TC-CLD-031b
	 */
	public function test_the_cloud_never_signs_in_an_administrator(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$linker = $this->container()->get( \EditorialOrbit\Modules\SignIn\Social\IdentityLinker::class );
		update_user_meta( $admin, $linker::META_KEYS['google'], 'g-admin' );

		$flow = $this->start_broker( 'google' );
		$to   = $this->back( $flow, $this->assertion( array( 'idp' => self::google_idp( 'g-admin', 'admin@lumen.com' ) ) ) );
		$this->assertSame( 'admin_needs_own_app', self::message( $to ) );
		$this->assertSame( 0, get_current_user_id() );

		// The same person as an Editor signs in.
		get_userdata( $admin )->set_role( 'editor' );
		$flow = $this->start_broker( 'google' );
		$this->back( $flow, $this->assertion( array( 'idp' => self::google_idp( 'g-admin', 'admin@lumen.com' ) ) ) );
		$this->assertSame( $admin, get_current_user_id() );
	}

	/**
	 * The site's own app always wins; without the cloud the methods need the site's own app, and
	 * nothing is sent to the cloud for sign-in (EO-CLD-031, ADR-024).
	 *
	 * @covers TC-CLD-031
	 */
	public function test_own_app_wins_and_no_cloud_without_connection(): void {
		$this->providers_on();
		$_GET = array(
			'provider' => 'google',
			'intent'   => 'sign_in',
		);
		$url  = $this->halted( fn() => $this->controller()->start() );
		$this->assertStringStartsWith( 'https://idp.test/google/authorize?', $url );
		$this->assertSame( array(), $this->cloud->requests_to( '/v1/sign-in/sessions' ) );

		// Not connected: the broker isn't offered, the buttons need the site's own app.
		CloudServiceProvider::uninstall();
		$this->container()->get( CloudSettings::class )->flush();
		$this->settings(
			array(
				'google.client_id'     => '',
				'google.client_secret' => '',
			)
		);
		$this->assertFalse( (bool) apply_filters( 'eorb_auth_cloud_broker_available', false ) );
		$this->assertNotContains( 'google', array_map( static fn( $p ) => $p->key(), $this->controller()->enabled() ) );
	}
}
