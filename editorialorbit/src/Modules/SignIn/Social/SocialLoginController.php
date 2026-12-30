<?php
/**
 * Continue with Google and Continue with Microsoft on the sign-in page (auth.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\ProviderRoles;
use EditorialOrbit\Modules\SignIn\Invite\InviteFlow;
use EditorialOrbit\Modules\SignIn\Login\SessionStarter;
use EditorialOrbit\Modules\SignIn\Oidc\OidcClient;
use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;
use EditorialOrbit\Modules\SignIn\Oidc\StateStore;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Modules\SignIn\Support\Halt;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed codes or go out as JSON; the pages escape what they show.

/**
 * - Buttons above the form (`login_form` 5) and the "or" divider; the same buttons on the invite
 *   page (`eorb_auth_invite_form`, intent `invite`) and in the profile (intent `link`).
 * - `?action=eorb_auth_start&provider=…&intent=…`: state, nonce and PKCE, then the provider.
 * - `?action=eorb_auth_return`: one redirect address for both; the provider comes from the stored
 *   state, never the query. Errors read in plain words with an `AUTH-` reference; cancelling is
 *   information, not a failure.
 * - Without an app of its own, a provider can go through the EditorialOrbit Cloud broker
 *   (CloudBrokerProvider, R683): the start sends the browser to the broker's address, and the
 *   return carries `broker=1` and a signed assertion instead of a code; from the claims on, both
 *   ways share the same checks, account linking, allowed domains, roles and two-step.
 */
class SocialLoginController {

	/**
	 * Start action.
	 */
	public const START = 'eorb_auth_start';

	/**
	 * Return action.
	 */
	public const RETURN = 'eorb_auth_return';

	/**
	 * Transient prefix of a failure's details (domain, email, consent address), by reference code.
	 */
	public const DETAILS_PREFIX = 'eorb_auth_fail_';

	/**
	 * Providers by key.
	 *
	 * @var array<string, Provider>
	 */
	private array $providers;

	/**
	 * OIDC client.
	 *
	 * @var OidcClient
	 */
	private OidcClient $client;

	/**
	 * State store.
	 *
	 * @var StateStore
	 */
	private StateStore $states;

	/**
	 * Account linking.
	 *
	 * @var IdentityLinker
	 */
	private IdentityLinker $linker;

	/**
	 * Two-step and the session.
	 *
	 * @var TwoStepChallenge
	 */
	private TwoStepChallenge $challenge;

	/**
	 * Invites.
	 *
	 * @var InviteFlow
	 */
	private InviteFlow $invites;

	/**
	 * Tokens.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Build it.
	 *
	 * @param Provider[]       $providers Providers.
	 * @param OidcClient       $client    OIDC client.
	 * @param StateStore       $states    State store.
	 * @param IdentityLinker   $linker    Account linking.
	 * @param TwoStepChallenge $challenge Two-step and the session.
	 * @param InviteFlow       $invites   Invites.
	 * @param TokenRepository  $tokens    Tokens.
	 * @param AuthSettings     $settings  Settings.
	 * @param AuthEvents       $events    Activity log events.
	 */
	public function __construct( array $providers, OidcClient $client, StateStore $states, IdentityLinker $linker, TwoStepChallenge $challenge, InviteFlow $invites, TokenRepository $tokens, AuthSettings $settings, AuthEvents $events ) {
		$this->providers = array();
		foreach ( $providers as $provider ) {
			$this->providers[ $provider->key() ] = $provider;
		}
		$this->client    = $client;
		$this->states    = $states;
		$this->linker    = $linker;
		$this->challenge = $challenge;
		$this->invites   = $invites;
		$this->tokens    = $tokens;
		$this->settings  = $settings;
		$this->events    = $events;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_action( 'login_form', array( $this, 'buttons' ), 5 );
		add_action( 'eorb_auth_invite_form', array( $this, 'invite_buttons' ), 10, 2 );
		add_filter( 'eorb_auth_methods', array( $this, 'methods' ), 10 );
		add_action( 'login_form_' . self::START, array( $this, 'start' ) );
		add_action( 'login_form_' . self::RETURN, array( $this, 'finish' ) );
	}

	/**
	 * A provider by key, or null.
	 *
	 * @param string $key Key.
	 */
	public function provider( string $key ): ?Provider {
		return $this->providers[ $key ] ?? null;
	}

	/**
	 * Providers that are on and set up, in order.
	 *
	 * @return list<Provider>
	 */
	public function enabled(): array {
		return array_values( array_filter( $this->providers, static fn( Provider $provider ): bool => $provider->enabled() ) );
	}

	/**
	 * `eorb_auth_methods`: Google and Microsoft first.
	 *
	 * @param mixed $methods Methods.
	 * @return mixed
	 */
	public function methods( $methods ) {
		if ( ! is_array( $methods ) ) {
			return $methods;
		}
		$keys = array_map( static fn( Provider $provider ): string => $provider->key(), $this->enabled() );

		return array_values( array_unique( array_merge( $keys, $methods ) ) );
	}

	/**
	 * `login_form` (5): the buttons and the "or" divider.
	 */
	public function buttons(): void {
		$enabled = $this->enabled();
		if ( array() === $enabled ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carried to the provider and checked by wp_validate_redirect() at the end.
		$redirect_to = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';

		echo '<div class="eo-login__methods eo-login__methods--providers">';
		foreach ( $enabled as $provider ) {
			$html = self::button( $provider, self::start_url( $provider->key(), 'sign_in', array( 'redirect_to' => $redirect_to ) ) );
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button().
		}
		echo '</div>';
		if ( $this->settings->password_on() ) {
			echo '<p class="eo-login__divider eo-login__divider--providers"><span>' . esc_html__( 'or', 'editorialorbit' ) . '</span></p>';
		}
	}

	/**
	 * `eorb_auth_invite_form`: accept an invite with Google or Microsoft.
	 *
	 * @param mixed $user The invited person.
	 * @param mixed $key  Invite key.
	 */
	public function invite_buttons( $user, $key = '' ): void {
		if ( ! $user instanceof WP_User || ! is_string( $key ) ) {
			return;
		}
		foreach ( $this->enabled() as $provider ) {
			$html = self::button(
				$provider,
				self::start_url(
					$provider->key(),
					'invite',
					array(
						'eorb_key' => $key,
						'u'        => (string) $user->ID,
					)
				)
			);
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in button().
		}
	}

	/**
	 * A provider button (official look, never recoloured by Branding).
	 *
	 * @param Provider $provider Provider.
	 * @param string   $url      Start address.
	 */
	public static function button( Provider $provider, string $url ): string {
		/* translators: %s: Google or Microsoft. */
		$label = sprintf( __( 'Continue with %s', 'editorialorbit' ), $provider->name() );

		return sprintf(
			'<a class="eo-login-provider eo-login-provider--%1$s" href="%2$s" data-eo-provider="%1$s"><span class="eo-login-provider__logo" aria-hidden="true">%3$s</span><span class="eo-login-provider__label">%4$s</span></a>',
			esc_attr( $provider->key() ),
			esc_url( $url ),
			self::logo( $provider->key() ),
			esc_html( $label )
		);
	}

	/**
	 * The official mark as inline SVG (fixed markup).
	 *
	 * @param string $key Provider key.
	 */
	public static function logo( string $key ): string {
		if ( 'google' === $key ) {
			return '<svg viewBox="0 0 48 48" width="18" height="18" focusable="false"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>';
		}

		return '<svg viewBox="0 0 21 21" width="21" height="21" focusable="false"><rect x="1" y="1" width="9" height="9" fill="#F25022"/><rect x="11" y="1" width="9" height="9" fill="#7FBA00"/><rect x="1" y="11" width="9" height="9" fill="#00A4EF"/><rect x="11" y="11" width="9" height="9" fill="#FFB900"/></svg>';
	}

	/**
	 * The start address.
	 *
	 * @param string                $provider Provider key.
	 * @param string                $intent   `sign_in`, `invite` or `link`.
	 * @param array<string, string> $extra    More arguments.
	 */
	public static function start_url( string $provider, string $intent, array $extra = array() ): string {
		$args = array_merge(
			array(
				'action'   => self::START,
				'provider' => $provider,
				'intent'   => $intent,
			),
			array_filter( $extra, static fn( string $value ): bool => '' !== $value )
		);
		if ( 'link' === $intent ) {
			$args['_wpnonce'] = wp_create_nonce( 'eorb_auth_link_' . $provider );
		}

		return add_query_arg( array_map( 'rawurlencode', $args ), wp_login_url() );
	}

	/**
	 * `login_form_eorb_auth_start`: send the browser to the provider.
	 */
	public function start(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- link intent checks its nonce below; the others only start a provider flow.
		$key         = isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		$intent      = isset( $_GET['intent'] ) && is_string( $_GET['intent'] ) ? sanitize_key( wp_unslash( $_GET['intent'] ) ) : 'sign_in';
		$redirect_to = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
		$invite_key  = isset( $_GET['eorb_key'] ) && is_string( $_GET['eorb_key'] ) ? sanitize_text_field( wp_unslash( $_GET['eorb_key'] ) ) : '';
		$invite_user = isset( $_GET['u'] ) && is_numeric( $_GET['u'] ) ? (int) $_GET['u'] : 0;
		$nonce       = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$provider = $this->provider( $key );
		if ( null === $provider || ! $provider->enabled() || ! in_array( $intent, array( 'sign_in', 'invite', 'link' ), true ) ) {
			Halt::redirect( wp_login_url() );
			return;
		}

		$extra = array();
		if ( 'link' === $intent ) {
			if ( ! is_user_logged_in() || false === wp_verify_nonce( $nonce, 'eorb_auth_link_' . $provider->key() ) ) {
				Halt::redirect( admin_url( 'profile.php' ) );
				return;
			}
			$extra['user_id'] = get_current_user_id();
		}
		if ( 'invite' === $intent ) {
			$invite = $this->invites->open( $invite_key, $invite_user );
			if ( null === $invite ) {
				Halt::redirect( InviteFlow::link( $invite_key, $invite_user ) );
				return;
			}
			$extra['invite_id']   = $invite['id'];
			$extra['invite_user'] = $invite['user']->ID;
		}

		$state = $this->states->create( $provider->key(), $intent, $redirect_to, $extra );
		if ( $provider instanceof BaseProvider && $provider->uses_broker() ) {
			$url = ( new CloudBrokerProvider() )->start_url( $provider->key(), $state['state'], $state['nonce'], OidcClient::redirect_uri() );
			if ( $url instanceof WP_Error ) {
				$this->fail( $provider, new SignInFailure( 'provider_error', 'provider_error', array(), 'broker: ' . $url->get_error_code() ), $intent );
				return;
			}
			Halt::redirect_external( $url );
			return;
		}
		try {
			$url = $this->client->authorize_url( $provider, $state['state'], $state['nonce'], $state['challenge'] );
		} catch ( SignInFailure $failure ) {
			$this->fail( $provider, $failure, $intent );
			return;
		}

		Halt::redirect_external( $url );
	}

	/**
	 * `login_form_eorb_auth_return`: check, find the account and sign in.
	 */
	public function finish(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the provider's return; `state` bound to the browser cookie is the check.
		$state       = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code        = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error       = isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		$description = isset( $_GET['error_description'] ) && is_string( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
		$broker      = isset( $_GET['broker'] ) && '1' === $_GET['broker'];
		$assertion   = isset( $_GET['assertion'] ) && is_string( $_GET['assertion'] ) ? sanitize_text_field( wp_unslash( $_GET['assertion'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $broker ) {
			$this->handle_broker_return( $state, $assertion, $error, Cookies::get( StateStore::COOKIE ) );
			return;
		}
		$this->handle_return( $state, $code, $error, $description, Cookies::get( StateStore::COOKIE ) );
	}

	/**
	 * The return from the EditorialOrbit Cloud broker (tests call this): the assertion's provider
	 * claims instead of a code exchange, then the same rules as the direct flow.
	 *
	 * @param string $state     `state`.
	 * @param string $assertion `assertion`.
	 * @param string $error     `error` (the person cancelled, or the provider failed).
	 * @param string $cookie    The browser's `eorb_auth_b`.
	 * @throws SignInFailure Never outside: every failure is caught and shown.
	 */
	public function handle_broker_return( string $state, string $assertion, string $error, string $cookie ): void {
		$stored   = $this->states->take( $state, $cookie );
		$provider = null === $stored ? null : $this->provider( $stored['provider'] );
		if ( null === $stored || null === $provider ) {
			$this->state_mismatch( $provider );
			return;
		}
		$this->complete(
			$provider,
			$stored,
			static function () use ( $provider, $stored, $assertion, $error ): array {
				if ( '' !== $error ) {
					throw $provider->map_error( $error, '' );
				}
				if ( '' === $assertion ) {
					throw new SignInFailure( 'provider_error', 'provider_error', array(), 'no assertion' );
				}
				$claims = ( new CloudBrokerProvider() )->verify( $assertion, (string) $stored['nonce'], $provider->key() );
				if ( $claims instanceof WP_Error ) {
					$reason = 'state_mismatch' === $claims->get_error_code() ? 'state_mismatch' : 'provider_error';
					throw new SignInFailure( $reason, $reason, array(), 'broker: ' . $claims->get_error_message() );
				}
				// The provider's own rules on the provider's claims, as after a direct code exchange.
				if ( ! $provider->issuer_ok( $claims ) ) {
					throw new SignInFailure( $provider->issuer_reason( $claims ), 'provider_error', array(), 'iss' );
				}
				if ( '' === $provider->stable_id( $claims ) ) {
					throw new SignInFailure( 'provider_error', 'provider_error', array(), 'sub' );
				}
				return $claims;
			},
			true
		);
	}

	/**
	 * A return whose state is unknown, used, expired or from another browser.
	 *
	 * @param Provider|null $provider Provider, when known.
	 */
	private function state_mismatch( ?Provider $provider ): void {
		$ref = $this->events->log(
			'auth.login_failed',
			array(
				'method' => null === $provider ? 'google' : $provider->key(),
				'reason' => 'state_mismatch',
			)
		);
		Halt::redirect( SessionStarter::login_url_with( 'state_mismatch', $ref ) );
	}

	/**
	 * The return, with its inputs (tests call this).
	 *
	 * @param string $state       `state`.
	 * @param string $code        `code`.
	 * @param string $error       `error`.
	 * @param string $description `error_description`.
	 * @param string $cookie      The browser's `eorb_auth_b`.
	 * @throws SignInFailure Never outside: every failure is caught and shown.
	 */
	public function handle_return( string $state, string $code, string $error, string $description, string $cookie ): void {
		$stored   = $this->states->take( $state, $cookie );
		$provider = null === $stored ? null : $this->provider( $stored['provider'] );
		if ( null === $stored || null === $provider ) {
			$this->state_mismatch( $provider );
			return;
		}

		$this->complete(
			$provider,
			$stored,
			function () use ( $provider, $stored, $code, $error, $description ): array {
				if ( '' !== $error ) {
					throw $provider->map_error( $error, $description );
				}
				if ( '' === $code ) {
					throw new SignInFailure( 'provider_error', 'provider_error', array(), 'no code' );
				}
				return $this->client->finish( $provider, $code, $stored['verifier'], $stored['nonce'] );
			}
		);
	}

	/**
	 * From the provider's claims on: the target account, linking, invites and the session.
	 *
	 * @param Provider             $provider  Provider.
	 * @param array<string, mixed> $stored    The state taken.
	 * @param callable             $claims_of Returns the claims or throws SignInFailure.
	 * @param bool                 $via_cloud Whether EditorialOrbit Cloud vouches for the claims.
	 * @throws SignInFailure Never outside: every failure is caught and shown.
	 */
	private function complete( Provider $provider, array $stored, callable $claims_of, bool $via_cloud = false ): void {
		$intent = $stored['intent'];
		try {
			$claims = (array) $claims_of();
			$target = null;
			if ( 'link' === $intent ) {
				$target = get_userdata( (int) ( $stored['extra']['user_id'] ?? 0 ) );
				if ( ! $target instanceof WP_User || get_current_user_id() !== $target->ID ) {
					throw new SignInFailure( 'state_mismatch', 'state_mismatch', array(), 'link user' );
				}
			}
			if ( 'invite' === $intent ) {
				$target = get_userdata( (int) ( $stored['extra']['invite_user'] ?? 0 ) );
				if ( ! $target instanceof WP_User ) {
					throw new SignInFailure( 'state_mismatch', 'state_mismatch', array(), 'invite user' );
				}
			}

			$target = $target instanceof WP_User ? $target : null;
			if ( $via_cloud ) {
				self::refuse_site_admin( $target ?? $this->linker->find( $provider->key(), $provider->stable_id( $claims ) ) );
			}
			$user = $this->linker->resolve( $provider, $claims, $intent, $target );
			if ( $via_cloud ) {
				self::refuse_site_admin( $user );
			}
		} catch ( SignInFailure $failure ) {
			$this->fail( $provider, $failure, $intent );
			return;
		}

		if ( 'link' === $intent ) {
			Halt::redirect( add_query_arg( 'eorb_linked', $provider->key(), admin_url( 'profile.php' ) ) . '#eo-sign-in-methods' );
			return;
		}

		if ( 'invite' === $intent ) {
			$invite_id = (int) ( $stored['extra']['invite_id'] ?? 0 );
			if ( $invite_id <= 0 || ! $this->tokens->use_token( $invite_id ) ) {
				Halt::redirect( wp_login_url() );
				return;
			}
			$this->events->log( 'auth.invite_accepted', array( 'method' => $provider->key() ), $user->ID, $user->ID );
		}

		do_action( 'eorb_auth_provider_sign_in', $user, $provider->key() );
		$this->challenge->complete( $user, $provider->key(), false, $stored['redirect_to'] );
	}

	/**
	 * No service of ours can open an account that manages the site (R1004): administrators sign in
	 * with a password, a sign-in link or the site's own Google or Microsoft app.
	 *
	 * @param WP_User|null $user The person, when known.
	 * @throws SignInFailure For someone who manages the site.
	 */
	private static function refuse_site_admin( ?WP_User $user ): void {
		if ( null !== $user && ProviderRoles::is_site_admin( $user ) ) {
			throw new SignInFailure( 'admin_needs_own_app', 'provider_error', array(), 'broker: administrator' );
		}
	}

	/**
	 * Log and show a failure.
	 *
	 * @param Provider      $provider Provider.
	 * @param SignInFailure $failure  What happened.
	 * @param string        $intent   Intent.
	 */
	private function fail( Provider $provider, SignInFailure $failure, string $intent ): void {
		$ref = '';
		if ( '' !== $failure->log_reason ) {
			$ref = $this->events->log(
				'auth.login_failed',
				array(
					'method' => $provider->key(),
					'reason' => $failure->log_reason,
				)
			);
		}

		// Names and addresses for the message stay on the server, keyed by the reference code, so
		// nothing typed into the address bar is ever shown on the page.
		if ( '' !== $ref && array() !== $failure->args ) {
			set_transient( self::DETAILS_PREFIX . strtolower( $ref ), $failure->args, 10 * MINUTE_IN_SECONDS );
		}

		if ( 'link' === $intent ) {
			Halt::redirect(
				add_query_arg(
					array_map(
						'rawurlencode',
						array(
							'eorb_auth_msg' => $failure->reason,
							'provider'      => $provider->key(),
							'ref'           => $ref,
						)
					),
					admin_url( 'profile.php' )
				) . '#eo-sign-in-methods'
			);
			return;
		}

		Halt::redirect( SessionStarter::login_url_with( $failure->reason, $ref, $provider->key() ) );
	}
}
