<?php
/**
 * OpenID Connect sign-out: back-channel logout from the provider and RP-initiated logout.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Login\SessionPolicy;
use EditorialOrbit\Modules\Sso\Login\SignInFinisher;

defined( 'ABSPATH' ) || exit;

/**
 * `wp-login.php?action=eorb_oidc_backchannel&connection={slug}` takes a POSTed `logout_token`
 * (Back-Channel Logout 1.0): a valid one ends every session of that person on this site and
 * answers 200; anything else answers 400 and changes nothing (EO-SSO-009).
 */
class BackChannelLogout {

	/**
	 * Collaborators.
	 *
	 * @var array{discovery: Discovery, validator: IdTokenValidator, connections: ConnectionResolver, session: SessionPolicy, finisher: SignInFinisher}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param Discovery          $discovery   Discovery.
	 * @param IdTokenValidator   $validator   Token checks.
	 * @param ConnectionResolver $connections Connections.
	 * @param SessionPolicy      $session     Sessions.
	 * @param SignInFinisher     $finisher    Finisher (for the responder).
	 */
	public function __construct( Discovery $discovery, IdTokenValidator $validator, ConnectionResolver $connections, SessionPolicy $session, SignInFinisher $finisher ) {
		$this->deps = array(
			'discovery'   => $discovery,
			'validator'   => $validator,
			'connections' => $connections,
			'session'     => $session,
			'finisher'    => $finisher,
		);
	}

	/**
	 * `login_form_eorb_oidc_backchannel`. Never returns.
	 */
	public function handle(): void {
		$responder = $this->deps['finisher']->responder();
		// phpcs:disable WordPress.Security.NonceVerification -- server-to-server call from the provider; the signed logout token is the check.
		$slug  = isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '';
		$token = isset( $_POST['logout_token'] ) ? sanitize_text_field( wp_unslash( $_POST['logout_token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		$connection = '' === $slug ? null : $this->deps['connections']->by_slug( $slug );
		if ( null === $connection || 'oidc' !== $connection->protocol() || '' === $token || 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			$responder->send( '', 'text/plain', 400 );
		}

		try {
			$config = $this->deps['discovery']->for_connection( $connection );
			$claims = $this->deps['validator']->validate_logout( $token, $config, $connection->str( 'oidc_client_id' ), (int) $connection->option( 'clock_skew_s' ) );
		} catch ( \Throwable $error ) {
			$responder->send( '', 'text/plain', 400 );
		}

		$sub = isset( $claims['sub'] ) && is_string( $claims['sub'] ) ? $claims['sub'] : '';
		$sid = isset( $claims['sid'] ) && is_string( $claims['sid'] ) ? $claims['sid'] : null;
		$this->deps['session']->end_sessions_from_provider( $connection, $this->external_id( $connection, $sub ), $sid );
		$responder->send( '', 'text/plain', 200 );
	}

	/**
	 * The identity-link ID for a `sub`: links use the mapped stable claim, which is `sub`
	 * unless the connection maps another claim (Entra `oid`, which logout tokens don't carry).
	 *
	 * @param Connection $connection Connection.
	 * @param string     $sub        `sub`.
	 */
	private function external_id( Connection $connection, string $sub ): string {
		$mapped = $connection->attribute( 'external_id' );

		return '' === $mapped || 'sub' === $mapped ? $sub : '';
	}

	/**
	 * RP-initiated logout address (OpenID Connect RP-Initiated Logout 1.0), or null when the
	 * provider has no `end_session_endpoint`.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $session    The session's `eorb_sso` details.
	 * @param string               $return_to  Where the provider sends the person back.
	 */
	public static function logout_url( Connection $connection, array $session, string $return_to ): ?string {
		$config   = $connection->json( 'oidc_config' );
		$endpoint = isset( $config['end_session_endpoint'] ) && is_string( $config['end_session_endpoint'] ) ? $config['end_session_endpoint'] : '';
		if ( '' === $endpoint || ! Http::allowed_url( $endpoint ) ) {
			return null;
		}
		$params = array(
			'client_id'                => $connection->str( 'oidc_client_id' ),
			'post_logout_redirect_uri' => $return_to,
		);
		if ( isset( $session['id_token_hint'] ) && is_string( $session['id_token_hint'] ) && '' !== $session['id_token_hint'] ) {
			$params = array_merge( array( 'id_token_hint' => $session['id_token_hint'] ), $params );
		}

		return $endpoint . ( str_contains( $endpoint, '?' ) ? '&' : '?' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}
}
