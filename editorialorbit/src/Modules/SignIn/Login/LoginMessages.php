<?php
/**
 * Words, heading and the one message box on wp-login.php (auth.md §2, EO-AUTH-002, EO-AUTH-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * - `gettext` swaps core's login words for the plain ones (R48), on wp-login.php only.
 * - `login_message` adds the card heading, the message from `eorb_auth_msg={code}&ref={ref}`
 *   and, when locked out, the Reset password button.
 * - `wp_login_errors` turns "unknown user" and "wrong password" into one answer with the
 *   reference code of the Activity log row (no account oracle), and shows the lockout.
 */
final class LoginMessages {

	/**
	 * Core error codes that mean "wrong details".
	 *
	 * @var list<string>
	 */
	public const BAD_CREDENTIAL_CODES = array( 'invalid_username', 'invalid_email', 'incorrect_password' );

	/**
	 * Lockout state.
	 *
	 * @var Lockout
	 */
	private Lockout $lockout;

	/**
	 * Activity log events (for the reference code).
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Whether this request answered "wrong details" (the password field then gets a hint).
	 *
	 * @var bool
	 */
	private bool $bad_credentials = false;

	/**
	 * Heading set by a step for this request, or null.
	 *
	 * @var array{title: string, lead: string, before: string}|null
	 */
	private static ?array $heading = null;

	/**
	 * Core string => replacement, built on first use.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $words = null;

	/**
	 * Build the messages.
	 *
	 * @param Lockout    $lockout Lockout state.
	 * @param AuthEvents $events  Activity log events.
	 */
	public function __construct( Lockout $lockout, AuthEvents $events ) {
		$this->lockout = $lockout;
		$this->events  = $events;
	}

	/**
	 * Hook wp-login.php. The word swaps are added only once wp-login.php starts (`login_init`).
	 */
	public function register(): void {
		add_action( 'login_init', array( $this, 'add_word_filters' ) );
		add_filter( 'login_message', array( $this, 'login_message' ) );
		add_filter( 'wp_login_errors', array( $this, 'login_errors' ), 10, 2 );
		add_filter( 'shake_error_codes', array( $this, 'no_shake' ) );
		add_action( 'login_form', array( $this, 'password_hint' ), 1 );
	}

	/**
	 * Add the `gettext` filters (wp-login.php only).
	 */
	public function add_word_filters(): void {
		add_filter( 'gettext', array( $this, 'gettext' ), 10, 3 );
		add_filter( 'gettext_with_context', array( $this, 'gettext_with_context' ), 10, 4 );
	}

	/**
	 * Plain words for core's login strings.
	 *
	 * @param mixed $translation Translated text.
	 * @param mixed $text        Original text.
	 * @param mixed $domain      Text domain.
	 * @return mixed
	 */
	public function gettext( $translation, $text = '', $domain = 'default' ) {
		if ( 'default' !== $domain || ! is_string( $text ) ) {
			return $translation;
		}

		$words = $this->words();

		return $words[ $text ] ?? $translation;
	}

	/**
	 * "← Back to {site}" instead of "← Go to {site}".
	 *
	 * @param mixed $translation Translated text.
	 * @param mixed $text        Original text.
	 * @param mixed $context     Context.
	 * @param mixed $domain      Text domain.
	 * @return mixed
	 */
	public function gettext_with_context( $translation, $text = '', $context = '', $domain = 'default' ) {
		if ( 'default' === $domain && 'site' === $context && '&larr; Go to %s' === $text ) {
			/* translators: %s: site name. */
			return _x( '&larr; Back to %s', 'site', 'editorialorbit' );
		}

		return $translation;
	}

	/**
	 * The card heading, the message from a redirect, and the locked-out actions.
	 *
	 * @param mixed $message Core's message for this screen.
	 * @return mixed
	 */
	public function login_message( $message ) {
		$message = is_string( $message ) ? $message : '';
		$action  = LoginScreen::action();
		$head    = self::heading( $action );

		$html = '<div class="eo-login__head">';
		if ( '' !== ( $head['before'] ?? '' ) ) {
			$html .= $head['before']; // Escaped by the step that set it.
		}
		if ( '' !== $head['title'] ) {
			$html .= '<h1 class="eo-login__title">' . esc_html( $head['title'] ) . '</h1>';
		}
		if ( '' !== $head['lead'] ) {
			$html .= '<p class="eo-login__lead">' . esc_html( $head['lead'] ) . '</p>';
		}
		$html .= '</div>';

		$html .= $message;

		if ( 'login' === $action && null !== $this->lockout->current_lock() ) {
			$html .= sprintf(
				'<div class="eo-login__after"><a class="eo-login__button eo-login__button--secondary" href="%1$s">%2$s</a></div>',
				esc_url( wp_lostpassword_url() ),
				esc_html__( 'Reset password', 'editorialorbit' )
			);
		}

		return $html;
	}

	/**
	 * One answer for unknown user and wrong password, the lockout message, empty fields and
	 * messages passed by other sign-in steps.
	 *
	 * @param mixed $errors      Errors and messages for the sign-in card.
	 * @param mixed $redirect_to Where the person goes after signing in.
	 * @return mixed
	 */
	public function login_errors( $errors, $redirect_to = '' ) {
		unset( $redirect_to );

		if ( ! $errors instanceof WP_Error ) {
			return $errors;
		}

		$lock = $this->lockout->current_lock();
		if ( null !== $lock ) {
			$out = new WP_Error();
			$out->add(
				Lockout::ERROR_CODE,
				self::banner( Lockout::message( $this->lockout->minutes_left( $lock ) ), $this->reference() )
			);

			return $out;
		}

		$codes = $errors->get_error_codes();
		$out   = new WP_Error();
		$bad   = false;

		foreach ( $codes as $code ) {
			if ( in_array( $code, self::BAD_CREDENTIAL_CODES, true ) ) {
				$bad = true;
				continue;
			}

			$data = $errors->get_error_data( $code );
			foreach ( $errors->get_error_messages( $code ) as $text ) {
				if ( 'empty_username' === $code ) {
					$text = esc_html__( 'Enter your email or username', 'editorialorbit' );
				} elseif ( 'empty_password' === $code ) {
					$text = esc_html__( 'Enter your password', 'editorialorbit' );
				}
				$out->add( $code, $text, $data );
			}
		}

		if ( $bad ) {
			$this->bad_credentials = true;

			// Kept as `incorrect_password` so core keeps the email filled and moves focus to the password.
			$out->add(
				'incorrect_password',
				self::banner( __( 'That email and password don\'t match. Try again or reset your password.', 'editorialorbit' ), $this->reference() )
			);
		}

		$redirect = $this->redirect_message();
		if ( null !== $redirect ) {
			$out->add( 'eorb_auth_msg', $redirect['html'], 'info' === $redirect['tone'] ? 'message' : null );
		}

		return $out;
	}

	/**
	 * `login_form` (core prints it right after the password field): "Enter your password again"
	 * under the cleared password after wrong details (SCR-AUTH-01 Error). login.js links it to
	 * the field with `aria-describedby`.
	 */
	public function password_hint(): void {
		if ( ! $this->bad_credentials || 'login' !== LoginScreen::action() ) {
			return;
		}

		printf(
			'<span class="eo-login__field-error" id="user_pass-eo-error">%s</span>',
			esc_html__( 'Enter your password again', 'editorialorbit' )
		);
	}

	/**
	 * No shaking card: the message says what happened.
	 *
	 * @param mixed $codes Error codes that shake the form.
	 * @return mixed
	 */
	public function no_shake( $codes ) {
		return is_array( $codes ) ? array() : $codes;
	}

	/**
	 * Heading and lead of the card for an action.
	 *
	 * @param string $action The wp-login.php action.
	 * @return array{title: string, lead: string, before?: string}
	 */
	public static function heading( string $action ): array {
		if ( null !== self::$heading ) {
			return self::$heading;
		}

		if ( in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) ) {
			return array(
				'title' => __( 'Reset your password', 'editorialorbit' ),
				'lead'  => __( 'Enter your email or username and we\'ll email you a link to choose a new password.', 'editorialorbit' ),
			);
		}

		if ( in_array( $action, array( 'rp', 'resetpass' ), true ) ) {
			// ResetFlow sets "for {email}" once it knows who the link is for.
			return array(
				'title' => __( 'Choose a new password', 'editorialorbit' ),
				'lead'  => '',
			);
		}

		if ( 'login' !== $action ) {
			return array(
				'title' => '',
				'lead'  => '',
			);
		}

		/**
		 * Filters the ways to sign in shown on the card (auth.md §14). Core shows `password` only.
		 *
		 * @param array<int, string> $methods Method keys in display order.
		 */
		$methods = apply_filters( 'eorb_auth_methods', array( 'password' ) );

		return array(
			/* translators: %s: site name. */
			'title' => sprintf( __( 'Sign in to %s', 'editorialorbit' ), LoginScreen::site_name() ),
			'lead'  => is_array( $methods ) && count( $methods ) > 1 ? __( 'Welcome back. Choose how to sign in.', 'editorialorbit' ) : '',
		);
	}

	/**
	 * Set the card heading for this request (a step that prints its own page: the reset pages,
	 * the invite). Null goes back to the heading of the action.
	 *
	 * @param string|null $title  Heading, or null.
	 * @param string      $lead   Line under it.
	 * @param string      $before HTML above the heading, already escaped (the invite's "… invited you").
	 */
	public static function set_heading( ?string $title, string $lead = '', string $before = '' ): void {
		self::$heading = null === $title ? null : array(
			'title'  => $title,
			'lead'   => $lead,
			'before' => $before,
		);
	}

	/**
	 * Message box HTML: the first sentence in bold, then the rest, then the reference code.
	 *
	 * @param string      $message   Plain text.
	 * @param string|null $reference Reference code, or null.
	 */
	public static function banner( string $message, ?string $reference ): string {
		$split = strpos( $message, '. ' );
		if ( false === $split ) {
			$html = esc_html( $message );
		} else {
			$html = '<strong>' . esc_html( substr( $message, 0, $split + 1 ) ) . '</strong> ' . esc_html( substr( $message, $split + 2 ) );
		}

		if ( null !== $reference && AuthEvents::is_reference( $reference ) ) {
			$html .= sprintf(
				'<span class="eo-login__ref"><span class="eo-login__ref-label">%1$s</span> <code class="eo-login__ref-code">%2$s</code></span>',
				esc_html__( 'Details for support', 'editorialorbit' ),
				esc_html( $reference )
			);
		}

		return $html;
	}

	/**
	 * Reference code of the event written for this attempt, or null.
	 */
	private function reference(): ?string {
		return $this->events->last_reference();
	}

	/**
	 * A message passed by another sign-in step (`?eorb_auth_msg={code}&ref={ref}`). Only fixed
	 * codes are read; nothing from the address is shown except a valid reference code.
	 *
	 * @return array{html: string, tone: string}|null
	 */
	private function redirect_message(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: a fixed code and a validated reference.
		if ( ! isset( $_GET['eorb_auth_msg'] ) || ! is_string( $_GET['eorb_auth_msg'] ) ) {
			return null;
		}

		$code      = sanitize_key( wp_unslash( $_GET['eorb_auth_msg'] ) );
		$reference = isset( $_GET['ref'] ) && is_string( $_GET['ref'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['ref'] ) ) ) : '';
		$provider  = isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$providers = array(
			'google'    => 'Google',
			'microsoft' => 'Microsoft',
		);
		$name      = $providers[ $provider ] ?? '';
		$reference = AuthEvents::is_reference( $reference ) ? $reference : null;
		$details   = self::failure_details( $reference );

		switch ( $code ) {
			case 'bad_credentials':
				$text = __( 'That email and password don\'t match. Try again or reset your password.', 'editorialorbit' );
				break;
			case 'locked_out':
			case 'rate_limited':
				$text = __( 'Too many attempts. Try again later, or reset your password.', 'editorialorbit' );
				break;
			case 'method_off':
				$text = __( 'This site doesn\'t use passwords. Choose another way to sign in.', 'editorialorbit' );
				break;
			case 'state_mismatch':
			case 'provider_error':
				$text = '' === $name
					? __( 'We couldn\'t sign you in. Try again, and if it keeps happening, send your administrator the code below.', 'editorialorbit' )
					/* translators: %s: Google or Microsoft. */
					: sprintf( __( 'We couldn\'t sign you in with %s. Try again, and if it keeps happening, send your administrator the code below.', 'editorialorbit' ), $name );
				break;
			case 'email_not_verified':
				if ( '' === $name ) {
					return null;
				}
				$text = 'microsoft' === $provider && '' !== $details['domain']
					/* translators: %s: email domain. */
					? sprintf( __( 'Your Microsoft account\'s email address isn\'t verified for %s. Ask an administrator to link it.', 'editorialorbit' ), $details['domain'] )
					/* translators: %s: Google or Microsoft. */
					: sprintf( __( 'Your %s email address isn\'t verified.', 'editorialorbit' ), $name );
				break;
			case 'email_in_use':
				if ( '' === $name ) {
					return null;
				}
				/* translators: %s: Google or Microsoft. */
				$text = sprintf( __( 'Sign in with your password first, then add %s in your profile.', 'editorialorbit' ), $name );
				break;
			case 'domain_not_allowed':
				$domain = '' === $details['domain'] ? __( 'that domain', 'editorialorbit' ) : $details['domain'];
				/* translators: %s: email domain, e.g. "gmail.com". */
				$text = sprintf( __( 'This site doesn\'t accept sign-ins from %s. Use your work account.', 'editorialorbit' ), $domain );
				break;
			case 'no_account':
				$text = '' === $details['email']
					/* translators: %s: site name. */
					? sprintf( __( 'There\'s no account for you on %s. Ask an administrator to invite you.', 'editorialorbit' ), LoginScreen::site_name() )
					/* translators: 1: email address, 2: site name. */
					: sprintf( __( 'There\'s no account for %1$s on %2$s. Ask an administrator to invite you.', 'editorialorbit' ), $details['email'], LoginScreen::site_name() );
				break;
			case 'consent_required':
				/* translators: %s: site name. */
				$text = sprintf( __( 'Your organisation needs to approve sign-in to %s. Send this to your IT team.', 'editorialorbit' ), LoginScreen::site_name() );
				$html = self::banner( $text, $reference );
				if ( '' !== $details['consent_url'] ) {
					$html .= sprintf( '<span class="eo-login__consent"><a href="%1$s" rel="noopener">%2$s</a></span>', esc_url( $details['consent_url'] ), esc_html__( 'Approval link for your IT team', 'editorialorbit' ) );
				}

				return array(
					'html' => $html,
					'tone' => 'error',
				);
			case 'not_in_org':
				$text = __( 'Your account isn\'t in the allowed organisation.', 'editorialorbit' );
				break;
			case 'admin_needs_own_app':
				/* translators: %s: Google or Microsoft. */
				$text = sprintf( __( 'Administrators can\'t sign in with %s until this site has its own app for it. Use your password.', 'editorialorbit' ), '' === $name ? 'Google' : $name );
				break;
			case 'linked_elsewhere':
				if ( '' === $name ) {
					return null;
				}
				/* translators: %s: Google or Microsoft. */
				$text = sprintf( __( 'This %s account is already linked to someone else on this site.', 'editorialorbit' ), $name );
				break;
			case 'invite_mismatch':
				if ( '' === $name ) {
					return null;
				}
				$text = '' === $details['invited']
					/* translators: %s: Google or Microsoft. */
					? sprintf( __( 'Use the %s account with the invited email address.', 'editorialorbit' ), $name )
					/* translators: 1: Google or Microsoft, 2: email address. */
					: sprintf( __( 'Use the %1$s account for %2$s, the address you were invited with.', 'editorialorbit' ), $name, $details['invited'] );
				break;
			case 'two_step_expired':
				$text = __( 'This took too long. Sign in again.', 'editorialorbit' );
				break;
			case 'two_step_too_many':
				$text = __( 'Too many wrong codes. Sign in again.', 'editorialorbit' );
				break;
			case 'cancelled':
				if ( '' === $name ) {
					return null;
				}

				return array(
					/* translators: %s: Google or Microsoft. */
					'html' => esc_html( sprintf( __( '%s sign-in was cancelled.', 'editorialorbit' ), $name ) ),
					'tone' => 'info',
				);
			default:
				return null;
		}

		return array(
			'html' => self::banner( $text, $reference ),
			'tone' => 'error',
		);
	}

	/**
	 * Details a sign-in step kept for its message (domain, email, consent address), read only by a
	 * valid reference code (never from the address bar).
	 *
	 * @param string|null $reference Reference code.
	 * @return array{domain: string, email: string, consent_url: string, invited: string}
	 */
	private static function failure_details( ?string $reference ): array {
		$details = null === $reference ? false : get_transient( 'eorb_auth_fail_' . strtolower( $reference ) );
		$details = is_array( $details ) ? $details : array();
		$read    = static fn( string $field ): string => isset( $details[ $field ] ) && is_string( $details[ $field ] ) ? $details[ $field ] : '';

		return array(
			'domain'      => $read( 'domain' ),
			'email'       => $read( 'email' ),
			'consent_url' => $read( 'consent_url' ),
			'invited'     => $read( 'invited' ),
		);
	}

	/**
	 * Core string => plain word (R48, auth.md §2).
	 *
	 * @return array<string, string>
	 */
	private function words(): array {
		if ( null === $this->words ) {
			$this->words = array(
				'Username or Email Address' => __( 'Email or username', 'editorialorbit' ),
				'Remember Me'               => __( 'Keep me signed in', 'editorialorbit' ),
				'Lost your password?'       => __( 'Forgot password?', 'editorialorbit' ),
				'Log In'                    => __( 'Sign in', 'editorialorbit' ),
				'You are now logged out.'   => __( 'You\'ve signed out.', 'editorialorbit' ),
			);
		}

		return $this->words;
	}
}
