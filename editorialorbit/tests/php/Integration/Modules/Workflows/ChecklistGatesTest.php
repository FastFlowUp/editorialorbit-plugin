<?php
/**
 * Checklist gates (M1-T45, EO-WF-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Blocking rules refuse approval (before approval) or publishing (before publish); advisory
 * rules let it through and are logged; the editor's re-check follows unsaved text.
 *
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature
 * @covers \EditorialOrbit\Modules\Workflows\Checklist\ChecklistService
 * @covers \EditorialOrbit\Modules\Workflows\Rest\ChecklistController
 */
final class ChecklistGatesTest extends WP_UnitTestCase {

	/**
	 * The approver (Approver role).
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * The administrator who writes the tasks.
	 *
	 * @var int
	 */
	private int $admin = 0;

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
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Every rule type saves with Blocking/Advisory and Before approval/Before publish, and comes
	 * back on `GET /workflows/{id}`; a wrong rule is refused with a message for the builder.
	 *
	 * @covers TC-WF-015
	 */
	public function test_rules_save_with_mode_and_moment(): void {
		$id = $this->workflow( array() );

		$rules = array(
			self::rule( 'featured_image', 'blocking', 'before_publish' ),
			self::rule( 'featured_image_alt', 'blocking', 'before_approval' ),
			self::rule( 'alt_text', 'advisory', 'before_publish' ),
			self::rule( 'excerpt', 'advisory', 'before_approval' ),
			self::rule(
				'word_count',
				'advisory',
				'before_approval',
				array(
					'min' => 600,
					'max' => 2000,
				)
			),
			self::rule( 'brief_attached', 'blocking', 'before_approval' ),
			self::rule( 'focus_keyword', 'advisory', 'before_publish' ),
		);
		$types = array_keys( ChecklistFeature::label_type_names() );
		if ( array() !== $types ) {
			$rules[] = self::rule( 'required_labels', 'blocking', 'before_publish', array( 'types' => array( $types[0] ) ) );
		}
		$fields = array_keys( ChecklistFeature::field_names() );
		if ( array() !== $fields ) {
			$rules[] = self::rule( 'required_fields', 'advisory', 'before_publish', array( 'fields' => array( $fields[0] ) ) );
		}

		$response = $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'checklist' => $rules ) ) );
		$this->assert_status( 200, $response );
		$this->assertSame( $rules, $response->get_data()['settings']['checklist'] );
		$this->assertSame( $rules, $this->call( 'GET', '/workflows/' . $id )->get_data()['settings']['checklist'] );

		// Saving the same list again makes no new version.
		$version = $response->get_data()['version'];
		$this->assertSame( $version, $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'checklist' => $rules ) ) )->get_data()['version'] );

		$bad = $this->call(
			'PUT',
			'/workflows/' . $id,
			array(
				'settings' => array(
					'checklist' => array(
						self::rule(
							'word_count',
							'blocking',
							'before_approval',
							array(
								'min' => 50,
								'max' => 10,
							)
						),
					),
				),
			)
		);
		$this->assert_status( 400, $bad );
		$this->assertArrayHasKey( 'checklist', $bad->get_data()['data']['params'] );

		$this->assert_status( 400, $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'checklist' => array( self::rule( 'made_up', 'blocking', 'before_approval' ) ) ) ) ) );
		$this->assert_status( 400, $this->call( 'PUT', '/workflows/' . $id, array( 'settings' => array( 'checklist' => array( self::rule( 'excerpt', 'sometimes', 'before_approval' ) ) ) ) ) );
	}

	/**
	 * A blocking "Featured image set" before approval refuses Approve with the failing rule.
	 *
	 * @covers TC-WF-015b
	 */
	public function test_blocking_rule_refuses_approval(): void {
		$id = $this->task_with( array( self::rule( 'featured_image', 'blocking', 'before_approval' ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		wp_set_current_user( $this->approver );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $response );
		$this->assertSame( 'eorb_checklist_blocking', $response->get_data()['code'] );
		$rules = $response->get_data()['data']['rules'];
		$this->assertCount( 1, $rules );
		$this->assertSame( 'featured_image', $rules[0]['rule'] );
		$this->assertSame( 'Featured image set', $rules[0]['label'] );
		$this->assertFalse( $rules[0]['passed'] );
		$this->assertSame( 'checklist', $response->get_data()['data']['missing'][0]['type'] );
		$this->assertSame( 'in-review', $this->task( $id )->status );

		// The Run lists the rule with its result.
		$gate = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['gate'];
		$this->assertSame( 'featured_image', $gate['checklist'][0]['rule'] );
		$this->assertFalse( $gate['checklist'][0]['passed'] );

		// With a featured image the approval goes through.
		wp_set_current_user( $this->admin );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Canola field' );
		set_post_thumbnail( (int) $this->task( $id )->post_id, $image );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
	}

	/**
	 * A blocking "Featured image has alt text" refuses Approve while the featured image (here
	 * imported from the post, with no alt text) has none; the task's own alt text fixes it, and
	 * the Free warning isn't listed twice (R66, M1-T132).
	 *
	 * @covers TC-WF-039f
	 */
	public function test_featured_image_alt_rule_reads_the_task_image(): void {
		$id    = $this->task_with( array( self::rule( 'featured_image_alt', 'blocking', 'before_approval' ) ) );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		delete_post_meta( $image, '_wp_attachment_image_alt' );
		set_post_thumbnail( (int) $this->task( $id )->post_id, $image );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		$gate = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['gate'];
		$this->assertSame( array( 'featured_image_alt' ), array_column( $gate['checklist'], 'rule' ) );
		$this->assertSame( 'blocking', $gate['checklist'][0]['mode'] );
		$this->assertTrue( $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data()['featured_image']['needs_alt'] );

		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assert_status( 409, $refused );
		$this->assertSame( 'eorb_checklist_blocking', $refused->get_data()['code'] );
		$this->assertSame( 'featured_image_alt', $refused->get_data()['data']['rules'][0]['rule'] );

		wp_set_current_user( $this->admin );
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/tasks/' . $id . '/featured-image',
				array(
					'attachment_id' => $image,
					'alt'           => 'A canola field',
				)
			)
		);
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
	}

	/**
	 * A blocking "Every image has alt text" before publish keeps an approved post from
	 * publishing (`checklist:alt_text`, with the rule's label); fixing the text lets it through.
	 *
	 * @covers TC-WF-015c
	 */
	public function test_blocking_rule_refuses_publish(): void {
		$id = $this->task_with( array( self::rule( 'alt_text', 'blocking', 'before_publish' ) ) );
		$this->save_doc( $id, array( self::paragraph( 'A chart below.' ), self::image( 'https://example.org/chart.png', '' ) ) );
		$this->approve( $id );

		$gate = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['gate'];
		$this->assertFalse( $gate['passed'] );
		$this->assertSame( array( 'checklist:alt_text' ), $gate['reasons'] );

		$post_id  = (int) $this->task( $id )->post_id;
		$response = $this->publish( $post_id );
		$this->assert_status( 403, $response );
		$this->assertSame( 'eorb_publish_gate', $response->get_data()['code'] );
		$this->assertContains( 'checklist:alt_text', $response->get_data()['data']['reasons'] );
		$this->assertSame( 'Every image has alt text', $response->get_data()['data']['labels']['checklist:alt_text'] );
		$this->assertSame( 'Every image has alt text', $response->get_data()['message'] );
		$this->assertNotSame( 'publish', get_post_status( $post_id ) );

		// Fixing the text resets the approval (R18), so it's approved again.
		$this->save_doc( $id, array( self::paragraph( 'A chart below.' ), self::image( 'https://example.org/chart.png', 'Signups by month' ) ) );
		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $id ) );
		wp_set_current_user( $this->admin );
		$this->assertTrue( $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['gate']['passed'] );
		$this->assert_status( 200, $this->publish( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	/**
	 * Publish without approval passes failing blocking "before publish" rules too (R19, R48
	 * dropped the "also skip" option), and `gate.overridden` names the rules it skipped (R766).
	 *
	 * @covers TC-WF-004ak
	 */
	public function test_override_skips_blocking_rules_and_names_them(): void {
		$id = $this->task_with(
			array(
				self::rule( 'alt_text', 'blocking', 'before_publish' ),
				self::rule( 'excerpt', 'blocking', 'before_publish' ),
				self::rule( 'word_count', 'advisory', 'before_publish', array( 'min' => 5000 ) ),
			)
		);
		$this->save_doc( $id, array( self::paragraph( 'A chart below.' ), self::image( 'https://example.org/chart.png', '' ) ) );
		$this->approve( $id );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assert_status( 403, $this->publish( $post_id ) );
		// Approved, yet held back: the administrator is offered the override.
		$this->assertContains( 'override', $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['available_actions'] );

		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/gate/override', array( 'reason' => 'Launch is now; images follow tomorrow.' ) ) );
		$this->assert_status( 200, $this->publish( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$meta = $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE action = %s AND object_id = %d ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_activity', 'gate.overridden', $id ) );
		$meta = json_decode( (string) $meta, true );
		$this->assertIsArray( $meta );
		$this->assertSame( array( 'alt_text', 'excerpt' ), $meta['skipped_checks'] );
	}

	/**
	 * Advisory rules let approve and publish through and log `checklist.advisory_failed`.
	 *
	 * @covers TC-WF-015d
	 */
	public function test_advisory_rule_proceeds_and_is_logged(): void {
		$id = $this->task_with(
			array(
				self::rule( 'word_count', 'advisory', 'before_approval', array( 'min' => 1000 ) ),
				self::rule( 'word_count', 'advisory', 'before_publish', array( 'min' => 1000 ) ),
			)
		);
		$this->save_doc( $id, array( self::paragraph( 'Short text.' ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
		$logged = $this->advisory_entries( $id );
		$this->assertCount( 1, $logged );
		$this->assertSame( 'approve', $logged[0]['at'] );
		$this->assertSame( 'word_count', $logged[0]['rules'][0]['rule'] );
		$this->assertSame( 'At least 1,000 words', $logged[0]['rules'][0]['label'] );

		wp_set_current_user( $this->admin );
		$this->service()->finalize_due( $this->task( $id ) );
		$this->age_and_finalize( $id );
		$post_id = (int) $this->task( $id )->post_id;
		$this->assert_status( 200, $this->publish( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$logged = $this->advisory_entries( $id );
		$this->assertCount( 2, $logged );
		$this->assertSame( 'publish', $logged[1]['at'] );
	}

	/**
	 * The editor's re-check reads unsaved text: an image without alt text fails the rule at
	 * once ("1 of 2 checks pass"), and nothing is saved. Authorize first, then validate.
	 *
	 * @covers TC-WF-015e
	 */
	public function test_editor_recheck_follows_unsaved_text(): void {
		$id   = $this->task_with(
			array(
				self::rule( 'alt_text', 'blocking', 'before_publish' ),
				self::rule( 'word_count', 'advisory', 'before_approval', array( 'min' => 2 ) ),
			)
		);
		$path = '/editor/0/checklist';

		$clean = $this->call(
			'POST',
			$path,
			array(
				'task_id' => $id,
				'doc'     => self::doc( array( self::paragraph( 'Three words here.' ) ) ),
			)
		);
		$this->assert_status( 200, $clean );
		$this->assertSame( array( true, true ), array_column( $clean->get_data()['rules'], 'passed' ) );

		$dirty = $this->call(
			'POST',
			$path,
			array(
				'task_id' => $id,
				'doc'     => self::doc( array( self::paragraph( 'Three words here.' ), self::image( 'https://example.org/a.png', '' ) ) ),
			)
		);
		$this->assertSame( array( false, true ), array_column( $dirty->get_data()['rules'], 'passed' ) );
		$this->assertSame( 'alt_text', $dirty->get_data()['rules'][0]['rule'] );

		// The post's own address works too, and nothing was saved.
		$post_id = (int) $this->task( $id )->post_id;
		$this->assertSame( array( true, true ), array_column( $this->call( 'POST', '/editor/' . $post_id . '/checklist', array( 'doc' => self::doc( array( self::paragraph( 'Two words' ) ) ) ) )->get_data()['rules'], 'passed' ) );

		$this->assert_status(
			400,
			$this->call(
				'POST',
				$path,
				array(
					'task_id' => $id,
					'doc'     => array( 'type' => 'nope' ),
				)
			)
		);
		$this->assert_status( 404, $this->call( 'POST', $path, array( 'task_id' => 999999 ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assert_status(
			403,
			$this->call(
				'POST',
				$path,
				array(
					'task_id' => $id,
					'doc'     => 'bad',
				)
			)
		);
		wp_set_current_user( 0 );
		$this->assert_status( 401, $this->call( 'POST', $path, array( 'task_id' => $id ) ) );
	}

	/**
	 * Without Yoast SEO or Rank Math the focus keyword rule is skipped and doesn't block.
	 *
	 * @covers TC-WF-015f
	 */
	public function test_focus_keyword_without_an_seo_plugin_is_skipped(): void {
		$id = $this->task_with( array( self::rule( 'focus_keyword', 'blocking', 'before_approval' ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		$checklist = $this->call( 'GET', '/tasks/' . $id . '/run' )->get_data()['gate']['checklist'];
		$this->assertSame( 'skipped', $checklist[0]['status'] );
		$this->assertTrue( $checklist[0]['passed'] );

		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/approve' ) );
	}

	/**
	 * A stored checklist isn't checked when no rule is registered (Pro off).
	 */
	public function test_unregistered_rules_are_ignored(): void {
		$id = $this->task_with( array( self::rule( 'featured_image', 'blocking', 'before_approval' ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $id . '/run/submit' ) );

		$none = static fn(): array => array();
		add_filter( 'eorb_checklist_rules', $none, 99 );
		$this->container()->get( ChecklistRegistry::class )->forget();
		wp_set_current_user( $this->approver );
		$response = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		remove_filter( 'eorb_checklist_rules', $none, 99 );
		$this->container()->get( ChecklistRegistry::class )->forget();

		$this->assert_status( 200, $response );
	}

	// Helpers.

	/**
	 * Approve without the Undo window, so the gate passes now.
	 *
	 * @param int $task_id Task.
	 */
	private function approve( int $task_id ): void {
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task_id . '/run/submit' ) );
		wp_set_current_user( $this->approver );
		$this->service()->approve( $this->task( $task_id ) );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Close the Undo window of the task's approvals (R51e).
	 *
	 * @param int $task_id Task.
	 */
	private function age_and_finalize( int $task_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET completed_at = DATE_SUB(completed_at, INTERVAL 1 MINUTE) WHERE status = 'approved' AND run_id = %d", $wpdb->prefix . 'eorb_step_runs', (int) $this->task( $task_id )->current_run_id ) );
		$this->service()->finalize_due( $this->task( $task_id ) );
	}

	/**
	 * Publish a post through the block editor's REST route.
	 *
	 * @param int $post_id Post.
	 */
	private function publish( int $post_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'status' => 'publish' ) ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Save the editor doc of a task.
	 *
	 * @param int                        $task_id Task.
	 * @param list<array<string, mixed>> $blocks  Blocks.
	 */
	private function save_doc( int $task_id, array $blocks ): void {
		$content = $this->call( 'GET', '/tasks/' . $task_id . '/content' );
		$this->assert_status( 200, $content );
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/tasks/' . $task_id . '/content',
				array(
					'doc'              => self::doc( $blocks ),
					'expected_version' => $content->get_data()['version'],
				)
			)
		);
	}

	/**
	 * `checklist.advisory_failed` entries of a task: their `meta`.
	 *
	 * @param int $task_id Task.
	 * @return list<array<string, mixed>>
	 */
	private function advisory_entries( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT meta FROM %i WHERE action = %s AND task_id = %d ORDER BY id', $wpdb->prefix . 'eorb_activity', 'checklist.advisory_failed', $task_id ) );

		return array_values( array_map( static fn( $meta ): array => (array) json_decode( (string) $meta, true ), $rows ) );
	}

	/**
	 * A task on a new Draft → Approval set with this checklist.
	 *
	 * @param list<array<string, mixed>> $checklist Rules.
	 */
	private function task_with( array $checklist ): int {
		$id   = $this->workflow( $checklist );
		$pick = static fn(): int => $id;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task = $this->container()->get( TaskService::class )->create( array( 'title' => 'Checklist gates' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );

		return $task->id;
	}

	/**
	 * A new Draft → Approval set.
	 *
	 * @param list<array<string, mixed>> $checklist Rules.
	 */
	private function workflow( array $checklist ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'     => 'Checklist ' . wp_generate_password( 4, false ),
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
		$this->assertSame( $checklist, $response->get_data()['settings']['checklist'] );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A stored rule.
	 *
	 * @param string               $rule Key.
	 * @param string               $mode `blocking` or `advisory`.
	 * @param string               $when `before_approval` or `before_publish`.
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>
	 */
	private static function rule( string $rule, string $mode, string $when, array $args = array() ): array {
		return array(
			'rule' => $rule,
			'mode' => $mode,
			'when' => $when,
			'args' => $args,
		);
	}

	/**
	 * A doc.
	 *
	 * @param list<array<string, mixed>> $content Blocks.
	 * @return array<string, mixed>
	 */
	private static function doc( array $content ): array {
		return array(
			'type'    => 'doc',
			'content' => $content,
		);
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	private static function paragraph( string $text ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
	}

	/**
	 * An image block.
	 *
	 * @param string $src Source.
	 * @param string $alt Alt text.
	 * @return array<string, mixed>
	 */
	private static function image( string $src, string $alt ): array {
		return array(
			'type'  => 'image',
			'attrs' => array(
				'src' => $src,
				'alt' => $alt,
			),
		);
	}

	/**
	 * Dispatch a REST request with a JSON body.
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
