<?php
/**
 * Sign-in attempt limits, sign-in events and conflict detection (Core; R86).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Auth\Rest\LockoutsController;
use EditorialOrbit\Core\Auth\Settings\AuthTab;
use EditorialOrbit\Core\Auth\Settings\SignInSettingsScreen;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Runs whenever EditorialOrbit is active, whether or not module `sign_in` (the branded page)
 * is on (R86, EO-AUTH-001): lockout and rate limits, the `authenticate` checks, the `auth.*`
 * Activity events and the conflict detector that makes lockout step aside. `EORB_AUTH_DISABLE`
 * turns all of it off. boot() only adds hooks; nothing here reads the database at boot.
 */
final class AuthServiceProvider implements ServiceProvider {

	/**
	 * Transient that keeps `auth.disabled_by_constant` to once a day.
	 */
	private const DISABLED_LOGGED_KEY = 'eorb_auth_disabled_logged';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( AuthSettings::class, static fn(): AuthSettings => new AuthSettings() );
		$container->singleton( RateLimiter::class, static fn(): RateLimiter => new RateLimiter() );
		$container->singleton(
			AuthEvents::class,
			static fn( Container $c ): AuthEvents => new AuthEvents( $c->get( ActivityLogger::class ) )
		);
		$container->singleton(
			ConflictDetector::class,
			static fn( Container $c ): ConflictDetector => new ConflictDetector( $c->get( AuthEvents::class ) )
		);
		$container->singleton(
			Lockout::class,
			static fn( Container $c ): Lockout => new Lockout(
				$c->get( RateLimiter::class ),
				$c->get( AuthSettings::class ),
				$c->get( AuthEvents::class )
			)
		);
		$container->singleton( PasswordAuth::class, static fn(): PasswordAuth => new PasswordAuth() );
		$container->singleton(
			LockoutsController::class,
			static fn( Container $c ): LockoutsController => new LockoutsController( $c->get( Lockout::class ), $c->get( ConflictDetector::class ) )
		);
		$container->singleton(
			SignInSettingsScreen::class,
			static fn( Container $c ): SignInSettingsScreen => new SignInSettingsScreen(
				$c->get( ConflictDetector::class ),
				$c->get( AuthEvents::class ),
				static fn(): bool => ! $c->has( ModuleLoader::class ) || $c->get( ModuleLoader::class )->is_effective( 'sign_in' ),
				static fn(): bool => $c->has( ModuleLoader::class ) && $c->get( ModuleLoader::class )->is_effective( 'sso' )
			)
		);
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		// Sign-in events need the Activity log writer; without it (a partial core list in tests) stay idle.
		if ( null === $this->container || ! $this->container->has( ActivityLogger::class ) ) {
			return;
		}

		$c = $this->container;

		// Settings › Sign-in is there whether or not module `sign_in` is on (R98), and read-only
		// with `EORB_AUTH_DISABLE`. The schema is added once the Settings registry exists.
		if ( $c->has( SettingsRegistry::class ) ) {
			$c->get( SettingsRegistry::class )->add_schema( new AuthTab() );
			add_filter( 'rest_request_before_callbacks', array( AuthTab::class, 'capture' ), 10, 3 );
			add_filter( 'rest_request_after_callbacks', array( AuthTab::class, 'release' ) );
		}
		$c->get( SignInSettingsScreen::class )->register();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		if ( self::disabled_by_constant() ) {
			add_action( 'init', array( $this, 'log_disabled_by_constant' ), 20 );
			return;
		}

		$c->get( AuthEvents::class )->register();
		$c->get( ConflictDetector::class )->register();

		add_filter( 'authenticate', array( $this, 'lockout_check' ), 1, 3 );
		add_filter( 'authenticate', array( $this, 'lockout_enforce' ), PHP_INT_MAX, 1 );
		add_action( 'wp_login_failed', array( $this, 'lockout_failed' ), 10, 2 );
		add_action( 'wp_login', array( $this, 'lockout_success' ), 10, 2 );

		$c->get( PasswordAuth::class )->register();
	}

	/**
	 * `rest_api_init`: `GET /auth/lockouts`, `DELETE /auth/lockouts/{key}`.
	 */
	public function register_routes(): void {
		if ( null !== $this->container ) {
			$this->container->get( LockoutsController::class )->register_routes();
		}
	}

	/**
	 * `authenticate` priority 1, unless another plugin handles lockout.
	 *
	 * @param mixed $user     Result so far.
	 * @param mixed $username What was typed.
	 * @param mixed $password Password typed.
	 * @return mixed
	 */
	public function lockout_check( $user, $username = '', $password = '' ) {
		$lockout = $this->lockout_on() ? $this->lockout() : null;

		return null === $lockout ? $user : $lockout->check( $user, $username, $password );
	}

	/**
	 * `authenticate` last: keep a refused attempt refused.
	 *
	 * @param mixed $user Result so far.
	 * @return mixed
	 */
	public function lockout_enforce( $user ) {
		$lockout = $this->lockout();

		return null === $lockout ? $user : $lockout->enforce( $user );
	}

	/**
	 * `wp_login_failed`: count the failure, unless another plugin handles lockout.
	 *
	 * @param mixed $username What was typed.
	 * @param mixed $error    Why it failed.
	 */
	public function lockout_failed( $username, $error = null ): void {
		$lockout = $this->lockout_on() ? $this->lockout() : null;
		$lockout?->on_failed( $username, $error );
	}

	/**
	 * `wp_login`: clear the account + IP counter.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function lockout_success( $user_login, $user = null ): void {
		$lockout = $this->lockout_on() ? $this->lockout() : null;
		$lockout?->on_success( $user_login, $user );
	}

	/**
	 * Log `auth.disabled_by_constant` at most once a day while the constant is set.
	 */
	public function log_disabled_by_constant(): void {
		if ( null === $this->container || false !== get_transient( self::DISABLED_LOGGED_KEY ) ) {
			return;
		}

		set_transient( self::DISABLED_LOGGED_KEY, 1, DAY_IN_SECONDS );
		$this->container->get( AuthEvents::class )->log( 'auth.disabled_by_constant', array( 'method' => 'password' ) );
	}

	/**
	 * Whether `EORB_AUTH_DISABLE` turns every EditorialOrbit sign-in rule off.
	 */
	public static function disabled_by_constant(): bool {
		return defined( 'EORB_AUTH_DISABLE' ) && (bool) EORB_AUTH_DISABLE;
	}

	/**
	 * Nothing to install: `eorb_settings_auth` falls back to the schema defaults.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo; locks and counters expire on their own.
	 */
	public function deactivate(): void {
	}

	/**
	 * Whether EditorialOrbit's own lockout runs (off when another plugin limits attempts).
	 */
	private function lockout_on(): bool {
		return null !== $this->container && ! $this->container->get( ConflictDetector::class )->handles_lockout();
	}

	/**
	 * The lockout service.
	 */
	private function lockout(): ?Lockout {
		$lockout = null === $this->container ? null : $this->container->get( Lockout::class );

		return $lockout instanceof Lockout ? $lockout : null;
	}
}
