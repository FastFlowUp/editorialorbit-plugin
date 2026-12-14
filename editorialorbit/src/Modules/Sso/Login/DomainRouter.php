<?php
/**
 * Sign in with SSO by work email (EO-AUTH-021, auth.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Support\SsoLog;

defined( 'ABSPATH' ) || exit;

/**
 * When an active connection lists work-email domains, the login form gets a neutral
 * **Sign in with SSO** button. `wp-login.php?action=eorb_sso_email` asks for the email, finds
 * the one connection whose `email_domains` has its domain and starts sign-in there with a
 * `login_hint`. No match shows the same "couldn't find" message whatever the reason, and the
 * page is rate limited per IP (`sso_email_ip`). With exactly one active connection the email
 * step is skipped.
 */
class DomainRouter {

	/**
	 * Connections.
	 *
	 * @var ConnectionResolver
	 */
	private ConnectionResolver $connections;

	/**
	 * Rate limits.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Build.
	 *
	 * @param ConnectionResolver $connections Connections.
	 * @param RateLimiter        $limiter     Rate limits.
	 */
	public function __construct( ConnectionResolver $connections, RateLimiter $limiter ) {
		$this->connections = $connections;
		$this->limiter     = $limiter;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'login_form', array( $this, 'button' ), 6 );
		add_action( 'login_form_eorb_sso_email', array( $this, 'handle' ) );
	}

	/**
	 * Whether any active connection routes by email.
	 */
	public function routes_by_email(): bool {
		foreach ( $this->connections->active() as $connection ) {
			if ( array() !== $connection->email_domains() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The connection for an email, or null.
	 *
	 * @param string $email Email.
	 */
	public function connection_for( string $email ): ?Connection {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return null;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );
		foreach ( $this->connections->active() as $connection ) {
			if ( in_array( $domain, $connection->email_domains(), true ) ) {
				return $connection;
			}
		}

		return null;
	}

	/**
	 * What a lookup with no connection says (EO-AUTH-021): only the domain typed, never which
	 * domains are set up.
	 *
	 * @param string $email Email as typed (sanitised).
	 */
	public static function no_match_message( string $email ): string {
		$at     = strrpos( $email, '@' );
		$domain = strtolower( false === $at ? $email : substr( $email, $at + 1 ) );

		return '' === $domain
			? __( 'We couldn\'t find single sign-on for this email address. Sign in another way.', 'editorialorbit' )
			/* translators: %s: email domain, e.g. "other.com". */
			: sprintf( __( 'We couldn\'t find single sign-on for %s. Sign in another way.', 'editorialorbit' ), $domain );
	}

	/**
	 * `login_form` (6): the neutral button.
	 */
	public function button(): void {
		// One connection: its own "Sign in with {label}" button is the way in, no email step.
		if ( LoginScreen::is_emergency_form() || ! $this->routes_by_email() || 1 === count( $this->connections->active() ) ) {
			return;
		}
		printf(
			'<p class="eorb-sso__by-email"><a class="button button-secondary button-large" href="%1$s">%2$s</a></p>',
			esc_url( add_query_arg( 'action', 'eorb_sso_email', wp_login_url() ) ),
			esc_html__( 'Sign in with SSO', 'editorialorbit' )
		);
	}

	/**
	 * `login_form_eorb_sso_email`: the email step.
	 */
	public function handle(): void {
		$active = $this->connections->active();
		if ( array() === $active ) {
			wp_safe_redirect( wp_login_url() );
			exit;
		}
		if ( 1 === count( $active ) ) {
			wp_safe_redirect( SignInFinisher::start_url( $active[0] ) );
			exit;
		}

		$error = '';
		$email = '';
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' ) ) {
			check_admin_referer( 'eorb_sso_email' );
			$email = isset( $_POST['eorb_email'] ) ? sanitize_email( wp_unslash( $_POST['eorb_email'] ) ) : '';
			$ip    = SsoLog::ip();
			if ( ! $this->limiter->attempt( 'sso_email_ip', '' !== $ip ? $ip : 'unknown' ) ) {
				$error = __( 'Too many tries. Wait 15 minutes.', 'editorialorbit' );
			} else {
				$connection = '' === $email ? null : $this->connection_for( $email );
				if ( null !== $connection ) {
					wp_safe_redirect( add_query_arg( 'login_hint', rawurlencode( $email ), SignInFinisher::start_url( $connection ) ) );
					exit;
				}
				$error = self::no_match_message( $email );
			}
		}

		login_header( __( 'Sign in with SSO', 'editorialorbit' ), '', null );
		if ( '' !== $error ) {
			echo '<div id="login_error" class="notice notice-error" role="alert"><p>' . esc_html( $error ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( add_query_arg( 'action', 'eorb_sso_email', wp_login_url() ) ) . '">';
		wp_nonce_field( 'eorb_sso_email' );
		echo '<p><label for="eorb_email">' . esc_html__( 'Work email', 'editorialorbit' ) . '</label><input type="email" name="eorb_email" id="eorb_email" class="input" autocomplete="email" required value="' . esc_attr( $email ) . '" /></p>';
		echo '<p class="submit"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Continue', 'editorialorbit' ) . '</button></p>';
		echo '</form>';
		echo '<p id="nav"><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Back', 'editorialorbit' ) . '</a></p>';
		login_footer( 'eorb_email' );
		exit;
	}
}
