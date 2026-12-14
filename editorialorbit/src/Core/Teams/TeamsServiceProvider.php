<?php
/**
 * Wires teams: storage, the real TeamMembership, the service, the routes and the clean-up hooks.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Teams;

use EditorialOrbit\Core\Activity\ActivityAccess;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Teams\Rest\TeamsController;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for M1-T60 (EO-SET-016, R47b). Register it after CapabilitiesServiceProvider
 * (so this TeamMembership replaces the stand-in) and after ActivityServiceProvider.
 */
final class TeamsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services and bind TeamMembership to the teams repository.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( TeamRepository::class, static fn(): TeamRepository => new TeamRepository() );
		$container->singleton( TeamMembership::class, static fn( Container $c ): TeamMembership => $c->get( TeamRepository::class ) );
		$container->singleton(
			TeamService::class,
			static fn( Container $c ): TeamService => new TeamService(
				$c->get( TeamRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			TeamsController::class,
			static fn( Container $c ): TeamsController => new TeamsController(
				$c->get( TeamRepository::class ),
				$c->get( TeamService::class )
			)
		);
	}

	/**
	 * Hook the routes, the deleted-user clean-up and the `team` history rule.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'deleted_user', array( $this, 'deleted_user' ), 10, 1 );
		$this->register_activity_rule();
	}

	/**
	 * Nothing to install: the tables come with the schema.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * Register the teams routes.
	 */
	public function register_routes(): void {
		if ( null !== $this->container ) {
			$this->container->get( TeamsController::class )->register_routes();
		}
	}

	/**
	 * `deleted_user`: remove the user's member rows (data-model.md §3.42).
	 *
	 * @param mixed $user_id Deleted user ID.
	 */
	public function deleted_user( $user_id ): void {
		if ( null !== $this->container && is_numeric( $user_id ) ) {
			$this->container->get( TeamService::class )->remove_deleted_user( (int) $user_id );
		}
	}

	/**
	 * `GET /activity?object_type=team`: anyone who can read the team (`eorb_view_plan`, as
	 * `GET /teams/{id}`) reads its history, deleted teams included.
	 */
	private function register_activity_rule(): void {
		if ( null === $this->container || ! $this->container->has( ActivityAccess::class ) ) {
			return;
		}

		$container = $this->container;
		$container->get( ActivityAccess::class )->register(
			'team',
			static function ( int $user_id, int $team_id ) use ( $container ): ?bool {
				if ( null === $container->get( TeamRepository::class )->find( $team_id, true ) ) {
					return null;
				}

				return user_can( $user_id, 'eorb_view_plan' );
			}
		);
	}
}
