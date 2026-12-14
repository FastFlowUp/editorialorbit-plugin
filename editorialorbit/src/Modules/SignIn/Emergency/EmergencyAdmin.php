<?php
/**
 * The emergency admin (auth.md §9, EO-AUTH-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Emergency;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Modules\SignIn\Password\PasswordPolicy;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One per site (`eorb_settings_auth.emergency_admin_id`, shared with single sign-on):
 * - `?eorb_emergency=1` shows the password form with its warning while Email and password is off;
 * - a sign-in by them then logs `auth.emergency_login`, emails every administrator and shows
 *   "You signed in with the emergency password." in wp-admin until they sign out;
 * - losing the Administrator role or being deleted turns Email and password back on for everyone,
 *   tells the administrators and leaves "Choose a new emergency admin" in Settings › Sign-in.
 * Never account-locked (Lockout) and never blocked by a two-step role rule (RoleRequirement).
 */
class EmergencyAdmin {

	/**
	 * User meta: hash of the session token of an emergency sign-in.
	 */
	public const META_SESSION = 'eorb_emergency_session';

	/**
	 * Option flag: the emergency admin was lost and needs replacing.
	 */
	public const LOST_OPTION = 'eorb_auth_emergency_lost';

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
	 * Session token set in this request.
	 *
	 * @var string
	 */
	private string $token = '';

	/**
	 * Whether lose() is writing the option (it logs its own event).
	 *
	 * @var bool
	 */
	private bool $losing = false;

	/**
	 * Extra banner sentence from single sign-on ("Everyone else must use single sign-on."), R720.
	 *
	 * @var (callable(): string)|null
	 */
	private $banner_sentence = null;

	/**
	 * Build it.
	 *
	 * @param AuthSettings $settings Settings.
	 * @param AuthEvents   $events   Activity log events.
	 */
	public function __construct( AuthSettings $settings, AuthEvents $events ) {
		$this->settings = $settings;
		$this->events   = $events;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_action( 'login_init', array( $this, 'heading' ), 20 );
		add_action( 'set_logged_in_cookie', array( $this, 'capture_token' ), 10, 6 );
		add_action( 'wp_login', array( $this, 'on_login' ), 15, 2 );
		add_action( 'wp_logout', array( $this, 'on_logout' ) );
		add_action( 'admin_notices', array( $this, 'banner' ) );
		add_action( 'set_user_role', array( $this, 'on_role_change' ), 10, 1 );
		add_action( 'remove_user_role', array( $this, 'on_role_change' ), 10, 1 );
		add_action( 'delete_user', array( $this, 'on_delete' ) );
		add_action( 'remove_user_from_blog', array( $this, 'on_delete' ) );
		add_action( 'update_option_' . AuthSettings::OPTION, array( $this, 'on_settings_change' ), 10, 2 );
	}

	/**
	 * `update_option_eorb_settings_auth`: log a new emergency admin and clear "Choose a new one".
	 *
	 * @param mixed $old_value Before.
	 * @param mixed $value     After.
	 */
	public function on_settings_change( $old_value, $value ): void {
		$before = is_array( $old_value ) && isset( $old_value['emergency_admin_id'] ) && is_numeric( $old_value['emergency_admin_id'] ) ? (int) $old_value['emergency_admin_id'] : 0;
		$after  = is_array( $value ) && isset( $value['emergency_admin_id'] ) && is_numeric( $value['emergency_admin_id'] ) ? (int) $value['emergency_admin_id'] : 0;
		if ( $before === $after ) {
			return;
		}
		if ( $after > 0 ) {
			delete_option( self::LOST_OPTION );
		}
		if ( $this->losing ) {
			return;
		}
		$this->events->log(
			'auth.emergency_admin_changed',
			array(
				'before' => $before,
				'after'  => $after,
			),
			get_current_user_id(),
			$after
		);
	}

	/**
	 * The emergency admin's user, or null.
	 */
	public function user(): ?WP_User {
		$id   = $this->settings->emergency_admin_id();
		$user = $id > 0 ? get_userdata( $id ) : false;

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * Whether a user is the emergency admin.
	 *
	 * @param WP_User $user The person.
	 */
	public function is( WP_User $user ): bool {
		return $user->ID > 0 && $this->settings->emergency_admin_id() === $user->ID;
	}

	/**
	 * `login_init`: "Emergency sign-in" heading on `?eorb_emergency=1` while passwords are off.
	 */
	public function heading(): void {
		if ( $this->settings->password_on() || ! PasswordPolicy::emergency_requested() ) {
			return;
		}
		LoginMessages::set_heading(
			__( 'Emergency sign-in', 'editorialorbit' ),
			__( 'Use this only when the usual way to sign in isn\'t working.', 'editorialorbit' )
		);
	}

	/**
	 * `set_logged_in_cookie`: remember the new session's token.
	 *
	 * @param mixed $cookie     Cookie value.
	 * @param mixed $expire     Expiry.
	 * @param mixed $expiration Expiration.
	 * @param mixed $user_id    User ID.
	 * @param mixed $scheme     Scheme.
	 * @param mixed $token      Session token.
	 */
	public function capture_token( $cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ): void {
		unset( $cookie, $expire, $expiration, $user_id, $scheme );
		$this->token = is_string( $token ) ? $token : '';
	}

	/**
	 * `wp_login`: a password sign-in by the emergency admin while passwords are off for others.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function on_login( $user_login, $user = null ): void {
		unset( $user_login );
		if ( ! $user instanceof WP_User || ! $this->is( $user ) || $this->settings->password_on() ) {
			return;
		}
		// Google, Microsoft and sign-in links aren't the emergency password.
		if ( did_action( 'eorb_auth_provider_sign_in' ) || did_action( 'eorb_auth_link_sign_in' ) ) {
			return;
		}

		if ( '' !== $this->token ) {
			update_user_meta( $user->ID, self::META_SESSION, hash( 'sha256', $this->token ) );
		}

		$this->events->log( 'auth.emergency_login', array( 'method' => 'emergency' ), $user->ID, $user->ID );
		$this->email_admins( $user );
	}

	/**
	 * `wp_logout`: the banner ends with the session.
	 *
	 * @param mixed $user_id Who signed out.
	 */
	public function on_logout( $user_id = 0 ): void {
		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			delete_user_meta( (int) $user_id, self::META_SESSION );
		}
	}

	/**
	 * Whether this module reports a password sign-in by this person as an emergency sign-in.
	 * Single sign-on's own emergency admin hands its email and banner over to this one when
	 * it does, so both modules on never send two emails or show two banners (R720).
	 *
	 * @param WP_User $user The person.
	 */
	public function covers( WP_User $user ): bool {
		return $this->is( $user ) && ! $this->settings->password_on();
	}

	/**
	 * Let single sign-on say why everyone else is shut out (R720).
	 *
	 * @param callable(): string $sentence Returns the sentence, or '' to keep the default.
	 */
	public function set_banner_sentence( callable $sentence ): void {
		$this->banner_sentence = $sentence;
	}

	/**
	 * Whether the current session is an emergency sign-in recorded by this module.
	 */
	public function session_flagged(): bool {
		$user = wp_get_current_user();
		if ( 0 === $user->ID || ! $this->is( $user ) ) {
			return false;
		}
		$stored = (string) get_user_meta( $user->ID, self::META_SESSION, true );
		$token  = wp_get_session_token();

		return '' !== $stored && '' !== $token && hash_equals( $stored, hash( 'sha256', $token ) );
	}

	/**
	 * `admin_notices`: "You signed in with the emergency password." It's marked as a page banner
	 * so EditorialOrbit screens show it above the page on every page (SiteNotices).
	 */
	public function banner(): void {
		if ( ! $this->session_flagged() ) {
			return;
		}
		$middle = null !== $this->banner_sentence ? (string) call_user_func( $this->banner_sentence ) : '';
		if ( '' === $middle ) {
			$middle = __( 'Every administrator was told.', 'editorialorbit' );
		}
		printf(
			'<!--eorb-page-banner--><div class="notice notice-warning eo-emergency-notice" role="status"><p><strong>%1$s</strong> %2$s %3$s</p></div><!--/eorb-page-banner-->',
			esc_html__( 'You signed in with the emergency password.', 'editorialorbit' ),
			esc_html( $middle ),
			esc_html__( 'Fix the problem, then sign out.', 'editorialorbit' )
		);
	}

	/**
	 * `set_user_role`, `remove_user_role`: losing Administrator ends the emergency admin.
	 *
	 * @param mixed $user_id User ID.
	 */
	public function on_role_change( $user_id ): void {
		if ( ! is_numeric( $user_id ) || (int) $user_id !== $this->settings->emergency_admin_id() ) {
			return;
		}
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof WP_User && in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}
		$this->lose( (int) $user_id );
	}

	/**
	 * `delete_user`: the emergency admin was deleted.
	 *
	 * @param mixed $user_id User ID.
	 */
	public function on_delete( $user_id ): void {
		if ( is_numeric( $user_id ) && (int) $user_id === $this->settings->emergency_admin_id() ) {
			$this->lose( (int) $user_id );
		}
	}

	/**
	 * Turn Email and password back on, clear the setting and tell the administrators.
	 *
	 * @param int $user_id The former emergency admin.
	 */
	private function lose( int $user_id ): void {
		$stored = get_option( AuthSettings::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$password_was_off             = isset( $stored['methods.password'] ) && false === $stored['methods.password'];
		$stored['methods.password']   = true;
		$stored['emergency_admin_id'] = 0;
		unset( $stored['methods'] );
		$this->losing = true;
		update_option( AuthSettings::OPTION, $stored );
		$this->losing = false;
		update_option( self::LOST_OPTION, 1, false );

		$this->events->log(
			'auth.emergency_admin_changed',
			array(
				'before'           => $user_id,
				'after'            => 0,
				'password_back_on' => $password_was_off,
			),
			get_current_user_id(),
			$user_id
		);

		foreach ( self::administrators( $user_id ) as $admin ) {
			$switched = switch_to_user_locale( $admin->ID );
			$site     = AuthEmail::site_name();
			AuthEmail::send(
				AuthEmail::build(
					$admin->user_email,
					/* translators: %s: site name. */
					sprintf( __( 'Choose a new emergency admin for %s', 'editorialorbit' ), $site ),
					/* translators: %s: site name. */
					sprintf( __( 'Choose a new emergency admin for %s', 'editorialorbit' ), $site ),
					array(
						__( 'The emergency admin is no longer an administrator, so Email and password is on again for everyone.', 'editorialorbit' ),
						__( 'Choose a new emergency admin in Settings › Sign-in.', 'editorialorbit' ),
					),
					__( 'Open Settings › Sign-in', 'editorialorbit' ),
					admin_url( 'admin.php?page=eorb-settings&tab=sign-in' )
				)
			);
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Email every administrator about an emergency sign-in (`auth_emergency_login`).
	 *
	 * @param WP_User $user The emergency admin.
	 */
	private function email_admins( WP_User $user ): void {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$agent = \EditorialOrbit\Modules\SignIn\Support\BrowserLabel::from();
		foreach ( self::administrators( 0 ) as $admin ) {
			$switched = switch_to_user_locale( $admin->ID );
			$site     = AuthEmail::site_name();
			AuthEmail::send(
				AuthEmail::build(
					$admin->user_email,
					/* translators: 1: person's name, 2: site name. */
					sprintf( __( '%1$s used the emergency sign-in on %2$s', 'editorialorbit' ), $user->display_name, $site ),
					__( 'Someone used the emergency sign-in', 'editorialorbit' ),
					array(
						/* translators: 1: person's name, 2: date and time. */
						sprintf( __( '%1$s signed in with the emergency password on %2$s.', 'editorialorbit' ), $user->display_name, wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ) ),
					),
					__( 'Open the Activity log', 'editorialorbit' ),
					admin_url( 'admin.php?page=eorb-settings&tab=activity' ),
					array(),
					array(
						'eyebrow' => array(
							'text' => __( 'Emergency sign-in', 'editorialorbit' ),
							'tone' => 'danger',
						),
						'facts'   => array_values(
							array_filter(
								array(
									array(
										'label' => __( 'Who', 'editorialorbit' ),
										'value' => (string) $user->display_name,
									),
									array(
										'label' => __( 'Device', 'editorialorbit' ),
										'value' => (string) $agent,
									),
									array(
										'label' => __( 'IP address', 'editorialorbit' ),
										'value' => $ip,
									),
								),
								static fn( array $f ): bool => '' !== $f['value']
							)
						),
						'callout' => array(
							'title' => __( 'Not planned?', 'editorialorbit' ),
							'text'  => __( 'If this wasn\'t planned, check Settings › Activity log and change that account\'s password.', 'editorialorbit' ),
						),
						/* translators: %s: site name. */
						'reason'  => sprintf( __( 'You get this email because you\'re an administrator of %s. It can\'t be turned off.', 'editorialorbit' ), $site ),
					)
				)
			);
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Administrators of the site (except one).
	 *
	 * @param int $except User ID to leave out.
	 * @return list<WP_User>
	 */
	private static function administrators( int $except ): array {
		$users = get_users(
			array(
				'role'    => 'administrator',
				'exclude' => $except > 0 ? array( $except ) : array(),
				'number'  => 50,
			)
		);

		return array_values( array_filter( $users, static fn( $user ): bool => $user instanceof WP_User ) );
	}
}
