<?php
/**
 * SAML Single Logout, both ways (EO-SSO-009, sso.md §3.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Connections\SpCertificate;
use EditorialOrbit\Modules\Sso\Login\RelayState;
use EditorialOrbit\Modules\Sso\Login\SessionPolicy;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Vendor\OneLogin\Saml2\Auth;
use EditorialOrbit\Vendor\OneLogin\Saml2\LogoutRequest;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Person logs out → signed LogoutRequest (HTTP-Redirect) to the provider → LogoutResponse back to
 * `eorb_saml_sls` → "You've signed out.". Provider-started: a signed LogoutRequest to
 * `eorb_saml_sls` ends every session of that person on this site and gets a signed
 * LogoutResponse. SHA-1 signatures are refused.
 */
class LogoutController {

	/**
	 * Connections.
	 *
	 * @var ConnectionResolver
	 */
	private ConnectionResolver $connections;

	/**
	 * Finisher (for the responder).
	 *
	 * @var SignInFinisher
	 */
	private SignInFinisher $finisher;

	/**
	 * Sessions.
	 *
	 * @var SessionPolicy
	 */
	private SessionPolicy $sessions;

	/**
	 * Requests.
	 *
	 * @var RequestStore
	 */
	private RequestStore $requests;

	/**
	 * Build.
	 *
	 * @param ConnectionResolver $connections Connections.
	 * @param SignInFinisher     $finisher    Finisher.
	 * @param SessionPolicy      $sessions    Sessions.
	 * @param RequestStore       $requests    Requests.
	 */
	public function __construct( ConnectionResolver $connections, SignInFinisher $finisher, SessionPolicy $sessions, RequestStore $requests ) {
		$this->connections = $connections;
		$this->finisher    = $finisher;
		$this->sessions    = $sessions;
		$this->requests    = $requests;
	}

	/**
	 * Logout builder for SessionPolicy: the provider's sign-out address with a LogoutRequest.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $session    Session details (`name_id`, `session_index`, `name_id_format`).
	 * @param string               $return_to  Where to land afterwards.
	 */
	public function logout_url( Connection $connection, array $session, string $return_to ): ?string {
		if ( '' === $connection->str( 'idp_slo_url' ) || '' === (string) ( $session['name_id'] ?? '' ) ) {
			return null;
		}
		try {
			$connection = SpCertificate::ensure( $connection );
			$nonce      = bin2hex( random_bytes( 12 ) );
			$state      = RelayState::encode(
				array(
					'c' => $connection->slug(),
					'r' => $return_to,
					'n' => $nonce,
				)
			);
			$auth       = new Auth( SamlSettingsFactory::settings( $connection, true ) );
			$url        = (string) $auth->logout(
				$state,
				array(),
				(string) $session['name_id'],
				self::nullable( $session['session_index'] ?? '' ),
				true,
				self::nullable( $session['name_id_format'] ?? '' )
			);
			$this->requests->remember( (string) $auth->getLastRequestID(), $connection->id(), $nonce );

			return $url;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * `login_form_eorb_saml_sls`.
	 */
	public function sls(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- SAML Redirect binding; checked by its signature.
		$slug = isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '';
		$this->handle( $slug );
	}

	/**
	 * Handle a LogoutRequest or LogoutResponse in `$_GET`.
	 *
	 * @param string $slug Connection slug.
	 */
	public function handle( string $slug ): void {
		$signed_out = add_query_arg( 'loggedout', 'true', wp_login_url() );
		$connection = '' === $slug ? null : $this->connections->by_slug( $slug );
		if ( null === $connection || 'saml' !== $connection->protocol() ) {
			$this->finisher->responder()->redirect( $signed_out );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- SAML Redirect binding; checked by its signature.
		$sig_alg = isset( $_GET['SigAlg'] ) ? (string) wp_unslash( $_GET['SigAlg'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		$is_req  = isset( $_GET['SAMLRequest'] );
		$encoded = $is_req ? (string) wp_unslash( $_GET['SAMLRequest'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- base64, validated by the SAML library.
		// phpcs:enable
		if ( 1 === preg_match( '/sha1$/i', $sig_alg ) ) {
			$this->refuse( $is_req );
			return;
		}

		$connection = SpCertificate::ensure( $connection );
		try {
			$auth = new Auth( SamlSettingsFactory::settings( $connection, false, true ) );
			$url  = UrlContext::run(
				Endpoints::slo_url( $connection ),
				static fn() => $auth->processSLO( true, null, false, null, true )
			);
		} catch ( Throwable $error ) {
			$this->refuse( $is_req );
			return;
		}

		if ( ! $is_req ) {
			// A LogoutResponse: the WordPress session already ended; land on the login page.
			$this->finisher->responder()->redirect( $signed_out );
		}
		if ( array() !== $auth->getErrors() || ! is_string( $url ) || '' === $url ) {
			$this->refuse( true );
			return;
		}

		$xml     = self::inflate( $encoded );
		$name_id = '';
		try {
			$name_id = '' === $xml ? '' : (string) LogoutRequest::getNameId( $xml );
		} catch ( Throwable $error ) {
			unset( $error );
		}
		if ( '' !== $name_id ) {
			$this->sessions->end_sessions_from_provider( $connection, $name_id );
		}
		$this->finisher->responder()->redirect( $url, true );
	}

	/**
	 * Refuse a logout message.
	 *
	 * @param bool $is_request Whether it was a LogoutRequest.
	 */
	private function refuse( bool $is_request ): void {
		if ( $is_request ) {
			$this->finisher->responder()->send( esc_html__( 'This sign-out request wasn\'t valid.', 'editorialorbit' ), 'text/plain', 400 );
		}
		$this->finisher->responder()->redirect( add_query_arg( 'loggedout', 'true', wp_login_url() ) );
	}

	/**
	 * Decode a Redirect-binding message.
	 *
	 * @param string $encoded Base64 (deflated) message.
	 */
	private static function inflate( string $encoded ): string {
		$raw = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SAML Redirect binding.
		if ( false === $raw ) {
			return '';
		}
		$xml = @gzinflate( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not every message is deflated.

		return false === $xml ? $raw : $xml;
	}

	/**
	 * A string, or null when empty.
	 *
	 * @param mixed $value Value.
	 */
	private static function nullable( $value ): ?string {
		$value = is_scalar( $value ) ? (string) $value : '';

		return '' === $value ? null : $value;
	}
}
