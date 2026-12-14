<?php
/**
 * Core background jobs on Action Scheduler (M1-T08, jobs.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Jobs;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\Jobs\ExportCsvJob;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the core job handlers, keeps `eorb_cleanup` scheduled and stops recurring jobs on
 * deactivation. Needs DatabaseServiceProvider registered first (for the Migrator).
 */
final class JobsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Put the scheduler and the core jobs into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( JobScheduler::class, static fn(): JobScheduler => new JobScheduler() );
		$container->singleton( CleanupRepository::class, static fn(): CleanupRepository => new CleanupRepository() );
		$container->singleton(
			CleanupJob::class,
			static fn( Container $c ): CleanupJob => new CleanupJob( $c->get( CleanupRepository::class ) )
		);
		$container->singleton(
			NetworkMigrateJob::class,
			static fn( Container $c ): NetworkMigrateJob => new NetworkMigrateJob( $c->get( Migrator::class ), $c->get( JobScheduler::class ) )
		);

		// On-demand CSV exports (M1-T46): types register with ExportService; the job writes the files.
		$container->singleton( ExportRepository::class, static fn(): ExportRepository => new ExportRepository() );
		$container->singleton(
			ExportService::class,
			static fn( Container $c ): ExportService => new ExportService( $c->get( ExportRepository::class ), $c->get( JobScheduler::class ) )
		);
		$container->singleton(
			ExportCsvJob::class,
			static fn( Container $c ): ExportCsvJob => new ExportCsvJob( $c->get( ExportService::class ), $c->get( ExportRepository::class ), $c->get( JobScheduler::class ) )
		);
	}

	/**
	 * Hook the job handlers and the recurring-job check.
	 */
	public function boot(): void {
		add_action( CleanupJob::HOOK, array( $this, 'run_cleanup' ) );
		add_action( NetworkMigrateJob::HOOK, array( $this, 'run_network_migrate' ) );
		add_action( ExportCsvJob::HOOK, array( $this, 'run_export_csv' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
		add_action( 'eorb_uninstall', array( $this, 'on_uninstall' ) );
	}

	/**
	 * Schedule the recurring jobs (or as soon as Action Scheduler is ready).
	 */
	public function activate(): void {
		$this->schedule_recurring();
	}

	/**
	 * Stop recurring jobs; one-off jobs stay queued (jobs.md §1).
	 */
	public function deactivate(): void {
		$this->container()->get( JobScheduler::class )->unschedule_recurring();
	}

	/**
	 * Recurring jobs are re-checked on admin, cron and WP-CLI requests, never on front-end page views.
	 */
	public function ensure_recurring(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->schedule_recurring();
			$this->start_network_migrate();
		}
	}

	/**
	 * On a network where the plugin is network-active, the main site's admin, cron and WP-CLI
	 * requests (the network admin included) queue `eorb_network_migrate` once after an update,
	 * so every site migrates (and starts its own background moves) without its dashboard being
	 * opened (EO-CORE-004, R946).
	 */
	public function start_network_migrate(): void {
		if ( ! is_multisite() || ! is_main_site() ) {
			return;
		}

		$this->container()->get( NetworkMigrateJob::class )->maybe_start( self::network_active() );
	}

	/**
	 * Whether this plugin is network-active.
	 */
	public static function network_active(): bool {
		if ( ! is_multisite() || ! defined( 'EORB_FILE' ) ) {
			return false;
		}
		$active = get_site_option( 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ plugin_basename( (string) constant( 'EORB_FILE' ) ) ] );
	}

	/**
	 * Handler for `eorb_cleanup`.
	 *
	 * @param mixed $payload Job payload (`{}`).
	 */
	public function run_cleanup( $payload = array() ): void {
		$this->container()->get( CleanupJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Handler for `eorb_network_migrate`.
	 *
	 * @param mixed $payload Job payload (`{offset}`).
	 */
	public function run_network_migrate( $payload = array() ): void {
		$this->container()->get( NetworkMigrateJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Handler for `eorb_export_csv`.
	 *
	 * @param mixed $payload Job payload (`{export_id}`).
	 */
	public function run_export_csv( $payload = array() ): void {
		$this->container()->get( ExportCsvJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * Delete-all-data uninstall removes every EditorialOrbit job (EO-CORE-011).
	 */
	public function on_uninstall(): void {
		$this->container()->get( JobScheduler::class )->unschedule_all();
	}

	/**
	 * Schedule each core recurring job unless it is already queued.
	 */
	private function schedule_recurring(): void {
		$this->container()->get( JobScheduler::class )->schedule_daily( CleanupJob::HOOK, CleanupJob::TIME, 'core' );
	}

	/**
	 * The container given to register(); a fresh one if register() was never called.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->register( new Container() );
		}

		return $this->container ?? new Container();
	}
}
