<?php
/**
 * The Plan Pro module (key `plan_pro`): campaigns, nesting, progress and health (M1-T50,
 * M1-T100, M1-T101, M1-T104).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Plan\Admin\CampaignScreens;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignContent;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignContentRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignExtras;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Campaigns\Hierarchy;
use EditorialOrbit\Modules\Plan\Campaigns\RequireCampaign;
use EditorialOrbit\Modules\Plan\Campaigns\Inheritance;
use EditorialOrbit\Modules\Plan\Campaigns\Rollup;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Jobs\CampaignHealthJob;
use EditorialOrbit\Modules\Plan\Rest\CampaignExtrasController;
use EditorialOrbit\Modules\Plan\Rest\CampaignsController;
use EditorialOrbit\Modules\Plan\SavedViews\SavedViewsServiceProvider;
use EditorialOrbit\Modules\Plan\Templates\TemplatesServiceProvider;
use EditorialOrbit\Modules\Plan\Timeline\TimelineScreen;

/**
 * Module provider, loaded by the free module loader when `plan_pro` is on and Pro is
 * entitled (overview.md §2.1). Needs the free `plan` module (tasks) and the core Labels,
 * Statuses, Activity and Capabilities providers.
 *
 * Binds the real CampaignLookup (replacing Free's fail-closed stand-in) and rebuilds MetaCaps
 * so `eorb_view_campaign` reads it. Hook callbacks resolve services when they run.
 */
final class CampaignsServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Saved and shared views (M1-T52), registered and booted with this module.
	 *
	 * @var SavedViewsServiceProvider|null
	 */
	private ?SavedViewsServiceProvider $saved_views = null;

	/**
	 * Campaign and task templates (M1-T109), registered and booted with this module.
	 *
	 * @var TemplatesServiceProvider|null
	 */
	private ?TemplatesServiceProvider $templates = null;

	/**
	 * Campaign briefs (M1-T107), registered and booted with this module.
	 *
	 * @var CampaignBriefExtension|null
	 */
	private ?CampaignBriefExtension $briefs = null;

	/**
	 * Register the campaign services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( CampaignRepository::class, static fn(): CampaignRepository => new CampaignRepository() );
		$container->singleton( CampaignLookup::class, static fn( Container $c ): CampaignLookup => $c->get( CampaignRepository::class ) );

		// MetaCaps is built on first use; rebuild it so it reads this CampaignLookup even if a
		// capability check ran before the module loaded.
		if ( $container->has( MetaCaps::class ) ) {
			$container->singleton(
				MetaCaps::class,
				static fn( Container $c ): MetaCaps => new MetaCaps(
					$c->get( TaskLookup::class ),
					$c->get( CampaignLookup::class ),
					$c->get( TeamMembership::class )
				)
			);
		}

		$container->singleton(
			CampaignLabels::class,
			static fn( Container $c ): CampaignLabels => new CampaignLabels(
				$c->get( LabelTypeRegistry::class ),
				$c->get( ObjectTermsRepository::class ),
				$c->get( CampaignRepository::class )
			)
		);
		$container->singleton(
			Inheritance::class,
			static fn( Container $c ): Inheritance => new Inheritance( $c->get( CampaignRepository::class ), $c->get( CampaignLabels::class ) )
		);
		$container->singleton(
			CampaignService::class,
			static fn( Container $c ): CampaignService => new CampaignService(
				$c->get( CampaignRepository::class ),
				$c->get( CampaignLabels::class ),
				$c->get( ActivityLogger::class ),
				$c->get( Inheritance::class )
			)
		);
		$container->singleton(
			Hierarchy::class,
			static fn( Container $c ): Hierarchy => new Hierarchy(
				$c->get( CampaignRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->has( TaskRepository::class ) ? $c->get( TaskRepository::class ) : null,
				$c->get( Inheritance::class )
			)
		);
		$container->singleton( Rollup::class, static fn( Container $c ): Rollup => new Rollup( $c->get( CampaignRepository::class ) ) );
		$container->singleton(
			CampaignHealth::class,
			static fn( Container $c ): CampaignHealth => new CampaignHealth(
				$c->get( CampaignRepository::class ),
				$c->get( Rollup::class ),
				$c->get( ActivityLogger::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null,
				$c->has( WatcherRepository::class ) ? $c->get( WatcherRepository::class ) : null
			)
		);
		$container->singleton(
			CampaignHealthJob::class,
			static fn( Container $c ): CampaignHealthJob => new CampaignHealthJob(
				$c->get( CampaignHealth::class ),
				$c->get( CampaignRepository::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : new JobScheduler()
			)
		);
		$container->singleton(
			TaskCampaigns::class,
			static fn( Container $c ): TaskCampaigns => new TaskCampaigns(
				$c->get( CampaignRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		// "Require a campaign" on new tasks (M1-T108, EO-PLAN-030).
		$container->singleton(
			RequireCampaign::class,
			static fn( Container $c ): RequireCampaign => new RequireCampaign(
				$c->has( SettingsRepository::class ) ? $c->get( SettingsRepository::class ) : null,
				$c->get( PostLinker::class ),
				$c->get( TaskRepository::class )
			)
		);
		$container->singleton(
			CampaignScreens::class,
			static fn( Container $c ): CampaignScreens => new CampaignScreens( $c->get( CampaignLabels::class ) )
		);
		$container->singleton(
			CampaignsController::class,
			static fn( Container $c ): CampaignsController => new CampaignsController(
				$c->get( CampaignRepository::class ),
				$c->get( CampaignService::class ),
				$c->get( Hierarchy::class ),
				$c->get( Rollup::class ),
				$c->get( CampaignLabels::class ),
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class ),
				$c->has( AttachmentService::class ) && $c->has( WatcherRepository::class ) ? $c->get( CampaignExtras::class ) : null,
				$c->get( CampaignHealth::class ),
				$c->get( CampaignContent::class ),
				CampaignBriefExtension::service( $c )
			)
		);
		// The Content tab (M1-T106, EO-PLAN-031).
		$container->singleton( CampaignContentRepository::class, static fn(): CampaignContentRepository => new CampaignContentRepository() );
		$container->singleton(
			CampaignContent::class,
			static fn( Container $c ): CampaignContent => new CampaignContent(
				$c->get( CampaignRepository::class ),
				$c->get( CampaignContentRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class )
			)
		);
		// Comments, files and following (M1-T105) use the Plan module's comment, attachment and
		// watcher services, which `plan_pro` depends on.
		$container->singleton(
			CampaignExtras::class,
			static fn( Container $c ): CampaignExtras => new CampaignExtras(
				$c->get( WatcherRepository::class ),
				$c->get( AttachmentService::class )
			)
		);
		$container->singleton(
			CampaignExtrasController::class,
			static fn( Container $c ): CampaignExtrasController => new CampaignExtrasController(
				$c->get( CampaignRepository::class ),
				$c->get( CommentsController::class ),
				$c->get( AttachmentService::class ),
				$c->get( CampaignExtras::class )
			)
		);

		$this->saved_views()->register( $container );
		$this->templates()->register( $container );
		$this->briefs()->register( $container );
	}

	/**
	 * Hook the task bridge and the routes. Only hooks: services (and the database) are
	 * resolved inside the callbacks, when they run.
	 */
	public function boot(): void {
		add_filter( 'eorb_task_query_args', array( $this, 'task_query_args' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 2 );
		add_filter( 'eorb_notification_rest_items', array( $this, 'notification_rest_items' ) );
		add_filter( 'eorb_task_filters', array( $this, 'task_filters' ) );
		add_filter( 'eorb_bulk_edit_changes', array( $this, 'bulk_edit_changes' ) );
		add_filter( 'rest_dispatch_request', array( $this, 'rest_dispatch_request' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'rest_request_after_callbacks' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_screens' ), 20 );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );

		// "Require a campaign" (M1-T108): after the campaign check, on REST post saves and Add New.
		add_filter( 'eorb_task_filters', array( $this, 'require_campaign_filters' ), 20 );
		add_filter( 'rest_dispatch_request', array( $this, 'require_campaign_on_create' ), 11, 2 );
		add_action( 'rest_api_init', array( $this, 'require_campaign_rest_filters' ), 99 );
		add_action( 'load-post-new.php', array( $this, 'require_campaign_post_new' ), 0, 0 );

		// Campaign health (M1-T104): recalculate after task and campaign changes, and daily.
		add_action( CampaignHealthJob::HOOK, array( $this, 'run_health_recalc' ) );
		add_action( 'action_scheduler_init', array( $this, 'ensure_recurring' ) );
		add_action( 'eorb_task_created', array( $this, 'health_task_created' ), 20, 1 );
		add_action( 'eorb_task_updated', array( $this, 'health_task_updated' ), 20, 2 );
		add_action( 'eorb_task_status_changed', array( $this, 'health_task_status_changed' ), 20, 1 );
		add_action( 'eorb_task_archived', array( $this, 'health_task_archived' ), 20, 1 );
		add_action( 'eorb_campaign_saved', array( $this, 'health_campaign_saved' ), 10, 2 );
		add_action( 'eorb_campaign_moved', array( $this, 'health_campaign_moved' ), 10, 3 );
		add_action( 'eorb_campaign_deleted', array( $this, 'health_campaign_deleted' ), 10, 1 );

		$this->saved_views()->boot();
		$this->templates()->boot();
		$this->briefs()->boot();

		// Plan › Timeline (M1-T51): the `timeline` view on the Plan page.
		( new TimelineScreen() )->register();
	}

	/**
	 * The saved views child provider, built once.
	 */
	private function saved_views(): SavedViewsServiceProvider {
		if ( null === $this->saved_views ) {
			$this->saved_views = new SavedViewsServiceProvider();
		}

		return $this->saved_views;
	}

	/**
	 * The templates child provider, built once.
	 */
	private function templates(): TemplatesServiceProvider {
		if ( null === $this->templates ) {
			$this->templates = new TemplatesServiceProvider();
		}

		return $this->templates;
	}

	/**
	 * The campaign brief child provider, built once.
	 */
	private function briefs(): CampaignBriefExtension {
		if ( null === $this->briefs ) {
			$this->briefs = new CampaignBriefExtension();
		}

		return $this->briefs;
	}

	/**
	 * `eorb_activity_labels`: names for the campaign file entries in History (M1-T105).
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return $labels + array(
			'campaign.attachment_added'   => __( 'Added a file', 'editorialorbit' ),
			'campaign.attachment_removed' => __( 'Removed a file', 'editorialorbit' ),
		);
	}

	/**
	 * Handler for `eorb_campaign_health_recalc`.
	 *
	 * @param mixed $payload `{campaign_id}` or `{}`.
	 */
	public function run_health_recalc( $payload = array() ): void {
		$this->container()->get( CampaignHealthJob::class )->run( is_array( $payload ) ? $payload : array() );
	}

	/**
	 * `action_scheduler_init`: keep the daily health run scheduled (admin, cron and WP-CLI
	 * requests, never front-end views).
	 */
	public function ensure_recurring(): void {
		if ( ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}

		$this->container()->get( CampaignHealthJob::class )->ensure_recurring();
	}

	/**
	 * `eorb_task_created`.
	 *
	 * @param mixed $task The task.
	 */
	public function health_task_created( $task ): void {
		if ( $task instanceof Task ) {
			$this->container()->get( CampaignHealthJob::class )->task_created( $task );
		}
	}

	/**
	 * `eorb_task_updated`.
	 *
	 * @param mixed $task    The task.
	 * @param mixed $changes Field => [old, new].
	 */
	public function health_task_updated( $task, $changes = array() ): void {
		if ( $task instanceof Task && is_array( $changes ) ) {
			$this->container()->get( CampaignHealthJob::class )->task_updated( $task, $changes );
		}
	}

	/**
	 * `eorb_task_status_changed`.
	 *
	 * @param mixed $task The task.
	 */
	public function health_task_status_changed( $task ): void {
		if ( $task instanceof Task ) {
			$this->container()->get( CampaignHealthJob::class )->task_status_changed( $task );
		}
	}

	/**
	 * `eorb_task_archived`.
	 *
	 * @param mixed $task The task.
	 */
	public function health_task_archived( $task ): void {
		if ( $task instanceof Task ) {
			$this->container()->get( CampaignHealthJob::class )->task_archived( $task );
		}
	}

	/**
	 * `eorb_campaign_saved`.
	 *
	 * @param mixed $campaign The campaign.
	 * @param mixed $created  Just created.
	 */
	public function health_campaign_saved( $campaign, $created = false ): void {
		if ( $campaign instanceof Campaign ) {
			$this->container()->get( CampaignHealthJob::class )->campaign_saved( $campaign, true === $created );
		}
	}

	/**
	 * `eorb_campaign_moved`.
	 *
	 * @param mixed $campaign   The campaign.
	 * @param mixed $old_parent Old parent.
	 * @param mixed $new_parent New parent.
	 */
	public function health_campaign_moved( $campaign, $old_parent = null, $new_parent = null ): void {
		if ( $campaign instanceof Campaign ) {
			$this->container()->get( CampaignHealthJob::class )->campaign_moved(
				$campaign,
				is_numeric( $old_parent ) ? (int) $old_parent : null,
				is_numeric( $new_parent ) ? (int) $new_parent : null
			);
		}
	}

	/**
	 * `eorb_campaign_deleted`.
	 *
	 * @param mixed $campaign The campaign.
	 */
	public function health_campaign_deleted( $campaign ): void {
		if ( $campaign instanceof Campaign ) {
			$this->container()->get( CampaignHealthJob::class )->campaign_deleted( $campaign );
		}
	}

	/**
	 * `admin_enqueue_scripts`: the Campaigns list or campaign page bundle (SCR-PLAN-07, 08).
	 */
	public function enqueue_screens(): void {
		$this->container()->get( CampaignScreens::class )->enqueue();
	}

	/**
	 * `eorb_task_query_args`: expand `campaign[]` into `campaign_ids`.
	 *
	 * @param mixed $args Arguments.
	 * @return mixed
	 */
	public function task_query_args( $args ) {
		return $this->container()->get( TaskCampaigns::class )->query_args( $args );
	}

	/**
	 * `eorb_notification_rest_items`: the campaign tag on each drawer row (R883).
	 *
	 * @param mixed $items Items.
	 * @return mixed
	 */
	public function notification_rest_items( $items ) {
		return is_array( $items ) ? $this->container()->get( TaskCampaigns::class )->notification_items( $items ) : $items;
	}

	/**
	 * `eorb_task_rest_response`: add the task's campaigns.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task = null ) {
		return $this->container()->get( TaskCampaigns::class )->task_response( $data, $task );
	}

	/**
	 * `eorb_task_filters`: add the campaigns.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		return $this->container()->get( TaskCampaigns::class )->task_filters( $filters );
	}

	/**
	 * `eorb_bulk_edit_changes`: bulk edit can set or clear the campaign (EO-PLAN-006).
	 *
	 * @param mixed $allowed Change keys.
	 * @return mixed
	 */
	public function bulk_edit_changes( $allowed ) {
		if ( ! is_array( $allowed ) || in_array( 'campaign_id', $allowed, true ) ) {
			return $allowed;
		}
		$allowed[] = 'campaign_id';

		return $allowed;
	}

	/**
	 * `rest_dispatch_request`: check the campaigns of a task write (only for task writes).
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function rest_dispatch_request( $result, $request ) {
		return $this->container()->get( TaskCampaigns::class )->check_write( $result, $request );
	}

	/**
	 * `eorb_task_filters` (20): add `require_campaign` for quick create.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function require_campaign_filters( $filters ) {
		return $this->container()->get( RequireCampaign::class )->task_filters( $filters );
	}

	/**
	 * `rest_dispatch_request` (11): `POST /tasks` without a campaign while the rule is on.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function require_campaign_on_create( $result, $request ) {
		return $this->container()->get( RequireCampaign::class )->check_rest_create( $result, $request );
	}

	/**
	 * `rest_api_init` (99): refuse the first REST save of a new gated post while the rule is on.
	 */
	public function require_campaign_rest_filters(): void {
		$this->container()->get( RequireCampaign::class )->register_rest_filters();
	}

	/**
	 * `load-post-new.php` (0): Add New opens quick create while the rule is on.
	 */
	public function require_campaign_post_new(): void {
		$this->container()->get( RequireCampaign::class )->on_post_new();
	}

	/**
	 * `rest_request_after_callbacks`: write the checked campaigns of a task write.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function rest_request_after_callbacks( $response, $handler, $request ) {
		return $this->container()->get( TaskCampaigns::class )->apply_write( $response, $handler, $request );
	}

	/**
	 * Nothing to install: the tables come with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Campaigns stay when the module is off (Plan rule 8).
	 */
	public function deactivate(): void {}

	/**
	 * Register the campaign routes.
	 */
	public function register_routes(): void {
		$container = $this->container();
		$container->get( CampaignsController::class )->register_routes();
		if ( $container->has( CommentsController::class ) && $container->has( AttachmentService::class ) ) {
			$container->get( CampaignExtrasController::class )->register_routes();
		}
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
