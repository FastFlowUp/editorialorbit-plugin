<?php
/**
 * SEO and readability analysis stored with the content, and the "SEO score at least OK" rule
 * (M3-T37, M3-T38, EO-WF-033).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The Write tab's yoastseo worker sends its result with the content (`PUT /tasks/{id}/content`
 * `analysis`); nothing leaves the site; the rule reads the last result.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\Rules\SeoScoreRule
 * @covers \EditorialOrbit\Modules\Workflows\Rest\ContentController
 */
final class SeoScoreRuleTest extends WP_UnitTestCase {

	/**
	 * The approver.
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * The administrator who writes.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Outgoing HTTP requests seen.
	 *
	 * @var list<string>
	 */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->container()->get( ChecklistRegistry::class )->forget();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );

		$this->requests = array();
		add_filter( 'pre_http_request', array( $this, 'record' ), 1, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'record' ), 1 );
		remove_all_filters( 'eorb_seo_analysis_locale' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * `pre_http_request` recorder: lets requests go on.
	 *
	 * @param mixed  $preempt Short-circuit value.
	 * @param mixed  $args    Request args.
	 * @param string $url     URL.
	 * @return mixed
	 */
	public function record( $preempt, $args, $url ) {
		unset( $args );
		$this->requests[] = (string) $url;

		return $preempt;
	}

	/**
	 * The analysis is saved with the content and comes back on `GET /tasks/{id}/content` and
	 * as the scores on task cards; saving it makes no request to another site.
	 *
	 * @covers TC-WF-033c
	 */
	public function test_analysis_is_saved_with_the_content_and_nothing_leaves_the_site(): void {
		$id = $this->task_with( array() );
		$this->save( $id, self::analysis( 'ok', 'good' ) );

		$content = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assert_status( 200, $content );
		$this->assertSame( 'ok', $content->get_data()['analysis']['seo_score'] );
		$this->assertSame( 'introductionKeyword', $content->get_data()['analysis']['checks'][0]['id'] );
		$this->assertSame( 'en_US', $content->get_data()['analysis_locale'] );

		$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $id );
		$request->set_param( 'include', array( 'content' ) );
		$task = rest_get_server()->dispatch( $request )->get_data();
		$this->assertSame( 'ok', $task['content']['seo_score'] );
		$this->assertSame( 'good', $task['content']['readability_score'] );

		$external = array_filter( $this->requests, static fn( string $url ): bool => ! str_starts_with( $url, home_url() ) && ! str_starts_with( $url, site_url() ) );
		$this->assertSame( array(), array_values( $external ) );
	}

	/**
	 * The analysis language follows the task and can be changed with the filter.
	 *
	 * @covers TC-WF-033e
	 */
	public function test_analysis_locale_follows_the_task_and_the_filter(): void {
		$id = $this->task_with( array() );
		add_filter( 'eorb_seo_analysis_locale', static fn(): string => 'bn_BD' );

		$this->assertSame( 'bn_BD', $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['analysis_locale'] );
	}

	/**
	 * A blocking "SEO score at least OK" refuses Approve with a "needs improvement" score,
	 * and with no score or no keyphrase; a score of OK lets it through.
	 *
	 * @covers TC-WF-033d
	 */
	public function test_blocking_seo_rule_refuses_approval_below_ok(): void {
		$id = $this->task_with( array( self::rule( 'seo_score', 'blocking', 'before_approval' ) ) );

		// No analysis yet.
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'eorb_checklist_blocking', $refused->get_data()['code'] );
		$this->assertSame( 'seo_score', $refused->get_data()['data']['rules'][0]['rule'] );
		$this->assertSame( 'SEO score at least OK', $refused->get_data()['data']['rules'][0]['label'] );

		// Needs improvement.
		wp_set_current_user( $this->admin );
		$this->save( $id, self::analysis( 'needs_improvement', 'ok' ) );
		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'eorb_checklist_blocking', $refused->get_data()['code'] );

		// No keyphrase: no SEO score.
		wp_set_current_user( $this->admin );
		$this->save( $id, self::analysis( null, 'good' ) );
		wp_set_current_user( $this->approver );
		$this->assert_status( 409, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );

		// OK passes.
		wp_set_current_user( $this->admin );
		$this->save( $id, self::analysis( 'ok', 'needs_improvement' ) );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
	}

	/**
	 * The rule is offered in the checklist builder.
	 *
	 * @covers TC-WF-033d
	 */
	public function test_rule_is_registered(): void {
		$rules = $this->container()->get( ChecklistRegistry::class )->rules();
		$this->assertArrayHasKey( 'seo_score', $rules );
		$this->assertTrue( $rules['seo_score']->available() );
	}

	/**
	 * An analysis as the worker stores it.
	 *
	 * @param string|null $seo         SEO band.
	 * @param string      $readability Readability band.
	 * @return array<string, mixed>
	 */
	private static function analysis( ?string $seo, string $readability ): array {
		return array(
			'version'                 => 1,
			'seo_score'               => $seo,
			'readability_score'       => $readability,
			'seo_score_value'         => null === $seo ? null : 50,
			'readability_score_value' => 60,
			'keyphrase'               => null === $seo ? '' : 'lumen',
			'language'                => 'en',
			'supported'               => true,
			'checks'                  => array(
				array(
					'id'         => 'introductionKeyword',
					'group'      => 'seo',
					'rating'     => 'problem',
					'label'      => 'Keyphrase in introduction',
					'text'       => 'Missing.',
					'highlights' => array(),
				),
			),
			'analysed_hash'           => 'abcd1234',
		);
	}

	/**
	 * Save the content with an analysis.
	 *
	 * @param int                  $task_id  Task.
	 * @param array<string, mixed> $analysis Analysis.
	 */
	private function save( int $task_id, array $analysis ): void {
		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' );
		$this->assert_status( 200, $content );
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/tasks/' . $task_id . '/content',
				array(
					'doc'              => array(
						'type'    => 'doc',
						'content' => array(
							array(
								'type'    => 'paragraph',
								'content' => array(
									array(
										'type' => 'text',
										'text' => 'Lumen pricing for every team.',
									),
								),
							),
						),
					),
					'expected_version' => $content->get_data()['version'],
					'analysis'         => $analysis,
				)
			)
		);
	}

	/**
	 * A task on a new Draft → Approval set with this checklist.
	 *
	 * @param list<array<string, mixed>> $checklist Rules.
	 */
	private function task_with( array $checklist ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'     => 'SEO ' . wp_generate_password( 4, false ),
				'steps'    => array(
					array(
						'name'      => 'Draft',
						'assignees' => array( array( 'type' => 'author' ) ),
						'actions'   => array( 'writeEditContent' ),
					),
					array(
						'name'        => 'Approval',
						'is_approval' => true,
						'assignees'   => array(
							array(
								'type'  => 'role',
								'value' => 'eorb_approver',
							),
						),
						'actions'     => array( 'approve' ),
					),
				),
				'settings' => array( 'checklist' => $checklist ),
			)
		);
		$this->assert_status( 201, $response );
		$workflow = (int) $response->get_data()['id'];
		$pick     = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task     = $this->container()->get( TaskService::class )->create( array( 'title' => 'SEO score' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A stored rule.
	 *
	 * @param string $rule Key.
	 * @param string $mode Mode.
	 * @param string $when When.
	 * @return array<string, mixed>
	 */
	private static function rule( string $rule, string $mode, string $when ): array {
		return array(
			'rule' => $rule,
			'mode' => $mode,
			'when' => $when,
			'args' => array(),
		);
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path below the namespace.
	 * @param array<string, mixed> $params JSON body.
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
	 * The plugin container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
