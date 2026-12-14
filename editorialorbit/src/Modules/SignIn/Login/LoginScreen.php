<?php
/**
 * The page frame of wp-login.php: mark, site name, body classes and the browser title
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
 * the hooks allow. When another plugin styles the login page, the mark and body classes are
 * left alone too.
 */
final class LoginScreen {

	/**
	 * The EditorialOrbit mark (brand.md), drawn in ink.
	 */
	private const MARK_SVG = '<svg viewBox="0 0 32 32" width="30" height="30" fill="currentColor" aria-hidden="true" focusable="false"><path d="M26.07 14.04A10.5 10.5 0 1 1 19.33 7.04" fill="none" stroke="currentColor" stroke-width="2.5"/><circle cx="16" cy="17" r="3.5"/><circle cx="24.4" cy="8.9" r="3.1"/></svg>';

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
	 * Whether the logo heading is being buffered (WordPress before 6.7).
	 *
	 * @var bool
	 */
	private bool $buffering = false;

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
		add_action( 'login_header', array( $this, 'start_logo' ), PHP_INT_MAX );
		add_filter( 'login_message', array( $this, 'end_logo' ), PHP_INT_MIN );
	}

	/**
	 * `login_header`: start buffering the logo heading core prints next.
	 *
	 * WordPress 6.7 prints the logo as `<h1 role="presentation" class="wp-login-logo">`, so the
	 * page's one heading is ours ("Sign in to Lumen"). Before 6.7 it is a plain `<h1>`, which
	 * made two level-one headings (TC-AUTH-001c on WordPress 6.6, R262).
	 */
	public function start_logo(): void {
		if ( $this->buffering || $this->conflicts->styles_login() || version_compare( (string) get_bloginfo( 'version' ), '6.7-alpha', '>=' ) ) {
			return;
		}

		$this->buffering = ob_start();
	}

	/**
	 * `login_message` (core applies it right after the logo): print the buffered logo with the
	 * markup WordPress 6.7 uses.
	 *
	 * @param mixed $message Message above the form.
	 * @return mixed The same message.
	 */
	public function end_logo( $message ) {
		if ( ! $this->buffering ) {
			return $message;
		}

		$this->buffering = false;
		$html            = (string) ob_get_clean();
		$logo            = preg_replace( '/<h1>(\s*<a\b)/', '<h1 role="presentation" class="wp-login-logo">$1', $html, 1 );

		echo null === $logo ? $html : $logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's own markup, already escaped by wp-login.php.

		return $message;
	}

	/**
	 * The mark links to the site's home page.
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
	 * The mark (site icon, else the EditorialOrbit mark) and the site name.
	 *
	 * @param mixed $text Core's text ("Powered by WordPress").
	 * @return mixed
	 */
	public function header_text( $text ) {
		if ( $this->conflicts->styles_login() ) {
			return $text;
		}

		$mark = self::MARK_SVG;
		if ( has_site_icon() ) {
			$mark = sprintf( '<img src="%s" width="30" height="30" alt="" />', esc_url( get_site_icon_url( 64 ) ) );
		}

		return sprintf(
			'<span class="eo-login__mark">%1$s</span><span class="eo-login__site">%2$s</span>',
			$mark,
			esc_html( self::site_name() )
		);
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
