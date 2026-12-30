<?php
/**
 * SAML sign-in: start (AuthnRequest) and the Assertion Consumer Service (sso.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Connections\SpCertificate;
use EditorialOrbit\Modules\Sso\Login\RelayState;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Vendor\OneLogin\Saml2\Auth;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The RelayState carries `{c, r, t, n, e}` signed; the AuthnRequest ID is stored with the
 * RelayState nonce, so the response must come back with the RelayState that went out with its
 * request. Provider-started sign-in (no InResponseTo) is accepted only when the connection
 * allows it, and then only once per assertion.
 */
class LoginController {

	/**
	 * Connections.
	 *
	 * @var ConnectionResolver
	 */
	private ConnectionResolver $connections;

	/**
	 * Finisher.
	 *
	 * @var SignInFinisher
	 */
	private SignInFinisher $finisher;

	/**
	 * Requests.
	 *
	 * @var RequestStore
	 */
	private RequestStore $requests;

	/**
	 * Seen assertions.
	 *
	 * @var ReplayCache
	 */
	private ReplayCache $replay;

	/**
	 * Validator.
	 *
	 * @var AssertionValidator
	 */
	private AssertionValidator $validator;

	/**
	 * Build.
	 *
	 * @param ConnectionResolver $connections Connections.
	 * @param SignInFinisher     $finisher    Finisher.
	 * @param RequestStore       $requests    Requests.
	 * @param ReplayCache        $replay      Seen assertions.
	 * @param AssertionValidator $validator   Validator.
	 */
	public function __construct( ConnectionResolver $connections, SignInFinisher $finisher, RequestStore $requests, ReplayCache $replay, AssertionValidator $validator ) {
		$this->connections = $connections;
		$this->finisher    = $finisher;
		$this->requests    = $requests;
		$this->replay      = $replay;
		$this->validator   = $validator;
	}

	/**
	 * The redirect to the provider with a new AuthnRequest.
	 *
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       RelayState payload (`c`, `r`, `t`, `p` passive).
	 * @param bool                 $force_authn Ask the provider to sign in again (test).
	 * @return string The provider URL.
	 */
	public function start_url( Connection $connection, array $relay, bool $force_authn = false ): string {
		$connection = SpCertificate::ensure( $connection );
		$relay['c'] = $connection->slug();
		$relay['n'] = bin2hex( random_bytes( 12 ) );
		$state      = RelayState::encode( $relay );
		$auth       = new Auth( SamlSettingsFactory::settings( $connection, true ) );
		$hint       = is_string( $relay['h'] ?? null ) && '' !== $relay['h'] ? $relay['h'] : null;
		$passive    = ! $force_authn && ! empty( $relay['p'] );
		$url        = (string) $auth->login( $state, array(), $force_authn, $passive, true, true, $hint );
		$this->requests->remember( (string) $auth->getLastRequestID(), $connection->id(), (string) $relay['n'] );

		return $url;
	}

	/**
	 * Starter for the ProtocolRegistry: redirect to the provider.
	 *
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       RelayState payload.
	 * @param bool                 $force_authn Force sign-in.
	 */
	public function start( Connection $connection, array $relay, bool $force_authn = false ): void {
		try {
			$url = $this->start_url( $connection, $relay, $force_authn );
		} catch ( Throwable $error ) {
			$this->finisher->fail( $connection, 'idp_error', isset( $relay['t'] ) ? $relay : array() );
			return;
		}
		$this->finisher->responder()->redirect( $url, true );
	}

	/**
	 * `login_form_eorb_saml_acs`: the provider posts the response here.
	 */
	public function acs(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- SAML POST binding; authenticity comes from the signature, RelayState HMAC and request store.
		$slug     = isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '';
		$encoded  = isset( $_POST['SAMLResponse'] ) && is_string( $_POST['SAMLResponse'] ) ? sanitize_text_field( wp_unslash( $_POST['SAMLResponse'] ) ) : '';
		$relay_in = isset( $_POST['RelayState'] ) && is_string( $_POST['RelayState'] ) ? sanitize_text_field( wp_unslash( $_POST['RelayState'] ) ) : '';
		// phpcs:enable
		// Text sanitising leaves base64 as it is (it only folds the line breaks some providers add);
		// anything outside the alphabet is refused before the XML is read.
		$encoded = (string) preg_replace( '/\s+/', '', $encoded );
		$encoded = 1 === preg_match( '#^[A-Za-z0-9+/]+={0,2}$#D', $encoded ) ? $encoded : '';
		$this->handle( $slug, $encoded, $relay_in );
	}

	/**
	 * Handle a response (testable without superglobals).
	 *
	 * @param string   $slug     Connection slug from the ACS address.
	 * @param string   $encoded  SAMLResponse.
	 * @param string   $relay_in RelayState as posted.
	 * @param int|null $now      Clock.
	 */
	public function handle( string $slug, string $encoded, string $relay_in, ?int $now = null ): void {
		$connection = '' === $slug ? null : $this->connections->by_slug( $slug );
		if ( null === $connection || 'saml' !== $connection->protocol() || '' === $encoded ) {
			$this->finisher->fail( $connection, 'idp_error' );
			return;
		}

		$relay   = '' === $relay_in ? null : RelayState::decode( $relay_in );
		$is_test = is_array( $relay ) && isset( $relay['t'] ) && is_string( $relay['t'] ) && '' !== $relay['t'];
		if ( null !== $relay && ( $relay['c'] ?? '' ) !== $connection->slug() ) {
			$relay = null;
		}
		if ( ! $is_test && ! $this->connections->usable( $connection ) ) {
			$this->finisher->fail( $connection, 'idp_error' );
			return;
		}

		$in_response_to = AssertionValidator::peek_in_response_to( $encoded );
		// A passive start (EO-SSO-018) the provider couldn't finish without a prompt: back to
		// the login screen quietly, as if the link had been a plain one. Keycloak leaves
		// InResponseTo out of this answer, so only the signed RelayState is trusted here; the
		// fallback signs nobody in.
		if ( is_array( $relay ) && ! $is_test && ! empty( $relay['p'] ) && AssertionValidator::peek_no_passive( $encoded ) ) {
			if ( '' !== $in_response_to && $this->requests->matches( $in_response_to, $connection->id(), (string) ( $relay['n'] ?? '' ) ) ) {
				$this->requests->consume( $in_response_to );
			}
			$this->finisher->passive_fallback( $relay );
			return;
		}
		$request_id = null;
		if ( '' !== $in_response_to ) {
			if ( null === $relay || ! $this->requests->matches( $in_response_to, $connection->id(), (string) ( $relay['n'] ?? '' ) ) ) {
				// A replay of a used response lands here too; the assertion cache below names it.
				$request_id = '';
			} else {
				$request_id = $in_response_to;
			}
		} elseif ( ! (bool) $connection->option( 'allow_idp_initiated' ) ) {
			$this->finisher->fail( $connection, 'state_mismatch', $is_test ? (array) $relay : array() );
			return;
		} else {
			$relay = is_array( $relay ) ? $relay : array();
		}

		$connection = SpCertificate::ensure( $connection );
		$result     = $this->validator->validate( $connection, $encoded, '' === $request_id ? $in_response_to : $request_id, $now );
		$trusted    = is_array( $relay ) ? $relay : array();

		if ( $result['ok'] && '' !== $result['assertion_id'] && $this->replay->seen( $result['assertion_id'] ) ) {
			$this->finisher->fail( $connection, 'replayed', $trusted, $result['checks'], $result['attributes'] );
			return;
		}
		if ( '' === $request_id ) {
			$this->finisher->fail( $connection, 'state_mismatch', $trusted, $result['checks'], $result['attributes'] );
			return;
		}
		if ( ! $result['ok'] || null === $result['attributes'] ) {
			$this->finisher->fail( $connection, $result['reason'], $trusted, $result['checks'], $result['attributes'] );
			return;
		}

		$this->replay->remember( $result['assertion_id'], $result['not_on_or_after'], (int) $connection->option( 'clock_skew_s' ) );
		if ( null !== $request_id ) {
			$this->requests->consume( $request_id );
		}

		$this->finisher->complete( $connection, $result['attributes'], $trusted, $result['checks'] );
	}

	/**
	 * `login_form_eorb_saml_metadata` and `/eorb-sso/{slug}`: our metadata XML.
	 *
	 * @param string $slug Connection slug.
	 */
	public function metadata( string $slug ): void {
		$connection = '' === $slug ? null : $this->connections->by_slug( $slug );
		if ( null === $connection || 'saml' !== $connection->protocol() ) {
			$this->finisher->responder()->send( esc_html__( 'We couldn\'t find that.', 'editorialorbit' ), 'text/plain', 404 );
		}
		$repository = new ConnectionRepository( 'network' === $connection->scope() );
		$xml        = SpMetadata::xml( SpCertificate::ensure( $connection, $repository ) );
		$this->finisher->responder()->send( $xml, 'application/samlmetadata+xml' );
	}

	/**
	 * Redirect the entity ID (an identifier, not a page) to the metadata.
	 *
	 * @param string $path Request path.
	 */
	public function entity_id_redirect( string $path ): void {
		if ( 1 !== preg_match( '#/eorb-sso/([a-z0-9-]{1,60})/?$#', $path, $match ) ) {
			return;
		}
		$connection = $this->connections->by_slug( $match[1] );
		if ( null === $connection || 'saml' !== $connection->protocol() ) {
			return;
		}
		$this->finisher->responder()->redirect( Endpoints::metadata_url( $connection ) );
	}
}
