<?php
/**
 * Campaign and task templates (M1-T109, EO-PLAN-029): a child of the Plan Pro module.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Briefs\BriefService;
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Modules\Plan\CampaignBriefExtension;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Rest\CampaignsController;

defined( 'ABSPATH' ) || exit;

/**
 * Registered and booted by CampaignsServiceProvider. Adds the `/templates` routes, `template_id`
 * on `POST /tasks` and `POST /campaigns`, `template_id` in the task shape and the
 * `template.updated` History label. "Start from template…" in + New is the Templates UI's
 * (M1-T110, through `window.editorialOrbit.newButton.registerItem`). Boot only hooks.
 */
final class TemplatesServiceProvider implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services. Briefs, Workflows and custom fields are optional.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$opt = static fn( Container $c, string $id ) => $c->has( $id ) ? $c->get( $id ) : null;

		$container->singleton( TemplateRepository::class, static fn(): TemplateRepository => new TemplateRepository() );
		$container->singleton(
			TemplateBuilder::class,
			static fn( Container $c ): TemplateBuilder => new TemplateBuilder(
				$c->get( CampaignRepository::class ),
				$c->get( CampaignLabels::class ),
				$c->get( TaskRepository::class ),
				$opt( $c, TaskLabels::class ),
				$opt( $c, FieldValues::class ),
				$opt( $c, BriefRepository::class ),
				$opt( $c, RunRepository::class )
			)
		);
		$container->singleton(
			TemplateService::class,
			static fn( Container $c ): TemplateService => new TemplateService(
				$c->get( TemplateRepository::class ),
				$c->get( TemplateBuilder::class ),
				$c->get( CampaignRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class )
			)
		);
		$container->singleton(
			TemplateApplier::class,
			static fn( Container $c ): TemplateApplier => new TemplateApplier(
				$c->get( CampaignService::class ),
				$c->get( CampaignRepository::class ),
				$c->get( CampaignLabels::class ),
				$c->get( TaskService::class ),
				$c->get( TaskRepository::class ),
				$c->get( TaskCampaigns::class ),
				$c->get( ActivityLogger::class ),
				$opt( $c, TaskLabels::class ),
				$opt( $c, FieldValues::class ),
				$opt( $c, TaskFields::class ),
				$opt( $c, BriefService::class ),
				CampaignBriefExtension::service( $c )
			)
		);
		$container->singleton(
			TemplatesController::class,
			static fn( Container $c ): TemplatesController => new TemplatesController(
				$c->get( TemplateService::class ),
				$opt( $c, WorkflowRepository::class )
			)
		);
		$container->singleton(
			TemplateWrites::class,
			static fn( Container $c ): TemplateWrites => new TemplateWrites(
				$c->get( TemplateService::class ),
				$c->get( TemplateApplier::class ),
				$c->get( TaskRepository::class ),
				$c->get( CampaignRepository::class ),
				$c->get( TasksController::class ),
				$c->get( CampaignsController::class )
			)
		);
	}

	/**
	 * Hook the routes and the two create bridges.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_dispatch_request', array( $this, 'check_task_write' ), 1, 2 );
		add_filter( 'rest_dispatch_request', array( $this, 'campaign_write' ), 20, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'finish_task_write' ), 5, 3 );
		add_filter( 'eorb_workflow_for_task', array( TemplateApplier::class, 'workflow_for_task' ), 50 );
		add_filter( 'eorb_task_rest_response', array( TemplateWrites::class, 'task_response' ), 10, 2 );
		add_filter( 'eorb_activity_labels', array( $this, 'activity_labels' ) );
		add_action( 'admin_enqueue_scripts', array( new TemplatesAssets(), 'enqueue' ), 30 );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$this->container()->get( TemplatesController::class )->register_routes();
	}

	/**
	 * `rest_dispatch_request` p1: `POST /tasks` with `template_id`.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function check_task_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request || ! TemplateWrites::applies( $request, 'tasks' ) ) {
			return $result;
		}

		return $this->container()->get( TemplateWrites::class )->check_task_write( $result, $request );
	}

	/**
	 * `rest_dispatch_request` p20: `POST /campaigns` with `template_id`.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function campaign_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request || ! TemplateWrites::applies( $request, 'campaigns' ) ) {
			return $result;
		}

		return $this->container()->get( TemplateWrites::class )->campaign_write( $result, $request );
	}

	/**
	 * `rest_request_after_callbacks` p5: finish a task made from a template.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function finish_task_write( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! TemplateWrites::applies( $request, 'tasks' ) ) {
			return $response;
		}

		return $this->container()->get( TemplateWrites::class )->finish_task_write( $response, $handler, $request );
	}

	/**
	 * `eorb_activity_labels`: the History name of a template change (the others are Free's).
	 *
	 * @param mixed $labels Action => label.
	 * @return mixed
	 */
	public function activity_labels( $labels ) {
		if ( ! is_array( $labels ) ) {
			return $labels;
		}

		return $labels + array(
			'template.updated'  => __( 'Changed the template', 'editorialorbit' ),
			'template.restored' => __( 'Brought the template back', 'editorialorbit' ),
		);
	}

	/**
	 * Nothing to install: `eorb_templates` comes with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Templates stay when the module is off (Plan rule 8).
	 */
	public function deactivate(): void {}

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
