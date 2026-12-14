<?php
/**
 * Accept an invite (SCR-AUTH-04; EO-AUTH-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Invite;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\Limits\ClientIp;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Modules\SignIn\Password\PasswordStrength;
use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - Users › Add New with "Send the new user an email" sends the EditorialOrbit invite instead of
 *   core's email (`wp_new_user_notification_email`): a 7-day link
 *   `wp-login.php?action=eorb_invite&eorb_key=…&u=…`, stored only as a hash (auth.md §4).
 * - Opening the link (GET) shows "Welcome to {site}" and never uses it, so mail scanners can open
 *   it. Accepting (POST, nonce) uses it with one conditional `UPDATE`, saves the password (Weak
 *   refused), signs in through the normal `authenticate` chain and lands on Home.
 * - Wrong keys count against the IP address (`token_ip`, 10 in 15 minutes, then the IP lock).
 * - **Resend invite** makes a new link and revokes the old one; a first sign-in by any method
 *   revokes open invites. Ways to sign in from Pro (Google, Microsoft, SSO) add their buttons
 *   through `eorb_auth_invite_form`.
 */
final class InviteFlow {

	/**
	 * The wp-login.php action.
	 */
	public const ACTION = 'eorb_invite';

	/**
	 * The link's key parameter. Not `key`: wp-login.php turns any `?key=` request into core's
	 * password reset before plugins can answer it.
	 */
	public const KEY_PARAM = 'eorb_key';

	/**
	 * How long an invite works (seconds).
	 */
	public const EXPIRY = 7 * DAY_IN_SECONDS;

	/**
	 * Who sent the invite (user meta).
	 */
	public const META_INVITED_BY = 'eorb_invited_by';

	/**
	 * When the person first signed in (user meta, UTC).
	 */
	public const META_FIRST_SIGN_IN = 'eorb_first_sign_in_at';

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
	 * @var InviteMailer
	 */
	private InviteMailer $mailer;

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
	 * Build the flow.
	 *
	 * @param TokenRepository $tokens  Tokens.
	 * @param TokenHasher     $hasher  Key maker and hasher.
	 * @param InviteMailer    $mailer  The email.
	 * @param Lockout         $lockout Lockout state.
	 * @param AuthEvents      $events  Activity log events.
	 */
	public function __construct( TokenRepository $tokens, TokenHasher $hasher, InviteMailer $mailer, Lockout $lockout, AuthEvents $events ) {
		$this->tokens  = $tokens;
		$this->hasher  = $hasher;
		$this->mailer  = $mailer;
		$this->lockout = $lockout;
		$this->events  = $events;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_filter( 'wp_new_user_notification_email', array( $this, 'new_user_email' ), 10, 2 );
		add_action( 'login_form_' . self::ACTION, array( $this, 'page' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue_meter' ), 5 );
		add_action( 'wp_login', array( $this, 'on_login' ), 20, 2 );
		add_action( 'password_reset', array( $this, 'on_password_reset' ) );
		add_action( 'delete_user', array( $this, 'on_delete_user' ) );
	}

	/**
	 * `wp_new_user_notification_email`: the invite instead of core's "set your password" email.
	 *
	 * @param mixed $email Core's email.
	 * @param mixed $user  The new user.
	 * @return mixed
	 */
	public function new_user_email( $email, $user = null ) {
		if ( ! is_array( $email ) || ! $user instanceof WP_User ) {
			return $email;
		}

		$inviter_id = get_current_user_id();
		$invite     = $this->issue( $user, $inviter_id );

		$this->events->log( 'auth.invite_sent', array(), $inviter_id, $user->ID );

		return array_merge( $email, AuthEmail::as_wp_mail_args( $this->mailer->build( $user, self::user( $inviter_id ), $invite['link'] ) ) );
	}

	/**
	 * Make a new 7-day invite (earlier open invites are revoked).
	 *
	 * @param WP_User $user       The invited person.
	 * @param int     $inviter_id Who invited them (0 when nobody is signed in).
	 * @return array{link: string, expires_at: string}
	 */
	public function issue( WP_User $user, int $inviter_id ): array {
		$key        = $this->hasher->new_key();
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + self::EXPIRY );

		$this->tokens->create(
			$user->ID,
			TokenRepository::PURPOSE_INVITE,
			$this->hasher->hash( $key ),
			$expires_at,
			$inviter_id > 0 ? $inviter_id : null,
			RateLimiter::hash( ClientIp::from_globals()->get() )
		);

		if ( $inviter_id > 0 ) {
			update_user_meta( $user->ID, self::META_INVITED_BY, $inviter_id );
		}

		return array(
			'link'       => self::link( $key, $user->ID ),
			'expires_at' => $expires_at,
		);
	}

	/**
	 * **Resend invite**: a new link by email; the old one stops working (`auth.invite_resent`).
	 *
	 * @param WP_User $user The invited person.
	 * @param int     $by   Who resent it.
	 * @return array{sent: bool, expires_at: string}|WP_Error `eorb_auth_already_signed_in` once they signed in.
	 */
	public function resend( WP_User $user, int $by ) {
		if ( self::has_signed_in( $user->ID ) ) {
			return new WP_Error(
				'eorb_auth_already_signed_in',
				__( 'This person has already signed in, so there\'s no invite to send.', 'editorialorbit' ),
				array( 'status' => 409 )
			);
		}

		$inviter_id = (int) get_user_meta( $user->ID, self::META_INVITED_BY, true );
		$invite     = $this->issue( $user, $inviter_id > 0 ? $inviter_id : $by );
		$sent       = AuthEmail::send( $this->mailer->build( $user, self::user( $inviter_id > 0 ? $inviter_id : $by ), $invite['link'] ) );

		$this->events->log( 'auth.invite_resent', array(), $by, $user->ID );

		return array(
			'sent'       => $sent,
			'expires_at' => $invite['expires_at'],
		);
	}

	/**
	 * `login_form_eorb_invite`: show the page or accept the invite, then stop.
	 */
	public function page(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- GET only shows the page; the POST is checked in accept().
		$key     = isset( $_REQUEST[ self::KEY_PARAM ] ) && is_string( $_REQUEST[ self::KEY_PARAM ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::KEY_PARAM ] ) ) : '';
		$user_id = isset( $_REQUEST['u'] ) && is_numeric( $_REQUEST['u'] ) ? (int) $_REQUEST['u'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );

		if ( 'POST' === $method ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked in accept(); a password is used as typed.
			$password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read here, checked in accept().
			$nonce  = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			$result = $this->accept( $key, $user_id, $password, $nonce );

			if ( $result instanceof WP_User ) {
				$this->sign_in( $result, $password );
			}

			$this->render( $key, $user_id, $result );
			return;
		}

		$this->render( $key, $user_id, null );
	}

	/**
	 * The open invite for a link, or null when it's wrong, used, revoked or expired.
	 *
	 * @param string $key     Key from the link.
	 * @param int    $user_id `u` from the link.
	 * @return array{id: int, user: WP_User, created_by: int|null}|null
	 */
	public function open( string $key, int $user_id ): ?array {
		if ( ! TokenHasher::is_key( $key ) || $user_id <= 0 ) {
			return null;
		}

		$row = $this->tokens->find_by_hash( $this->hasher->hash( $key ) );
		if ( null === $row || ! $this->hasher->matches( $key, $row['token_hash'] ) ) {
			return null;
		}

		if ( TokenRepository::PURPOSE_INVITE !== $row['purpose'] || $row['user_id'] !== $user_id ) {
			return null;
		}

		if ( null !== $row['used_at'] || null !== $row['revoked_at'] || $row['expires_at'] <= Dates::now_utc() ) {
			return null;
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'         => $row['id'],
			'user'       => $user,
			'created_by' => $row['created_by'],
		);
	}

	/**
	 * Accept with a password: the user on success, else an error whose code says what to show.
	 *
	 * @param string $key      Key from the link.
	 * @param int    $user_id  `u` from the link.
	 * @param string $password Chosen password.
	 * @param string $nonce    Form nonce.
	 * @return WP_User|WP_Error `eorb_locked_out`, `eorb_invite_expired`, `eorb_form_expired`, `eorb_password_weak` or `eorb_password_empty`.
	 */
	public function accept( string $key, int $user_id, string $password, string $nonce ) {
		if ( $this->lockout->is_ip_locked() ) {
			$lock = $this->lockout->current_lock();
			return new WP_Error( Lockout::ERROR_CODE, Lockout::message( null === $lock ? 60 : $this->lockout->minutes_left( $lock ) ) );
		}

		$invite = $this->open( $key, $user_id );

		if ( null === $invite ) {
			$this->bad_key();
			return new WP_Error( 'eorb_invite_expired', self::expired_message() );
		}

		if ( false === wp_verify_nonce( $nonce, $this->nonce_action( $key ) ) ) {
			return new WP_Error( 'eorb_form_expired', __( 'This page was open for a long time. Enter your password again.', 'editorialorbit' ) );
		}

		$user = $invite['user'];

		if ( '' === trim( $password ) ) {
			return new WP_Error( 'eorb_password_empty', __( 'Choose a password', 'editorialorbit' ) );
		}

		if ( ! PasswordStrength::is_strong_enough( $password, PasswordStrength::user_inputs( $user ) ) ) {
			return new WP_Error( 'eorb_password_weak', __( 'Choose a stronger password. Try a few unrelated words.', 'editorialorbit' ) );
		}

		if ( ! $this->tokens->use_token( $invite['id'] ) ) {
			return new WP_Error( 'eorb_invite_expired', self::expired_message() );
		}

		wp_set_password( $password, $user->ID );

		$this->events->log( 'auth.invite_accepted', array( 'method' => 'password' ), $user->ID, $user->ID );

		$fresh = get_userdata( $user->ID );

		return $fresh instanceof WP_User ? $fresh : $user;
	}

	/**
	 * Sign in with the new password through the `authenticate` chain and go to Home.
	 *
	 * @param WP_User $user     The person.
	 * @param string  $password The new password.
	 */
	private function sign_in( WP_User $user, string $password ): void {
		$signed_in = wp_signon(
			array(
				'user_login'    => $user->user_login,
				'user_password' => $password,
				'remember'      => false,
			),
			is_ssl()
		);

		if ( $signed_in instanceof WP_Error ) {
			// Two-step set-up or another plugin's check takes over from the sign-in page.
			wp_safe_redirect( wp_login_url() );
			exit;
		}

		$to = apply_filters( 'login_redirect', admin_url(), '', $signed_in ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		wp_safe_redirect( is_string( $to ) && '' !== $to ? $to : admin_url() );
		exit;
	}

	/**
	 * `wp_login`: remember the first sign-in and revoke open invites (Resend invite then hides).
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function on_login( $user_login, $user = null ): void {
		unset( $user_login );

		if ( ! $user instanceof WP_User || self::has_signed_in( $user->ID ) ) {
			return;
		}

		update_user_meta( $user->ID, self::META_FIRST_SIGN_IN, Dates::now_utc() );
		$this->tokens->revoke_open( $user->ID, TokenRepository::PURPOSE_INVITE );
	}

	/**
	 * `password_reset`: a password chosen through Forgot password ends open invites, so an old
	 * invite link can't set another password over it (whether or not a sign-in follows).
	 *
	 * @param mixed $user The user.
	 */
	public function on_password_reset( $user ): void {
		if ( $user instanceof WP_User ) {
			$this->tokens->revoke_open( $user->ID, TokenRepository::PURPOSE_INVITE );
		}
	}

	/**
	 * `delete_user`: the person's invites and links go too.
	 *
	 * @param mixed $user_id User ID.
	 */
	public function on_delete_user( $user_id ): void {
		if ( is_numeric( $user_id ) ) {
			$this->tokens->delete_for_user( (int) $user_id );
		}
	}

	/**
	 * `login_enqueue_scripts` (5): the strength meter on the invite page.
	 */
	public function enqueue_meter(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing value compared with a fixed action.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( self::ACTION === $action ) {
			wp_enqueue_script( 'password-strength-meter' );
		}
	}

	/**
	 * Whether the person has signed in at least once since EditorialOrbit tracked it.
	 *
	 * @param int $user_id User ID.
	 */
	public static function has_signed_in( int $user_id ): bool {
		return '' !== (string) get_user_meta( $user_id, self::META_FIRST_SIGN_IN, true );
	}

	/**
	 * Whether the person was invited and hasn't signed in yet (Users › Resend invite).
	 *
	 * @param int $user_id User ID.
	 */
	public static function is_pending( int $user_id ): bool {
		return '' !== (string) get_user_meta( $user_id, self::META_INVITED_BY, true ) && ! self::has_signed_in( $user_id );
	}

	/**
	 * The invite link, on whatever address `wp_login_url()` gives (WPS Hide Login and others).
	 *
	 * @param string $key     Secret key.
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
	 * Nonce action of an invite form: bound to the key's hash prefix.
	 *
	 * @param string $key Secret key.
	 */
	public function nonce_action( string $key ): string {
		return 'eorb_invite_' . substr( $this->hasher->hash( $key ), 0, 12 );
	}

	/**
	 * Count a wrong or used key against the IP address.
	 */
	private function bad_key(): void {
		$this->lockout->on_bad_token();
	}

	/**
	 * "This invite has expired or was already used. Ask {site} for a new one."
	 */
	private static function expired_message(): string {
		/* translators: %s: site name. */
		return sprintf( __( 'This invite has expired or was already used. Ask %s for a new one.', 'editorialorbit' ), AuthEmail::site_name() );
	}

	/**
	 * A user, or null.
	 *
	 * @param int $user_id User ID.
	 */
	private static function user( int $user_id ): ?WP_User {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * Print the invite page (or the expired page) and stop.
	 *
	 * @param string                $key     Key from the link.
	 * @param int                   $user_id `u` from the link.
	 * @param WP_User|WP_Error|null $result What a POST answered, or null for a GET.
	 */
	private function render( string $key, int $user_id, $result ): void {
		if ( ! function_exists( 'login_header' ) || ! function_exists( 'login_footer' ) ) {
			return;
		}

		$site   = AuthEmail::site_name();
		$invite = $this->open( $key, $user_id );
		$errors = new WP_Error();

		if ( $result instanceof WP_Error && Lockout::ERROR_CODE === $result->get_error_code() ) {
			$errors->add( Lockout::ERROR_CODE, LoginMessages::banner( $result->get_error_message(), null ) );
			$invite = null;
		}

		$inviter = null;
		if ( null !== $invite ) {
			$inviter = self::user( null !== $invite['created_by'] ? $invite['created_by'] : (int) get_user_meta( $invite['user']->ID, self::META_INVITED_BY, true ) );
		}

		LoginMessages::set_heading(
			/* translators: %s: site name. */
			sprintf( __( 'Welcome to %s', 'editorialorbit' ), $site ),
			null === $invite ? '' : InviteMailer::role_sentence( $invite['user'] ),
			null === $inviter ? '' : self::inviter_line( $inviter )
		);

		if ( null === $invite ) {
			if ( ! $errors->has_errors() ) {
				$errors->add( 'eorb_invite_expired', LoginMessages::banner( self::expired_message(), null ) );
			}
			$this->page_frame( $errors, 'eo-login--invite-expired' );
			printf(
				'<p class="eo-login__after"><a class="eo-login__button eo-login__button--secondary" href="%1$s">%2$s</a></p>',
				esc_url( wp_login_url() ),
				esc_html__( 'Go to sign in', 'editorialorbit' )
			);
			login_footer();
			exit;
		}

		$user       = $invite['user'];
		$field_text = '';
		if ( $result instanceof WP_Error && in_array( $result->get_error_code(), array( 'eorb_password_weak', 'eorb_password_empty', 'eorb_form_expired' ), true ) ) {
			$field_text = $result->get_error_message();
		}

		$this->page_frame( $errors, 'eo-login--invite' );
		$this->form( $key, $user, $field_text );
		login_footer( 'pass1' );
		exit;
	}

	/**
	 * Start the page with login_header().
	 *
	 * @param WP_Error $errors     Messages for the box.
	 * @param string   $body_class Body class.
	 */
	private function page_frame( WP_Error $errors, string $body_class ): void {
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

		/* translators: %s: site name. */
		login_header( sprintf( __( 'Welcome to %s', 'editorialorbit' ), AuthEmail::site_name() ), '', $errors );
	}

	/**
	 * "(DO) Daniel Okafor invited you".
	 *
	 * @param WP_User $inviter Who invited.
	 */
	private static function inviter_line( WP_User $inviter ): string {
		$name     = (string) $inviter->display_name;
		$parts    = preg_split( '/\s+/u', trim( $name ) );
		$parts    = false === $parts ? array() : $parts;
		$initials = '';
		foreach ( array_slice( $parts, 0, 2 ) as $part ) {
			$initials .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
		}

		return sprintf(
			'<p class="eo-login__inviter"><span class="eo-login__avatar" aria-hidden="true">%1$s</span><span>%2$s</span></p>',
			esc_html( $initials ),
			/* translators: %s: name of the person who sent the invite. */
			esc_html( sprintf( __( '%s invited you', 'editorialorbit' ), $name ) )
		);
	}

	/**
	 * The form: email, other ways to sign in (Pro), password with the meter, Accept and sign in.
	 *
	 * @param string  $key        Key from the link.
	 * @param WP_User $user       The invited person.
	 * @param string  $field_text Message under the password, or ''.
	 */
	private function form( string $key, WP_User $user, string $field_text ): void {
		ob_start();
		/**
		 * Prints other ways to accept the invite above the password (Continue with Google or
		 * Microsoft, Sign in with SSO; Pro and Enterprise, M5/M6). auth.md §14.
		 *
		 * @param WP_User $user The invited person.
		 * @param string  $key  The invite key (for the provider's `intent=invite` start link).
		 */
		do_action( 'eorb_auth_invite_form', $user, $key );
		$buttons = (string) ob_get_clean();

		$described = 'eo-strength';
		$invalid   = '';
		if ( '' !== $field_text ) {
			$described .= ' pass1-eo-error';
			$invalid    = ' aria-invalid="true"';
		}
		?>
		<form name="eorb-inviteform" id="eorb-inviteform" class="eo-login__invite-form" action="<?php echo esc_url( self::link( $key, $user->ID ) ); ?>" method="post" autocomplete="off">
			<div class="eo-login__readonly">
				<span class="eo-login__readonly-label"><?php esc_html_e( 'Email', 'editorialorbit' ); ?></span>
				<span class="eo-login__readonly-value"><?php echo esc_html( $user->user_email ); ?></span>
				<input type="text" class="eo-login__username-hint" name="log" value="<?php echo esc_attr( $user->user_email ); ?>" autocomplete="username" readonly tabindex="-1" aria-hidden="true" />
			</div>
			<?php if ( '' !== trim( $buttons ) ) : ?>
				<div class="eo-login__methods"><?php echo $buttons; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the method's own escaped template. ?></div>
				<p class="eo-login__divider"><span><?php esc_html_e( 'or choose a password', 'editorialorbit' ); ?></span></p>
			<?php endif; ?>
			<div class="user-pass-wrap user-pass1-wrap">
				<label for="pass1"><?php esc_html_e( 'Password', 'editorialorbit' ); ?></label>
				<div class="wp-pwd">
					<input type="password" name="pass1" id="pass1" class="input password-input" size="24" value="" autocomplete="new-password" spellcheck="false" required data-eo-strength aria-describedby="<?php echo esc_attr( $described ); ?>"<?php echo $invalid; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute. ?> />
					<button type="button" class="button button-secondary wp-hide-pw hide-if-no-js" data-toggle="0" aria-label="<?php esc_attr_e( 'Show password', 'editorialorbit' ); ?>">
						<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
					</button>
				</div>
				<div id="eo-strength" class="eo-login__strength hide-if-no-js" aria-live="polite"></div>
				<?php if ( '' !== $field_text ) : ?>
					<span class="eo-login__field-error" id="pass1-eo-error" role="alert"><?php echo esc_html( $field_text ); ?></span>
				<?php endif; ?>
				<p class="description indicator-hint"><?php esc_html_e( 'Use three or more unrelated words. A password manager can make one for you.', 'editorialorbit' ); ?></p>
			</div>
			<input type="hidden" name="<?php echo esc_attr( self::KEY_PARAM ); ?>" value="<?php echo esc_attr( $key ); ?>" />
			<input type="hidden" name="u" value="<?php echo esc_attr( (string) $user->ID ); ?>" />
			<?php wp_nonce_field( $this->nonce_action( $key ), '_wpnonce', false ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Accept and sign in', 'editorialorbit' ); ?>" />
			</p>
			<?php
			$privacy = get_privacy_policy_url();
			if ( '' !== $privacy ) :
				?>
				<p class="eo-login__terms">
					<?php
					printf(
						/* translators: 1: site name, 2: "privacy policy" link. */
						esc_html__( 'By continuing you agree to %1$s\'s %2$s.', 'editorialorbit' ),
						esc_html( AuthEmail::site_name() ),
						'<a href="' . esc_url( $privacy ) . '">' . esc_html__( 'privacy policy', 'editorialorbit' ) . '</a>'
					);
					?>
				</p>
			<?php endif; ?>
		</form>
		<?php
	}
}
