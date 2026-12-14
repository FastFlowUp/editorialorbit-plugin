<?php
/**
 * Require single sign-on: passwords refused everywhere except for the emergency admin
 * (EO-SSO-007, sso.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Every password path goes through `authenticate`, so priority 30 (after core checked the
 * password at 20) refuses the wp-login.php form, XML-RPC, REST Basic auth and other plugins'
 * login forms alike. Application passwords are a separate switch. Nothing here runs when the
 * module is off or `EORB_SSO_DISABLE` is set (SSO rule 10).
 */
class PasswordPolicy {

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
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Build.
	 *
	 * @param SsoSettings        $settings    Settings.
	 * @param ConnectionResolver $connections Connections.
	 * @param SsoLog             $log         Log.
	 */
	public function __construct( SsoSettings $settings, ConnectionResolver $connections, SsoLog $log ) {
		$this->settings    = $settings;
		$this->connections = $connections;
		$this->log         = $log;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'authenticate', array( $this, 'authenticate' ), 30, 3 );
		add_filter( 'allow_password_reset', array( $this, 'allow_password_reset' ), 30, 2 );
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'app_passwords' ), 30, 2 );
		add_filter( 'show_password_fields', array( $this, 'show_password_fields' ), 30, 2 );
		add_filter( 'wp_new_user_notification_email', array( $this, 'new_user_email' ), 30, 3 );
	}

	/**
	 * Whether Require SSO applies now (on, and a connection is on for this site).
	 */
	public function enforced(): bool {
		return $this->settings->require_sso() && array() !== $this->connections->active();
	}

	/**
	 * The refusal.
	 */
	private function blocked_error(): WP_Error {
		$active = $this->connections->active();

		return new WP_Error( 'eorb_sso_required', LoginErrors::message( 'password_blocked', array() === $active ? '' : $active[0]->button_label() ) );
	}

	/**
	 * How the password arrived.
	 */
	private static function via(): string {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		return 'form';
	}

	/**
	 * `authenticate` (30).
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username Username.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public function authenticate( $user, $username = '', $password = '' ) {
		unset( $password );
		if ( ! $this->enforced() ) {
			return $user;
		}
		if ( $user instanceof WP_Error && 'application_passwords_disabled_for_user' === $user->get_error_code() ) {
			$this->blocked( 0, 'rest', (string) $username );
			return $this->blocked_error();
		}
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		// An application password that's allowed (Allow app passwords) isn't a password sign-in.
		if ( did_action( 'application_password_did_authenticate' ) > 0 ) {
			return $user;
		}
		if ( $this->settings->is_emergency_admin( $user->ID ) && $this->settings->emergency_admin_valid() ) {
			return $user;
		}
		$this->blocked( $user->ID, self::via(), $user->user_login );

		return $this->blocked_error();
	}

	/**
	 * `allow_password_reset`: no reset email except for the emergency admin.
	 *
	 * @param bool|WP_Error $allow   Allowed.
	 * @param int           $user_id User.
	 * @return bool|WP_Error
	 */
	public function allow_password_reset( $allow, $user_id = 0 ) {
		if ( ! $this->enforced() || $this->settings->is_emergency_admin( (int) $user_id ) ) {
			return $allow;
		}

		return $this->blocked_error();
	}

	/**
	 * `wp_is_application_passwords_available_for_user`: off unless Allow app passwords.
	 *
	 * @param bool  $available Available.
	 * @param mixed $user      User.
	 */
	public function app_passwords( $available, $user = null ): bool {
		unset( $user );
		if ( ! $this->enforced() || $this->settings->allow_app_passwords() ) {
			return (bool) $available;
		}

		return false;
	}

	/**
	 * `show_password_fields`: hidden for people linked to a provider.
	 *
	 * @param bool  $show Show.
	 * @param mixed $user Profile user.
	 */
	public function show_password_fields( $show, $user = null ): bool {
		if ( ! $this->enforced() || ! $user instanceof WP_User || $this->settings->is_emergency_admin( $user->ID ) ) {
			return (bool) $show;
		}

		return array() === ( new IdentityLinkRepository() )->user_links_for( $user->ID ) ? (bool) $show : false;
	}

	/**
	 * `wp_new_user_notification_email`: "Sign in with {connection}" instead of a password link.
	 *
	 * @param array<string, mixed> $email    Email.
	 * @param WP_User              $user     User.
	 * @param string               $blogname Site name.
	 * @return array<string, mixed>
	 */
	public function new_user_email( $email, $user = null, $blogname = '' ) {
		$active = $this->connections->active();
		if ( ! $this->enforced() || ! is_array( $email ) || array() === $active ) {
			return $email;
		}
		$name             = $user instanceof WP_User ? $user->display_name : '';
		$email['message'] = sprintf(
			/* translators: 1: person's name, 2: site name, 3: button words, 4: address. */
			__( "Hi %1\$s,\n\nYou have an account on %2\$s. This site uses single sign-on: open the address below and choose \"%3\$s\".\n\n%4\$s\n", 'editorialorbit' ),
			$name,
			(string) $blogname,
			$active[0]->button_label(),
			wp_login_url()
		);

		return $email;
	}

	/**
	 * `sso.password_blocked`.
	 *
	 * @param int    $user_id User, or 0.
	 * @param string $via     `form`, `xmlrpc` or `rest`.
	 * @param string $login   Login typed.
	 */
	private function blocked( int $user_id, string $via, string $login ): void {
		unset( $login );
		$this->log->log(
			'sso.password_blocked',
			$user_id,
			array( 'via' => $via ),
			array( 'actor_id' => $user_id )
		);
	}
}
