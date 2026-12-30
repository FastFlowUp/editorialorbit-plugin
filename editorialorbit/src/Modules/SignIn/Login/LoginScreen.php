<?php
/**
 * The page frame of wp-login.php: site icon, site name, body classes and the browser title
 * (auth.md §2, EO-AUTH-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;

defined( 'ABSPATH' ) || exit;

/**
 * Core's form, field names and actions stay as they are (ADR-023); this only changes what
 * the hooks allow. When another plugin styles the login page, the header and body classes are
 * left alone too. The page never shows EditorialOrbit's name, mark or links (Guideline 10, R1002).
 */
final class LoginScreen {

	/**
	 * Conflict detection.
	 *
	 * @var ConflictDetector
	 */
	private ConflictDetector $conflicts;

	/**
	 * Lockout state, for the locked-out card.
	 *
	 * @var Lockout
	 */
	private Lockout $lockout;

	/**
	 * Build the screen.
	 *
	 * @param ConflictDetector $conflicts Conflict detection.
	 * @param Lockout          $lockout   Lockout state.
	 */
	public function __construct( ConflictDetector $conflicts, Lockout $lockout ) {
		$this->conflicts = $conflicts;
		$this->lockout   = $lockout;
	}

	/**
	 * Hook wp-login.php.
	 */
	public function register(): void {
		add_filter( 'login_headerurl', array( $this, 'header_url' ) );
		add_filter( 'login_headertext', array( $this, 'header_text' ) );
		add_filter( 'login_body_class', array( $this, 'body_class' ), 10, 2 );
		add_filter( 'login_title', array( $this, 'title' ), 10, 2 );
	}

	/**
	 * The header links to the site's home page.
	 *
	 * @param mixed $url Core's URL (wordpress.org).
	 * @return mixed
	 */
	public function header_url( $url ) {
		if ( $this->conflicts->styles_login() ) {
			return $url;
		}

		return home_url( '/' );
	}

	/**
	 * The site icon, when the site has one, and the site name.
	 *
	 * @param mixed $text Core's text ("Powered by WordPress").
	 * @return mixed
	 */
	public function header_text( $text ) {
		if ( $this->conflicts->styles_login() ) {
			return $text;
		}

		$icon = has_site_icon() ? sprintf( '<span class="eo-login__mark"><img src="%s" width="30" height="30" alt="" /></span>', esc_url( get_site_icon_url( 64 ) ) ) : '';

		return $icon . '<span class="eo-login__site">' . esc_html( self::site_name() ) . '</span>';
	}

	/**
	 * `eo-root` (so the design tokens apply), `eo-login`, `eo-login--{action}` and state classes.
	 *
	 * @param mixed $classes Body classes.
	 * @param mixed $action  The wp-login.php action.
	 * @return mixed
	 */
	public function body_class( $classes, $action = 'login' ) {
		if ( ! is_array( $classes ) || $this->conflicts->styles_login() ) {
			return $classes;
		}

		$action = is_string( $action ) && '' !== $action ? $action : 'login';

		$classes[] = 'eo-root';
		$classes[] = 'eo-login';
		$classes[] = 'eo-login--' . sanitize_html_class( $action );

		if ( 'login' === $action && null !== $this->lockout->current_lock() ) {
			$classes[] = 'eo-login--locked';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag set by core's sign-out redirect.
		if ( 'login' === $action && ! empty( $_GET['loggedout'] ) ) {
			$classes[] = 'eo-login--signed-out';
		}

		return $classes;
	}

	/**
	 * The browser tab title.
	 *
	 * @param mixed $login_title Core's title.
	 * @param mixed $title       The screen name.
	 * @return mixed
	 */
	public function title( $login_title, $title = '' ) {
		unset( $title );

		switch ( self::action() ) {
			case 'login':
				/* translators: %s: site name. */
				return esc_html( sprintf( __( 'Sign in to %s', 'editorialorbit' ), self::site_name() ) );
			case 'lostpassword':
			case 'retrievepassword':
			case 'rp':
			case 'resetpass':
				return esc_html__( 'Reset your password', 'editorialorbit' );
			case 'eorb_invite':
				/* translators: %s: site name. */
				return esc_html( sprintf( __( 'Welcome to %s', 'editorialorbit' ), self::site_name() ) );
			default:
				return $login_title;
		}
	}

	/**
	 * The current wp-login.php action, as core reads it.
	 */
	public static function action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing value, compared against a fixed list.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';

		return '' === $action ? 'login' : $action;
	}

	/**
	 * The site name as people read it.
	 */
	public static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name', 'display' ), ENT_QUOTES );
	}
}
