<?php
/**
 * The emergency admin: the one password sign-in left with Require SSO on (EO-SSO-008, SCR-SSO-04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Notifications\EmailLayout;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin as SignInEmergencyAdmin;
use EditorialOrbit\Modules\Sso\SiteHealth\SsoChecks;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `wp-login.php?eorb_emergency=1` shows the password form with the emergency notice. Failed
 * tries are limited to 5 per 15 minutes per IP address. A successful emergency sign-in is
 * flagged in the session (`eorb_sso.emergency`), logged, emailed to every administrator and
 * shown as a banner in wp-admin until sign-out. If the emergency admin stops being an
 * Administrator or is deleted, Require SSO stays on and administrators are told to choose a
 * new one.
 */
class EmergencyAdmin {

	public const TRIES  = 5;
	public const WINDOW = 15 * MINUTE_IN_SECONDS;
	private const SCOPE = 'eorb_sso_emerg';

	/**
	 * Settings.
	 *
	 * @var SsoSettings
	 */
	private SsoSettings $settings;

	/**
	 * Sessions.
	 *
	 * @var SessionPolicy
	 */
	private SessionPolicy $session;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Rate limits.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Notifications.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Whether an emergency sign-in is in progress in this request.
	 *
	 * @var bool
	 */
	private bool $signing_in = false;

	/**
	 * Emergency admins already reported lost in this request.
	 *
	 * @var array<int, int>
	 */
	private array $lost_users = array();

	/**
	 * Build.
	 *
	 * @param SsoSettings   $settings Settings.
	 * @param SessionPolicy $session  Sessions.
	 * @param SsoLog        $log      Log.
	 * @param RateLimiter   $limiter  Rate limits.
	 * @param Notifier|null $notifier Notifications.
	 */
	public function __construct( SsoSettings $settings, SessionPolicy $session, SsoLog $log, RateLimiter $limiter, ?Notifier $notifier ) {
		$this->settings = $settings;
		$this->session  = $session;
		$this->log      = $log;
		$this->limiter  = $limiter;
		$this->notifier = $notifier;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'login_message', array( $this, 'notice' ), 15 );
		add_filter( 'login_form_bottom', array( $this, 'keep_flag' ) );
		add_action( 'login_form', array( $this, 'hidden_field' ) );
		add_filter( 'authenticate', array( $this, 'limit' ), 99, 1 );
		add_filter( 'authenticate', array( $this, 'mark' ), 35, 1 );
		add_action( 'wp_login_failed', array( $this, 'failed' ) );
		add_action( 'wp_login', array( $this, 'signed_in' ), 20, 2 );
		add_action( 'admin_notices', array( $this, 'banner' ) );
		add_action( 'admin_notices', array( $this, 'choose_new_notice' ) );
		// Before Sign-in's own watcher (priority 10), which clears the shared setting.
		add_action( 'set_user_role', array( $this, 'role_changed' ), 5, 3 );
		add_action( 'remove_user_role', array( $this, 'role_removed' ), 5, 2 );
		add_action( 'delete_user', array( $this, 'user_deleted' ), 5 );
		$sign_in = self::sign_in();
		if ( null !== $sign_in ) {
			$settings = $this->settings;
			$sign_in->set_banner_sentence( static fn(): string => $settings->require_sso() ? __( 'Everyone else must use single sign-on.', 'editorialorbit' ) : '' );
		}
	}

	/**
	 * Sign-in's emergency admin (auth.md §9) when that module is loaded. It shares the setting;
	 * when it reports an emergency sign-in, this one hands it the email and the banner (R720).
	 */
	private static function sign_in(): ?SignInEmergencyAdmin {
		$container = \EditorialOrbit\Plugin::instance()->container();
		if ( ! $container->has( SignInEmergencyAdmin::class ) ) {
			return null;
		}
		$service = $container->get( SignInEmergencyAdmin::class );

		return $service instanceof SignInEmergencyAdmin ? $service : null; // @phpstan-ignore ternary.elseUnreachable
	}

	/**
	 * Whether the posted form is the emergency form.
	 */
	private static function emergency_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification -- display/route flag only; the password is the credential.
		return LoginScreen::is_emergency_form() || ( isset( $_POST['eorb_emergency'] ) && '1' === $_POST['eorb_emergency'] );
	}

	/**
	 * The client IP for the rate limit.
	 */
	private static function ip(): string {
		$ip = SsoLog::ip();

		return '' !== $ip ? $ip : 'unknown';
	}

	/**
	 * `login_message`: the emergency notice (SCR-SSO-04).
	 *
	 * @param string $message Message.
	 */
	public function notice( $message ): string {
		$message = (string) $message;
		if ( ! LoginScreen::is_emergency_form() ) {
			return $message;
		}

		return $message . '<div class="notice notice-warning eorb-sso__emergency" role="status"><p><strong>' . esc_html__( 'Emergency sign-in.', 'editorialorbit' ) . '</strong> ' . esc_html__( 'Use this only when single sign-on isn\'t working.', 'editorialorbit' ) . '</p></div>';
	}

	/**
	 * Keep the flag on the form post (the form action drops the query string).
	 */
	public function hidden_field(): void {
		if ( LoginScreen::is_emergency_form() ) {
			echo '<input type="hidden" name="eorb_emergency" value="1" />';
		}
	}

	/**
	 * `login_form_bottom` (wp_login_form()): same flag.
	 *
	 * @param string $html HTML.
	 */
	public function keep_flag( $html ): string {
		return (string) $html . ( LoginScreen::is_emergency_form() ? '<input type="hidden" name="eorb_emergency" value="1" />' : '' );
	}

	/**
	 * `authenticate` (99, last): too many tries from this IP on the emergency form wins over
	 * any earlier result, even a correct password.
	 *
	 * @param WP_User|WP_Error|null $user Result so far.
	 * @return WP_User|WP_Error|null
	 */
	public function limit( $user ) {
		if ( ! self::emergency_request() || ! $this->settings->require_sso() ) {
			return $user;
		}
		if ( $this->limiter->count( self::SCOPE, self::ip() ) >= self::TRIES ) {
			$this->signing_in = false;
			$this->session->end_pending();
			return new WP_Error( 'eorb_too_many_tries', esc_html__( 'Too many tries. Wait 15 minutes.', 'editorialorbit' ) );
		}

		return $user;
	}

	/**
	 * `wp_login_failed`: count emergency-form failures per IP.
	 */
	public function failed(): void {
		if ( self::emergency_request() && $this->settings->require_sso() ) {
			$this->limiter->hit( self::SCOPE, self::ip(), self::WINDOW );
		}
	}

	/**
	 * `authenticate` (35): the emergency admin got through Require SSO; mark the session.
	 *
	 * @param WP_User|WP_Error|null $user Result so far.
	 * @return WP_User|WP_Error|null
	 */
	public function mark( $user ) {
		if ( $user instanceof WP_User && $this->settings->require_sso() && $this->settings->is_emergency_admin( $user->ID ) && did_action( 'application_password_did_authenticate' ) === 0 ) {
			$this->signing_in = true;
			$this->session->begin( array( 'emergency' => true ) );
		}

		return $user;
	}

	/**
	 * `wp_login`: log and email every administrator.
	 *
	 * @param string $login Login.
	 * @param mixed  $user  User.
	 */
	public function signed_in( $login, $user = null ): void {
		unset( $login );
		if ( ! $this->signing_in || ! $user instanceof WP_User ) {
			return;
		}
		$this->signing_in = false;
		$this->session->end_pending();
		$this->limiter->clear( self::SCOPE, self::ip() );
		$this->log->log( 'sso.emergency_login', $user->ID, array(), array( 'actor_id' => $user->ID ) );
		update_option( SsoChecks::LAST_EMERGENCY, time(), false );

		// Sign-in already emails every administrator about this sign-in (R720).
		$sign_in = self::sign_in();
		if ( null !== $sign_in && $sign_in->covers( $user ) ) {
			return;
		}

		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		if ( null !== $this->notifier ) {
			$this->notifier->notify(
				'sso_emergency_login',
				array_map( 'intval', $admins ),
				array(
					'actor_id' => 0,
					'link'     => 'admin.php?page=eorb-settings&tab=sso',
					'vars'     => array(
						'user'    => $user->display_name,
						/* translators: 1: IP address, 2: browser. */
						'details' => sprintf( __( 'From %1$s (%2$s).', 'editorialorbit' ), SsoLog::ip(), SsoLog::user_agent() ),
					),
				)
			);
		}
	}

	/**
	 * `admin_notices`: the banner for an emergency session (SCR-SSO-04). It's marked as a page
	 * banner so EditorialOrbit screens show it above the page instead of folding it into
	 * "Notices from WordPress and other plugins" (SiteNotices): it must show on every page.
	 */
	public function banner(): void {
		$session = SessionPolicy::current();
		if ( null === $session || empty( $session['emergency'] ) ) {
			return;
		}
		// Sign-in shows its own banner for this session, with our sentence in it (R720).
		$sign_in = self::sign_in();
		if ( null !== $sign_in && $sign_in->session_flagged() ) {
			return;
		}
		echo '<!--eorb-page-banner--><div class="notice notice-warning eorb-sso-emergency-banner" role="status"><p>' . esc_html__( 'You signed in with the emergency password. Everyone else must use single sign-on. Fix the problem, then sign out.', 'editorialorbit' ) . '</p></div><!--/eorb-page-banner-->';
	}

	/**
	 * `admin_notices`: "Choose a new emergency admin" while Require SSO is on without a valid one,
	 * on EditorialOrbit screens and Users (where the account was changed).
	 */
	public function choose_new_notice(): void {
		if ( ! $this->settings->require_sso() || $this->settings->emergency_admin_valid() || ! current_user_can( 'eorb_manage_sso' ) || ! OwnScreens::current_or( 'users', 'user-edit' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Single sign-on is required but there\'s no emergency admin.', 'editorialorbit' ),
			esc_url( admin_url( 'admin.php?page=eorb-settings&tab=sso' ) ),
			esc_html__( 'Choose a new emergency admin', 'editorialorbit' )
		);
	}

	/**
	 * `set_user_role`: the emergency admin stopped being an Administrator.
	 *
	 * @param int          $user_id   User.
	 * @param string       $role      New role.
	 * @param array<mixed> $old_roles Old roles.
	 */
	public function role_changed( $user_id, $role = '', $old_roles = array() ): void {
		unset( $old_roles );
		if ( 'administrator' !== $role && $this->settings->is_emergency_admin( (int) $user_id ) ) {
			$this->lost( (int) $user_id, 'role_changed' );
		}
	}

	/**
	 * `remove_user_role` (fires inside set_role() before `set_user_role`).
	 *
	 * @param int    $user_id User.
	 * @param string $role    Removed role.
	 */
	public function role_removed( $user_id, $role = '' ): void {
		if ( 'administrator' === $role && $this->settings->is_emergency_admin( (int) $user_id ) ) {
			$this->lost( (int) $user_id, 'role_changed' );
		}
	}

	/**
	 * `delete_user` (before the user is gone).
	 *
	 * @param int $user_id User.
	 */
	public function user_deleted( $user_id ): void {
		if ( $this->settings->is_emergency_admin( (int) $user_id ) ) {
			$this->lost( (int) $user_id, 'deleted' );
		}
	}

	/**
	 * The emergency admin is gone: Require SSO stays on; tell the administrators.
	 *
	 * @param int    $user_id User.
	 * @param string $why     Reason.
	 */
	private function lost( int $user_id, string $why ): void {
		if ( in_array( $user_id, $this->lost_users, true ) ) {
			return;
		}
		$this->lost_users[] = $user_id;
		$this->log->log(
			'sso.emergency_admin_changed',
			$user_id,
			array( 'reason' => $why ),
			array(
				'before' => $user_id,
				'after'  => 0,
			)
		);
		// Sign-in's EmergencyAdmin (auth.md §9) clears the shared setting and emails the
		// administrators; only send our own email when that module isn't loaded.
		if ( ! $this->settings->require_sso_stored() || null !== self::sign_in() ) {
			return;
		}
		$emails = get_users(
			array(
				'role'   => 'administrator',
				'fields' => array( 'user_email' ),
			)
		);
		$to     = array_values( array_filter( array_map( static fn( $u ): string => (string) $u->user_email, $emails ) ) );
		if ( array() !== $to ) {
			$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
			$email = EmailLayout::render(
				array(
					/* translators: %s: site name. */
					'subject'   => sprintf( __( '[%s] Choose a new emergency admin', 'editorialorbit' ), $site ),
					'preheader' => __( 'Single sign-on is still required. Pick someone who can always get in.', 'editorialorbit' ),
					'eyebrow'   => array(
						'text' => __( 'Single sign-on', 'editorialorbit' ),
						'tone' => 'warning',
					),
					'heading'   => __( 'Choose a new emergency admin', 'editorialorbit' ),
					'body'      => array(
						array( 'p' => __( 'The emergency admin is no longer an administrator on this site. Single sign-on is still required.', 'editorialorbit' ) ),
						array( 'p' => __( 'Choose a new emergency admin in Settings › Single sign-on, so someone can still sign in if your sign-in provider is down.', 'editorialorbit' ) ),
					),
					'action'    => array(
						'label' => __( 'Open Settings › Single sign-on', 'editorialorbit' ),
						'url'   => admin_url( 'admin.php?page=eorb-settings&tab=sso' ),
					),
					'footer'    => array(
						/* translators: %s: site name. */
						'reason' => sprintf( __( 'You get this email because you\'re an administrator of %s.', 'editorialorbit' ), $site ),
					),
				),
				$site
			);
			EmailLayout::send( array_merge( $email, array( 'to' => $to ) ) );
		}
	}
}
