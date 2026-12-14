<?php
/**
 * Fields required at a step (EO-WF-020, M1-T98): the builder saves and checks them, and
 * Submit, Complete step and Approve refuse while one is empty, listing each.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\Rest\FieldsController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Through the REST API, as the builder and the task page use it.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
 * @covers \EditorialOrbit\Modules\Workflows\Runs\WorkflowService
 * @covers \EditorialOrbit\Modules\Workflows\Rest\RunController
 * @covers \EditorialOrbit\Modules\Plan\Labels\TaskLabels
 */
final class RequiredAtStepTest extends WP_UnitTestCase {

	/**
	 * The person who writes the task.
	 *
	 * @var int
	 */
	private int $writer = 0;

	/**
	 * Another administrator, who approves it.
	 *
	 * @var int
	 */
	private int $approver = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();

		if ( ! $this->container()->has( FieldsController::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->writer   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->writer );

		$this->make_field();
		$this->label_type( 'audience', array( 'SMB', 'Enterprise' ) );
	}

	public function tear_down(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, LabelType::TAXONOMY_PREFIX ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}
		$this->container()->get( LabelTypeRepository::class )->flush();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The builder saves the label types and custom fields picked for a step.
	 *
	 * @covers TC-WF-020
	 */
	public function test_builder_saves_what_a_step_requires(): void {
		$response = $this->save_workflow(
			array(
				'labels' => array( 'audience', 'audience' ),
				'fields' => array( 'target_market' ),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$steps = $response->get_data()['steps'];
		$this->assertSame(
			array(
				'labels' => array( 'audience' ),
				'fields' => array( 'target_market' ),
			),
			(array) $steps[1]['required_fields']
		);
		$this->assertSame( array(), (array) $steps[0]['required_fields'] );

		$again = $this->call( 'GET', '/workflows/' . (int) $response->get_data()['id'] )->get_data();
		$this->assertSame( array( 'target_market' ), ( (array) $again['steps'][1]['required_fields'] )['fields'] );
	}

	/**
	 * Fields and label types that don't exist, or a wrong shape, mark the step; nothing is saved.
	 *
	 * @covers TC-WF-020
	 */
	public function test_builder_refuses_what_does_not_exist(): void {
		foreach ( array(
			array( 'fields' => array( 'no_such_field' ) ),
			array( 'labels' => array( 'no_such_type' ) ),
			array( 'target_market' ),
			array( 'other' => array( 'x' ) ),
		) as $required ) {
			$response = $this->save_workflow( $required );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $required ) );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
			$marked = (array) $response->get_data()['data']['steps'];
			$this->assertArrayHasKey( 'required_fields', (array) $marked[1] );
		}
	}

	/**
	 * Submit and Complete step refuse while a required label or field is empty, listing each;
	 * the Run says what's missing; the status doesn't change.
	 *
	 * @covers TC-WF-020c
	 */
	public function test_submit_and_complete_refuse_until_filled_in(): void {
		$task_id = $this->task_on(
			array(
				'labels' => array( 'audience' ),
				'fields' => array( 'target_market' ),
			),
			array()
		);

		$run = $this->call( 'GET', '/tasks/' . $task_id, array( 'include' => array( 'run' ) ) )->get_data()['run'];
		$this->assertSame( array( 'audience', 'target_market' ), array_column( $run['missing'], 'key' ) );

		foreach ( array(
			'submit'   => 'eorb_transition_invalid',
			'complete' => 'eorb_step_incomplete',
		) as $action => $code ) {
			$blocked = $this->call( 'POST', '/tasks/' . $task_id . '/run/' . $action );
			$this->assertSame( 409, $blocked->get_status(), (string) wp_json_encode( $blocked->get_data() ) );
			$this->assertSame( $code, $blocked->get_data()['code'] );
			$missing = $blocked->get_data()['data']['missing'];
			$this->assertContains(
				array(
					'type'  => 'label',
					'key'   => 'audience',
					'label' => 'Audience',
				),
				$missing
			);
			$this->assertContains(
				array(
					'type'  => 'field',
					'key'   => 'target_market',
					'label' => 'Target market',
				),
				$missing
			);
		}
		$this->assertSame( 'draft', $this->status( $task_id ) );

		$this->call(
			'PATCH',
			'/tasks/' . $task_id,
			array(
				'labels' => array( 'audience' => array( 'smb' ) ),
				'fields' => array( 'target_market' => 'EMEA' ),
			)
		);
		$run = $this->call( 'GET', '/tasks/' . $task_id, array( 'include' => array( 'run' ) ) )->get_data()['run'];
		$this->assertSame( array(), $run['missing'] );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' )->get_status() );
		$this->assertSame( 'in-review', $this->status( $task_id ) );
	}

	/**
	 * A label type marked "Needed before review" stops Submit for review on any set of steps
	 * until the task has one of its labels; it never stops an approval (EO-SET-006, R773).
	 *
	 * @covers TC-SET-006e
	 */
	public function test_a_label_type_needed_before_review_stops_submit(): void {
		$type = $this->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => 'Pillar',
				'slug'         => 'pillar',
				'object_types' => array( 'post', 'task' ),
				'required'     => true,
			)
		);
		wp_insert_term( 'Product', $type->taxonomy );
		$task_id = $this->task_on( array(), array() );

		$blocked = $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' );
		$this->assertSame( 409, $blocked->get_status(), (string) wp_json_encode( $blocked->get_data() ) );
		$this->assertSame( 'eorb_transition_invalid', $blocked->get_data()['code'] );
		$this->assertContains(
			array(
				'type'  => 'label',
				'key'   => 'pillar',
				'label' => 'Pillar',
			),
			$blocked->get_data()['data']['missing']
		);

		$this->call( 'PATCH', '/tasks/' . $task_id, array( 'labels' => array( 'pillar' => array( 'product' ) ) ) );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' )->get_status() );
	}

	/**
	 * Approve (and Complete on the approval step) refuse while the approval step's field is
	 * empty, then approve once it's filled in.
	 *
	 * @covers TC-WF-020c
	 */
	public function test_approve_refuses_until_filled_in(): void {
		$task_id = $this->task_on( array(), array( 'fields' => array( 'target_market' ) ) );
		$this->assertSame( 200, $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' )->get_status() );

		wp_set_current_user( $this->approver );
		$run = $this->call( 'GET', '/tasks/' . $task_id, array( 'include' => array( 'run' ) ) )->get_data()['run'];
		$this->assertContains( 'approve', $run['available_actions'] );
		$this->assertSame( array( 'target_market' ), array_column( $run['missing'], 'key' ) );

		foreach ( array( 'approve', 'complete' ) as $action ) {
			$blocked = $this->call( 'POST', '/tasks/' . $task_id . '/run/' . $action );
			$this->assertSame( 409, $blocked->get_status(), (string) wp_json_encode( $blocked->get_data() ) );
			$this->assertSame( 'eorb_step_incomplete', $blocked->get_data()['code'] );
			$this->assertSame(
				array(
					array(
						'type'  => 'field',
						'key'   => 'target_market',
						'label' => 'Target market',
					),
				),
				$blocked->get_data()['data']['missing']
			);
		}
		$this->assertSame( 'in-review', $this->status( $task_id ) );

		$this->call( 'PATCH', '/tasks/' . $task_id, array( 'fields' => array( 'target_market' => 'APAC' ) ) );
		$approved = $this->call( 'POST', '/tasks/' . $task_id . '/run/approve' );
		$this->assertSame( 200, $approved->get_status(), (string) wp_json_encode( $approved->get_data() ) );
		$this->assertSame( 'approved', $this->status( $task_id ) );
	}

	/**
	 * A two-step set: Draft (work) then Editor review (approval by administrators).
	 *
	 * @param mixed $review What Editor review requires.
	 * @param mixed $draft  What Draft requires.
	 */
	private function save_workflow( $review, $draft = array() ): WP_REST_Response {
		return $this->call(
			'POST',
			'/workflows',
			array(
				'name'  => 'Required test ' . wp_generate_password( 4, false ),
				'steps' => array(
					array(
						'name'            => 'Draft',
						'assignees'       => array( array( 'type' => 'author' ) ),
						'actions'         => array( 'writeEditContent' ),
						'required_fields' => $draft,
					),
					array(
						'name'            => 'Editor review',
						'is_approval'     => true,
						'assignees'       => array(
							array(
								'type'  => 'role',
								'value' => 'administrator',
							),
						),
						'actions'         => array( 'approve' ),
						'required_fields' => $review,
					),
				),
			)
		);
	}

	/**
	 * A task with a post on a new set.
	 *
	 * @param array<string, mixed> $draft  What Draft requires.
	 * @param array<string, mixed> $review What Editor review requires.
	 */
	private function task_on( array $draft, array $review ): int {
		$workflow = $this->save_workflow( $review, $draft );
		$this->assertSame( 201, $workflow->get_status(), (string) wp_json_encode( $workflow->get_data() ) );

		$id   = (int) $workflow->get_data()['id'];
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Needs a market' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );
		$this->assertNotNull( $task->post_id );

		return $task->id;
	}

	/**
	 * The task's status now.
	 *
	 * @param int $task_id Task.
	 */
	private function status( int $task_id ): string {
		$this->container()->get( TaskRepository::class )->forget();

		return (string) $this->container()->get( TaskRepository::class )->get( $task_id )?->status;
	}

	/**
	 * The "Target market" dropdown for Posts.
	 */
	private function make_field(): void {
		$response = $this->call(
			'POST',
			'/fields',
			array(
				'key'     => 'target_market',
				'label'   => 'Target market',
				'type'    => 'dropdown',
				'choices' => array( 'EMEA', 'APAC' ),
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A label type for tasks and posts with some terms.
	 *
	 * @param string   $slug  Type slug.
	 * @param string[] $terms Term names.
	 */
	private function label_type( string $slug, array $terms ): void {
		$type = $this->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => ucfirst( $slug ),
				'slug'         => $slug,
				'object_types' => array( 'post', 'task' ),
			)
		);
		foreach ( $terms as $term ) {
			wp_insert_term( $term, $type->taxonomy );
		}
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
