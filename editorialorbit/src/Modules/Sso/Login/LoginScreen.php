<?php
/**
 * The SSO buttons, messages and Require SSO state on wp-login.php (SCR-SSO-03, EO-SSO-010),
 * and `eorb_sso=start` from the Instances menu (EO-SSO-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\SsoSettings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Buttons print on `login_form` (priority 5) in `position` order, above the password form with
 * "or use your password"; with Require SSO on the password fields, Remember me and Lost your
 * password are hidden (except on the emergency form). With one connection, Require SSO on and
 * a `redirect_to` or `reauth` (an expired session), sign-in starts straight away (EO-SSO-009).
 */
class LoginScreen {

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
	 * Build.
	 *
	 * @param SsoSettings        $settings    Settings.
	 * @param ConnectionResolver $connections Connections.
	 */
	public function __construct( SsoSettings $settings, ConnectionResolver $connections ) {
		$this->settings    = $settings;
		$this->connections = $connections;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'login_init', array( $this, 'maybe_start' ), 5 );
		add_action( 'login_form', array( $this, 'buttons' ), 5 );
		add_filter( 'login_message', array( $this, 'message' ), 20 );
		add_filter( 'wp_login_errors', array( $this, 'errors' ), 20 );
		add_action( 'login_enqueue_scripts', array( $this, 'styles' ), 20 );
		add_filter( 'login_body_class', array( $this, 'body_class' ), 20 );
		add_filter( 'eorb_instance_link', array( $this, 'instance_link' ), 10, 2 );
	}

	/**
	 * Whether this request is the emergency form.
	 */
	public static function is_emergency_form(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch only.
		return isset( $_GET['eorb_emergency'] ) && '1' === $_GET['eorb_emergency'];
	}

	/**
	 * Whether the password form is hidden on this request.
	 */
	public function password_hidden(): bool {
		return $this->settings->require_sso() && ! self::is_emergency_form() && array() !== $this->connections->active();
	}

	/**
	 * `login_init`: `eorb_sso=start` (EO-SSO-018) and the automatic start after an expired
	 * session with Require SSO on (EO-SSO-009). Ignored when no connection matches.
	 */
	public function maybe_start(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- plain GET links.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';
		if ( 'login' !== $action || 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' ) || self::is_emergency_form() ) {
			return;
		}
		$query = array();
		foreach ( array( 'eorb_sso', 'reauth', 'redirect_to', 'eorb_sso_error', 'loggedout', 'eorb_sso_email' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$query[ $key ] = 'redirect_to' === $key ? esc_url_raw( wp_unslash( $_GET[ $key ] ) ) : sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$url = $this->start_redirect( $query );
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Where wp-login.php sends this request instead of showing the form, or null to show it.
	 *
	 * @param array<string, string> $query The request's `eorb_sso`, `reauth`, `redirect_to`,
	 *                                     `eorb_sso_error`, `loggedout` and `eorb_sso_email`.
	 */
	public function start_redirect( array $query ): ?string {
		$start  = 'start' === ( $query['eorb_sso'] ?? '' );
		$reauth = isset( $query['reauth'] ) || isset( $query['redirect_to'] );
		$target = wp_validate_redirect( (string) ( $query['redirect_to'] ?? '' ), '' );
		if ( isset( $query['eorb_sso_error'] ) || isset( $query['loggedout'] ) || isset( $query['eorb_sso_email'] ) ) {
			return null;
		}
		if ( is_user_logged_in() ) {
			// On a network the sign-in is shared: someone who already works here goes straight
			// on; someone signed in elsewhere on the network but not yet on this site gets a
			// quiet sign-in below, so this site's rules add them (EO-SSO-017, EO-SSO-018).
			if ( ! $start ) {
				return null;
			}
			if ( ! is_multisite() || is_user_member_of_blog() || is_super_admin() ) {
				return '' !== $target ? $target : admin_url();
			}
		}
		$active = $this->connections->active();
		if ( 1 !== count( $active ) ) {
			return null;
		}
		if ( $start ) {
			// The Instances link carries no token, so this site can't know which provider the
			// person came from: it asks its own provider for a sign-in without a prompt, and
			// the normal login screen shows when that provider would have to ask (EO-SSO-018).
			return SignInFinisher::start_url( $active[0], $target, true );
		}
		if ( $reauth && $this->settings->require_sso() ) {
			return SignInFinisher::start_url( $active[0], $target );
		}

		return null;
	}

	/**
	 * `login_form` (5): the buttons and the divider.
	 */
	public function buttons(): void {
		if ( self::is_emergency_form() ) {
			return;
		}
		$active = $this->connections->active();
		if ( array() === $active ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carried into the start link.
		$target = isset( $_REQUEST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), '' ) : '';
		echo '<div class="eorb-sso" data-eorb-sso>';
		foreach ( $active as $connection ) {
			printf(
				'<a class="button button-primary button-large eorb-sso__button" href="%1$s" data-loading="%3$s"><svg class="eorb-sso__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="7" cy="13" r="3.5"/><path d="M9.5 10.5 16.5 3.5M13.5 6.5l2 2"/></svg> %2$s</a>',
				esc_url( SignInFinisher::start_url( $connection, $target ) ),
				esc_html( $connection->button_label() ),
				/* translators: %s: sign-in provider name. */
				esc_attr( sprintf( __( 'Opening %s…', 'editorialorbit' ), $connection->name() ) )
			);
		}
		if ( ! $this->password_hidden() ) {
			echo '<p class="eorb-sso__divider"><span>' . esc_html__( 'or use your password', 'editorialorbit' ) . '</span></p>';
		}
		echo '</div>';
	}

	/**
	 * `login_message`: the Require SSO note and the SSO error with its reference.
	 *
	 * @param string $message Message HTML.
	 */
	public function message( $message ): string {
		$message = (string) $message;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$ref = isset( $_GET['eorb_sso_error'] ) ? sanitize_text_field( wp_unslash( $_GET['eorb_sso_error'] ) ) : '';
		if ( '' !== $ref ) {
			$reason   = LoginErrors::reason_for( $ref ) ?? 'idp_error';
			$label    = $this->first_label();
			$message .= sprintf(
				'<div id="login_error" class="notice notice-error eorb-sso__error" role="alert"><p>%1$s</p><details class="eorb-sso__ref"><summary>%2$s</summary><code>%3$s</code> <button type="button" class="button-link" aria-label="%4$s" onclick="navigator.clipboard&&navigator.clipboard.writeText(\'%3$s\')">%5$s</button></details></div>',
				esc_html( LoginErrors::message( $reason, $label ) ),
				esc_html__( 'Details for support', 'editorialorbit' ),
				esc_html( $ref ),
				esc_attr__( 'Copy support code', 'editorialorbit' ),
				esc_html__( 'Copy', 'editorialorbit' )
			);
		}
		if ( $this->password_hidden() ) {
			$message .= '<p class="message eorb-sso__required">' . esc_html__( 'Your company manages sign-in for this site.', 'editorialorbit' ) . '</p>';
		}

		return $message;
	}

	/**
	 * `wp_login_errors`: core's "You are now logged out" reads "You've signed out." here.
	 *
	 * @param mixed $errors Errors.
	 * @return mixed
	 */
	public function errors( $errors ) {
		if ( $errors instanceof WP_Error && in_array( 'loggedout', $errors->get_error_codes(), true ) && array() !== $this->connections->active() ) {
			$errors->remove( 'loggedout' );
			$errors->add( 'loggedout', esc_html__( 'You\'ve signed out.', 'editorialorbit' ), 'message' );
		}

		return $errors;
	}

	/**
	 * `login_enqueue_scripts`: button layout and the Require SSO state. The buttons are
	 * `.button-primary`, so the Branding button colour (EO-ADM-006) applies to them as is.
	 */
	public function styles(): void {
		if ( array() === $this->connections->active() ) {
			return;
		}
		$css = '.eorb-sso{margin:0 0 16px}.eorb-sso__button{display:flex!important;align-items:center;justify-content:center;gap:8px;width:100%;margin:0 0 8px!important;text-align:center;float:none!important}.eorb-sso__icon{flex:none}.eorb-sso__button.is-busy{opacity:.7;pointer-events:none}.eorb-sso__divider{display:flex;align-items:center;gap:8px;margin:12px 0;color:#50575e;font-size:13px}.eorb-sso__divider:before,.eorb-sso__divider:after{content:"";flex:1;border-top:1px solid #dcdcde}.eorb-sso__ref{margin-top:8px;font-size:12px}.eorb-sso-on #wp-submit{background:#f6f7f7!important;color:#2271b1!important;border-color:#2271b1!important}';
		if ( $this->password_hidden() ) {
			$css .= '.eorb-sso-required #loginform>p,.eorb-sso-required #loginform .user-pass-wrap,.eorb-sso-required #loginform .forgetmenot,.eorb-sso-required #loginform .submit,.eorb-sso-required #nav{display:none!important}';
		}
		wp_register_style( 'editorialorbit-sso-login', false, array(), EORB_VERSION );
		wp_enqueue_style( 'editorialorbit-sso-login' );
		wp_add_inline_style( 'editorialorbit-sso-login', $css );

		// "Opening {provider}…" while the browser leaves for the provider.
		wp_register_script( 'editorialorbit-sso-login', false, array(), EORB_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'editorialorbit-sso-login' );
		wp_add_inline_script( 'editorialorbit-sso-login', 'document.querySelectorAll("[data-eorb-sso] a").forEach(function(a){a.addEventListener("click",function(){if(a.getAttribute("aria-busy")){return;}a.setAttribute("aria-busy","true");a.classList.add("is-busy");a.textContent=a.getAttribute("data-loading");});});' );
	}

	/**
	 * `login_body_class`.
	 *
	 * @param array<int, string> $classes Classes.
	 * @return array<int, string>
	 */
	public function body_class( $classes ): array {
		$classes = (array) $classes;
		if ( array() !== $this->connections->active() && ! self::is_emergency_form() ) {
			$classes[] = 'eorb-sso-on';
			if ( $this->password_hidden() ) {
				$classes[] = 'eorb-sso-required';
			}
		}

		return $classes;
	}

	/**
	 * `eorb_instance_link`: when I signed in through SSO here, other instances' links start
	 * sign-in on their side (`{address}/wp-login.php?eorb_sso=start&redirect_to=…`). No token,
	 * session or user ID goes into the link (TC-SSO-018e).
	 *
	 * @param string $url     Plain link to the instance's Home.
	 * @param string $address The instance's address.
	 */
	public function instance_link( $url, $address = '' ): string {
		$url     = (string) $url;
		$session = SessionPolicy::current();
		if ( null === $session || ! empty( $session['emergency'] ) || '' === (string) $address ) {
			return $url;
		}

		return add_query_arg(
			array(
				'eorb_sso'    => 'start',
				'redirect_to' => rawurlencode( $url ),
			),
			untrailingslashit( (string) $address ) . '/wp-login.php'
		);
	}

	/**
	 * The first active connection's button words.
	 */
	private function first_label(): string {
		$active = $this->connections->active();

		return array() === $active ? '' : $active[0]->button_label();
	}
}
