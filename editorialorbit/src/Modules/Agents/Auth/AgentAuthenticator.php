<?php
/**
 * Agent sign-in on the MCP route: OAuth Bearer tokens and application passwords
 * (agents.md §4, EO-AGT-007, EO-AGT-011, EO-AGT-012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Auth;

use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\AgentContext;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\OAuth\Metadata;
use EditorialOrbit\Modules\Agents\OAuth\TokenRepository;
use EditorialOrbit\Modules\Agents\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The MCP route's permission callback. In order: kill switch (`403 eorb_agents_off`), HTTPS
 * (`403 eorb_agents_https_required`, localhost allowed), too many failed sign-ins from the IP
 * (`429`), then the `Authorization` header. Cookies never sign an agent in. An agent
 * application password (`app_id = eorb-agent`) works only on this route; OAuth tokens are only
 * checked here, so other routes see an unauthenticated request (EO-AGT-008 rule 2).
 */
class AgentAuthenticator {

	public const APP_ID = 'eorb-agent';

	/**
	 * The application password core authenticated on this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $app_password = null;

	/**
	 * Build the authenticator.
	 *
	 * @param AgentsSettings   $settings Settings.
	 * @param ClientRepository $clients  Connections.
	 * @param TokenRepository  $tokens   Tokens.
	 * @param AgentContext     $context  Current agent.
	 * @param RateLimiter      $limiter  Failed sign-in limit.
	 */
	public function __construct( private AgentsSettings $settings, private ClientRepository $clients, private TokenRepository $tokens, private AgentContext $context, private RateLimiter $limiter ) {
	}

	/**
	 * Whether the site is served securely enough for agents: HTTPS, or a local address.
	 */
	public static function secure(): bool {
		return is_ssl() || self::is_local_host();
	}

	/**
	 * Whether the site runs on a local address (localhost, 127.0.0.1, *.localhost).
	 */
	public static function is_local_host(): bool {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true ) || str_ends_with( $host, '.localhost' );
	}

	/**
	 * Whether the site address itself is https (or local), for the Agents page notice.
	 */
	public static function site_is_secure(): bool {
		return 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) || self::is_local_host();
	}

	/**
	 * The MCP route's permission callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		if ( $this->settings->is_off() ) {
			return new WP_Error( 'eorb_agents_off', __( 'Agent access is turned off on this site.', 'editorialorbit' ), array( 'status' => 403 ) );
		}
		if ( ! self::secure() ) {
			return new WP_Error( 'eorb_agents_https_required', __( 'Agents need a secure (https) address to connect.', 'editorialorbit' ), array( 'status' => 403 ) );
		}
		$ip = self::ip();
		if ( $this->limiter->auth_blocked( $ip ) ) {
			return new WP_Error( 'eorb_agent_rate_limited', __( 'Too many failed sign-ins. Try again later.', 'editorialorbit' ), array( 'status' => 429 ) );
		}

		$header = (string) $request->get_header( 'authorization' );
		$signed = null;
		if ( 1 === preg_match( '/^Bearer\s+(\S+)$/i', $header, $match ) ) {
			$signed = $this->bearer( $match[1] );
		} elseif ( 1 === preg_match( '/^Basic\s+(\S+)$/i', $header, $match ) ) {
			$signed = $this->basic( $match[1] );
		}

		if ( $signed instanceof WP_Error ) {
			$this->limiter->auth_blocked( $ip, true );
			return $signed;
		}
		if ( null === $signed ) {
			if ( '' !== $header ) {
				$this->limiter->auth_blocked( $ip, true );
			}
			wp_set_current_user( 0 );

			return self::unauthorized();
		}

		return true;
	}

	/**
	 * `401` asking OAuth clients to sign in (RFC 9728).
	 */
	public static function unauthorized(): WP_Error {
		return new WP_Error(
			'invalid_token',
			__( 'Sign in to use this server.', 'editorialorbit' ),
			array(
				'status'           => 401,
				'www_authenticate' => sprintf( 'Bearer resource_metadata="%s"', Metadata::resource_metadata_url() ),
			)
		);
	}

	/**
	 * An OAuth access token.
	 *
	 * @param string $token Raw token.
	 * @return true|WP_Error|null Null when the token is unknown or expired.
	 */
	private function bearer( string $token ) {
		if ( ! $this->settings->auth()['oauth'] ) {
			return null;
		}
		$row = $this->tokens->find( TokenRepository::KIND_ACCESS, $token );
		if ( null === $row || strtotime( $row['expires_at'] . ' UTC' ) < time() || Metadata::mcp_url() !== $row['resource'] ) {
			return null; // Unknown, expired or meant for another server (audience).
		}
		$client = $this->clients->find( $row['agent_client_id'] );
		if ( null === $client || ! in_array( $client->status, array( AgentClient::STATUS_ACTIVE, AgentClient::STATUS_PAUSED ), true ) ) {
			return null;
		}

		return $this->sign_in( $client, $row['user_id'], $row['abilities'] );
	}

	/**
	 * A WordPress application password.
	 *
	 * @param string $encoded base64(user:password).
	 * @return true|WP_Error|null
	 */
	private function basic( string $encoded ) {
		if ( ! $this->settings->auth()['app_passwords'] ) {
			return null;
		}
		$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HTTP Basic credentials.
		if ( false === $decoded || ! str_contains( $decoded, ':' ) ) {
			return null;
		}
		[ $login, $password ] = explode( ':', $decoded, 2 );

		$this->app_password = null;
		$is_api             = static fn(): bool => true;
		add_filter( 'application_password_is_api_request', $is_api );
		$user               = wp_authenticate_application_password( null, $login, $password );
		remove_filter( 'application_password_is_api_request', $is_api );
		$item = $this->authenticated_password();
		if ( ! $user instanceof WP_User || null === $item ) {
			return null; // Wrong password, or core refuses app passwords (Require SSO, EO-SSO-007).
		}

		$uuid   = (string) ( $item['uuid'] ?? '' );
		$client = $this->clients->by_app_password( $uuid );
		if ( null === $client ) {
			// A password made in the profile: listed from its first call so it can be disconnected.
			$id     = $this->clients->insert(
				array(
					'user_id'           => $user->ID,
					'name'              => preg_replace( '/^Agent:\s*/', '', (string) ( $item['name'] ?? 'Agent' ) ),
					'auth_type'         => AgentClient::AUTH_APP_PASSWORD,
					'app_password_uuid' => $uuid,
				)
			);
			$client = $this->clients->find( $id );
		}
		if ( null === $client || AgentClient::STATUS_REVOKED === $client->status ) {
			return null;
		}

		return $this->sign_in( $client, $user->ID, null );
	}

	/**
	 * Sign the person in for this request, after checking they may still use agents.
	 *
	 * @param AgentClient   $client    Connection.
	 * @param int           $user_id   Person.
	 * @param string[]|null $abilities Token abilities.
	 * @return true|WP_Error
	 */
	private function sign_in( AgentClient $client, int $user_id, ?array $abilities ) {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User || $client->user_id !== $user_id || ! user_can( $user, 'eorb_use_agents' ) || (bool) get_user_meta( $user_id, 'eorb_sso_deactivated', true ) ) {
			if ( AgentClient::STATUS_ACTIVE === $client->status ) {
				$this->clients->update( $client->id, array( 'status' => AgentClient::STATUS_PAUSED ) );
			}
			wp_set_current_user( 0 );

			return self::unauthorized();
		}
		if ( AgentClient::STATUS_PAUSED === $client->status ) {
			$this->clients->update( $client->id, array( 'status' => AgentClient::STATUS_ACTIVE ) );
			$client = $this->clients->find( $client->id ) ?? $client;
		}

		wp_set_current_user( $user_id );
		$this->context->sign_in( $client, $abilities );

		return true;
	}

	/**
	 * The application password core authenticated on this request, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public function authenticated_password(): ?array {
		return $this->app_password;
	}

	/**
	 * `application_password_did_authenticate`: remember which password signed in.
	 *
	 * @param mixed $user User.
	 * @param mixed $item Application password.
	 */
	public function remember_app_password( $user, $item ): void {
		unset( $user );
		$this->app_password = is_array( $item ) ? $item : null;
	}

	/**
	 * `rest_authentication_errors`: an agent's application password signs in only on `/mcp`.
	 *
	 * @param mixed $errors Errors so far.
	 * @return mixed
	 */
	public function keep_agent_passwords_on_mcp( $errors ) {
		if ( null !== $errors && true !== $errors ) {
			return $errors;
		}
		$item = $this->app_password ?? null;
		if ( ! is_array( $item ) || self::APP_ID !== ( $item['app_id'] ?? '' ) || self::is_mcp_request() ) {
			return $errors;
		}

		return new WP_Error( 'eorb_agent_mcp_only', __( 'Agent passwords work only for the EditorialOrbit agent address.', 'editorialorbit' ), array( 'status' => 401 ) );
	}

	/**
	 * Whether this HTTP request is for the MCP route.
	 */
	public static function is_mcp_request(): bool {
		$route = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the route only.
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			$route = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$route = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		}

		return 1 === preg_match( '#/editorialorbit/v1/mcp/?$#', $route );
	}

	/**
	 * The client IP (for sign-in limits only).
	 */
	public static function ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
	}
}
