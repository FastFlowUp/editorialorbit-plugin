<?php
/**
 * Wires the activity log: logger, storage, labels, per-object rules, `GET /activity` and the
 * retention clean-up.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use EditorialOrbit\Core\Activity\Rest\ActivityController;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Core provider for M1-T13 (EO-CORE-007, EO-CORE-008). Register it after
 * CapabilitiesServiceProvider (it reads TaskLookup and CampaignLookup on use).
 */
final class ActivityServiceProvider implements ServiceProvider {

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

		$container->singleton( ActivityRepository::class, static fn(): ActivityRepository => new ActivityRepository() );
		$container->singleton(
			ActivityLogger::class,
			static fn( Container $c ): ActivityLogger => new ActivityLogger( $c->get( ActivityRepository::class ) )
		);
		$container->singleton(
			ActivityPruneJob::class,
			static fn( Container $c ): ActivityPruneJob => new ActivityPruneJob(
				$c->get( ActivityRepository::class ),
				static fn(): int => ActivityRetention::current()
			)
		);
		$container->singleton( ActivityLabels::class, static fn(): ActivityLabels => new ActivityLabels() );
		$container->singleton(
			ActivityAccess::class,
			static fn( Container $c ): ActivityAccess => new ActivityAccess(
				static fn(): TaskLookup => $c->get( TaskLookup::class ),
				static fn(): CampaignLookup => $c->get( CampaignLookup::class ),
				$c->get( ActivityRepository::class )
			)
		);
		$container->singleton(
			ActivityController::class,
			static fn( Container $c ): ActivityController => new ActivityController(
				$c->get( ActivityRepository::class ),
				$c->get( ActivityAccess::class ),
				$c->get( ActivityLabels::class )
			)
		);
	}

	/**
	 * Hook the `eorb_view_task_activity` meta capability, the route and the daily
	 * retention clean-up (`eorb_activity_prune`, R137).
	 */
	public function boot(): void {
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( ActivityPruneJob::HOOK, array( $this, 'run_prune' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
	}

	/**
	 * Handler for `eorb_activity_prune`.
	 *
	 * @param mixed $payload Job payload (`{}`).
	 */
	public function run_prune( $payload = array() ): void {
		$this->container?->get( ActivityPruneJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `action_scheduler_init`: keep the daily clean-up scheduled (admin, cron and WP-CLI
	 * requests, never front-end views). It runs every day and does nothing while the period
	 * is Forever, so changing the setting needs no rescheduling.
	 */
	public function ensure_recurring(): void {
		if ( null === $this->container || ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}

		$scheduler = $this->container->has( JobScheduler::class ) ? $this->container->get( JobScheduler::class ) : new JobScheduler();
		$scheduler->schedule_daily( ActivityPruneJob::HOOK, ActivityPruneJob::TIME, 'core' );
	}

	/**
	 * Nothing to install: the table comes with the schema.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}

	/**
	 * The `map_meta_cap` callback; builds ActivityAccess only for its own capability.
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    Extra arguments.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ActivityAccess::VIEW_TASK_ACTIVITY !== $cap || null === $this->container ) {
			return $caps;
		}

		return $this->container->get( ActivityAccess::class )->map_meta_cap( $caps, $cap, $user_id, $args );
	}

	/**
	 * Register `GET /activity`.
	 */
	public function register_routes(): void {
		if ( null !== $this->container ) {
			$this->container->get( ActivityController::class )->register_routes();
		}
	}
}
