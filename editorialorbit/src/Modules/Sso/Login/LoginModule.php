<?php
/**
 * Wires the login screen, starting sign-in, Require SSO, the emergency admin and the admin
 * connection routes (M6-T03, T10, T11, T12, T14, T37, T38).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Sso\Cli\SsoCommand;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Rest\ConnectionsController;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SiteHealth\SsoChecks;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoActivityLabels;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;

defined( 'ABSPATH' ) || exit;

/**
 * `wp-login.php?action=eorb_sso&connection={slug}[&redirect_to=…][&eorb_test={id}]` starts
 * sign-in: a normal start needs a connection that's on for this site; a test start needs the
 * test to belong to the signed-in admin.
 */
final class LoginModule {

	/**
	 * Services.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		$c->singleton(
			PasswordPolicy::class,
			static fn( Container $c ): PasswordPolicy => new PasswordPolicy( $c->get( SsoSettings::class ), $c->get( ConnectionResolver::class ), $c->get( SsoLog::class ) )
		);
		$c->singleton(
			EmergencyAdmin::class,
			static fn( Container $c ): EmergencyAdmin => new EmergencyAdmin(
				$c->get( SsoSettings::class ),
				$c->get( SessionPolicy::class ),
				$c->get( SsoLog::class ),
				$c->has( RateLimiter::class ) ? $c->get( RateLimiter::class ) : new RateLimiter(),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$c->singleton(
			LoginScreen::class,
			static fn( Container $c ): LoginScreen => new LoginScreen( $c->get( SsoSettings::class ), $c->get( ConnectionResolver::class ) )
		);
		$c->singleton(
			DomainRouter::class,
			static fn( Container $c ): DomainRouter => new DomainRouter( $c->get( ConnectionResolver::class ), $c->has( RateLimiter::class ) ? $c->get( RateLimiter::class ) : new RateLimiter() )
		);
	}

	/**
	 * Hooks.
	 *
	 * @param Container $c Container.
	 */
	public static function boot( Container $c ): void {
		add_action(
			'rest_api_init',
			static function (): void {
				( new ConnectionsController() )->register_routes();
				if ( is_multisite() ) {
					( new ConnectionsController( true ) )->register_routes();
				}
			}
		);
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'editorialorbit sso', new SsoCommand( static fn(): Container => $c ) );
		}
		add_filter( 'eorb_security_health_tests', array( SsoChecks::class, 'register' ) );
		add_action( 'wp_ajax_health-check-eo-sec-scim-auth-header', array( SsoChecks::class, 'ajax_scim_auth_header' ) );
		add_filter( 'eorb_activity_labels', array( SsoActivityLabels::class, 'filter' ) );

		if ( ! $c->get( SsoSchema::class )->is_current() ) {
			return;
		}

		if ( SsoSettings::disabled_by_constant() ) {
			add_action( 'init', array( self::class, 'log_disabled_by_constant' ) );
			return;
		}

		add_action( 'login_form_eorb_sso', static fn() => self::start( $c ) );
		$c->get( LoginScreen::class )->register();
		$c->get( PasswordPolicy::class )->register();
		$c->get( EmergencyAdmin::class )->register();
		$c->get( DomainRouter::class )->register();
	}

	/**
	 * `sso.disabled_by_constant`, once a day while `EORB_SSO_DISABLE` is set (EO-SSO-008).
	 */
	public static function log_disabled_by_constant(): void {
		if ( false !== get_transient( 'eorb_sso_disabled_logged' ) ) {
			return;
		}
		set_transient( 'eorb_sso_disabled_logged', 1, DAY_IN_SECONDS );
		\EditorialOrbit\Plugin::instance()->container()->get( SsoLog::class )->log( 'sso.disabled_by_constant', 0, array(), array( 'actor_id' => 0 ) );
	}

	/**
	 * `login_form_eorb_sso`: start sign-in with a connection.
	 *
	 * @param Container $c Container.
	 */
	public static function start( Container $c ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the start link is a plain GET; RelayState and state carry the CSRF protection.
		$slug    = isset( $_GET['connection'] ) ? sanitize_key( wp_unslash( $_GET['connection'] ) ) : '';
		$test_id = isset( $_GET['eorb_test'] ) ? sanitize_text_field( wp_unslash( $_GET['eorb_test'] ) ) : '';
		$target  = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		$hint    = isset( $_GET['login_hint'] ) ? sanitize_email( wp_unslash( $_GET['login_hint'] ) ) : '';
		$passive = isset( $_GET['eorb_passive'] ) && '1' === $_GET['eorb_passive'];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$responder  = $c->get( SignInFinisher::class )->responder();
		$resolver   = $c->get( ConnectionResolver::class );
		$connection = '' === $slug ? null : $resolver->by_slug( $slug );

		if ( null === $connection ) {
			$responder->redirect( wp_login_url() );
		}

		$relay = array(
			'c' => $connection->slug(),
			's' => $connection->scope(),
			'r' => '' === $target ? '' : wp_validate_redirect( $target, '' ),
		);
		if ( '' !== $hint ) {
			$relay['h'] = $hint;
		}
		if ( $passive && '' === $test_id ) {
			$relay['p'] = 1;
		}

		if ( '' !== $test_id ) {
			$record = $c->get( TestResultStore::class )->get( $test_id, get_current_user_id() );
			if ( null === $record || (int) $record['connection_id'] !== $connection->id() ) {
				$responder->send( '<!DOCTYPE html><html><body><p>' . esc_html__( 'This test has expired. Start it again from Settings › Single sign-on.', 'editorialorbit' ) . '</p></body></html>', 'text/html', 403 );
			}
			$relay['t'] = $test_id;
			$relay['r'] = '';
			self::go( $c, $connection, $relay, true );
		} else {
			if ( ! $resolver->usable( $connection ) ) {
				$responder->redirect( wp_login_url() );
			}
			self::go( $c, $connection, $relay, false );
		}
	}

	/**
	 * Hand over to the protocol's starter.
	 *
	 * @param Container            $c           Container.
	 * @param Connection           $connection  Connection.
	 * @param array<string, mixed> $relay       Relay payload.
	 * @param bool                 $force_authn Test sign-in.
	 */
	private static function go( Container $c, Connection $connection, array $relay, bool $force_authn ): void {
		if ( ! $c->get( ProtocolRegistry::class )->start( $connection, $relay, $force_authn ) ) {
			$c->get( SignInFinisher::class )->responder()->redirect( wp_login_url() );
		}
	}
}
