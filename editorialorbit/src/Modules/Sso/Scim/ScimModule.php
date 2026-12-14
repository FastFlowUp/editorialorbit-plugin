<?php
/**
 * Automatic account updates: SCIM routes, provisioning keys, people and turning off access.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Deprovision\TurnedOffSignIn;
use EditorialOrbit\Modules\Sso\Deprovision\UserDeactivator;
use EditorialOrbit\Modules\Sso\Deprovision\WorkReassigner;
use EditorialOrbit\Modules\Sso\Deprovision\WorkRepository;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Identity\IdentityResolver;
use EditorialOrbit\Modules\Sso\Jobs\GroupRecalcJob;
use EditorialOrbit\Modules\Sso\Jobs\ReassignWorkJob;
use EditorialOrbit\Modules\Sso\Rest\PeopleController;
use EditorialOrbit\Modules\Sso\Rest\ScimKeysController;
use EditorialOrbit\Modules\Sso\Rest\ScimLogController;
use EditorialOrbit\Modules\Sso\Schema\SsoSchema;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registered by SsoServiceProvider (PARTS).
 */
final class ScimModule {

	/**
	 * Services.
	 *
	 * @param Container $c Container.
	 */
	public static function register( Container $c ): void {
		$opt  = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;
		$make = static fn( Container $c, string $id, callable $fallback ) => $c->has( $id ) ? $c->get( $id ) : $fallback();

		$c->singleton( ScimTokenRepository::class, static fn(): ScimTokenRepository => new ScimTokenRepository() );
		$c->singleton( ScimLinkRepository::class, static fn(): ScimLinkRepository => new ScimLinkRepository() );
		$c->singleton( ScimLogRepository::class, static fn(): ScimLogRepository => new ScimLogRepository() );
		$c->singleton( WorkRepository::class, static fn(): WorkRepository => new WorkRepository() );
		$c->singleton( ScimAuth::class, static fn( Container $c ): ScimAuth => new ScimAuth( $c->get( ScimTokenRepository::class ), $c->get( ConnectionRepository::class ) ) );
		$c->singleton( DiscoveryController::class, static fn(): DiscoveryController => new DiscoveryController() );
		$c->singleton(
			GroupRecalcJob::class,
			static fn( Container $c ): GroupRecalcJob => new GroupRecalcJob( $c->get( ConnectionResolver::class ), $c->get( EffectiveGroups::class ), $c->get( GroupMapper::class ), $opt( $c, JobScheduler::class ) )
		);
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
			UsersController::class,
			static fn( Container $c ): UsersController => new UsersController(
				$c->get( ScimAuth::class ),
				$c->get( IdentityLinkRepository::class ),
				$c->get( ScimLinkRepository::class ),
				$c->get( IdentityResolver::class ),
				$c->get( EffectiveGroups::class ),
				$c->get( GroupMapper::class ),
				$c->get( UserDeactivator::class ),
				$c->get( SsoSettings::class ),
				$c->get( SsoLog::class )
			)
		);
		$c->singleton(
			GroupsController::class,
			static fn( Container $c ): GroupsController => new GroupsController(
				$c->get( ScimAuth::class ),
				$c->get( IdentityLinkRepository::class ),
				$c->get( ScimLinkRepository::class ),
				$c->get( GroupRecalcJob::class ),
				$c->get( SsoLog::class )
			)
		);
		$c->singleton(
			ScimServer::class,
			static fn( Container $c ): ScimServer => new ScimServer(
				$c->get( ScimAuth::class ),
				$c->get( DiscoveryController::class ),
				$c->get( UsersController::class ),
				$c->get( GroupsController::class ),
				$c->get( SsoLog::class ),
				$opt( $c, Notifier::class )
			)
		);
		$c->singleton(
			ScimKeysController::class,
			static fn( Container $c ): ScimKeysController => new ScimKeysController( $c->get( ScimTokenRepository::class ), $c->get( ConnectionRepository::class ), $c->get( IdentityLinkRepository::class ), $c->get( SsoLog::class ) )
		);
		$c->singleton( ScimLogController::class, static fn( Container $c ): ScimLogController => new ScimLogController( $c->get( ScimLogRepository::class ) ) );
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
	 * The container the hooks read from.
	 *
	 * @var Container|null
	 */
	private static ?Container $container = null;

	/**
	 * Hooks (static callbacks, so booting twice adds nothing twice).
	 *
	 * @param Container $c Container.
	 */
	public static function boot( Container $c ): void {
		self::$container = $c;
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( self::class, 'post_dispatch' ), 20, 3 );
		add_action( GroupRecalcJob::HOOK, array( self::class, 'group_recalc' ) );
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
		if ( ! $c->get( SsoSchema::class )->is_current() ) {
			return;
		}
		$c->get( ScimServer::class )->register_routes();
		$c->get( ScimKeysController::class )->register_routes();
		$c->get( ScimLogController::class )->register_routes();
		$c->get( PeopleController::class )->register_routes();
	}

	/**
	 * `rest_post_dispatch`.
	 *
	 * @param mixed $result  Response.
	 * @param mixed $server  Server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function post_dispatch( $result, $server, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! ScimServer::is_scim( $request ) ) {
			return $result;
		}

		return self::c()->get( ScimServer::class )->post_dispatch( $result, $server, $request );
	}

	/**
	 * `eorb_sso_group_recalc`.
	 *
	 * @param mixed $payload Payload.
	 */
	public static function group_recalc( $payload = array() ): void {
		self::c()->get( GroupRecalcJob::class )->handle( $payload );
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
