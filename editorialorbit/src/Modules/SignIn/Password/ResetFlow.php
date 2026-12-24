<?php
/**
 * Forgot and reset password on wp-login.php (SCR-AUTH-03; EO-AUTH-003, EO-AUTH-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Password;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\ClientIp;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Login\LoginScreen;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Core's lost-password and reset actions, kept (ADR-023) and changed through hooks:
 *
 * - **Forgot** (`?action=lostpassword`): every input gets the same "If there's an account for…"
 *   page with status 200, whether or not the account exists, was rate-limited (3 per account and
 *   10 per IP address an hour, `auth.rate_limited`) or may not use a password. The email is the
 *   EditorialOrbit one ("Reset your {site} password", **Choose a new password**) and the link works
 *   for 1 hour. Where PHP-FPM can end the response first, the email is sent after it, so the time
 *   taken doesn't tell either. An IP address locked for every sign-in action sees the lockout.
 * - **Reset** (`?action=rp`): "Choose a new password for {email}", a strength meter in words, Weak
 *   (zxcvbn below 3, re-checked here) refused, then every session ends, remembered devices are
 *   forgotten, the person is signed in through the normal `authenticate` chain (two-step still
 *   asks, Pro) and lands on Home; a "password was changed" email is sent and `auth.password_reset`
 *   is logged.
 * - An expired, used or wrong link shows "This link has expired or was already used." with
 *   **Email me a new link**, and nothing about the account.
 */
final class ResetFlow {

	/**
	 * How long a reset link works (seconds).
	 */
	public const EXPIRY = HOUR_IN_SECONDS;

	/**
	 * Core errors that only say "no such account" or "the email failed": answered like a success.
	 *
	 * @var list<string>
	 */
	private const SILENT_CODES = array( 'invalid_email', 'invalidcombo', 'invalid_username', 'retrieve_password_email_failure' );

	/**
	 * Error code of a refused weak password.
	 */
	public const WEAK_CODE = 'eorb_password_weak';

	/**
	 * Counters.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Lockout state.
	 *
	 * @var Lockout
	 */
	private Lockout $lockout;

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
	 * Whether this request's reset email must not be sent (limit, policy).
	 *
	 * @var bool
	 */
	private bool $suppress = false;

	/**
	 * Whether core runs `retrieve_password()` a second time to show another plugin's error.
	 *
	 * @var bool
	 */
	private bool $replaying = false;

	/**
	 * Whether this request refused a weak password (shown under the field).
	 *
	 * @var bool
	 */
	private bool $weak = false;

	/**
	 * Emails to send after the response ends (PHP-FPM only).
	 *
	 * @var list<array{to: string, subject: string, message: string, headers: list<string>}>
	 */
	private array $deferred = array();

	/**
	 * Build the flow.
	 *
	 * @param RateLimiter  $limiter  Counters.
	 * @param Lockout      $lockout  Lockout state.
	 * @param AuthSettings $settings Settings.
	 * @param AuthEvents   $events   Activity log events.
	 */
	public function __construct( RateLimiter $limiter, Lockout $lockout, AuthSettings $settings, AuthEvents $events ) {
		$this->limiter  = $limiter;
		$this->lockout  = $lockout;
		$this->settings = $settings;
		$this->events   = $events;
	}

	/**
	 * Hook wp-login.php and core's reset functions.
	 */
	public function register(): void {
		add_action( 'login_form_lostpassword', array( $this, 'lost_password_page' ) );
		add_action( 'login_form_retrievepassword', array( $this, 'lost_password_page' ) );
		add_action( 'lostpassword_post', array( $this, 'lostpassword_post' ), 10, 2 );
		add_filter( 'send_retrieve_password_email', array( $this, 'send_email' ), 10, 3 );
		add_filter( 'password_reset_expiration', array( $this, 'expiration' ) );
		add_action( 'validate_password_reset', array( $this, 'validate_password_reset' ), 10, 2 );
		add_action( 'after_password_reset', array( $this, 'after_password_reset' ), 10, 2 );
		add_action( 'resetpass_form', array( $this, 'weak_hint' ) );
		add_filter( 'login_message', array( $this, 'drop_core_message' ), 5 );
		add_filter( 'wp_login_errors', array( $this, 'login_errors' ), 20 );
		add_filter( 'login_body_class', array( $this, 'body_class' ), 20, 2 );
		add_filter( 'password_hint', array( $this, 'password_hint' ) );
		add_action( 'login_init', array( $this, 'add_word_filters' ) );
	}

	/**
	 * `login_form_lostpassword`: answer a request with the one page, or show the expired-link page.
	 */
	public function lost_password_page(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		if ( 'POST' !== $method ) {
			if ( self::link_error() ) {
				$this->render_expired();
			}
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's lost-password form has no nonce; the answer is the same for every input.
		$typed = isset( $_POST['user_login'] ) && is_string( $_POST['user_login'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['user_login'] ) ) ) : '';

		if ( 'sent' === $this->handle_request( $typed ) ) {
			$this->render_sent( $typed );
		}
	}

	/**
	 * Run the request: `sent` when the one "If there's an account…" page answers it, `core` when
	 * core's form shows an error instead (empty field, IP address locked, another plugin's check).
	 *
	 * @param string $typed What was typed.
	 * @return string `sent` or `core`.
	 */
	public function handle_request( string $typed ): string {
		if ( '' === $typed || $this->lockout->is_ip_locked() ) {
			return 'core';
		}

		$result = retrieve_password( $typed );

		if ( $result instanceof WP_Error && array() !== array_diff( $result->get_error_codes(), self::SILENT_CODES ) ) {
			// Another plugin refused (a CAPTCHA, say): core runs it again and shows its message.
			$this->replaying = true;
			return 'core';
		}

		return 'sent';
	}

	/**
	 * `lostpassword_post`: the IP lock, the rate limits and who may use a password.
	 *
	 * @param mixed $errors    Errors so far.
	 * @param mixed $user_data The matching user, or false.
	 */
	public function lostpassword_post( $errors, $user_data = false ): void {
		$this->suppress = false;
		$user           = $user_data instanceof WP_User ? $user_data : null;

		// An administrator sending a reset from Users isn't limited.
		if ( $this->replaying || ( is_user_logged_in() && current_user_can( 'edit_users' ) ) ) {
			return;
		}

		if ( $this->lockout->is_ip_locked() ) {
			$lock = $this->lockout->current_lock();
			if ( $errors instanceof WP_Error && null !== $lock ) {
				$errors->add( Lockout::ERROR_CODE, Lockout::message( $this->lockout->minutes_left( $lock ) ) );
			}
			$this->suppress = true;
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see lost_password_page().
		$typed = isset( $_POST['user_login'] ) && is_string( $_POST['user_login'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['user_login'] ) ) ) : '';
		if ( '' === $typed && null !== $user ) {
			$typed = $user->user_login;
		}

		$ip_ok      = $this->limiter->attempt( 'lost_password_ip', ClientIp::group( ClientIp::from_globals()->get() ) );
		$account_ok = $this->limiter->attempt( 'lost_password_account', Lockout::account_value( $typed, $user ) );

		if ( ! $ip_ok || ! $account_ok ) {
			$this->suppress = true;
			$this->events->log( 'auth.rate_limited', array( 'action' => 'lost_password' ), 0, null === $user ? 0 : $user->ID );
			return;
		}

		if ( null === $user ) {
			// Spend about what making a reset key costs, so "no account" takes as long.
			// wp_fast_hash() is WordPress 6.8+; 6.6 and 6.7 hash reset keys with wp_hash_password().
			if ( function_exists( 'wp_fast_hash' ) ) {
				wp_fast_hash( wp_generate_password( 20, false ) );
			} else {
				wp_hash_password( wp_generate_password( 20, false ) );
			}
			return;
		}

		if ( ! $this->may_use_password( $user ) ) {
			$this->suppress = true;
		}
	}

	/**
	 * `send_retrieve_password_email`: send the EditorialOrbit email (or nothing); core sends none.
	 *
	 * @param mixed $send       Whether core would send.
	 * @param mixed $user_login What was typed.
	 * @param mixed $user_data  The user.
	 * @return bool Always false: the email is sent here.
	 */
	public function send_email( $send, $user_login = '', $user_data = null ): bool {
		unset( $user_login );

		if ( ! $send || $this->suppress || ! $user_data instanceof WP_User ) {
			$this->suppress = false;
			return false;
		}

		$this->send_reset_email( $user_data );

		return false;
	}

	/**
	 * Make the key and send "Reset your {site} password".
	 *
	 * @param WP_User $user The person.
	 * @return bool Whether an email was handed over (or queued for after the response).
	 */
	public function send_reset_email( WP_User $user ): bool {
		$key = get_password_reset_key( $user );
		if ( $key instanceof WP_Error ) {
			return false;
		}

		$switched = switch_to_user_locale( $user->ID );
		$site     = AuthEmail::site_name();
		$link     = add_query_arg(
			array(
				'action' => 'rp',
				'key'    => $key,
				'login'  => rawurlencode( $user->user_login ),
			),
			wp_login_url()
		);

		$email = AuthEmail::build(
			$user->user_email,
			/* translators: %s: site name. */
			sprintf( __( 'Reset your %s password', 'editorialorbit' ), $site ),
			__( 'Reset your password', 'editorialorbit' ),
			array(
				/* translators: 1: email address, 2: site name. */
				sprintf( __( 'Someone asked to reset the password for %1$s on %2$s.', 'editorialorbit' ), $user->user_email, $site ),
			),
			__( 'Choose a new password', 'editorialorbit' ),
			$link,
			array(
				__( 'The link works for 1 hour.', 'editorialorbit' ),
			),
			array(
				'preheader' => __( 'Choose a new password. The link works for 1 hour.', 'editorialorbit' ),
				'eyebrow'   => array(
					'text' => __( 'Password reset', 'editorialorbit' ),
					'tone' => 'neutral',
				),
				'callout'   => array(
					'title' => __( 'Didn\'t ask for this?', 'editorialorbit' ),
					'text'  => __( 'You can ignore this email. Your password stays the same until someone uses the link.', 'editorialorbit' ),
				),
				/* translators: %s: site name. */
				'reason'    => sprintf( __( 'You get this email because someone asked to reset the password for this address on %s.', 'editorialorbit' ), $site ),
			)
		);

		if ( $switched ) {
			restore_previous_locale();
		}

		$args = AuthEmail::as_wp_mail_args( $email );

		/** This filter is documented in wp-includes/user.php */
		$filtered = apply_filters( 'retrieve_password_notification_email', $args, $key, $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, so plugins that change the reset email still can.
		if ( is_array( $filtered ) ) {
			$args = array_merge( $args, $filtered );
		}

		$this->events->log( 'auth.password_reset_requested', array(), 0, $user->ID );

		$mail = array(
			'to'      => (string) $args['to'],
			'subject' => wp_specialchars_decode( (string) $args['subject'] ),
			'message' => (string) $args['message'],
			'headers' => is_array( $args['headers'] ) ? array_values( array_map( 'strval', $args['headers'] ) ) : array( (string) $args['headers'] ),
		);

		if ( $this->on_login_page() && function_exists( 'fastcgi_finish_request' ) ) {
			if ( array() === $this->deferred ) {
				add_action( 'shutdown', array( $this, 'send_deferred' ), 1 );
			}
			$this->deferred[] = $mail;
			return true;
		}

		return wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'] );
	}

	/**
	 * `shutdown`: end the response, then send the queued emails.
	 */
	public function send_deferred(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		foreach ( $this->deferred as $mail ) {
			wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'] );
		}
		$this->deferred = array();
	}

	/**
	 * `password_reset_expiration`: 1 hour.
	 *
	 * @param mixed $seconds Core's (1 day).
	 */
	public function expiration( $seconds ): int {
		unset( $seconds );

		return self::EXPIRY;
	}

	/**
	 * `validate_password_reset`: remember who for the heading, and refuse a weak password.
	 *
	 * @param mixed $errors Errors so far.
	 * @param mixed $user   The user, or an error for a bad link.
	 */
	public function validate_password_reset( $errors, $user = null ): void {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		LoginMessages::set_heading(
			__( 'Choose a new password', 'editorialorbit' ),
			/* translators: %s: email address. */
			sprintf( __( 'for %s', 'editorialorbit' ), $user->user_email )
		);

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- core checks the reset key (rp_key) against the cookie before this runs; a password is used as typed.
		$password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) ? trim( wp_unslash( $_POST['pass1'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $password || ! $errors instanceof WP_Error ) {
			return;
		}

		$error = $this->check_strength( $password, $user );
		if ( null !== $error ) {
			$this->weak = true;
			$errors->add( self::WEAK_CODE, $error );
		}
	}

	/**
	 * The weak-password message, or null when the password may be saved.
	 *
	 * @param string       $password Password.
	 * @param WP_User|null $user     The person.
	 */
	public function check_strength( string $password, ?WP_User $user ): ?string {
		if ( PasswordStrength::is_strong_enough( $password, PasswordStrength::user_inputs( $user ) ) ) {
			return null;
		}

		return __( 'Choose a stronger password. Try a few unrelated words.', 'editorialorbit' );
	}

	/**
	 * `after_password_reset`: end every session, forget remembered devices, email, log, then (on
	 * wp-login.php) sign in and go to the landing page.
	 *
	 * @param mixed $user     The user.
	 * @param mixed $password The new password.
	 */
	public function after_password_reset( $user, $password = '' ): void {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$this->finish_reset( $user );

		if ( ! $this->on_login_page() || ! is_string( $password ) || '' === $password ) {
			return;
		}

		$signed_in = wp_signon(
			array(
				'user_login'    => $user->user_login,
				'user_password' => $password,
				'remember'      => false,
			),
			is_ssl()
		);

		if ( $signed_in instanceof WP_Error ) {
			wp_safe_redirect( add_query_arg( 'password', 'changed', wp_login_url() ) );
			exit;
		}

		$to = apply_filters( 'login_redirect', admin_url(), '', $signed_in ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		wp_safe_redirect( is_string( $to ) && '' !== $to ? $to : admin_url() );
		exit;
	}

	/**
	 * The parts of a finished reset that don't depend on the page: sessions, devices, email, log.
	 *
	 * @param WP_User $user The person.
	 */
	public function finish_reset( WP_User $user ): void {
		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();

		// Remembered devices (Pro two-step, EO-AUTH-017) are forgotten with the old password.
		delete_user_meta( $user->ID, 'eorb_two_step_devices' );

		$this->events->log( 'auth.password_reset', array(), $user->ID, $user->ID );

		$switched = switch_to_user_locale( $user->ID );
		$site     = AuthEmail::site_name();
		$email    = AuthEmail::build(
			$user->user_email,
			/* translators: %s: site name. */
			sprintf( __( 'Your %s password was changed', 'editorialorbit' ), $site ),
			__( 'Your password was changed', 'editorialorbit' ),
			array(
				/* translators: 1: email address, 2: site name. */
				sprintf( __( 'The password for %1$s on %2$s was changed just now, and you were signed out everywhere else.', 'editorialorbit' ), $user->user_email, $site ),
			),
			__( 'Reset your password', 'editorialorbit' ),
			wp_lostpassword_url(),
			array(),
			array(
				'eyebrow' => array(
					'text' => __( 'Security notice', 'editorialorbit' ),
					'tone' => 'warning',
				),
				'facts'   => array(
					array(
						'label' => __( 'Account', 'editorialorbit' ),
						'value' => (string) $user->user_email,
					),
					array(
						'label' => __( 'When', 'editorialorbit' ),
						'value' => (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ),
					),
				),
				'callout' => array(
					'title' => __( 'Wasn\'t you?', 'editorialorbit' ),
					'text'  => __( 'If you didn\'t change it, reset your password now and tell your administrator.', 'editorialorbit' ),
				),
			)
		);
		if ( $switched ) {
			restore_previous_locale();
		}

		AuthEmail::send( $email );
	}

	/**
	 * `resetpass_form`: the weak-password message under the field (login.js links it).
	 */
	public function weak_hint(): void {
		if ( ! $this->weak ) {
			return;
		}

		printf(
			'<span class="eo-login__field-error" id="pass1-eo-error" role="alert">%s</span>',
			esc_html__( 'Choose a stronger password. Try a few unrelated words.', 'editorialorbit' )
		);
	}

	/**
	 * `login_message` (5): drop core's info line on the reset pages; the card heading says it.
	 *
	 * @param mixed $message Core's message.
	 * @return mixed
	 */
	public function drop_core_message( $message ) {
		return in_array( LoginScreen::action(), array( 'lostpassword', 'retrievepassword', 'rp', 'resetpass' ), true ) ? '' : $message;
	}

	/**
	 * `wp_login_errors` (20): the weak-password message shows under the field, not in the box.
	 *
	 * @param mixed $errors Errors.
	 * @return mixed
	 */
	public function login_errors( $errors ) {
		if ( $errors instanceof WP_Error && $this->weak ) {
			$errors->remove( self::WEAK_CODE );
		}

		return $errors;
	}

	/**
	 * `login_body_class` (20): state classes for the expired-link and sent pages.
	 *
	 * @param mixed $classes Body classes.
	 * @param mixed $action  The action.
	 * @return mixed
	 */
	public function body_class( $classes, $action = '' ) {
		if ( ! is_array( $classes ) || ! in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) ) {
			return $classes;
		}

		if ( self::link_error() ) {
			$classes[] = 'eo-login--link-expired';
		}

		return $classes;
	}

	/**
	 * `password_hint` on wp-login.php: one plain sentence.
	 *
	 * @param mixed $hint Core's hint.
	 * @return mixed
	 */
	public function password_hint( $hint ) {
		if ( ! $this->on_login_page() ) {
			return $hint;
		}

		return __( 'Use three or more unrelated words. A password manager can make one for you.', 'editorialorbit' );
	}

	/**
	 * Add the `gettext` swaps for the reset pages (wp-login.php only).
	 */
	public function add_word_filters(): void {
		add_filter( 'gettext', array( $this, 'gettext' ), 10, 3 );
	}

	/**
	 * Plain words for core's reset strings.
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

		switch ( $text ) {
			case 'Get New Password':
				return __( 'Email me a reset link', 'editorialorbit' );
			case 'Save Password':
				return __( 'Save password and sign in', 'editorialorbit' );
			case 'Generate Password':
				return __( 'Suggest a password', 'editorialorbit' );
			case 'Log in':
				return __( 'Back to sign in', 'editorialorbit' );
			case 'Confirm new password':
				return __( 'New password again', 'editorialorbit' );
			default:
				return $translation;
		}
	}

	/**
	 * Whether the person may get a password reset: Email and password on, or the emergency admin.
	 *
	 * @param WP_User $user The person.
	 */
	public function may_use_password( WP_User $user ): bool {
		if ( $this->settings->password_on() ) {
			return true;
		}

		return $user->ID === $this->settings->emergency_admin_id();
	}

	/**
	 * Print the "If there's an account…" page and stop.
	 *
	 * @param string $typed What was typed.
	 */
	private function render_sent( string $typed ): void {
		$notice = new WP_Error();
		$notice->add(
			'eorb_reset_sent',
			sprintf(
				/* translators: %s: the email or username the person typed. */
				esc_html__( 'If there\'s an account for %s, we\'ve sent a link to reset the password. It works for 1 hour.', 'editorialorbit' ),
				'<strong>' . esc_html( $typed ) . '</strong>'
			),
			'message'
		);

		LoginMessages::set_heading( __( 'Reset your password', 'editorialorbit' ), '' );

		$this->render(
			$notice,
			sprintf(
				'<p class="eo-login__after"><a class="eo-login__button eo-login__button--secondary" href="%1$s">%2$s</a></p>',
				esc_url( wp_login_url() ),
				esc_html__( 'Back to sign in', 'editorialorbit' )
			),
			'eo-login--reset-sent'
		);
	}

	/**
	 * Print the expired-link page and stop.
	 */
	private function render_expired(): void {
		$notice = new WP_Error();
		$notice->add(
			'eorb_link_expired',
			LoginMessages::banner( __( 'This link has expired or was already used. Reset links work for 1 hour.', 'editorialorbit' ), null )
		);

		LoginMessages::set_heading( __( 'Reset your password', 'editorialorbit' ), '' );

		$this->render(
			$notice,
			sprintf(
				'<p class="eo-login__after"><a class="eo-login__button eo-login__button--primary" href="%1$s">%2$s</a></p><p id="nav"><a class="wp-login-log-in" href="%3$s">%4$s</a></p>',
				esc_url( wp_lostpassword_url() ),
				esc_html__( 'Email me a new link', 'editorialorbit' ),
				esc_url( wp_login_url() ),
				esc_html__( 'Back to sign in', 'editorialorbit' )
			),
			'eo-login--link-expired'
		);
	}

	/**
	 * Print a page in the sign-in card and stop.
	 *
	 * @param WP_Error $notice Message for the box.
	 * @param string   $body   HTML after the box (already escaped).
	 * @param string   $body_class Extra body class.
	 */
	private function render( WP_Error $notice, string $body, string $body_class ): void {
		if ( ! function_exists( 'login_header' ) || ! function_exists( 'login_footer' ) ) {
			return;
		}

		add_filter(
			'login_body_class',
			static function ( $classes ) use ( $body_class ) {
				if ( is_array( $classes ) ) {
					$classes[] = $body_class;
				}
				return $classes;
			},
			30
		);

		login_header( __( 'Reset your password', 'editorialorbit' ), '', $notice );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		login_footer();
		exit;
	}

	/**
	 * Whether core sent the person back with a bad reset link (`&error=invalidkey|expiredkey`).
	 */
	private static function link_error(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag set by core's reset redirect.
		$error = isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';

		return in_array( $error, array( 'invalidkey', 'expiredkey' ), true );
	}

	/**
	 * Whether this request is wp-login.php.
	 */
	private function on_login_page(): bool {
		return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'];
	}
}
