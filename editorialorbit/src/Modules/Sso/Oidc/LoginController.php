<?php
/**
 * OpenID Connect sign-in: start and callback (sso.md §3.2, EO-SSO-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;

defined( 'ABSPATH' ) || exit;

/**
 * Start: state, nonce and PKCE, then the provider's authorize page. Callback
 * (`wp-login.php?action=eorb_oidc_callback`): state single use and bound to the browser,
 * code exchange, ID token checks, then SignInFinisher. Every check runs into the test report
 * when the sign-in is a test.
 */
class LoginController {

	/**
	 * Errors a `prompt=none` start gets when the provider needs to ask (OIDC Core §3.1.2.6).
	 */
	private const PASSIVE_ERRORS = array( 'login_required', 'interaction_required', 'consent_required', 'account_selection_required' );

	/**
	 * Collaborators.
	 *
	 * @var array{discovery: Discovery, state: StateStore, client: ClientFactory, validator: IdTokenValidator, connections: ConnectionResolver, finisher: SignInFinisher}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param Discovery          $discovery   Discovery.
	 * @param StateStore         $state       State records.
	 * @param ClientFactory      $client      Client.
	 * @param IdTokenValidator   $validator   ID token checks.
	 * @param ConnectionResolver $connections Connections.
	 * @param SignInFinisher     $finisher    Finisher.
	 */
	public function __construct( Discovery $discovery, StateStore $state, ClientFactory $client, IdTokenValidator $validator, ConnectionResolver $connections, SignInFinisher $finisher ) {
		$this->deps = array(
			'discovery'   => $discovery,
			'state'       => $state,
			'client'      => $client,
			'validator'   => $validator,
			'connections' => $connections,
			'finisher'    => $finisher,
		);
	}

	/**
	 * Send the person to the provider. Never returns.
	 *
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       RelayState payload.
	 * @param bool                 $force_authn Ask the provider to sign in again (test).
	 */
	public function start( Connection $connection, array $relay, bool $force_authn = false ): void {
		$finisher = $this->deps['finisher'];
		try {
			$config = $this->deps['discovery']->for_connection( $connection );
		} catch ( RestError $error ) {
			$finisher->fail( $connection, 'idp_error', $relay, array( SignInFinisher::check( 'answered', false, __( 'Provider answered', 'editorialorbit' ), $error->getMessage(), __( 'Check the issuer address under Advanced.', 'editorialorbit' ) ) ) );
			return;
		}
		$state = $this->deps['state']->create( $connection, $relay );
		$finisher->responder()->redirect( $this->deps['client']->authorize_url( $connection, $config, $state, $force_authn, is_string( $relay['h'] ?? null ) ? $relay['h'] : '', ! $force_authn && ! empty( $relay['p'] ) ), true );
	}

	/**
	 * `login_form_eorb_oidc_callback`. Never returns.
	 */
	public function callback(): void {
		$finisher = $this->deps['finisher'];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the provider's redirect; `state` bound to the browser cookie is the CSRF check.
		$state  = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code   = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$failed = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$cookie = isset( $_COOKIE[ StateStore::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ StateStore::COOKIE ] ) ) : '';

		$record = $this->deps['state']->take( $state, $cookie );
		if ( null === $record ) {
			$finisher->fail( null, 'state_mismatch' );
			return;
		}
		$relay      = $record['relay'];
		$connection = $this->deps['connections']->by_id( $record['connection_id'], $record['scope'] );
		$is_test    = isset( $relay['t'] ) && is_string( $relay['t'] ) && '' !== $relay['t'];
		if ( null === $connection || ( ! $is_test && ! $this->deps['connections']->usable( $connection ) ) ) {
			$finisher->fail( $connection, 'idp_error', $is_test ? $relay : array() );
			return;
		}

		// A passive start (EO-SSO-018, `prompt=none`) the provider couldn't finish without a
		// prompt: back to the login screen quietly.
		if ( ! $is_test && ! empty( $relay['p'] ) && in_array( $failed, self::PASSIVE_ERRORS, true ) ) {
			$finisher->passive_fallback( $relay );
			return;
		}

		$checks = array();
		if ( '' !== $failed || '' === $code ) {
			$checks[] = SignInFinisher::check(
				'answered',
				false,
				__( 'Provider answered', 'editorialorbit' ),
				'' !== $failed ? $failed : __( 'No sign-in code came back.', 'editorialorbit' ),
				__( 'Check that this site\'s redirect address is registered with the provider exactly as shown.', 'editorialorbit' )
			);
			$finisher->fail( $connection, 'idp_error', $relay, $checks );
			return;
		}

		try {
			$config   = $this->deps['discovery']->for_connection( $connection );
			$id_token = $this->deps['client']->exchange( $connection, $config, $code, $record['verifier'] );
			$checks[] = SignInFinisher::check( 'answered', true, __( 'Provider answered', 'editorialorbit' ) );
			$claims   = $this->deps['validator']->validate( $id_token, $config, $connection->str( 'oidc_client_id' ), $record['nonce'], (int) $connection->option( 'clock_skew_s' ) );
		} catch ( RestError $error ) {
			$checks[] = SignInFinisher::check( 'answered', false, __( 'Provider answered', 'editorialorbit' ), $error->getMessage() );
			$finisher->fail( $connection, 'idp_error', $relay, $checks );
			return;
		} catch ( OidcError $error ) {
			$checks = array_merge( $checks, self::failed_checks( $connection, $error ) );
			$finisher->fail( $connection, $error->reason, $relay, $checks );
			return;
		}

		$jwt      = Jwt::parse( $id_token );
		$skew     = (int) ( $claims['iat'] ?? time() ) - time();
		$checks[] = SignInFinisher::check(
			'signed',
			true,
			__( 'Signed with a known key', 'editorialorbit' ),
			sprintf( '%s · %s', (string) ( $jwt->header['alg'] ?? '' ), (string) ( $jwt->header['kid'] ?? '' ) )
		);
		$checks[] = SignInFinisher::check( 'addressed', true, __( 'Addressed to this site', 'editorialorbit' ) );
		/* translators: %d: clock difference in seconds. */
		$checks[] = SignInFinisher::check( 'clock', true, __( 'Clocks agree', 'editorialorbit' ), sprintf( _n( '%d second apart', '%d seconds apart', abs( $skew ), 'editorialorbit' ), abs( $skew ) ) );

		$attributes = ClaimsMapper::attributes( $connection, $claims, $is_test ? '' : $id_token );
		$finisher->complete( $connection, $attributes, $relay, $checks );
	}

	/**
	 * Check lines for a refused token: the ones that passed before the failure, then the failure.
	 *
	 * @param Connection $connection Connection.
	 * @param OidcError  $error      Failure.
	 * @return array<int, array{key: string, ok: bool, label: string, detail: string, fix: string}>
	 */
	private static function failed_checks( Connection $connection, OidcError $error ): array {
		$labels = array(
			'signed'    => __( 'Signed with a known key', 'editorialorbit' ),
			'addressed' => __( 'Addressed to this site', 'editorialorbit' ),
			'clock'     => __( 'Clocks agree', 'editorialorbit' ),
			'answered'  => __( 'Provider answered', 'editorialorbit' ),
		);
		$fixes  = array(
			'signed'    => __( 'The provider signed with a key we can\'t find or an algorithm we don\'t accept. Use RS256, PS256 or ES256.', 'editorialorbit' ),
			'addressed' => sprintf(
				/* translators: %s: client ID. */
				__( 'Check the issuer address and that the client ID is %s.', 'editorialorbit' ),
				$connection->str( 'oidc_client_id' )
			),
			'clock'     => __( 'This server\'s clock and the provider\'s differ by more than 2 minutes. Fix the server time.', 'editorialorbit' ),
			'answered'  => __( 'The provider\'s answer was incomplete. Try again.', 'editorialorbit' ),
		);
		$lines  = array();
		foreach ( array( 'signed', 'addressed', 'clock' ) as $key ) {
			if ( $key === $error->check ) {
				break;
			}
			$lines[] = SignInFinisher::check( $key, true, $labels[ $key ] );
		}
		$lines[] = SignInFinisher::check( $error->check, false, $labels[ $error->check ] ?? $labels['answered'], $error->getMessage(), $fixes[ $error->check ] ?? $fixes['answered'] );

		return $lines;
	}
}
