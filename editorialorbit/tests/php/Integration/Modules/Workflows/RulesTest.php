<?php
/**
 * Rules on steps and reviewers: the evaluator in the run (M1-T116, EO-WF-037).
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
use EditorialOrbit\Modules\Plan\Labels\TaskLabels;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\Reviewers\StepReviewRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Fixture "Regulated article" (wf.md): Draft → Review (Legal = team Legal with `nadia`, only
 * when Content type is Product claims; Brand = `priya`) → Publish. Label type "Content type"
 * with "Product claims" and "Opinion"; category "Sponsored".
 *
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RulesFeature
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RuleRunner
 * @covers \EditorialOrbit\Modules\Workflows\Rules\StepRules
 * @covers \EditorialOrbit\Modules\Workflows\Rules\TaskFactsReader
 * @covers \EditorialOrbit\Modules\Workflows\Rules\SiteRuleCatalog
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RuleSchema
 * @covers \EditorialOrbit\Modules\Workflows\Rules\RulesController
 * @covers \EditorialOrbit\Modules\Workflows\MultiStepEngine
 */
final class RulesTest extends WP_UnitTestCase {

	/**
	 * Administrator who writes the tasks.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Approver in team Legal.
	 *
	 * @var int
	 */
	private int $nadia = 0;

	/**
	 * Approver, the Brand reviewer.
	 *
	 * @var int
	 */
	private int $priya = 0;

	/**
	 * Team Legal.
	 *
	 * @var int
	 */
	private int $legal = 0;

	/**
	 * Category "Sponsored".
	 *
	 * @var int
	 */
	private int $sponsored = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->nadia = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->priya = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $this->admin );
		$this->legal = $this->team( 'Legal', array( $this->nadia ) );

		$type = $this->container()->get( TaskLabels::class )->types()['content_type'] ?? $this->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => 'Content type',
				'slug'         => 'content_type',
				'object_types' => array( 'post', 'task' ),
			)
		);
		wp_insert_term( 'Product claims', $type->taxonomy, array( 'slug' => 'product-claims' ) );
		wp_insert_term( 'Opinion', $type->taxonomy, array( 'slug' => 'opinion' ) );
		$term            = wp_insert_term( 'Sponsored', 'category' );
		$this->sponsored = is_array( $term ) ? (int) $term['term_id'] : 0;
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
	 * The builder stores rules on steps and reviewer rows in their normal shape; a rule with
	 * the wrong shape marks its step.
	 */
	public function test_builder_saves_rules(): void {
		$body                          = $this->body();
		$body['steps'][2]['condition'] = array(
			'match' => 'any',
			'rules' => array(
				array(
					'field' => 'category',
					'op'    => 'is',
					'value' => (string) $this->sponsored,
				),
			),
		);
		$response                      = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 201, $response );
		$steps = $response->get_data()['steps'];
		$this->assertNull( $steps[0]['condition'] );
		$this->assertSame(
			array(
				'match' => 'any',
				'rules' => array(
					array(
						'field' => 'category',
						'key'   => null,
						'op'    => 'is',
						'value' => $this->sponsored,
					),
				),
			),
			$steps[2]['condition']
		);
		$this->assertSame( self::claims(), $steps[1]['reviewers'][0]['condition'] );
		$this->assertNull( $steps[1]['reviewers'][1]['condition'] );

		$bad                          = $this->body();
		$bad['steps'][2]['condition'] = array( 'rules' => array( array( 'field' => 'author' ) ) );
		$refused                      = $this->call( 'POST', '/workflows', $bad );
		$this->assert_status( 400, $refused );
		$this->assertArrayHasKey( 'condition', ( (array) $refused->get_data()['data']['steps'] )[2] );
	}

	/**
	 * A workflow whose only approval step has a rule is refused, and so is one whose only
	 * approval step has a rule on every reviewer row; nothing is saved (WF rule 4).
	 *
	 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
	 * @covers TC-WF-037f
	 */
	public function test_a_workflow_without_an_unruled_approval_step_is_refused(): void {
		$before = count( $this->container()->get( WorkflowRepository::class )->all() );

		$ruled                          = $this->body();
		$ruled['steps'][1]['condition'] = self::claims();
		$refused                        = $this->call( 'POST', '/workflows', $ruled );
		$this->assert_status( 400, $refused );
		$this->assertSame( 'eorb_workflow_needs_approval', $refused->get_data()['code'] );
		$this->assertSame( 'Every task needs at least one approval step. Add one without a rule.', $refused->get_data()['message'] );
		$this->assertSame( 'every_approval_has_rule', $refused->get_data()['data']['reason'] );

		$rows = $this->body();
		$rows['steps'][1]['reviewers'][1]['condition'] = self::claims();
		$this->assert_status( 400, $this->call( 'POST', '/workflows', $rows ) );

		$this->assertCount( $before, $this->container()->get( WorkflowRepository::class )->all() );

		// One unruled approval step is enough, even when another has a rule.
		$this->assert_status( 201, $this->call( 'POST', '/workflows', $this->sponsored_body() ) );

		// The same check on an update.
		$created = $this->call( 'POST', '/workflows', $this->body() );
		$this->assert_status( 201, $created );
		$this->assert_status( 400, $this->call( 'PUT', '/workflows/' . $created->get_data()['id'], array( 'steps' => $ruled['steps'] ) ) );
	}

	/**
	 * A rule on the first step is marked on that step: the run always starts there (R239).
	 *
	 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
	 * @covers TC-WF-037
	 */
	public function test_a_rule_on_the_first_step_is_refused(): void {
		$body                          = $this->body();
		$body['steps'][0]['condition'] = self::claims();
		$refused                       = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 400, $refused );
		$this->assertSame( 'rest_invalid_param', $refused->get_data()['code'] );
		$marked = (array) $refused->get_data()['data']['steps'];
		$this->assertSame( array( 0 ), array_keys( $marked ) );
		$this->assertStringContainsString( 'first step always runs', $marked[0]['condition'] );
	}

	/**
	 * A rule of up to five conditions is kept; a sixth is refused on its step.
	 *
	 * @covers \EditorialOrbit\Modules\Workflows\Builder\WorkflowValidator
	 * @covers TC-WF-037
	 */
	public function test_a_rule_has_at_most_five_conditions(): void {
		$rule = array(
			'match' => 'any',
			'rules' => array_fill( 0, 5, self::claims()['rules'][0] ),
		);

		$body                          = $this->sponsored_body();
		$body['steps'][1]['condition'] = $rule;
		$saved                         = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 201, $saved );
		$this->assertCount( 5, $saved->get_data()['steps'][1]['condition']['rules'] );

		$rule['rules'][]               = self::claims()['rules'][0];
		$body['steps'][1]['condition'] = $rule;
		$refused                       = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 400, $refused );
		$this->assertSame( 'A rule can have up to 5 conditions.', ( (array) $refused->get_data()['data']['steps'] )[1]['condition'] );
	}

	/**
	 * A reviewer row whose rule doesn't match is "Not needed" with the reason, logged, and its
	 * people aren't told; only the other reviewer approves, and the gate opens.
	 *
	 * @covers TC-WF-037b
	 */
	public function test_reviewer_not_needed_when_the_rule_does_not_match(): void {
		$id = $this->submitted_task( $this->body() );

		$this->assertSame( array( 'not_needed', 'pending' ), $this->statuses( $id ) );
		$this->assertSame( array( $this->priya ), $this->notified( 'submitted_for_review', $id ) );
		$this->assertContains( 'step.skipped_by_rule', $this->logged( $id ) );
		$this->assertSame( "Rule didn't match: Content type isn't Product claims", $this->last_meta( $id, 'step.skipped_by_rule' )['reason'] ?? null );

		wp_set_current_user( $this->priya );
		$reviews = $this->call( 'GET', '/tasks/' . $id . '/reviews' )->get_data();
		$this->assertSame( array( 'skipped', 'applies' ), array_column( $reviews['reviewers'], 'rule_result' ) );
		$this->assertSame( array( "Rule didn't match: Content type isn't Product claims", null ), array_column( $reviews['reviewers'], 'rule_reason' ) );

		$this->service()->approve( $this->task( $id ), '', false, 'brand' ); // No Undo window, so the gate opens now.
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );
		$this->assertTrue( $this->gate( $id )->passed() );
	}

	/**
	 * A row that didn't apply is added to the open step once the task matches, and its
	 * reviewer is told; the step then waits for it.
	 *
	 * @covers TC-WF-037d
	 */
	public function test_reviewer_added_when_the_task_starts_matching(): void {
		$id = $this->submitted_task( $this->body() );
		$this->assertSame( array( 'not_needed', 'pending' ), $this->statuses( $id ) );

		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'labels' => array( 'content_type' => array( 'product-claims' ) ) ) ) );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );
		$this->assertContains( 'step.reviewer_added_by_rule', $this->logged( $id ) );
		$this->assertContains( $this->nadia, $this->notified( 'submitted_for_review', $id ) );

		wp_set_current_user( $this->priya );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve', array( 'reviewer_key' => 'brand' ) ) );
		$this->assertSame( 'in-review', $this->task( $id )->status, 'Legal has to approve now.' );

		wp_set_current_user( $this->nadia );
		$this->service()->approve( $this->task( $id ) );
		$this->assertSame( 'approved', $this->task( $id )->status );
	}

	/**
	 * A row that applied when the step started stays when the task stops matching.
	 *
	 * @covers TC-WF-037e
	 */
	public function test_reviewer_that_applied_stays_when_the_task_changes(): void {
		$id = $this->submitted_task( $this->body(), array( 'product-claims' ) );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );
		$this->assertEqualsCanonicalizing( array( $this->nadia, $this->priya ), $this->notified( 'submitted_for_review', $id ) );

		$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'labels' => array( 'content_type' => array() ) ) ) );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );

		wp_set_current_user( $this->nadia );
		$this->assertContains( 'approve', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );
	}

	/**
	 * A whole step whose rule doesn't match is skipped automatically, with the reason in the
	 * run and the activity log, whether it's an approval step or a work step; a skipped
	 * approval step doesn't hold the gate. A matching task runs it.
	 *
	 * @covers TC-WF-037c
	 */
	public function test_step_skipped_when_its_rule_does_not_match(): void {
		$body = $this->sponsored_body();

		$id = $this->submitted_task( $body );
		$this->assertSame( 'Review', $this->current_step_name( $id ) );
		$run   = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data();
		$legal = $run['steps'][1];
		$this->assertSame( 'Legal check', $legal['name'] );
		$this->assertSame( 'skipped', $legal['run']['status'] );
		$this->assertTrue( $legal['run']['skipped_by_rule'] );
		$this->assertSame( "Rule didn't match: Category isn't Sponsored", $legal['run']['skipped_reason'] );
		$this->assertFalse( $run['steps'][0]['run']['skipped_by_rule'] );
		$this->assertSame( "Rule didn't match: Category isn't Sponsored", $this->last_meta( $id, 'step.skipped_by_rule' )['reason'] ?? null );
		$this->assertSame( 'Legal check', $this->last_after( $id, 'step.skipped_by_rule' )['step'] ?? null );

		wp_set_current_user( $this->priya );
		$this->service()->approve( $this->task( $id ) );
		$this->assertSame( 'approved', $this->task( $id )->status );
		$this->assertSame( 'Publish', $this->current_step_name( $id ), 'Fact check is skipped too.' );
		$this->assertSame( 2, count( array_keys( $this->logged( $id ), 'step.skipped_by_rule', true ) ) );
		$this->assertSame( Run::GATE_PASSED, $this->run_of( $id )->gate_state );

		// A Sponsored task runs the step.
		wp_set_current_user( $this->admin );
		$other = $this->task_on( $body );
		wp_set_post_categories( (int) $this->task( $other )->post_id, array( $this->sponsored ) );
		$this->service()->submit( $this->task( $other ) );
		$this->assertSame( 'Legal check', $this->current_step_name( $other ) );
		$this->assertNotContains( 'step.skipped_by_rule', $this->logged( $other ) );
	}

	/**
	 * A rule on a deleted label can't be checked, so the reviewer applies; Settings › Steps
	 * lists the warning.
	 *
	 * @covers TC-WF-037g
	 */
	public function test_deleted_label_fails_closed(): void {
		$response = $this->call( 'POST', '/workflows', $this->body() );
		$this->assert_status( 201, $response );
		$workflow = (int) $response->get_data()['id'];

		$type = $this->container()->get( TaskLabels::class )->types()['content_type'];
		$term = get_term_by( 'slug', 'product-claims', $type->taxonomy );
		$this->assertInstanceOf( \WP_Term::class, $term );
		wp_delete_term( $term->term_id, $type->taxonomy );

		$id = $this->submitted_task_on( $workflow );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $id ) );
		$this->assertEqualsCanonicalizing( array( $this->nadia, $this->priya ), $this->notified( 'submitted_for_review', $id ) );
		$reviews = $this->call( 'GET', '/tasks/' . $id . '/reviews' )->get_data();
		$this->assertSame( 'unknown', $reviews['reviewers'][0]['rule_result'] );

		$problems = $this->call( 'GET', '/workflows/rule-schema' )->get_data()['problems'];
		$mine     = array_values( array_filter( $problems, static fn( array $problem ): bool => $workflow === $problem['workflow_id'] ) );
		$this->assertCount( 1, $mine );
		$this->assertSame( 'legal', $mine[0]['reviewer_key'] );
		$this->assertSame( 'A rule uses a label that was deleted. The reviewer is always asked until you fix it.', $mine[0]['message'] );
	}

	/**
	 * A running task keeps the rules of the version it started on; new tasks use the new one.
	 *
	 * @covers TC-WF-037h
	 */
	public function test_running_tasks_keep_their_rules(): void {
		$response = $this->call( 'POST', '/workflows', $this->body() );
		$this->assert_status( 201, $response );
		$workflow = (int) $response->get_data()['id'];
		$old      = $this->task_on_workflow( $workflow );

		$body = $this->body();
		$body['steps'][1]['reviewers'][0]['condition'] = null;
		$this->assert_status( 200, $this->call( 'PUT', '/workflows/' . $workflow, $body ) );
		$new = $this->task_on_workflow( $workflow );

		$this->service()->submit( $this->task( $old ) );
		$this->service()->submit( $this->task( $new ) );
		$this->assertSame( array( 'not_needed', 'pending' ), $this->statuses( $old ), 'v1 keeps the rule.' );
		$this->assertSame( array( 'pending', 'pending' ), $this->statuses( $new ), 'v2 has none.' );
	}

	/**
	 * `GET /workflows/rule-schema`: fields, operators and values for the builder, to workflow
	 * managers only.
	 */
	public function test_rule_schema_route(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/workflows/rule-schema';
		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertArrayHasKey( 'GET', $routes[ $route ][0]['methods'] );
		$this->assertNotNull( $routes[ $route ][0]['permission_callback'] );

		$schema = $this->call( 'GET', '/workflows/rule-schema' );
		$this->assert_status( 200, $schema );
		$data = $schema->get_data();
		$this->assertSame( 5, $data['max_conditions'] );
		$this->assertSame( array( 'is', 'is_not', 'in', 'set' ), array_column( $data['operators'], 'value' ) );
		$this->assertSame( array( 'label', 'category', 'campaign', 'post_type', 'field', 'site' ), array_column( $data['fields'], 'field' ) );
		$labels = array_column( $data['fields'][0]['keys'], null, 'key' );
		$this->assertSame( 'Content type', $labels['content_type']['label'] );
		$this->assertContains(
			array(
				'value' => 'product-claims',
				'label' => 'Product claims',
			),
			$labels['content_type']['values']
		);
		$this->assertContains(
			array(
				'value' => $this->sponsored,
				'label' => 'Sponsored',
			),
			$data['fields'][1]['values']
		);
		$this->assertFalse( $data['fields'][5]['available'], 'Sites come in M2.' );

		wp_set_current_user( $this->nadia );
		$this->assert_status( 403, $this->call( 'GET', '/workflows/rule-schema' ) );
		wp_set_current_user( 0 );
		$this->assertContains( $this->call( 'GET', '/workflows/rule-schema' )->get_status(), array( 401, 403 ) );
	}

	/**
	 * The "Regulated article" body: Legal only for Product claims.
	 *
	 * @return array<string, mixed>
	 */
	private function body(): array {
		return array(
			'name'  => 'Regulated article ' . wp_generate_password( 4, false ),
			'steps' => array(
				array(
					'name'      => 'Draft',
					'assignees' => array( array( 'type' => 'author' ) ),
					'actions'   => array( 'writeEditContent' ),
				),
				array(
					'name'        => 'Review',
					'is_approval' => true,
					'assignees'   => array(),
					'actions'     => array( 'approve' ),
					'reviewers'   => array(
						array(
							'key'       => 'legal',
							'name'      => 'Legal',
							'assignee'  => array(
								'type'  => 'team',
								'value' => $this->legal,
							),
							'condition' => self::claims(),
						),
						array(
							'key'      => 'brand',
							'name'     => 'Brand',
							'assignee' => array(
								'type'  => 'user',
								'value' => $this->priya,
							),
						),
					),
				),
				array(
					'name'      => 'Publish',
					'assignees' => array( array( 'type' => 'author' ) ),
					'actions'   => array( 'publish' ),
				),
			),
		);
	}

	/**
	 * Draft → Legal check (approval, only Sponsored) → Review (approval, `priya`) → Fact check
	 * (only Sponsored) → Publish.
	 *
	 * @return array<string, mixed>
	 */
	private function sponsored_body(): array {
		$rule = array(
			'match' => 'all',
			'rules' => array(
				array(
					'field' => 'category',
					'op'    => 'is',
					'value' => $this->sponsored,
				),
			),
		);

		return array(
			'name'  => 'Sponsored check ' . wp_generate_password( 4, false ),
			'steps' => array(
				array(
					'name'      => 'Draft',
					'assignees' => array( array( 'type' => 'author' ) ),
				),
				array(
					'name'        => 'Legal check',
					'is_approval' => true,
					'assignees'   => array(
						array(
							'type'  => 'team',
							'value' => $this->legal,
						),
					),
					'condition'   => $rule,
				),
				array(
					'name'        => 'Review',
					'is_approval' => true,
					'assignees'   => array(
						array(
							'type'  => 'user',
							'value' => $this->priya,
						),
					),
				),
				array(
					'name'      => 'Fact check',
					'assignees' => array( array( 'type' => 'author' ) ),
					'condition' => $rule,
				),
				array(
					'name'      => 'Publish',
					'assignees' => array( array( 'type' => 'author' ) ),
				),
			),
		);
	}

	/**
	 * "Only when Content type is Product claims".
	 *
	 * @return array<string, mixed>
	 */
	private static function claims(): array {
		return array(
			'match' => 'all',
			'rules' => array(
				array(
					'field' => 'label',
					'key'   => 'content_type',
					'op'    => 'is',
					'value' => 'product-claims',
				),
			),
		);
	}

	/**
	 * A task on a new workflow, with labels, submitted.
	 *
	 * @param array<string, mixed> $body   Workflow body.
	 * @param string[]             $labels Content type labels.
	 */
	private function submitted_task( array $body, array $labels = array() ): int {
		$id = $this->task_on( $body );
		if ( array() !== $labels ) {
			$this->assert_status( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'labels' => array( 'content_type' => $labels ) ) ) );
		}
		$this->service()->submit( $this->task( $id ) );

		return $id;
	}

	/**
	 * A task on an existing workflow, submitted.
	 *
	 * @param int $workflow Workflow ID.
	 */
	private function submitted_task_on( int $workflow ): int {
		$id = $this->task_on_workflow( $workflow );
		$this->service()->submit( $this->task( $id ) );

		return $id;
	}

	/**
	 * A task on a new workflow.
	 *
	 * @param array<string, mixed> $body Workflow body.
	 */
	private function task_on( array $body ): int {
		$response = $this->call( 'POST', '/workflows', $body );
		$this->assert_status( 201, $response );

		return $this->task_on_workflow( (int) $response->get_data()['id'] );
	}

	/**
	 * A task on a workflow.
	 *
	 * @param int $workflow Workflow ID.
	 */
	private function task_on_workflow( int $workflow ): int {
		$pick = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Regulated' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A team with members.
	 *
	 * @param string          $name    Name.
	 * @param array<int, int> $members Members.
	 */
	private function team( string $name, array $members ): int {
		$teams = $this->container()->get( TeamRepository::class );
		$id    = $teams->insert( $name, sanitize_title( $name . '-' . wp_generate_password( 6, false ) ), '', $this->admin );
		$teams->add_members( $id, $members, $this->admin );

		return $id;
	}

	/**
	 * The reviewer statuses of the task's step with reviewers, latest attempt, in order.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function statuses( int $task_id ): array {
		$run    = $this->run_of( $task_id );
		$latest = $this->service()->latest_step_runs( $run );
		foreach ( $this->service()->steps( $run ) as $step ) {
			if ( $step->has_reviewers() && isset( $latest[ $step->id ] ) ) {
				return array_map( static fn( $row ): string => $row->status, $this->container()->get( StepReviewRepository::class )->for_step_run( $latest[ $step->id ]->id ) );
			}
		}

		return array();
	}

	/**
	 * The name of the run's current step.
	 *
	 * @param int $task_id Task.
	 */
	private function current_step_name( int $task_id ): string {
		$step = $this->service()->current_step( $this->run_of( $task_id ) );

		return null === $step ? '' : $step->name;
	}

	/**
	 * Call a route.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $params Body.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Assert a response status, showing the body on failure.
	 *
	 * @param int              $status   Expected status.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_status( int $status, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The publish gate's answer for the task's post.
	 *
	 * @param int $task_id Task.
	 */
	private function gate( int $task_id ): \EditorialOrbit\Modules\Workflows\Gate\GateResult {
		$post = get_post( (int) $this->task( $task_id )->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $this->container()->get( PublishGate::class )->evaluate( $post, $this->admin, 'rest' );
	}

	/**
	 * Notifications of an event, as user IDs.
	 *
	 * @param string $event   Event key.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Activity actions logged on the task.
	 *
	 * @param int $task_id Task.
	 * @return list<string>
	 */
	private function logged( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$actions = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', $task_id ) );

		return array_values( array_map( 'strval', $actions ) );
	}

	/**
	 * The `meta` of the task's latest entry of an action.
	 *
	 * @param int    $task_id Task.
	 * @param string $action  Action.
	 * @return array<string, mixed>
	 */
	private function last_meta( int $task_id, string $action ): array {
		return $this->last_column( $task_id, $action, 'meta' );
	}

	/**
	 * The `after` of the task's latest entry of an action.
	 *
	 * @param int    $task_id Task.
	 * @param string $action  Action.
	 * @return array<string, mixed>
	 */
	private function last_after( int $task_id, string $action ): array {
		return $this->last_column( $task_id, $action, 'after_value' );
	}

	/**
	 * A JSON column of the task's latest entry of an action.
	 *
	 * @param int    $task_id Task.
	 * @param string $action  Action.
	 * @param string $column  Column.
	 * @return array<string, mixed>
	 */
	private function last_column( int $task_id, string $action, string $column ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE task_id = %d AND action = %s ORDER BY id DESC LIMIT 1', $column, $wpdb->prefix . 'eorb_activity', $task_id, $action ) );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * The task's run.
	 *
	 * @param int $task_id Task.
	 */
	private function run_of( int $task_id ): Run {
		$run = $this->container()->get( RunRepository::class )->find( (int) $this->task( $task_id )->current_run_id );
		$this->assertNotNull( $run );

		return $run;
	}

	/**
	 * A fresh task.
	 *
	 * @param int $task_id Task.
	 */
	private function task( int $task_id ): Task {
		$repository = $this->container()->get( TaskRepository::class );
		$repository->forget();
		$task = $repository->get( $task_id );
		$this->assertNotNull( $task );

		return $task;
	}

	/**
	 * The workflow service.
	 */
	private function service(): WorkflowService {
		return $this->container()->get( WorkflowService::class );
	}

	/**
	 * The free plugin's container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
