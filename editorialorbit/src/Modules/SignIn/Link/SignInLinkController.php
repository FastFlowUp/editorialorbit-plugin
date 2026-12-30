<?php
/**
 * Email me a sign-in link (SCR-AUTH-02; auth.md §4; EO-AUTH-014, EO-AUTH-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Link;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\ClientIp;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Modules\SignIn\Support\BrowserLabel;
use EditorialOrbit\Modules\SignIn\Support\Halt;
use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepChallenge;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - **Email me a sign-in link** under the form (`login_form` 20) when the method is on.
 * - `?action=eorb_link`: the request form; every email gets the same "Check your inbox" answer.
 *   Limits: 3 per email per 15 minutes, 10 per IP an hour (silent, `auth.rate_limited`).
 * - One open link per person (`eorb_auth_tokens`, purpose `sign_in_link`, 15 minutes; a new one
 *   revokes the last). Roles in **Roles that can't use sign-in links** get nothing.
 * - Opening the link (GET) shows "Sign in to {site} as {email}" and never uses it; **Sign in**
 *   (POST, nonce bound to the key) uses it with one conditional `UPDATE`, then two-step when on.
 * - Wrong keys count against the IP (`token_ip`). A password change revokes open links.
 */
class SignInLinkController {

	/**
	 * The wp-login.php action.
	 */
	public const ACTION = 'eorb_link';

	/**
	 * The link's key parameter (not `key`: wp-login.php treats that as a password reset).
	 */
	public const KEY_PARAM = 'eorb_key';

	/**
	 * How long a link works (seconds).
	 */
	public const EXPIRY = 15 * MINUTE_IN_SECONDS;

	/**
	 * Tokens.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Key maker and hasher.
	 *
	 * @var TokenHasher
	 */
	private TokenHasher $hasher;

	/**
	 * The email.
	 *
	 * @var SignInLinkMailer
	 */
	private SignInLinkMailer $mailer;

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Limits.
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
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Two-step and the session.
	 *
	 * @var TwoStepChallenge
	 */
	private TwoStepChallenge $challenge;

	/**
	 * Build it.
	 *
	 * @param TokenRepository  $tokens    Tokens.
	 * @param TokenHasher      $hasher    Key maker and hasher.
	 * @param SignInLinkMailer $mailer    The email.
	 * @param AuthSettings     $settings  Settings.
	 * @param RateLimiter      $limiter   Limits.
	 * @param Lockout          $lockout   Lockout state.
	 * @param AuthEvents       $events    Activity log events.
	 * @param TwoStepChallenge $challenge Two-step and the session.
	 */
	public function __construct( TokenRepository $tokens, TokenHasher $hasher, SignInLinkMailer $mailer, AuthSettings $settings, RateLimiter $limiter, Lockout $lockout, AuthEvents $events, TwoStepChallenge $challenge ) {
		$this->tokens    = $tokens;
		$this->hasher    = $hasher;
		$this->mailer    = $mailer;
		$this->settings  = $settings;
		$this->limiter   = $limiter;
		$this->lockout   = $lockout;
		$this->events    = $events;
		$this->challenge = $challenge;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_action( 'login_form', array( $this, 'button' ), 20 );
		add_action( 'login_form_' . self::ACTION, array( $this, 'page' ) );
		add_filter( 'eorb_auth_methods', array( $this, 'methods' ), 20 );
		add_action( 'after_password_reset', array( $this, 'revoke_for' ) );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 2 );
	}

	/**
	 * Whether the method is on.
	 */
	public function on(): bool {
		return $this->settings->method_on( 'sign_in_link' );
	}

	/**
	 * `eorb_auth_methods`: add `sign_in_link` when on.
	 *
	 * @param mixed $methods Methods.
	 * @return mixed
	 */
	public function methods( $methods ) {
		if ( is_array( $methods ) && $this->on() ) {
			$methods[] = 'sign_in_link';
		}

		return $methods;
	}

	/**
	 * `login_form` (20): **Email me a sign-in link** under the password form.
	 */
	public function button(): void {
		if ( ! $this->on() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carried to the next page only.
		$redirect_to = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		$url         = add_query_arg( 'action', self::ACTION, wp_login_url( $redirect_to ) );
		printf(
			'<p class="eo-login__link-request"><a class="eo-login__text-button" href="%1$s">%2$s</a></p>',
			esc_url( $url ),
			esc_html__( 'Email me a sign-in link', 'editorialorbit' )
		);
	}

	/**
	 * `after_password_reset`: open links stop working.
	 *
	 * @param mixed $user The user.
	 */
	public function revoke_for( $user ): void {
		if ( $user instanceof WP_User ) {
			$this->tokens->revoke_open( $user->ID, TokenRepository::PURPOSE_SIGN_IN_LINK );
		}
	}

	/**
	 * `profile_update`: a changed password revokes open links.
	 *
	 * @param mixed $user_id  User ID.
	 * @param mixed $old_user The user before.
	 */
	public function on_profile_update( $user_id, $old_user = null ): void {
		if ( ! is_numeric( $user_id ) || ! $old_user instanceof WP_User ) {
			return;
		}
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof WP_User && $user->user_pass !== $old_user->user_pass ) {
			$this->tokens->revoke_open( (int) $user_id, TokenRepository::PURPOSE_SIGN_IN_LINK );
		}
	}

	/**
	 * `login_form_eorb_link`: request, confirm or use.
	 */
	public function page(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
		}

		if ( ! $this->on() ) {
			Halt::redirect( wp_login_url() );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification -- GET pages only show; POSTs are checked below.
		$key     = isset( $_REQUEST[ self::KEY_PARAM ] ) && is_string( $_REQUEST[ self::KEY_PARAM ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::KEY_PARAM ] ) ) : '';
		$user_id = isset( $_REQUEST['u'] ) && is_numeric( $_REQUEST['u'] ) ? (int) $_REQUEST['u'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( '' !== $key || $user_id > 0 ) {
			if ( 'POST' === $method ) {
				$nonce  = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
				$result = $this->use( $key, $user_id, $nonce );
				if ( $result instanceof WP_User ) {
					do_action( 'eorb_auth_link_sign_in', $result );
					$this->challenge->complete( $result, 'link', false, '' );
					return;
				}
				$this->render_problem( $result );
				return;
			}

			$status = $this->status( $key, $user_id );
			if ( 'ok' === $status['status'] && $status['user'] instanceof WP_User ) {
				$this->render_confirm( $key, $status['user'] );
				return;
			}
			if ( 'invalid' === $status['status'] ) {
				$this->lockout->on_bad_token();
			}
			$this->events->log(
				'auth.link_rejected',
				array(
					'method' => 'link',
					'reason' => 'link_' . $status['status'],
				),
				0,
				$status['user'] instanceof WP_User ? $status['user']->ID : 0
			);
			$this->render_problem( new WP_Error( 'link_' . $status['status'], '' ) );
			return;
		}

		if ( 'POST' === $method ) {
			$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			$email = isset( $_POST['eorb_email'] ) && is_string( $_POST['eorb_email'] ) ? sanitize_text_field( wp_unslash( $_POST['eorb_email'] ) ) : '';
			if ( false === wp_verify_nonce( $nonce, self::ACTION ) ) {
				$this->render_request( $email, __( 'This page was open for a long time. Try again.', 'editorialorbit' ) );
				return;
			}
			if ( ! is_email( $email ) ) {
				$this->render_request( $email, __( 'Enter your email address, like name@example.com.', 'editorialorbit' ) );
				return;
			}
			$this->request( $email );
			$this->render_inbox( $email );
			return;
		}

		$this->render_request( '', '' );
	}

	/**
	 * Ask for a link: sends one when the account may use links and no limit is reached. The
	 * caller always shows the same answer.
	 *
	 * @param string $email Typed email.
	 * @return bool Whether an email was sent (never shown to the person).
	 */
	public function request( string $email ): bool {
		$email = strtolower( trim( $email ) );
		if ( $this->lockout->is_ip_locked() ) {
			return false;
		}

		$ip = ClientIp::group( ClientIp::from_globals()->get() );
		if ( ! $this->limiter->attempt( 'sign_in_link_ip', $ip ) || ! $this->limiter->attempt( 'sign_in_link_email', $email ) ) {
			$this->events->log( 'auth.rate_limited', array( 'action' => 'sign_in_link' ) );
			return false;
		}

		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof WP_User || ! $this->may_use( $user ) ) {
			return false;
		}

		$key     = $this->hasher->new_key();
		$expires = time() + self::EXPIRY;
		$browser = BrowserLabel::from();
		$this->tokens->create(
			$user->ID,
			TokenRepository::PURPOSE_SIGN_IN_LINK,
			$this->hasher->hash( $key ),
			gmdate( 'Y-m-d H:i:s', $expires ),
			null,
			RateLimiter::hash( ClientIp::from_globals()->get() ),
			$browser
		);

		$sent = $this->mailer->send( $user, self::link( $key, $user->ID ), $expires, $browser );
		$this->events->log( 'auth.link_sent', array( 'method' => 'link' ), 0, $user->ID );

		return $sent;
	}

	/**
	 * Whether the account may get links (role not blocked; `eorb_auth_allow_sign_in` agrees).
	 *
	 * @param WP_User $user The person.
	 */
	public function may_use( WP_User $user ): bool {
		if ( array() !== array_intersect( $this->settings->link_blocked_roles(), (array) $user->roles ) ) {
			return false;
		}

		/** This filter is documented in src/Core/Auth/PasswordAuth.php */
		return true === apply_filters( 'eorb_auth_allow_sign_in', true, $user, 'link' );
	}

	/**
	 * What a link is: `ok`, `used`, `expired` or `invalid`.
	 *
	 * @param string $key     Key.
	 * @param int    $user_id `u`.
	 * @return array{status: string, user: WP_User|null, id: int}
	 */
	public function status( string $key, int $user_id ): array {
		$none = array(
			'status' => 'invalid',
			'user'   => null,
			'id'     => 0,
		);
		if ( ! TokenHasher::is_key( $key ) || $user_id <= 0 ) {
			return $none;
		}
		$row = $this->tokens->find_by_hash( $this->hasher->hash( $key ) );
		if ( null === $row || ! $this->hasher->matches( $key, $row['token_hash'] ) || TokenRepository::PURPOSE_SIGN_IN_LINK !== $row['purpose'] || $row['user_id'] !== $user_id ) {
			return $none;
		}
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return $none;
		}

		$status = 'ok';
		if ( null !== $row['used_at'] ) {
			$status = 'used';
		} elseif ( null !== $row['revoked_at'] || $row['expires_at'] <= Dates::now_utc() ) {
			$status = 'expired';
		}

		return array(
			'status' => $status,
			'user'   => $user,
			'id'     => $row['id'],
		);
	}

	/**
	 * Use a link (POST): the user, or an error whose code says which page to show.
	 *
	 * @param string $key     Key.
	 * @param int    $user_id `u`.
	 * @param string $nonce   Form nonce.
	 * @return WP_User|WP_Error `eorb_locked_out`, `link_used`, `link_expired`, `link_invalid`, `eorb_form_expired`.
	 */
	public function use( string $key, int $user_id, string $nonce ) {
		if ( $this->lockout->is_ip_locked() ) {
			$lock = $this->lockout->current_lock();
			return new WP_Error( Lockout::ERROR_CODE, Lockout::message( null === $lock ? 60 : $this->lockout->minutes_left( $lock ) ) );
		}

		$status = $this->status( $key, $user_id );
		if ( 'ok' !== $status['status'] || ! $status['user'] instanceof WP_User ) {
			if ( 'invalid' === $status['status'] ) {
				$this->lockout->on_bad_token();
			}
			return $this->reject( 'link_' . $status['status'], $status['user'] );
		}
		if ( false === wp_verify_nonce( $nonce, $this->nonce_action( $key ) ) ) {
			return new WP_Error( 'eorb_form_expired', __( 'This page was open for a long time. Open the link from your email again.', 'editorialorbit' ) );
		}
		if ( ! $this->may_use( $status['user'] ) ) {
			return $this->reject( 'link_expired', $status['user'] );
		}
		if ( ! $this->tokens->use_token( $status['id'] ) ) {
			return $this->reject( 'link_used', $status['user'] );
		}

		$this->events->log( 'auth.link_used', array( 'method' => 'link' ), $status['user']->ID, $status['user']->ID );

		return $status['user'];
	}

	/**
	 * Log `auth.link_rejected` and return the error.
	 *
	 * @param string       $reason `link_used`, `link_expired`, `link_invalid`.
	 * @param WP_User|null $user   The person, when known.
	 */
	private function reject( string $reason, ?WP_User $user ): WP_Error {
		$this->events->log(
			'auth.link_rejected',
			array(
				'method' => 'link',
				'reason' => $reason,
			),
			0,
			null === $user ? 0 : $user->ID
		);

		return new WP_Error( $reason, '' );
	}

	/**
	 * The link, on whatever address `wp_login_url()` gives.
	 *
	 * @param string $key     Key.
	 * @param int    $user_id User ID.
	 */
	public static function link( string $key, int $user_id ): string {
		return add_query_arg(
			array(
				'action'        => self::ACTION,
				self::KEY_PARAM => $key,
				'u'             => $user_id,
			),
			wp_login_url()
		);
	}

	/**
	 * Nonce action of the confirm form (bound to the key's hash prefix).
	 *
	 * @param string $key Key.
	 */
	public function nonce_action( string $key ): string {
		return 'eorb_link_' . substr( $this->hasher->hash( $key ), 0, 12 );
	}

	/**
	 * Start the page.
	 *
	 * @param string   $title      Card heading.
	 * @param string   $lead       Line under it.
	 * @param string   $icon       Icon HTML above the heading.
	 * @param string   $body_class Body class.
	 * @param WP_Error $messages   Message box.
	 */
	private function frame( string $title, string $lead, string $icon, string $body_class, WP_Error $messages ): void {
		LoginMessages::set_heading( $title, $lead, $icon );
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
		login_header( $title, '', $messages );
	}

	/**
	 * The request form.
	 *
	 * @param string $email Typed email.
	 * @param string $error Inline error.
	 */
	private function render_request( string $email, string $error ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}
		$this->frame(
			__( 'Get a sign-in link', 'editorialorbit' ),
			__( 'We\'ll email you a link that signs you in. No password needed.', 'editorialorbit' ),
			'',
			'eo-login--link-request',
			new WP_Error()
		);
		$described = '' === $error ? '' : ' aria-describedby="eorb-email-error" aria-invalid="true"';
		?>
		<form name="eorb-link" id="eorb-link" action="<?php echo esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ); ?>" method="post">
			<p>
				<label for="eorb_email"><?php esc_html_e( 'Email', 'editorialorbit' ); ?></label>
				<input type="email" name="eorb_email" id="eorb_email" class="input" value="<?php echo esc_attr( $email ); ?>" autocomplete="email" autocapitalize="none" spellcheck="false" required autofocus<?php echo $described; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?> />
				<?php if ( '' !== $error ) : ?>
					<span class="eo-login__field-error" id="eorb-email-error" role="alert"><?php echo esc_html( $error ); ?></span>
				<?php endif; ?>
			</p>
			<?php wp_nonce_field( self::ACTION, '_wpnonce', false ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Email me a link', 'editorialorbit' ); ?>" />
			</p>
			<p class="eo-login__back"><a class="eo-login__back-link" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( '← Back to sign in', 'editorialorbit' ); ?></a></p>
		</form>
		<?php
		login_footer( 'eorb_email' );
		Halt::now();
	}

	/**
	 * "Check your inbox" (the same for every email).
	 *
	 * @param string $email Typed email.
	 */
	private function render_inbox( string $email ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}
		$this->frame(
			__( 'Check your inbox', 'editorialorbit' ),
			/* translators: %s: email address. */
			sprintf( __( 'If %s has an account, we\'ve sent a sign-in link. It works once, for 15 minutes.', 'editorialorbit' ), $email ),
			self::icon( 'mail' ),
			'eo-login--link-sent',
			new WP_Error()
		);
		?>
		<div class="eo-login__panel eo-login__inbox" data-eo-focus-heading>
			<p class="eo-login__actions">
				<a class="eo-login__button eo-login__button--secondary" href="<?php echo esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ); ?>"><?php esc_html_e( 'Use a different email', 'editorialorbit' ); ?></a>
			</p>
			<p class="eo-login__help"><?php esc_html_e( 'Check your spam folder. You can ask for a new link in a minute.', 'editorialorbit' ); ?></p>
			<p class="eo-login__back"><a class="eo-login__back-link" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( '← Back to sign in', 'editorialorbit' ); ?></a></p>
		</div>
		<?php
		login_footer();
		Halt::now();
	}

	/**
	 * The confirm page: "Sign in to {site} as {email}" and **Sign in** (POST).
	 *
	 * @param string  $key  Key.
	 * @param WP_User $user The person.
	 */
	private function render_confirm( string $key, WP_User $user ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}
		$this->frame(
			/* translators: %s: site name. */
			sprintf( __( 'Sign in to %s', 'editorialorbit' ), AuthEmail::site_name() ),
			/* translators: %s: email address. */
			sprintf( __( 'as %s', 'editorialorbit' ), $user->user_email ),
			'',
			'eo-login--link-confirm',
			new WP_Error()
		);
		?>
		<form name="eorb-link-confirm" id="eorb-link-confirm" action="<?php echo esc_url( self::link( $key, $user->ID ) ); ?>" method="post">
			<?php wp_nonce_field( $this->nonce_action( $key ), '_wpnonce', false ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Sign in', 'editorialorbit' ); ?>" autofocus />
			</p>
			<p class="eo-login__back"><a class="eo-login__back-link" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Not you? Back to sign in', 'editorialorbit' ); ?></a></p>
		</form>
		<?php
		login_footer( 'wp-submit' );
		Halt::now();
	}

	/**
	 * Used, expired, invalid, locked or stale page.
	 *
	 * @param WP_Error $error What happened.
	 */
	private function render_problem( WP_Error $error ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}
		$code = (string) $error->get_error_code();
		switch ( $code ) {
			case 'link_used':
				$text = __( 'This link was already used. Get a new one.', 'editorialorbit' );
				break;
			case Lockout::ERROR_CODE:
			case 'eorb_form_expired':
				$text = $error->get_error_message();
				break;
			default:
				$text = __( 'This link has expired. Get a new one.', 'editorialorbit' );
		}

		$messages = new WP_Error();
		$messages->add( $code, LoginMessages::banner( $text, $this->events->last_reference() ) );
		$this->frame( __( 'Get a sign-in link', 'editorialorbit' ), '', '', 'eo-login--link-expired', $messages );
		?>
		<div class="eo-login__panel">
			<p class="eo-login__actions">
				<a class="eo-login__button eo-login__button--primary" href="<?php echo esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ); ?>"><?php esc_html_e( 'Email me a new link', 'editorialorbit' ); ?></a>
			</p>
			<p class="eo-login__back"><a class="eo-login__back-link" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( '← Back to sign in', 'editorialorbit' ); ?></a></p>
		</div>
		<?php
		login_footer();
		Halt::now();
	}

	/**
	 * A small icon above a heading.
	 *
	 * @param string $name `mail`.
	 */
	private static function icon( string $name ): string {
		unset( $name );

		return '<span class="eo-login__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg></span>';
	}
}
