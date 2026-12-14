<?php
/**
 * `wp editorialorbit auth status|unlock|two-step|emergency-admin` (auth.md §9; EO-AUTH-009, 018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Cli;

use Closure;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Modules\SignIn\Emergency\EmergencyAdmin;
use EditorialOrbit\Modules\SignIn\TwoStep\TwoStepManager;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The way back for hosts with shell access: see how people sign in, end a lock, reset someone's
 * two-step verification and choose the emergency admin. Every change is logged with "WP-CLI".
 */
final class AuthCommand extends Command {

	/**
	 * Returns the services.
	 *
	 * @var Closure(string): object
	 */
	private Closure $get;

	/**
	 * Build the command.
	 *
	 * @param Closure $get `fn( string $class ): object` from the container.
	 * @phpstan-param Closure(string): object $get
	 */
	public function __construct( Closure $get ) {
		$this->get = $get;
	}

	/**
	 * Show the ways to sign in, two-step, lockout and the emergency admin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit auth status
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$settings  = $this->settings();
		$emergency = $settings->emergency_admin_id();
		$user      = $emergency > 0 ? get_userdata( $emergency ) : false;
		$manager   = $this->two_step_manager();
		$lockout   = $this->lockout();

		$rows = array(
			array(
				'item'  => 'EORB_AUTH_DISABLE',
				'value' => AuthServiceProvider::disabled_by_constant() ? 'set (plain WordPress login)' : 'not set',
			),
		);
		foreach ( array( 'password', 'google', 'microsoft', 'sign_in_link' ) as $method ) {
			$rows[] = array(
				'item'  => 'Method ' . $method,
				'value' => $settings->method_on( $method ) ? 'on' : 'off',
			);
		}
		$rows[] = array(
			'item'  => 'Two-step',
			'value' => null === $manager->deferred_to() ? 'EditorialOrbit' : 'handled by ' . $manager->deferred_to(),
		);
		$rows[] = array(
			'item'  => 'Two-step required for',
			'value' => implode( ', ', $settings->two_step_required_roles() ),
		);
		$rows[] = array(
			'item'  => 'Emergency admin',
			'value' => $user instanceof WP_User ? $user->user_login . ' (#' . $user->ID . ')' : 'none',
		);
		$rows[] = array(
			'item'  => 'Locked right now',
			'value' => (string) count( $lockout->locked_now() ),
		);

		$this->print_items( $assoc_args, $rows, array( 'item', 'value' ) );
	}

	/**
	 * End locks for a person or an IP address.
	 *
	 * ## OPTIONS
	 *
	 * <user-or-ip>
	 * : Login, email, user ID or IP address.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit auth unlock maya
	 *     wp editorialorbit auth unlock 203.0.113.7
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function unlock( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$needle = strtolower( trim( $args[0] ?? '' ) );
		if ( '' === $needle ) {
			$this->fail( 'Give a login, email, user ID or IP address.' );
			return;
		}
		$user    = $this->find_user( $needle );
		$names   = $user instanceof WP_User ? array( strtolower( $user->user_login ), strtolower( $user->user_email ), strtolower( $user->display_name ) ) : array( $needle );
		$lockout = $this->lockout();
		$ended   = 0;
		foreach ( $lockout->locked_now() as $lock ) {
			$label = strtolower( $lock['label'] );
			foreach ( $names as $name ) {
				if ( '' !== $name && str_contains( $label, $name ) ) {
					$ended += $lockout->unlock( (string) $lock['key'], 0 ) ? 1 : 0;
					break;
				}
			}
		}
		if ( 0 === $ended ) {
			$this->warning( 'No lock matched.' );
			return;
		}
		$this->success( sprintf( 'Ended %d lock(s).', $ended ) );
	}

	/**
	 * Two-step verification for one person.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : `reset`.
	 *
	 * <user>
	 * : Login, email or user ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit auth two-step reset maya
	 *
	 * @subcommand two-step
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function two_step( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		if ( 'reset' !== ( $args[0] ?? '' ) ) {
			$this->fail( 'Use: wp editorialorbit auth two-step reset <user>' );
			return;
		}
		$user = $this->find_user( (string) ( $args[1] ?? '' ) );
		if ( ! $user instanceof WP_User ) {
			$this->fail( 'User not found.' );
			return;
		}
		$this->two_step_manager()->reset( $user, 0 );
		$this->success( sprintf( 'Two-step verification reset for %s. They were signed out everywhere.', $user->user_login ) );
	}

	/**
	 * Choose the emergency admin (an Administrator).
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : Login, email or user ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit auth emergency-admin admin
	 *
	 * @subcommand emergency-admin
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function emergency_admin( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$user = $this->find_user( (string) ( $args[0] ?? '' ) );
		if ( ! $user instanceof WP_User || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			$this->fail( 'Choose an Administrator.' );
			return;
		}
		$stored = get_option( AuthSettings::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$stored['emergency_admin_id'] = $user->ID;
		update_option( AuthSettings::OPTION, $stored );
		delete_option( EmergencyAdmin::LOST_OPTION );

		$this->success( sprintf( '%s is the emergency admin.', $user->user_login ) );
	}

	/**
	 * A user by ID, login or email.
	 *
	 * @param string $value Value.
	 */
	private function find_user( string $value ): ?WP_User {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$user = is_numeric( $value ) ? get_userdata( (int) $value ) : false;
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'login', $value );
		}
		if ( ! $user instanceof WP_User && is_email( $value ) ) {
			$user = get_user_by( 'email', $value );
		}

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * Settings.
	 */
	private function settings(): AuthSettings {
		$settings = ( $this->get )( AuthSettings::class );

		return $settings instanceof AuthSettings ? $settings : new AuthSettings();
	}

	/**
	 * Lockout.
	 */
	private function lockout(): Lockout {
		$lockout = ( $this->get )( Lockout::class );
		assert( $lockout instanceof Lockout );

		return $lockout;
	}

	/**
	 * Two-step rules.
	 */
	private function two_step_manager(): TwoStepManager {
		$manager = ( $this->get )( TwoStepManager::class );
		assert( $manager instanceof TwoStepManager );

		return $manager;
	}
}
