<?php
/**
 * Runs are snapshots, per-post-type workflows (EO-WF-009, EO-WF-014; M1-T42).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension (like BuilderFeature).
 *
 * - `eorb_workflow_for_task`: a new task of a post type with a set chosen in
 *   `eorb_settings_workflows.post_type_workflows` runs that set (EO-WF-014); a set that is turned
 *   off or deleted falls back to the default (WF rule 9).
 * - `eorb_reset_approval_on_edit`: the run's own version decides ("Re-approve after edits", R18),
 *   so a running task keeps the setting it started with (EO-WF-009).
 * - `rest_request_after_callbacks`: after `PUT /workflows/{id}` with `apply_to_in_flight: true`
 *   has saved, running tasks move to the new version and the response's `migrated_runs` says how
 *   many (EO-WF-009).
 * - `eorb_run_migrate`: the job that moves the rest in batches (jobs.md).
 *
 * boot() only adds hooks; services are resolved when the hooks run.
 */
final class SnapshotsFeature {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the migrator.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			RunMigrator::class,
			static fn( Container $c ): RunMigrator => new RunMigrator(
				$c->get( WorkflowRepository::class ),
				$c->get( RunRepository::class ),
				$c->get( StepRunRepository::class ),
				$c->get( TaskRepository::class ),
				$c->get( WorkflowEngine::class ),
				$c->get( ActivityLogger::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : null
			)
		);
	}

	/**
	 * Hook the filters, the save and the job.
	 */
	public function boot(): void {
		// Early, so code that picks a set for one task (imports, tests) still wins.
		add_filter( 'eorb_workflow_for_task', array( $this, 'workflow_for_task' ), 5, 2 );
		add_filter( 'eorb_reset_approval_on_edit', array( $this, 'reset_approval_on_edit' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after_save' ), 10, 3 );
		add_action( RunMigrator::HOOK, array( $this, 'run_job' ) );
	}

	/**
	 * `eorb_workflow_for_task`: the post type's set, when it's on (EO-WF-014).
	 *
	 * @param mixed $workflow_id The default set.
	 * @param mixed $task        The new task.
	 * @return mixed
	 */
	public function workflow_for_task( $workflow_id, $task = null ) {
		if ( ! $task instanceof Task ) {
			return $workflow_id;
		}

		$settings = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		$map      = is_array( $settings ) && is_array( $settings['post_type_workflows'] ?? null ) ? $settings['post_type_workflows'] : array();
		$chosen   = isset( $map[ $task->post_type ] ) && is_numeric( $map[ $task->post_type ] ) ? (int) $map[ $task->post_type ] : 0;
		if ( $chosen <= 0 ) {
			return $workflow_id;
		}

		$workflow = $this->container()->get( WorkflowRepository::class )->find( $chosen );

		return null !== $workflow && $workflow->is_active && null !== $workflow->current_version_id ? $workflow->id : $workflow_id;
	}

	/**
	 * `eorb_reset_approval_on_edit`: the run's version setting (R18). Never turns a "keep" back on.
	 *
	 * @param mixed $reset Whether to reset.
	 * @param mixed $run   The run.
	 * @return mixed
	 */
	public function reset_approval_on_edit( $reset, $run = null ) {
		if ( true !== $reset || ! $run instanceof Run ) {
			return $reset;
		}

		$settings = $this->container()->get( WorkflowRepository::class )->version_settings( $run->workflow_version_id );

		return false !== ( $settings['reset_approval_on_edit'] ?? true );
	}

	/**
	 * `rest_request_after_callbacks`: "Apply to in-flight tasks" after a successful save.
	 *
	 * @param mixed $response Route result.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function after_save( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request || 'PUT' !== strtoupper( $request->get_method() ) || 1 !== preg_match( '#^/editorialorbit/v1/workflows/(\d+)$#', $request->get_route(), $found ) ) {
			return $response;
		}
		if ( ! $response instanceof WP_HTTP_Response || $response->get_status() >= 300 || ! in_array( $request->get_param( 'apply_to_in_flight' ), array( true, 'true', '1', 1 ), true ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$migrated              = $this->container()->get( RunMigrator::class )->apply( (int) $found[1] );
		$data['migrated_runs'] = $migrated;
		$data['in_flight']     = count( $this->container()->get( RunRepository::class )->active_for_workflow( (int) $found[1] ) );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Job `eorb_run_migrate`.
	 *
	 * @param mixed $payload Job payload.
	 */
	public function run_job( $payload ): void {
		$this->container()->get( RunMigrator::class )->run_batch( is_array( $payload ) ? $payload : array() );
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
