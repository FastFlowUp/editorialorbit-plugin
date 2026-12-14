<?php
/**
 * Session length, session details and signing out (EO-SSO-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Session_Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * An SSO session lasts `session_hours` whatever "Remember me" says, and carries
 * `eorb_sso: {connection_id, session_index, name_id, name_id_format, sid, id_token_hint,
 * emergency}` in core's session tokens. On Log out with "Sign out of provider too", the
 * protocol's logout builder sends the person to the provider.
 */
class SessionPolicy {

	/**
	 * Session details for the sign-in in progress.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $pending = null;

	/**
	 * Session of the person logging out, captured before core destroys it.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $leaving = null;

	/**
	 * Logout URL builders by protocol: fn( Connection, array $session, string $return_to ): ?string.
	 *
	 * @var array<string, callable>
	 */
	private array $logout_builders = array();

	/**
	 * Settings.
	 *
	 * @var SsoSettings
	 */
	private SsoSettings $settings;

	/**
	 * Connections.
	 *
	 * @var ConnectionResolver
	 */
	private ConnectionResolver $connections;

	/**
	 * Links.
	 *
	 * @var IdentityLinkRepository
	 */
	private IdentityLinkRepository $links;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Build.
	 *
	 * @param SsoSettings            $settings    Settings.
	 * @param ConnectionResolver     $connections Connections.
	 * @param IdentityLinkRepository $links       Links.
	 * @param SsoLog                 $log         Log.
	 */
	public function __construct( SsoSettings $settings, ConnectionResolver $connections, IdentityLinkRepository $links, SsoLog $log ) {
		$this->settings    = $settings;
		$this->connections = $connections;
		$this->links       = $links;
		$this->log         = $log;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'auth_cookie_expiration', array( $this, 'cookie_expiration' ), 99, 3 );
		add_filter( 'attach_session_information', array( $this, 'session_information' ), 10, 2 );
		add_action( 'login_form_logout', array( $this, 'capture_logout' ), 1 );
		add_filter( 'logout_redirect', array( $this, 'logout_redirect' ), 99, 3 );
	}

	/**
	 * Add a protocol's logout URL builder.
	 *
	 * @param string   $protocol `saml` or `oidc`.
	 * @param callable $builder  fn( Connection $c, array $session, string $return_to ): ?string.
	 */
	public function register_logout_builder( string $protocol, callable $builder ): void {
		$this->logout_builders[ $protocol ] = $builder;
	}

	/**
	 * Mark the next auth cookie as an SSO (or emergency) session.
	 *
	 * @param array<string, mixed> $session Session details.
	 */
	public function begin( array $session ): void {
		$this->pending = $session;
	}

	/**
	 * Forget the pending session (after the cookie is set).
	 */
	public function end_pending(): void {
		$this->pending = null;
	}

	/**
	 * `auth_cookie_expiration`: SSO sessions last `session_hours`, Remember me or not.
	 *
	 * @param int  $length   Seconds.
	 * @param int  $user_id  User.
	 * @param bool $remember Remember me.
	 */
	public function cookie_expiration( $length, $user_id = 0, $remember = false ): int {
		unset( $user_id, $remember );
		if ( null !== $this->pending && empty( $this->pending['emergency'] ) ) {
			return $this->settings->session_hours() * HOUR_IN_SECONDS;
		}

		return (int) $length;
	}

	/**
	 * `attach_session_information`.
	 *
	 * @param mixed $info    Session info.
	 * @param int   $user_id User.
	 * @return array<string, mixed>
	 */
	public function session_information( $info, $user_id = 0 ): array {
		unset( $user_id );
		$info = is_array( $info ) ? $info : array();
		if ( null !== $this->pending ) {
			$info['eorb_sso'] = $this->pending;
		}

		return $info;
	}

	/**
	 * The current session's SSO details, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$user_id = get_current_user_id();
		$token   = wp_get_session_token();
		if ( $user_id <= 0 || '' === $token ) {
			return null;
		}
		$session = WP_Session_Tokens::get_instance( $user_id )->get( $token );

		return is_array( $session ) && isset( $session['eorb_sso'] ) && is_array( $session['eorb_sso'] ) ? $session['eorb_sso'] : null;
	}

	/**
	 * `login_form_logout` (before core ends the session): remember where the person signed in.
	 */
	public function capture_logout(): void {
		$current = self::current();
		if ( null !== $current ) {
			$current['user_id'] = get_current_user_id();
			$this->leaving      = $current;
		}
	}

	/**
	 * `logout_redirect`: to the provider's sign-out when "Sign out of provider too" is on.
	 *
	 * @param string $redirect_to Where core goes.
	 * @param string $requested   Requested.
	 * @param mixed  $user        User.
	 */
	public function logout_redirect( $redirect_to, $requested = '', $user = null ): string {
		unset( $requested, $user );
		$redirect_to = (string) $redirect_to;
		$session     = $this->leaving;
		if ( null === $session || ! empty( $session['emergency'] ) ) {
			return $redirect_to;
		}
		$this->log->log(
			'sso.logout',
			(int) ( $session['user_id'] ?? 0 ),
			array( 'source' => 'user' ),
			array( 'actor_id' => (int) ( $session['user_id'] ?? 0 ) )
		);
		if ( ! $this->settings->slo() || SsoSettings::disabled_by_constant() ) {
			return $redirect_to;
		}
		$connection = $this->connections->by_id( (int) ( $session['connection_id'] ?? 0 ), (string) ( $session['scope'] ?? 'site' ) );
		if ( null === $connection || ! isset( $this->logout_builders[ $connection->protocol() ] ) ) {
			return $redirect_to;
		}
		$url = ( $this->logout_builders[ $connection->protocol() ] )( $connection, $session, add_query_arg( 'loggedout', 'true', wp_login_url() ) );
		if ( ! is_string( $url ) || '' === $url ) {
			return $redirect_to;
		}
		// The provider is off-site: allow its host for this one redirect.
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) use ( $host ) {
					$hosts   = is_array( $hosts ) ? $hosts : array();
					$hosts[] = $host;
					return $hosts;
				}
			);
		}

		return $url;
	}

	/**
	 * End every session of the person a provider signed out (SAML LogoutRequest, OIDC
	 * back-channel). Matches the identity link, and the session's `sid` when given.
	 *
	 * @param Connection  $connection  Connection.
	 * @param string      $external_id Provider ID (NameID or `sub`), or '' with a `sid`.
	 * @param string|null $sid         OIDC session ID, when the provider sent only that.
	 * @return int Users signed out.
	 */
	public function end_sessions_from_provider( Connection $connection, string $external_id, ?string $sid = null ): int {
		$user_ids = array();
		if ( '' !== $external_id ) {
			$link = $this->links->find_user( $connection->link_id(), $external_id );
			if ( null !== $link && $link['local_id'] > 0 ) {
				$user_ids[] = $link['local_id'];
			}
		}
		if ( array() === $user_ids && null !== $sid && '' !== $sid ) {
			foreach ( $this->links->people( $connection->link_id() ) as $link ) {
				foreach ( (array) get_user_meta( $link['local_id'], 'session_tokens', true ) as $session ) {
					if ( is_array( $session ) && isset( $session['eorb_sso']['sid'] ) && $sid === $session['eorb_sso']['sid'] ) {
						$user_ids[] = $link['local_id'];
						break;
					}
				}
			}
		}
		foreach ( array_unique( $user_ids ) as $user_id ) {
			WP_Session_Tokens::get_instance( $user_id )->destroy_all();
			$this->log->log(
				'sso.logout',
				$user_id,
				array(
					'source'     => 'provider',
					'connection' => $connection->slug(),
				),
				array(
					'actor_id'    => 0,
					'actor_label' => SsoLog::ACTOR_PROVIDER,
				)
			);
		}

		return count( array_unique( $user_ids ) );
	}
}
