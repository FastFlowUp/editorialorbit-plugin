<?php
/**
 * The Sign-in page module (key `sign_in`, off until an administrator turns it on, R1002; R67, ADR-023).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\SignIn\Login\KeepSignedIn;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Login\LoginRedirect;
use EditorialOrbit\Modules\SignIn\Login\LoginScreen;
use EditorialOrbit\Modules\SignIn\Login\LoginStyles;
use EditorialOrbit\Modules\SignIn\Invite\InviteFlow;
use EditorialOrbit\Modules\SignIn\Invite\InviteMailer;
use EditorialOrbit\Modules\SignIn\Invite\UsersRowAction;
use EditorialOrbit\Modules\SignIn\Password\ResetFlow;
use EditorialOrbit\Modules\SignIn\Rest\InvitesController;
use EditorialOrbit\Modules\SignIn\Tokens\TokenHasher;
use EditorialOrbit\Modules\SignIn\Tokens\TokenRepository;
use EditorialOrbit\Modules\SignIn\Tokens\TokensCleanupJob;

defined( 'ABSPATH' ) || exit;

/**
 * The branded wp-login.php page (auth.md §2): look, words, landing page and "Keep me signed in".
 * Attempt limits, `authenticate` checks and `auth.*` events are Core (`Core\Auth`, R86) and run
 * whether or not this module is on. M1-T137 and M1-T138; forgot and reset password (M1-T139) and
 * accept invite with Resend invite (M1-T140). M5 adds Continue with Google and Microsoft, sign-in
 * links, two-step verification and the emergency admin ({@see SignInMethods}, M5-T44…T53).
 */
final class SignInServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services. They use the Core\Auth services, resolved lazily.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			LoginScreen::class,
			static fn( Container $c ): LoginScreen => new LoginScreen( $c->get( ConflictDetector::class ), $c->get( Lockout::class ) )
		);
		$container->singleton(
			LoginStyles::class,
			static fn( Container $c ): LoginStyles => new LoginStyles( $c->get( ConflictDetector::class ), EORB_PATH . 'build/', EORB_URL . 'build/' )
		);
		$container->singleton(
			LoginMessages::class,
			static fn( Container $c ): LoginMessages => new LoginMessages( $c->get( Lockout::class ), $c->get( AuthEvents::class ) )
		);
		$container->singleton(
			LoginRedirect::class,
			static fn( Container $c ): LoginRedirect => new LoginRedirect(
				static function () use ( $c ): bool {
					if ( ! $c->has( ModuleLoader::class ) ) {
						return true;
					}
					$loader = $c->get( ModuleLoader::class );

					return ! $loader instanceof ModuleLoader || $loader->is_effective( 'plan' );
				}
			)
		);
		$container->singleton(
			KeepSignedIn::class,
			static fn( Container $c ): KeepSignedIn => new KeepSignedIn( $c->get( AuthSettings::class ) )
		);
		$container->singleton(
			ResetFlow::class,
			static fn( Container $c ): ResetFlow => new ResetFlow(
				$c->get( RateLimiter::class ),
				$c->get( Lockout::class ),
				$c->get( AuthSettings::class ),
				$c->get( AuthEvents::class )
			)
		);
		$container->singleton( TokenRepository::class, static fn(): TokenRepository => new TokenRepository() );
		$container->singleton( TokenHasher::class, static fn(): TokenHasher => new TokenHasher() );
		$container->singleton(
			InviteFlow::class,
			static fn( Container $c ): InviteFlow => new InviteFlow(
				$c->get( TokenRepository::class ),
				$c->get( TokenHasher::class ),
				new InviteMailer(),
				$c->get( Lockout::class ),
				$c->get( AuthEvents::class )
			)
		);
		$container->singleton(
			UsersRowAction::class,
			static fn( Container $c ): UsersRowAction => new UsersRowAction( $c->get( InviteFlow::class ) )
		);
		$container->singleton(
			InvitesController::class,
			static fn( Container $c ): InvitesController => new InvitesController( $c->get( InviteFlow::class ) )
		);
		$container->singleton(
			TokensCleanupJob::class,
			static fn( Container $c ): TokensCleanupJob => new TokensCleanupJob( $c->get( TokenRepository::class ) )
		);
		SignInMethods::register( $container );
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		// The page needs the Core\Auth services; without them (a partial core list in tests) stay idle.
		if ( null === $this->container || ! $this->container->has( Lockout::class ) ) {
			return;
		}

		if ( AuthServiceProvider::disabled_by_constant() ) {
			return;
		}

		$c = $this->container;

		$c->get( KeepSignedIn::class )->register();
		$c->get( LoginRedirect::class )->register();
		$c->get( LoginScreen::class )->register();
		$c->get( LoginMessages::class )->register();
		$c->get( LoginStyles::class )->register();
		$c->get( ResetFlow::class )->register();
		$c->get( InviteFlow::class )->register();
		$c->get( UsersRowAction::class )->register();
		SignInMethods::boot( $c );

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( TokensCleanupJob::HOOK, array( $this, 'run_tokens_cleanup' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
	}

	/**
	 * `rest_api_init`: `POST /users/{id}/invite`.
	 */
	public function register_routes(): void {
		$this->container?->get( InvitesController::class )->register_routes();
	}

	/**
	 * Handler for `eorb_auth_tokens_cleanup`.
	 */
	public function run_tokens_cleanup(): void {
		$this->container?->get( TokensCleanupJob::class )->run();
	}

	/**
	 * `action_scheduler_init`: keep the daily clean-up scheduled (admin, cron and WP-CLI requests).
	 */
	public function ensure_recurring(): void {
		if ( null === $this->container || ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}

		$scheduler = $this->container->has( JobScheduler::class ) ? $this->container->get( JobScheduler::class ) : new JobScheduler();
		$scheduler->schedule_daily( TokensCleanupJob::HOOK, TokensCleanupJob::TIME, 'core' );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}
}
