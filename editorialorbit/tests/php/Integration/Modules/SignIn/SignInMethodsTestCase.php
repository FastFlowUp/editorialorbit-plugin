<?php
/**
 * Shared set-up for the M5 sign-in tests: no exits, no headers, captured redirects and a
 * stand-in OpenID provider signed with a test RSA key.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\SignIn;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Modules\SignIn\Support\Halted;
use EditorialOrbit\Tests\Integration\Core\Auth\AuthTestCase;

/**
 * `eorb_auth_halt` → throws Halted; `wp_redirect` is captured; cookies only go to `$_COOKIE`.
 * The stand-in provider answers discovery, JWKS and the token request through
 * `pre_http_request`; {@see self::$next_claims} is what the next token holds.
 */
abstract class SignInMethodsTestCase extends AuthTestCase {

	/**
	 * Last redirect target.
	 *
	 * @var string
	 */
	protected string $redirected = '';

	/**
	 * Test RSA key (PEM) and its JWK.
	 *
	 * @var array{pem: string, jwk: array<string, string>}|null
	 */
	protected static ?array $key = null;

	/**
	 * Claims of the next ID token.
	 *
	 * @var array<string, mixed>
	 */
	protected array $next_claims = array();

	/**
	 * Token endpoint answer override (status, body).
	 *
	 * @var array{status: int, body: array<string, mixed>}|null
	 */
	protected ?array $token_answer = null;

	/**
	 * Outgoing request URLs.
	 *
	 * @var list<string>
	 */
	protected array $requests = array();

	/**
	 * JWKS served (tests rotate it).
	 *
	 * @var list<array<string, string>>
	 */
	protected array $jwks = array();

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		$this->redirected   = '';
		$this->requests     = array();
		$this->token_answer = null;
		Cookies::$sent      = array();
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( str_starts_with( (string) $name, 'eorb_' ) ) {
				unset( $_COOKIE[ $name ] );
			}
		}

		add_filter( 'eorb_auth_halt', '__return_false' );
		add_filter( 'eorb_auth_send_cookies', '__return_false' );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'eorb_auth_on_login_page', '__return_true' );
		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ), 999 );
		add_filter( 'wp_mail_from', static fn(): string => 'wordpress@lumen.test' );
		add_filter( 'pre_http_request', array( $this, 'provider' ), 10, 3 );
		add_filter( 'eorb_auth_discovery_url', static fn( $url, $provider ) => 'https://idp.test/' . $provider . '/.well-known/openid-configuration', 10, 2 );
		add_filter( 'eorb_auth_google_issuers', static fn() => array( 'https://accounts.google.com' ) );

		$this->jwks = array( self::key()['jwk'] );

		$this->assertTrue( ( new Crypto() )->can_encrypt(), 'The test site needs salts for Crypto.' );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'provider' ), 10 );
		remove_filter( 'wp_redirect', array( $this, 'capture_redirect' ), 999 );
		reset_phpmailer_instance();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * `wp_redirect`: keep the target and send no header.
	 *
	 * @param mixed $location Target.
	 * @return false
	 */
	public function capture_redirect( $location ) {
		$this->redirected = is_string( $location ) ? $location : '';

		return false;
	}

	/**
	 * Run a step that ends in a redirect or page; returns the redirect target ('' for a page).
	 *
	 * @param callable $step Step.
	 */
	protected function halted( callable $step ): string {
		try {
			ob_start();
			$step();
		} catch ( Halted $halted ) {
			return $halted->location();
		} finally {
			ob_end_clean();
		}
		$this->fail( 'The step should have stopped.' );
	}

	/**
	 * Save sign-in settings directly.
	 *
	 * @param array<string, mixed> $values Flat keys.
	 */
	protected function settings( array $values ): void {
		$stored = get_option( AuthSettings::OPTION, array() );
		update_option( AuthSettings::OPTION, array_merge( is_array( $stored ) ? $stored : array(), $values ) );
	}

	/**
	 * Google and Microsoft set up and on (secrets encrypted like a real save).
	 */
	protected function providers_on(): void {
		$crypto = new Crypto();
		$this->settings(
			array(
				'methods.google'          => true,
				'methods.microsoft'       => true,
				'google.client_id'        => 'site.apps.googleusercontent.com',
				'google.client_secret'    => $crypto->encrypt( 'google-secret' ),
				'microsoft.client_id'     => '11111111-2222-3333-4444-555555555555',
				'microsoft.client_secret' => $crypto->encrypt( 'microsoft-secret' ),
				'microsoft.audience'      => 'organizations',
			)
		);
		add_filter( 'eorb_auth_microsoft_issuer', static fn() => 'https://login.microsoftonline.com/{tid}/v2.0' );
	}

	/**
	 * The test key.
	 *
	 * @return array{pem: string, jwk: array<string, string>}
	 */
	protected static function key(): array {
		if ( null === self::$key ) {
			$res = openssl_pkey_new(
				array(
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				)
			);
			$pem = '';
			openssl_pkey_export( $res, $pem );
			$details   = openssl_pkey_get_details( $res );
			self::$key = array(
				'pem' => $pem,
				'jwk' => array(
					'kty' => 'RSA',
					'kid' => 'k1',
					'alg' => 'RS256',
					'use' => 'sig',
					'n'   => self::b64( $details['rsa']['n'] ),
					'e'   => self::b64( $details['rsa']['e'] ),
				),
			);
		}

		return self::$key;
	}

	/**
	 * Sign claims as an RS256 JWT.
	 *
	 * @param array<string, mixed>  $claims Claims.
	 * @param array<string, string> $header Header overrides.
	 */
	protected static function jwt( array $claims, array $header = array() ): string {
		$header = array_merge(
			array(
				'alg' => 'RS256',
				'kid' => 'k1',
				'typ' => 'JWT',
			),
			$header
		);
		$input  = self::b64( (string) wp_json_encode( $header ) ) . '.' . self::b64( (string) wp_json_encode( $claims ) );
		$sig    = '';
		if ( 'none' !== $header['alg'] ) {
			openssl_sign( $input, $sig, self::key()['pem'], OPENSSL_ALGO_SHA256 );
		}
		if ( 'HS256' === $header['alg'] ) {
			$sig = hash_hmac( 'sha256', $input, 'secret', true );
		}

		return $input . '.' . self::b64( $sig );
	}

	/**
	 * Base64url.
	 *
	 * @param string $raw Bytes.
	 */
	protected static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding.
	}

	/**
	 * Google claims for a person.
	 *
	 * @param string               $sub   Stable ID.
	 * @param string               $email Email.
	 * @param array<string, mixed> $extra More claims.
	 * @return array<string, mixed>
	 */
	protected function google_claims( string $sub, string $email, array $extra = array() ): array {
		return array_merge(
			array(
				'iss'            => 'https://accounts.google.com',
				'aud'            => 'site.apps.googleusercontent.com',
				'sub'            => $sub,
				'email'          => $email,
				'email_verified' => true,
				'iat'            => time(),
				'exp'            => time() + 600,
				'given_name'     => 'New',
				'family_name'    => 'Hire',
				'name'           => 'New Hire',
			),
			$extra
		);
	}

	/**
	 * Microsoft claims for a person.
	 *
	 * @param string               $tid   Tenant.
	 * @param string               $oid   Object ID.
	 * @param string               $email Email.
	 * @param array<string, mixed> $extra More claims.
	 * @return array<string, mixed>
	 */
	protected function microsoft_claims( string $tid, string $oid, string $email, array $extra = array() ): array {
		return array_merge(
			array(
				'iss'      => 'https://login.microsoftonline.com/' . $tid . '/v2.0',
				'aud'      => '11111111-2222-3333-4444-555555555555',
				'tid'      => $tid,
				'oid'      => $oid,
				'sub'      => 'pairwise-' . $oid,
				'email'    => $email,
				'xms_edov' => true,
				'iat'      => time(),
				'exp'      => time() + 600,
				'name'     => 'Kim Lee',
			),
			$extra
		);
	}

	/**
	 * `pre_http_request`: the stand-in provider.
	 *
	 * @param mixed  $pre  Earlier answer.
	 * @param mixed  $args Request arguments.
	 * @param string $url  Address.
	 * @return mixed
	 */
	public function provider( $pre, $args, $url ) {
		if ( ! str_starts_with( (string) $url, 'https://idp.test/' ) ) {
			return $pre;
		}
		$this->requests[] = (string) $url;
		$path             = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$provider         = explode( '/', trim( $path, '/' ) )[0] ?? '';

		if ( str_ends_with( $path, '/.well-known/openid-configuration' ) ) {
			return self::json(
				200,
				array(
					'issuer'                 => 'google' === $provider ? 'https://accounts.google.com' : 'https://login.microsoftonline.com/{tenantid}/v2.0',
					'authorization_endpoint' => 'https://idp.test/' . $provider . '/authorize',
					'token_endpoint'         => 'https://idp.test/' . $provider . '/token',
					'jwks_uri'               => 'https://idp.test/' . $provider . '/jwks',
				)
			);
		}
		if ( str_ends_with( $path, '/jwks' ) ) {
			return self::json( 200, array( 'keys' => $this->jwks ) );
		}
		if ( str_ends_with( $path, '/token' ) ) {
			if ( null !== $this->token_answer ) {
				return self::json( $this->token_answer['status'], $this->token_answer['body'] );
			}
			$body   = is_array( $args ) && isset( $args['body'] ) && is_array( $args['body'] ) ? $args['body'] : array();
			$claims = $this->next_claims;
			if ( ! isset( $claims['nonce'] ) && isset( $body['code'] ) ) {
				$claims['nonce'] = (string) get_transient( 'eorb_test_nonce_' . $body['code'] );
			}

			return self::json( 200, array( 'id_token' => self::jwt( $claims ) ) );
		}

		return self::json( 404, array() );
	}

	/**
	 * A JSON HTTP answer.
	 *
	 * @param int                  $status Status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	protected static function json( int $status, array $body ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => 200 === $status ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
