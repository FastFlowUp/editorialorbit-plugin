<?php
/**
 * The two-step check at sign-in (SCR-AUTH-06; auth.md §5.3; EO-AUTH-017, EO-AUTH-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Login\SessionStarter;
use EditorialOrbit\Modules\SignIn\Support\BrowserLabel;
use EditorialOrbit\Modules\SignIn\Support\Cookies;
use EditorialOrbit\Modules\SignIn\Support\Halt;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * 1. `authenticate` (99) sees a right password for someone with two-step on and no remembered
 *    device: it stores a 5-minute challenge `eorb_2s_{sha256(cid)}`, sets cookie `eorb_2s` = cid and
 *    sends the browser to `?action=eorb_two_step` before any session exists. XML-RPC gets
 *    `WP_Error eorb_two_step_required` (no session, no page).
 * 2. Sign-in links and Google or Microsoft (when asked) call {@see complete()}, which does the same.
 * 3. The page takes one code (or a backup code). 5 wrong codes end the challenge and count one
 *    failed sign-in for lockout; 10 wrong codes an hour per account refuse further tries.
 * 4. A right code signs in with the first step's "Keep me signed in" and remembers the device when
 *    ticked.
 */
class TwoStepChallenge {

	/**
	 * The wp-login.php action.
	 */
	public const ACTION = 'eorb_two_step';

	/**
	 * Challenge cookie.
	 */
	public const COOKIE = 'eorb_2s';

	/**
	 * Transient prefix.
	 */
	public const PREFIX = 'eorb_2s_';

	/**
	 * How long a challenge lasts (seconds).
	 */
	public const TTL = 300;

	/**
	 * Wrong codes per challenge.
	 */
	public const MAX_TRIES = 5;

	/**
	 * Two-step rules.
	 *
	 * @var TwoStepManager
	 */
	private TwoStepManager $manager;

	/**
	 * Session start.
	 *
	 * @var SessionStarter
	 */
	private SessionStarter $sessions;

	/**
	 * Limits.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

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
	 * @param TwoStepManager $manager  Two-step rules.
	 * @param SessionStarter $sessions Session start.
	 * @param RateLimiter    $limiter  Limits.
	 * @param AuthSettings   $settings Settings.
	 * @param AuthEvents     $events   Activity log events.
	 */
	public function __construct( TwoStepManager $manager, SessionStarter $sessions, RateLimiter $limiter, AuthSettings $settings, AuthEvents $events ) {
		$this->manager  = $manager;
		$this->sessions = $sessions;
		$this->limiter  = $limiter;
		$this->settings = $settings;
		$this->events   = $events;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_filter( 'authenticate', array( $this, 'gate' ), 99, 3 );
		add_action( 'login_form_' . self::ACTION, array( $this, 'page' ) );
	}

	/**
	 * `authenticate` (99): a right password with two-step on goes to the check first.
	 *
	 * @param mixed $user     Result so far.
	 * @param mixed $username What was typed.
	 * @param mixed $password Password typed.
	 * @return mixed
	 */
	public function gate( $user, $username = '', $password = '' ) {
		unset( $username, $password );
		if ( ! $user instanceof WP_User ) {
			return $user;
		}

		$method = $this->password_method( $user );
		if ( ! $this->manager->needs_challenge( $user, $method ) ) {
			return $user;
		}

		if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ! self::on_login_page() ) {
			return new WP_Error( 'eorb_two_step_required', __( 'Two-step verification is on for this account. Sign in on the sign-in page.', 'editorialorbit' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification -- core's login form; read only to carry them past the check.
		$remember    = ! empty( $_POST['rememberme'] );
		$redirect_to = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		Halt::redirect( $this->begin( $user, $remember, $redirect_to, $method ) );

		return new WP_Error( 'eorb_two_step_required', '' );
	}

	/**
	 * Finish a sign-in by any EditorialOrbit method: the check when needed, else the session.
	 *
	 * @param WP_User $user        The person.
	 * @param string  $method      `link`, `google`, `microsoft`, `emergency`, `password`.
	 * @param bool    $remember    Keep me signed in.
	 * @param string  $redirect_to Requested address.
	 */
	public function complete( WP_User $user, string $method, bool $remember, string $redirect_to ): void {
		/** This filter is documented in src/Core/Auth/PasswordAuth.php */
		$allow = apply_filters( 'eorb_auth_allow_sign_in', true, $user, $method );
		if ( $allow instanceof WP_Error ) {
			$reason = AuthEvents::reason_for( $allow );
			$ref    = $this->events->log(
				'auth.login_failed',
				array(
					'method'  => $method,
					'reason'  => $reason,
					'user_id' => $user->ID,
				),
				0,
				$user->ID
			);
			Halt::redirect( SessionStarter::login_url_with( $reason, $ref ) );
			return;
		}

		if ( $this->manager->needs_challenge( $user, $method ) ) {
			Halt::redirect( $this->begin( $user, $remember, $redirect_to, $method ) );
			return;
		}

		$this->sessions->start( $user, $method, $remember, $redirect_to );
	}

	/**
	 * Store a challenge and set its cookie; returns the check page address.
	 *
	 * @param WP_User $user        The person.
	 * @param bool    $remember    Keep me signed in.
	 * @param string  $redirect_to Requested address.
	 * @param string  $method      Way the first step used.
	 */
	public function begin( WP_User $user, bool $remember, string $redirect_to, string $method ): string {
		$cid = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random cookie value.

		set_transient(
			self::PREFIX . hash( 'sha256', $cid ),
			array(
				'user_id'     => $user->ID,
				'remember'    => $remember,
				'redirect_to' => $redirect_to,
				'method'      => $method,
				'attempts'    => 0,
				'created'     => $this->manager->store()->now(),
			),
			self::TTL
		);
		Cookies::set( self::COOKIE, $cid, 0, 'Lax' );

		return add_query_arg( 'action', self::ACTION, wp_login_url() );
	}

	/**
	 * The open challenge for this browser, or null.
	 *
	 * @return array{cid: string, user: WP_User, remember: bool, redirect_to: string, method: string, attempts: int, created: int, expired: bool}|null
	 */
	public function current(): ?array {
		$cid = Cookies::get( self::COOKIE );
		if ( '' === $cid ) {
			return null;
		}
		$data = get_transient( self::PREFIX . hash( 'sha256', $cid ) );
		if ( ! is_array( $data ) || ! isset( $data['user_id'] ) ) {
			return null;
		}
		$user = get_userdata( (int) $data['user_id'] );
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'cid'         => $cid,
			'user'        => $user,
			'remember'    => ! empty( $data['remember'] ),
			'redirect_to' => (string) ( $data['redirect_to'] ?? '' ),
			'method'      => (string) ( $data['method'] ?? 'password' ),
			'attempts'    => (int) ( $data['attempts'] ?? 0 ),
			'created'     => (int) ( $data['created'] ?? 0 ),
			'expired'     => (int) ( $data['created'] ?? 0 ) + self::TTL < $this->manager->store()->now(),
		);
	}

	/**
	 * `login_form_eorb_two_step`: show the check or take a code.
	 */
	public function page(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
		}

		$challenge = $this->current();
		if ( null === $challenge || $challenge['expired'] ) {
			$this->end( $challenge );
			Halt::redirect( SessionStarter::login_url_with( 'two_step_expired' ) );
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch only.
		$backup = isset( $_REQUEST['eorb_backup'] ) && '1' === $_REQUEST['eorb_backup'];

		if ( 'POST' !== $method ) {
			$this->render( $challenge, '', $backup );
			return;
		}

		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( false === wp_verify_nonce( $nonce, self::nonce_action( $challenge['cid'] ) ) ) {
			$this->render( $challenge, __( 'This page was open for a long time. Enter the newest code.', 'editorialorbit' ), $backup );
			return;
		}

		if ( isset( $_POST['eorb_cancel'] ) ) {
			$this->end( $challenge );
			Halt::redirect( wp_login_url() );
			return;
		}

		$typed    = isset( $_POST['eorb_code'] ) && is_string( $_POST['eorb_code'] ) ? sanitize_text_field( wp_unslash( $_POST['eorb_code'] ) ) : '';
		$remember = ! empty( $_POST['eorb_remember'] ) && $this->settings->two_step_remember_devices();
		$this->verify( $challenge, $typed, $backup, $remember );
	}

	/**
	 * Check a code for the open challenge; signs in or shows the page again.
	 *
	 * @param array  $challenge From current().
	 * @param string $typed     What was typed.
	 * @param bool   $backup    Backup-code mode.
	 * @param bool   $remember  Remember this device.
	 * @phpstan-param array{cid: string, user: WP_User, remember: bool, redirect_to: string, method: string, attempts: int, created: int, expired: bool} $challenge
	 */
	public function verify( array $challenge, string $typed, bool $backup, bool $remember ): void {
		$user = $challenge['user'];

		if ( $this->limiter->is_exhausted( 'two_step_account', (string) $user->ID ) ) {
			$this->too_many( $challenge, 'rate_limited' );
			return;
		}

		$result = $this->manager->verify( $user, $typed, $backup );
		if ( 'ok' === $result ) {
			$this->end( $challenge );
			if ( $remember ) {
				$this->manager->devices()->remember( $user->ID, BrowserLabel::from() );
				$this->events->log( 'auth.device_remembered', array( 'method' => $challenge['method'] ), $user->ID, $user->ID );
			}
			$this->sessions->start( $user, $challenge['method'], $challenge['remember'], $challenge['redirect_to'] );
			return;
		}

		$this->limiter->attempt( 'two_step_account', (string) $user->ID );
		$attempts = $challenge['attempts'] + 1;
		if ( $attempts >= self::MAX_TRIES ) {
			$this->too_many( $challenge, $result );
			return;
		}

		set_transient(
			self::PREFIX . hash( 'sha256', $challenge['cid'] ),
			array(
				'user_id'     => $user->ID,
				'remember'    => $challenge['remember'],
				'redirect_to' => $challenge['redirect_to'],
				'method'      => $challenge['method'],
				'attempts'    => $attempts,
				'created'     => $challenge['created'],
			),
			max( 1, $challenge['created'] + self::TTL - $this->manager->store()->now() )
		);
		$challenge['attempts'] = $attempts;

		$message = 'code_reused' === $result
			? __( 'That code was already used. Wait for the next code.', 'editorialorbit' )
			: ( $backup ? __( 'That backup code didn\'t work. Check it and try again.', 'editorialorbit' ) : __( 'That code didn\'t work. Try the newest code.', 'editorialorbit' ) );
		$left    = self::MAX_TRIES - $attempts;
		if ( $attempts >= 3 ) {
			/* translators: %d: tries left. */
			$message .= ' ' . sprintf( _n( '%d try left.', '%d tries left.', $left, 'editorialorbit' ), $left );
		}

		$this->render( $challenge, $message, $backup );
	}

	/**
	 * End the challenge after too many wrong codes: one failed sign-in for lockout.
	 *
	 * @param array  $challenge From current().
	 * @param string $reason    `code_wrong`, `code_reused` or `rate_limited`.
	 * @phpstan-param array{cid: string, user: WP_User, remember: bool, redirect_to: string, method: string, attempts: int, created: int, expired: bool} $challenge
	 */
	private function too_many( array $challenge, string $reason ): void {
		$this->end( $challenge );
		$user = $challenge['user'];
		do_action( 'wp_login_failed', $user->user_login, new WP_Error( 'eorb_' . $reason, '' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
		$ref = (string) $this->events->last_reference();
		Halt::redirect( SessionStarter::login_url_with( 'two_step_too_many', $ref ) );
	}

	/**
	 * Delete the challenge and its cookie.
	 *
	 * @param array|null $challenge From current().
	 * @phpstan-param array{cid: string}|null $challenge
	 */
	private function end( ?array $challenge ): void {
		if ( null !== $challenge ) {
			delete_transient( self::PREFIX . hash( 'sha256', $challenge['cid'] ) );
		}
		Cookies::clear( self::COOKIE );
	}

	/**
	 * Which way the password step counts as: `emergency` when password sign-in is off for others.
	 *
	 * @param WP_User $user The person.
	 */
	private function password_method( WP_User $user ): string {
		return ! $this->settings->password_on() && $this->settings->emergency_admin_id() === $user->ID ? 'emergency' : 'password';
	}

	/**
	 * Whether this request is wp-login.php.
	 */
	private static function on_login_page(): bool {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) && is_string( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';

		/**
		 * Whether this request counts as the sign-in page (moved login addresses keep wp-login.php
		 * as the script; tests say yes).
		 *
		 * @param bool $on_login Is the sign-in page.
		 */
		return (bool) apply_filters( 'eorb_auth_on_login_page', str_ends_with( $script, 'wp-login.php' ) || ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) );
	}

	/**
	 * Nonce action bound to the challenge.
	 *
	 * @param string $cid Challenge ID.
	 */
	public static function nonce_action( string $cid ): string {
		return 'eorb_two_step_' . substr( hash( 'sha256', $cid ), 0, 12 );
	}

	/**
	 * Print SCR-AUTH-06 and stop.
	 *
	 * @param array  $challenge From current().
	 * @param string $error     Inline error, or ''.
	 * @param bool   $backup    Backup-code mode.
	 * @phpstan-param array{cid: string, user: WP_User, remember: bool, redirect_to: string, method: string, attempts: int, created: int, expired: bool} $challenge
	 */
	private function render( array $challenge, string $error, bool $backup ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}

		$user  = $challenge['user'];
		$email = (string) $user->user_email;
		$lead  = $backup
			? __( 'Enter one of your backup codes.', 'editorialorbit' )
			/* translators: %s: email address. */
			: sprintf( __( 'Enter the code from your authenticator app for %s.', 'editorialorbit' ), $email );

		LoginMessages::set_heading( __( 'Two-step verification', 'editorialorbit' ), $lead, self::icon() );
		add_filter(
			'login_body_class',
			static function ( $classes ) {
				if ( is_array( $classes ) ) {
					$classes[] = 'eo-login--two-step';
				}
				return $classes;
			},
			30
		);

		login_header( __( 'Two-step verification', 'editorialorbit' ), '', new WP_Error() );

		$action     = add_query_arg( 'action', self::ACTION, wp_login_url() );
		$switch_url = add_query_arg(
			array(
				'action'      => self::ACTION,
				'eorb_backup' => $backup ? '0' : '1',
			),
			wp_login_url()
		);
		$described  = '' === $error ? '' : ' aria-describedby="eorb-code-error" aria-invalid="true"';
		?>
		<form name="eorb-two-step" id="eorb-two-step" class="eo-login__code-form" action="<?php echo esc_url( add_query_arg( 'eorb_backup', $backup ? '1' : '0', $action ) ); ?>" method="post" autocomplete="off" data-eo-code-form="<?php echo $backup ? 'backup' : 'totp'; ?>">
			<p>
				<label for="eorb_code"><?php echo esc_html( $backup ? __( 'Backup code', 'editorialorbit' ) : __( 'Verification code', 'editorialorbit' ) ); ?></label>
				<?php if ( $backup ) : ?>
					<input type="text" name="eorb_code" id="eorb_code" class="input eo-login__code eo-login__code--backup" value="" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="xxxxx-xxxxx" maxlength="16" required autofocus<?php echo $described; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?> />
				<?php else : ?>
					<input type="text" name="eorb_code" id="eorb_code" class="input eo-login__code" value="" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="9" required autofocus data-eo-autosubmit="6"<?php echo $described; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?> />
				<?php endif; ?>
				<?php if ( '' !== $error ) : ?>
					<span class="eo-login__field-error" id="eorb-code-error" role="alert"><?php echo esc_html( $error ); ?></span>
				<?php endif; ?>
			</p>
			<?php if ( $this->settings->two_step_remember_devices() ) : ?>
				<p class="forgetmenot eo-login__remember-device">
					<input name="eorb_remember" type="checkbox" id="eorb_remember" value="1" />
					<label for="eorb_remember"><?php esc_html_e( 'Remember this device for 30 days', 'editorialorbit' ); ?></label>
				</p>
			<?php endif; ?>
			<?php wp_nonce_field( self::nonce_action( $challenge['cid'] ), '_wpnonce', false ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Verify', 'editorialorbit' ); ?>" />
			</p>
			<p class="eo-login__switch">
				<a class="eo-login__text-button" href="<?php echo esc_url( $switch_url ); ?>"><?php echo esc_html( $backup ? __( 'Use my app instead', 'editorialorbit' ) : __( 'Use a backup code', 'editorialorbit' ) ); ?></a>
			</p>
			<p class="eo-login__back">
				<button type="submit" name="eorb_cancel" value="1" class="eo-login__back-link" formnovalidate><?php esc_html_e( '← Sign in as someone else', 'editorialorbit' ); ?></button>
			</p>
		</form>
		<?php
		login_footer( 'eorb_code' );
		Halt::now();
	}

	/**
	 * Shield icon above the heading.
	 */
	private static function icon(): string {
		return '<span class="eo-login__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span>';
	}
}
