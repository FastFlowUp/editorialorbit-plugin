<?php
/**
 * The Sites module (key `sites`): this site as the main site for connected WordPress sites
 * (M2-T33…T46, R36, ADR-007).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\Media\ShareImage;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Previews\PreviewRepository;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Sites\Admin\SitesAssets;
use EditorialOrbit\Modules\Sites\Cli\SitesCommand;
use EditorialOrbit\Modules\Sites\Destination\DestinationSide;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationErrorRepository;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Jobs\SitesJobRunner;
use EditorialOrbit\Modules\Sites\Mappings\MappingRepository;
use EditorialOrbit\Modules\Sites\Pairing\PairingCodeRepository;
use EditorialOrbit\Modules\Sites\Pairing\PairingService;
use EditorialOrbit\Modules\Sites\Pairing\SiteStore;
use EditorialOrbit\Modules\Sites\Rest\IntegrationErrorsController;
use EditorialOrbit\Modules\Sites\Rest\MasterRoutesController;
use EditorialOrbit\Modules\Sites\Rest\SitesController;
use EditorialOrbit\Modules\Sites\Rest\TargetsController;
use EditorialOrbit\Modules\Sites\Targets\Drift;
use EditorialOrbit\Modules\Sites\Targets\EnvironmentRule;
use EditorialOrbit\Modules\Sites\Targets\GateCheck;
use EditorialOrbit\Modules\Sites\Targets\PayloadBuilder;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetService;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedTargets;
use EditorialOrbit\Modules\Sites\Targets\Pusher;
use EditorialOrbit\Modules\Workflows\Editor\HoldRelease;
use Throwable;
use WP_Post;

/**
 * Loaded by the free module loader when `sites` is on and Pro is entitled (depends on
 * Workflows). Turning the module off stops pushes, polls and webhooks (its routes and jobs
 * aren't registered) and keeps pairings and targets (HUB rule 7, TC-HUB-SIG-07).
 */
final class SitesServiceProvider implements ServiceProvider {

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
		$opt             = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;

		$container->singleton( SitesSettings::class, static fn(): SitesSettings => new SitesSettings() );
		$container->singleton( Schema::class, static fn(): Schema => new Schema() );
		$container->singleton( SiteRepository::class, static fn(): SiteRepository => new SiteRepository() );
		$container->singleton( MappingRepository::class, static fn(): MappingRepository => new MappingRepository() );
		$container->singleton( PublishTargetRepository::class, static fn(): PublishTargetRepository => new PublishTargetRepository() );
		$container->singleton( SyncEventRepository::class, static fn(): SyncEventRepository => new SyncEventRepository() );
		$container->singleton( IntegrationErrorRepository::class, static fn(): IntegrationErrorRepository => new IntegrationErrorRepository() );
		$container->singleton( PairingCodeRepository::class, static fn(): PairingCodeRepository => new PairingCodeRepository() );
		$container->singleton(
			SitesClient::class,
			static fn( Container $c ): SitesClient => new SitesClient(
				$c->get( SitesSettings::class ),
				static function () use ( $c ): array {
					$instance = $c->has( InstanceService::class ) ? $c->get( InstanceService::class ) : null;

					return array(
						'environment' => null === $instance ? 'production' : $instance->current_environment(),
						'install_id'  => null === $instance ? null : ( $instance->get()['install_id'] ?? null ),
					);
				}
			)
		);
		$container->singleton(
			EnvironmentRule::class,
			static fn( Container $c ): EnvironmentRule => new EnvironmentRule(
				static fn(): string => $c->has( InstanceService::class ) ? $c->get( InstanceService::class )->current_environment() : 'production'
			)
		);
		$container->singleton(
			IntegrationHealth::class,
			static fn( Container $c ): IntegrationHealth => new IntegrationHealth( $c->get( IntegrationErrorRepository::class ), $opt( $c, ActivityLogger::class ) )
		);
		$container->singleton(
			SiteStore::class,
			static fn( Container $c ): SiteStore => new SiteStore(
				$c->get( SitesSettings::class ),
				$c->get( SiteRepository::class ),
				$c->get( PairingCodeRepository::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, JobScheduler::class ),
				$c->get( IntegrationHealth::class )
			)
		);
		$container->singleton(
			SiteService::class,
			static fn( Container $c ): SiteService => new SiteService(
				$c->get( SiteRepository::class ),
				$c->get( MappingRepository::class ),
				$c->get( SitesClient::class ),
				$c->get( IntegrationHealth::class ),
				$c->get( SitesSettings::class ),
				$opt( $c, ActivityLogger::class )
			)
		);
		$container->singleton(
			PairingService::class,
			static fn( Container $c ): PairingService => new PairingService(
				$c->get( SiteRepository::class ),
				$c->get( SiteStore::class ),
				$c->get( SitesSettings::class ),
				$c->get( PublishTargetRepository::class ),
				$c->get( MappingRepository::class ),
				$c->get( SitesClient::class ),
				$c->get( IntegrationHealth::class ),
				$opt( $c, ActivityLogger::class )
			)
		);
		$container->singleton(
			PayloadBuilder::class,
			static fn( Container $c ): PayloadBuilder => new PayloadBuilder(
				$c->get( ContentRepository::class ),
				$c->has( ContentSync::class ) ? $c->get( ContentSync::class ) : new ContentSync(),
				$c->get( MappingRepository::class ),
				$c->get( SiteRepository::class ),
				$c->get( SitesSettings::class ),
				new CanonicalParams( $opt( $c, SettingsRepository::class ) ),
				$opt( $c, ObjectTermsRepository::class ),
				$opt( $c, RunRepository::class ),
				new ShareImage(),
				$opt( $c, FieldValues::class )
			)
		);
		$container->singleton( GateCheck::class, static fn( Container $c ): GateCheck => new GateCheck( $opt( $c, PublishGate::class ), $opt( $c, RunRepository::class ) ) );
		$container->singleton(
			PublishTargetService::class,
			static fn( Container $c ): PublishTargetService => new PublishTargetService(
				$c->get( PublishTargetRepository::class ),
				$c->get( SiteRepository::class ),
				$c->get( PayloadBuilder::class ),
				$c->get( GateCheck::class ),
				$c->get( SitesSettings::class ),
				$c->get( SitesClient::class ),
				$c->get( SiteService::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, JobScheduler::class ),
				$opt( $c, PreviewRepository::class ),
				new CanonicalParams( $opt( $c, SettingsRepository::class ) ),
				$c->get( EnvironmentRule::class ),
				$opt( $c, FeedTargets::class ),
				$opt( $c, HoldRelease::class )
			)
		);
		$container->singleton(
			Pusher::class,
			static fn( Container $c ): Pusher => new Pusher(
				$c->get( PublishTargetRepository::class ),
				$c->get( SiteRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( PayloadBuilder::class ),
				$c->get( GateCheck::class ),
				$c->get( SitesSettings::class ),
				$c->get( SitesClient::class ),
				$c->get( SiteService::class ),
				$c->get( IntegrationHealth::class ),
				$c->get( PublishTargetService::class ),
				$c->get( SyncEventRepository::class ),
				$opt( $c, JobScheduler::class ),
				$opt( $c, Notifier::class ),
				$opt( $c, WatcherRepository::class ),
				$c->get( EnvironmentRule::class )
			)
		);
		$container->singleton(
			Drift::class,
			static fn( Container $c ): Drift => new Drift(
				$c->get( PublishTargetRepository::class ),
				$c->get( SiteRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( SyncEventRepository::class ),
				$c->get( IntegrationHealth::class ),
				$c->get( PublishTargetService::class ),
				$opt( $c, JobScheduler::class ),
				$opt( $c, Notifier::class ),
				$opt( $c, WatcherRepository::class )
			)
		);
		$container->singleton(
			Pause::class,
			static fn( Container $c ): Pause => new Pause(
				$c->get( SitesSettings::class ),
				$c->get( PublishTargetRepository::class ),
				$c->get( TaskRepository::class ),
				$opt( $c, ContentRepository::class ),
				$opt( $c, ActivityLogger::class ),
				$opt( $c, JobScheduler::class ),
				$opt( $c, Notifier::class )
			)
		);
		$container->singleton(
			InstanceHooks::class,
			static fn( Container $c ): InstanceHooks => new InstanceHooks(
				$c->get( SitesSettings::class ),
				$c->get( SiteRepository::class ),
				$c->get( SitesClient::class ),
				$c->get( IntegrationHealth::class ),
				$opt( $c, JobScheduler::class )
			)
		);
		$container->singleton(
			SitesJobRunner::class,
			static fn( Container $c ): SitesJobRunner => new SitesJobRunner(
				$c->get( SiteRepository::class ),
				$c->get( SiteService::class ),
				$c->get( SitesClient::class ),
				$c->get( SyncEventRepository::class ),
				$c->get( Drift::class ),
				$c->get( Pusher::class ),
				$c->get( Pause::class ),
				$c->get( SitesSettings::class ),
				$c->get( InstanceHooks::class )
			)
		);
		$container->singleton(
			SitesController::class,
			static fn( Container $c ): SitesController => new SitesController(
				$c->get( SiteRepository::class ),
				$c->get( PairingService::class ),
				$c->get( SiteService::class ),
				$c->get( MappingRepository::class ),
				$c->get( PublishTargetRepository::class ),
				$c->get( IntegrationErrorRepository::class ),
				$c->get( Pause::class ),
				$c->get( SitesSettings::class ),
				$c->get( EnvironmentRule::class )
			)
		);
		$container->singleton(
			MasterRoutesController::class,
			static fn( Container $c ): MasterRoutesController => new MasterRoutesController(
				$c->get( PairingService::class ),
				$c->get( SiteRepository::class ),
				$c->get( Drift::class ),
				$c->get( IntegrationHealth::class ),
				$c->get( SitesSettings::class )
			)
		);
		$container->singleton(
			TargetsController::class,
			static fn( Container $c ): TargetsController => new TargetsController(
				$c->get( TaskRepository::class ),
				$c->get( PublishTargetRepository::class ),
				$c->get( PublishTargetService::class )
			)
		);
		$container->singleton(
			IntegrationErrorsController::class,
			static fn( Container $c ): IntegrationErrorsController => new IntegrationErrorsController(
				$c->get( IntegrationErrorRepository::class ),
				$c->get( IntegrationHealth::class ),
				$c->get( SiteRepository::class ),
				$c->get( TaskRepository::class )
			)
		);
	}

	/**
	 * Hooks only: services and the database are resolved inside the callbacks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_init', array( $this, 'maybe_install' ) );

		// Defaults for new sites through `/settings/sites` (M2-T46).
		if ( $this->container()->has( SettingsRegistry::class ) ) {
			$this->container()->get( SettingsRegistry::class )->add_schema( new SitesTab() );
		}

		add_action( SiteJobs::PUSH, array( $this, 'job_push' ) );
		add_action( SiteJobs::HEALTH_POLL, array( $this, 'job_health_poll' ) );
		add_action( SiteJobs::STRUCTURE_SYNC, array( $this, 'job_structure_sync' ) );
		add_action( SiteJobs::WEBHOOK_PROCESS, array( $this, 'job_webhook_process' ) );
		add_action( SiteJobs::RESUME, array( $this, 'job_resume' ) );
		add_action( 'eorb_relay_delivery_updated', array( $this, 'relay_delivery' ), 10, 2 );
		add_action( 'eorb_preview_cleanup', array( $this, 'job_preview_cleanup' ), 20 );

		add_filter( 'eorb_gate_check', array( $this, 'gate_check' ), 20, 2 );
		add_action( 'publish_future_post', array( $this, 'hold_future_post' ), 1 );
		add_action( 'transition_post_status', array( $this, 'post_transition' ), 20, 3 );
		add_action( 'eorb_approval_reset', array( $this, 'approval_reset' ), 20, 2 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_targets' ), 20, 2 );
		add_filter( 'eorb_geo_target_schema', array( $this, 'geo_target_schema' ), 10, 2 );
		add_filter( 'eorb_site_health_tests', array( $this, 'site_health_tests' ) );
		add_action( 'eorb_uninstall', array( $this, 'uninstall' ) );
		add_action( 'eorb_instance_marked', array( $this, 'instance_marked' ), 10, 3 );
		add_action( InstanceHooks::NOTIFY, array( $this, 'job_moved_notify' ) );
		add_filter( 'eorb_instance_paused_counts', array( $this, 'paused_counts' ) );
		add_filter( 'eorb_page_banner', array( $this, 'page_banner' ), 5 );

		( new SitesAssets( fn(): IntegrationHealth => $this->container()->get( IntegrationHealth::class ), fn(): Pause => $this->container()->get( Pause::class ) ) )->register();
		DestinationSide::boot();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'editorialorbit sites', new SitesCommand( fn(): Container => $this->container() ) );
		}
	}

	/**
	 * Tables, this site's row, keys and the hourly health check.
	 */
	public function activate(): void {
		$this->container()->get( Schema::class )->install();
		$this->container()->get( SiteRepository::class )->ensure_local();
		$settings = $this->container()->get( SitesSettings::class );
		if ( $settings->can_store_keys() ) {
			$settings->master_keys();
		}
		$settings->master_id();
		$this->schedule();
	}

	/**
	 * Nothing to undo: the module switcher cancels the recurring jobs (HUB rule 7).
	 */
	public function deactivate(): void {
	}

	/**
	 * `rest_api_init`.
	 */
	public function register_routes(): void {
		$c = $this->container();
		$c->get( SitesController::class )->register_routes();
		$c->get( MasterRoutesController::class )->register_routes();
		$c->get( TargetsController::class )->register_routes();
		$c->get( IntegrationErrorsController::class )->register_routes();
	}

	/**
	 * `admin_init`: create or upgrade the tables when needed, keep the hourly check scheduled.
	 */
	public function maybe_install(): void {
		$schema = $this->container()->get( Schema::class );
		if ( ! $schema->is_current() ) {
			try {
				$this->activate();
			} catch ( Throwable $error ) {
				unset( $error ); // Site Health reports missing tables.
			}
			return;
		}
		$this->schedule();
	}

	/**
	 * Job callbacks.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_push( $payload = array() ): void {
		$this->runner()->push( $payload );
	}

	/**
	 * `eorb_relay_delivery_updated`: the publishing relay delivered, failed or retried (R612).
	 *
	 * @param mixed $target_id Publish target ID.
	 * @param mixed $delivery  Delivery.
	 */
	public function relay_delivery( $target_id, $delivery = array() ): void {
		if ( is_numeric( $target_id ) && is_array( $delivery ) ) {
			$this->container()->get( Pusher::class )->relay_result( (int) $target_id, $delivery );
		}
	}

	/**
	 * `eorb_site_health_poll`.
	 */
	public function job_health_poll(): void {
		$this->runner()->health_poll();
	}

	/**
	 * `eorb_site_structure_sync`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_structure_sync( $payload = array() ): void {
		$this->runner()->structure_sync( $payload );
	}

	/**
	 * `eorb_webhook_process`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_webhook_process( $payload = array() ): void {
		$this->runner()->webhook_process( $payload );
	}

	/**
	 * `eorb_publish_resume`.
	 */
	public function job_resume(): void {
		$this->runner()->resume();
	}

	/**
	 * `eorb_preview_cleanup`, remote branch.
	 */
	public function job_preview_cleanup(): void {
		$this->runner()->preview_cleanup();
	}

	/**
	 * `eorb_instance_marked`.
	 *
	 * @param mixed $role Role.
	 * @param mixed $old  Before.
	 * @param mixed $after After.
	 */
	public function instance_marked( $role, $old = array(), $after = array() ): void {
		$this->container()->get( InstanceHooks::class )->marked( $role, $old, $after );
	}

	/**
	 * `eorb_master_moved_notify`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function job_moved_notify( $payload = array() ): void {
		$this->container()->get( InstanceHooks::class )->notify( $payload );
	}

	/**
	 * `eorb_instance_paused_counts`.
	 *
	 * @param mixed $counts Counts.
	 * @return mixed
	 */
	public function paused_counts( $counts ) {
		return $this->container()->get( InstanceHooks::class )->paused_counts( $counts );
	}

	/**
	 * `eorb_page_banner`.
	 *
	 * @param mixed $banner Banner.
	 * @return mixed
	 */
	public function page_banner( $banner ) {
		return $this->container()->get( InstanceHooks::class )->page_banner( $banner );
	}

	/**
	 * `eorb_gate_check`: Pause all publishing.
	 *
	 * @param mixed $result Result.
	 * @param mixed $post   Post.
	 * @return mixed
	 */
	public function gate_check( $result, $post = null ) {
		return $this->container()->get( Pause::class )->filter_gate_check( $result, $post );
	}

	/**
	 * `publish_future_post` p1: hold managed posts while paused.
	 *
	 * @param mixed $post_id Post.
	 */
	public function hold_future_post( $post_id ): void {
		$this->container()->get( Pause::class )->hold_future_post( $post_id );
	}

	/**
	 * `transition_post_status`: when a task's post here is published or scheduled, its copies on
	 * other sites go out too (EO-HUB-013).
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function post_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || $new_status === $old_status || ! in_array( $new_status, array( 'publish', 'future' ), true ) ) {
			return;
		}
		$task = $this->container()->get( TaskRepository::class )->find_by_post( $post->ID );
		if ( null === $task || array() === $this->container()->get( PublishTargetRepository::class )->for_task( $task->id ) ) {
			return;
		}
		$this->container()->get( PublishTargetService::class )->queue_all( $task );
	}

	/**
	 * `eorb_approval_reset`: scheduled copies are taken back on their sites (R18, TC-HUB-013c).
	 *
	 * @param mixed $run  Run.
	 * @param mixed $task Task.
	 */
	public function approval_reset( $run, $task = null ): void {
		unset( $run );
		if ( $task instanceof Task ) {
			$this->container()->get( PublishTargetService::class )->queue_unschedule( $task );
		}
	}

	/**
	 * `eorb_task_rest_response`: the Task shape's `targets` (EO-HUB-010).
	 *
	 * @param mixed $data Data.
	 * @param mixed $task Task.
	 * @return mixed
	 */
	public function task_targets( $data, $task = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task ) {
			return $data;
		}
		try {
			$targets = $this->container()->get( PublishTargetRepository::class )->for_task( $task->id );
		} catch ( Throwable $error ) {
			return $data;
		}
		$sites = $this->container()->get( SiteRepository::class )->find_many( array_values( array_filter( array_map( static fn( PublishTarget $t ): int => (int) $t->site_id, $targets ) ) ) );
		$out   = is_array( $data['targets'] ?? null ) ? $data['targets'] : array();
		foreach ( $targets as $target ) {
			$site = $sites[ (int) $target->site_id ] ?? null;
			if ( null === $site ) {
				continue;
			}
			$out[] = array(
				'target_id' => $target->id,
				'site_id'   => $site->id,
				'site_name' => $site->label(),
				'icon'      => $site->icon_url,
				'status'    => $target->status,
			);
		}
		$data['targets'] = $out;

		return $data;
	}

	/**
	 * `eorb_geo_target_schema` (AI search readiness, M4-T36): one entry per connected site the
	 * task goes to, true when its last health check found Yoast SEO or Rank Math.
	 *
	 * @param mixed $targets This site first.
	 * @param mixed $task    Task.
	 * @return mixed
	 */
	public function geo_target_schema( $targets, $task = null ) {
		if ( ! is_array( $targets ) || ! $task instanceof Task ) {
			return $targets;
		}
		try {
			$rows  = $this->container()->get( PublishTargetRepository::class )->for_task( $task->id );
			$sites = $this->container()->get( SiteRepository::class )->find_many( array_values( array_filter( array_map( static fn( PublishTarget $t ): int => (int) $t->site_id, $rows ) ) ) );
		} catch ( Throwable $error ) {
			return $targets;
		}
		foreach ( $sites as $site ) {
			$targets[] = in_array( $site->seo_plugin, array( 'yoast', 'rank_math' ), true );
		}

		return $targets;
	}

	/**
	 * `eorb_site_health_tests`: connected sites.
	 *
	 * @param mixed $tests Tests.
	 * @return mixed
	 */
	public function site_health_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['eorb_connected_sites'] = array(
			'label' => __( 'EditorialOrbit connected sites', 'editorialorbit' ),
			'test'  => array( $this, 'site_health_result' ),
		);

		return $tests;
	}

	/**
	 * The Site Health result: open connection problems.
	 *
	 * @return array<string, mixed>
	 */
	public function site_health_result(): array {
		$open = $this->container()->get( IntegrationHealth::class )->open_count();

		return array(
			'label'       => 0 === $open
				? __( 'Connected sites are working', 'editorialorbit' )
				/* translators: %d: number of problems. */
				: sprintf( _n( '%d connection problem with your other sites', '%d connection problems with your other sites', $open, 'editorialorbit' ), $open ),
			'status'      => 0 === $open ? 'good' : 'recommended',
			'badge'       => array(
				'label' => __( 'EditorialOrbit', 'editorialorbit' ),
				'color' => 0 === $open ? 'blue' : 'orange',
			),
			'description' => '<p>' . esc_html__( 'EditorialOrbit checks the sites it publishes to every hour.', 'editorialorbit' ) . '</p>',
			'actions'     => '<a href="' . esc_url( admin_url( 'admin.php?page=eorb-settings&tab=sites&view=problems' ) ) . '">' . esc_html__( 'Open Connection problems', 'editorialorbit' ) . '</a>',
			'test'        => 'eorb_connected_sites',
		);
	}

	/**
	 * `eorb_uninstall` ("Delete all data"): drop the Sites tables and options.
	 */
	public function uninstall(): void {
		( new Schema() )->drop();
		delete_option( SitesSettings::OPTION );
	}

	/**
	 * Keep the hourly health check scheduled.
	 */
	private function schedule(): void {
		if ( $this->container()->has( JobScheduler::class ) ) {
			$this->container()->get( JobScheduler::class )->schedule_every( SiteJobs::HEALTH_POLL, HOUR_IN_SECONDS, SiteJobs::MODULE );
		}
	}

	/**
	 * The job runner.
	 */
	private function runner(): SitesJobRunner {
		return $this->container()->get( SitesJobRunner::class );
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
