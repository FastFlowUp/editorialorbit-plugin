<?php
/**
 * People who signed in with single sign-on, and turning their access off or on from wp-admin.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Deprovision;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Jobs\ReassignWorkJob;
use EditorialOrbit\Modules\Sso\Rest\PeopleController;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registered by SsoServiceProvider (PARTS). Only a signed-in administrator starts any of this
 * (R1004): a sign-in provider has no way to turn an account off or on.
 */
final class DeprovisionModule {

	/**
	 * The container the hooks read from.
	 *
	 * @var Container|null
	 */
	private static ?Container $container = null;

	/**
	 * Services.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		$opt  = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;
		$make = static fn( Container $c, string $id, callable $fallback ) => $c->has( $id ) ? $c->get( $id ) : $fallback();

		$c->singleton( WorkRepository::class, static fn(): WorkRepository => new WorkRepository() );
		$c->singleton(
			UserDeactivator::class,
			static fn( Container $c ): UserDeactivator => new UserDeactivator(
				$c->get( SsoSettings::class ),
				$c->get( IdentityLinkRepository::class ),
				$c->get( ConnectionResolver::class ),
				$c->get( EffectiveGroups::class ),
				$c->get( GroupMapper::class ),
				$c->get( WorkRepository::class ),
				$c->get( SsoLog::class ),
				$opt( $c, JobScheduler::class )
			)
		);
		$c->singleton(
			WorkReassigner::class,
			static fn( Container $c ): WorkReassigner => new WorkReassigner(
				$c->get( WorkRepository::class ),
				$make( $c, TaskRepository::class, static fn(): TaskRepository => new TaskRepository() ),
				$make( $c, StepRunRepository::class, static fn(): StepRunRepository => new StepRunRepository() ),
				$make( $c, CampaignRepository::class, static fn(): CampaignRepository => new CampaignRepository() ),
				$make( $c, TeamRepository::class, static fn(): TeamRepository => new TeamRepository() ),
				$c->get( SsoSettings::class ),
				$c->get( SsoLog::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, Notifier::class )
			)
		);
		$c->singleton( ReassignWorkJob::class, static fn( Container $c ): ReassignWorkJob => new ReassignWorkJob( $c->get( WorkReassigner::class ) ) );
		$c->singleton(
			PeopleController::class,
			static fn( Container $c ): PeopleController => new PeopleController(
				$c->get( IdentityLinkRepository::class ),
				$c->get( ConnectionResolver::class ),
				$c->get( EffectiveGroups::class ),
				$make( $c, TeamRepository::class, static fn(): TeamRepository => new TeamRepository() ),
				$c->get( UserDeactivator::class )
			)
		);
	}

	/**
	 * Hooks (static callbacks, so booting twice adds nothing twice).
	 *
	 * @param Container $c Container.
	 */
	public static function boot( Container $c ): void {
		self::$container = $c;
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( UserDeactivator::JOB, array( self::class, 'reassign_work' ) );
		TurnedOffSignIn::register();
	}

	/**
	 * The container.
	 */
	private static function c(): Container {
		return self::$container ?? \EditorialOrbit\Plugin::instance()->container();
	}

	/**
	 * `rest_api_init`.
	 */
	public static function register_routes(): void {
		$c = self::c();
		if ( $c->get( SsoSchema::class )->is_current() ) {
			$c->get( PeopleController::class )->register_routes();
		}
	}

	/**
	 * `eorb_sso_reassign_work`.
	 *
	 * @param mixed $payload Payload.
	 */
	public static function reassign_work( $payload = array() ): void {
		self::c()->get( ReassignWorkJob::class )->handle( $payload );
	}
}
