<?php
/**
 * Where people land after signing in (auth.md §2, EO-AUTH-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use Closure;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `redirect_to` when it's on this site (`wp_validate_redirect`), otherwise WordPress's own
 * landing page (R1002). Only people who review but can't write posts (the Approver role), whom
 * WordPress would send to their profile, land on Home. An administrator can choose a landing
 * page per role in Focused admin (priority 30, EO-ADM-005).
 * Someone already signed in who opens wp-login.php without an action goes straight there.
 */
final class LoginRedirect {

	/**
	 * Whether Home can open (the `plan` module is on).
	 *
	 * @var Closure(): bool
	 */
	private Closure $home_available;

	/**
	 * Build the redirect.
	 *
	 * @param Closure|null $home_available Whether the Home screen is available.
	 * @phpstan-param (Closure(): bool)|null $home_available
	 */
	public function __construct( ?Closure $home_available = null ) {
		$this->home_available = $home_available ?? static fn(): bool => true;
	}

	/**
	 * Hook sign-in.
	 */
	public function register(): void {
		add_filter( 'login_redirect', array( $this, 'redirect' ), 20, 3 );
		add_action( 'login_init', array( $this, 'redirect_signed_in' ) );
	}

	/**
	 * `login_redirect`: a safe requested target, else the landing page.
	 *
	 * @param mixed $redirect_to Core's target.
	 * @param mixed $requested   What the request asked for.
	 * @param mixed $user        The result of signing in.
	 * @return mixed
	 */
	public function redirect( $redirect_to, $requested = '', $user = null ) {
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return $redirect_to;
		}

		$requested = is_string( $requested ) ? trim( $requested ) : '';

		if ( '' !== $requested && ! self::is_default_target( $requested ) ) {
			$safe = wp_validate_redirect( $requested, '' );
			if ( '' !== $safe ) {
				return $safe;
			}
		}

		return $this->landing( $user ) ?? $redirect_to;
	}

	/**
	 * `login_init`: someone already signed in who opens the sign-in page goes to their landing
	 * page. Re-authentication, the session-expired window and sign-out keep core's behaviour.
	 */
	public function redirect_signed_in(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing checks.
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' )
			|| 'login' !== LoginScreen::action()
			|| ! empty( $_REQUEST['reauth'] )
			|| ! empty( $_REQUEST['interim-login'] )
			|| ! empty( $_REQUEST['customize-login'] )
			|| ! empty( $_GET['loggedout'] )
			|| ! is_user_logged_in()
		) {
			return;
		}

		$requested = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$target = $this->redirect( admin_url(), $requested, wp_get_current_user() );

		wp_safe_redirect( is_string( $target ) && '' !== $target ? $target : admin_url() );
		$this->stop();
	}

	/**
	 * The landing page of a user, or null for core's default.
	 *
	 * @param WP_User $user The user.
	 */
	public function landing( WP_User $user ): ?string {
		if ( ! ( $this->home_available )() || ! user_can( $user, 'eorb_view_plan' ) || user_can( $user, 'edit_posts' ) ) {
			return null;
		}

		return admin_url( 'admin.php?page=eorb-home' );
	}

	/**
	 * Whether a requested target is core's default (the form posts `admin_url()` when nothing
	 * was asked for), which means "no target".
	 *
	 * @param string $requested Requested target.
	 */
	private static function is_default_target( string $requested ): bool {
		$admin = admin_url();

		return in_array( $requested, array( $admin, untrailingslashit( $admin ), 'wp-admin/', 'wp-admin' ), true );
	}

	/**
	 * End the request after a redirect.
	 *
	 * @codeCoverageIgnore
	 */
	private function stop(): void {
		exit;
	}
}
