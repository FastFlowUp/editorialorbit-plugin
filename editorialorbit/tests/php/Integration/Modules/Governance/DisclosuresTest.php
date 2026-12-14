<?php
/**
 * Disclosure rules, the missing-note warning, the checklist rule, "Add it for me" blocks and
 * the AI-use note (M3-T41, M3-T42, M3-T47; EO-SET-018, EO-AI-016).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Governance;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Governance\Disclosures\AiNote;
use EditorialOrbit\Modules\Governance\Disclosures\DisclosureRuleRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Tests.
 *
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\DisclosuresController
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\DisclosureRules
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\DisclosureWarnings
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\PostBlocks
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\AiNote
 * @covers \EditorialOrbit\Modules\Governance\Disclosures\RequiredDisclosuresRule
 */
final class DisclosuresTest extends WP_UnitTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Approver.
	 *
	 * @var int
	 */
	private int $approver = 0;

	/**
	 * The "Sponsored" category.
	 *
	 * @var int
	 */
	private int $category = 0;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();
		$this->container()->get( TaskRepository::class )->forget();
		$this->container()->get( DisclosureRuleRepository::class )->forget();
		$this->container()->get( ChecklistRegistry::class )->forget();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->category = (int) self::factory()->category->create(
			array(
				'name' => 'Sponsored',
				'slug' => 'sponsored',
			)
		);
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Add a rule: validation (6 values, 1,001 characters), saved, listed with its open-task
	 * count, logged.
	 *
	 * @covers TC-SET-018
	 */
	public function test_add_rule_with_validation_and_count(): void {
		$this->assertSame( array(), $this->call( 'GET', '/brand-rules/disclosures' )->get_data() );

		$six = $this->call(
			'POST',
			'/brand-rules/disclosures',
			array(
				'name' => 'Sponsored note',
				'when' => array(
					'rules' => array(
						array(
							'field' => 'category',
							'value' => array( 'a', 'b', 'c', 'd', 'e', 'f' ),
						),
					),
				),
				'text' => 'Sponsored.',
				'mode' => 'check',
			)
		);
		$this->assert_status( 400, $six );
		$this->assertArrayHasKey( 'when', $six->get_data()['data']['params'] );

		$long = $this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', str_repeat( 'x', 1001 ) ) );
		$this->assert_status( 400, $long );
		$this->assertArrayHasKey( 'text', $long->get_data()['data']['params'] );

		$created = $this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', 'This post is <a href="https://example.com/ads">sponsored</a> by Lumen.' ) );
		$this->assert_status( 201, $created );
		$this->assertSame( 'sponsored-note', $created->get_data()['slug'] );

		$task = $this->sponsored_task();
		unset( $task );
		$listed = $this->call( 'GET', '/brand-rules/disclosures', array( 'include_counts' => true ) )->get_data();
		$this->assertCount( 1, $listed );
		$this->assertSame( 1, $listed[0]['open_tasks'] );
		$this->assertSame( 1, $this->activity_count( 'disclosure_rule.created' ) );
	}

	/**
	 * Normalised matching: case, spacing and punctuation don't matter.
	 *
	 * @covers TC-SET-018d
	 */
	public function test_text_matching_is_normalised(): void {
		$id   = (int) $this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', 'This post is sponsored by Lumen.' ) )->get_data()['id'];
		$rule = $this->container()->get( DisclosureRuleRepository::class )->find( $id );
		$this->assertNotNull( $rule );
		$this->assertTrue( \EditorialOrbit\Modules\Governance\Disclosures\DisclosureRules::present( $rule, "Intro.\nTHIS post  is sponsored by lumen" ) );
		$this->assertFalse( \EditorialOrbit\Modules\Governance\Disclosures\DisclosureRules::present( $rule, 'This post is sponsored' ) );
	}

	/**
	 * Submit and approve answer with the missing note as a warning and aren't blocked; the
	 * result is stored as a check.
	 *
	 * @covers TC-SET-018b
	 */
	public function test_submit_and_approve_warn_without_blocking(): void {
		$this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', 'This post is sponsored by Lumen.' ) );
		$task = $this->sponsored_task();
		$this->save_doc( $task->id, array( self::paragraph( 'A post without the note.' ) ) );

		$submit = $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' );
		$this->assert_status( 200, $submit );
		$warning = $submit->get_data()['warnings']['disclosures'];
		$this->assertCount( 1, $warning );
		$this->assertSame( 'This post needs the Sponsored note', $warning[0]['message'] );

		wp_set_current_user( $this->approver );
		$approve = $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' );
		$this->assert_status( 200, $approve );
		$this->assertCount( 1, $approve->get_data()['warnings']['disclosures'] );
		$this->assertGreaterThanOrEqual( 1, $this->check_rows( $task->id ) );
	}

	/**
	 * The blocking checklist rule refuses approval until the note is there.
	 *
	 * @covers TC-SET-018e
	 */
	public function test_blocking_rule_refuses_approval(): void {
		$this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', 'This post is sponsored by Lumen.' ) );
		$task = $this->sponsored_task(
			array(
				array(
					'rule' => 'required_disclosures',
					'mode' => 'blocking',
					'when' => 'before_approval',
					'args' => array(),
				),
			)
		);
		$this->save_doc( $task->id, array( self::paragraph( 'No note.' ) ) );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/submit' ) );

		wp_set_current_user( $this->approver );
		$refused = $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' );
		$this->assertGreaterThanOrEqual( 400, $refused->get_status() );
		$this->assertStringContainsString( 'Sponsored note', (string) wp_json_encode( $refused->get_data() ) );

		wp_set_current_user( $this->admin );
		$this->save_doc( $task->id, array( self::paragraph( 'Body.' ), self::paragraph( 'This post is sponsored by Lumen' ) ) );
		wp_set_current_user( $this->approver );
		$this->assert_status( 200, $this->call( 'POST', '/tasks/' . $task->id . '/run/approve' ) );
	}

	/**
	 * "Add it for me" adds a block at the end of the post, and removes it on the next update
	 * once the task no longer matches.
	 *
	 * @covers TC-SET-018f
	 */
	public function test_insert_rule_adds_and_removes_block(): void {
		$this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'insert', 'Paid partnership with Lumen.' ) );
		$task = $this->sponsored_task();
		$this->save_doc( $task->id, array( self::paragraph( 'Body text.' ) ) );

		$content = (string) get_post_field( 'post_content', (int) $task->post_id );
		$this->assertStringContainsString( 'eo-disclosure eo-disclosure-sponsored-note', $content );
		$this->assertStringEndsWith( '<!-- /wp:paragraph -->', trim( $content ) );
		$this->assertLessThan( strpos( $content, 'eo-disclosure' ), strpos( $content, 'Body text.' ) );

		wp_set_post_categories( (int) $task->post_id, array() );
		$this->save_doc( $task->id, array( self::paragraph( 'Body text, edited.' ) ) );
		$this->assertStringNotContainsString( 'eo-disclosure', (string) get_post_field( 'post_content', (int) $task->post_id ) );
	}

	/**
	 * Only people who manage settings change rules.
	 *
	 * @covers TC-SET-018h
	 */
	public function test_editor_cannot_change_rules(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $editor )->remove_cap( 'eorb_manage_settings' );
		wp_set_current_user( $editor );
		$this->assert_status( 403, $this->call( 'POST', '/brand-rules/disclosures', $this->rule_body( 'check', 'Note.' ) ) );
	}

	/**
	 * The AI-use note is off by default; 301 characters are refused.
	 *
	 * @covers TC-AI-016
	 */
	public function test_ai_note_settings(): void {
		$values = $this->call( 'GET', '/settings/brand-rules' )->get_data()['values'];
		$this->assertFalse( $values['ai_note']['enabled'] );

		$this->assert_status( 400, $this->call( 'PUT', '/settings/brand-rules', array( 'values' => array( 'ai_note' => array( 'text' => str_repeat( 'a', 301 ) ) ) ) ) );
		$saved = $this->call(
			'PUT',
			'/settings/brand-rules',
			array(
				'values' => array(
					'ai_note' => array(
						'enabled'  => true,
						'position' => 'start',
					),
				),
			)
		);
		$this->assert_status( 200, $saved );
		$this->assertTrue( $saved->get_data()['values']['ai_note']['enabled'] );
		$this->assertSame( 'start', $saved->get_data()['values']['ai_note']['position'] );
	}

	/**
	 * The note shows by share or any help, `_eorb_ai_assisted` is set either way, and it goes
	 * away when switched off.
	 *
	 * @covers TC-AI-016b
	 * @covers TC-AI-016c
	 * @covers TC-AI-016e
	 */
	public function test_ai_note_rule_and_meta(): void {
		$this->save_note( true, 'share' );
		$task = $this->sponsored_task();
		$this->set_ai( $task->id, 18 );
		$this->save_doc( $task->id, array( self::ai_paragraph( 18 ) ) );
		$post_id = (int) $task->post_id;
		$this->assertStringContainsString( 'eo-ai-disclosure', (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, AiNote::META, true ) );

		$this->set_ai( $task->id, 4 );
		$this->save_doc( $task->id, array( self::ai_paragraph( 4 ) ) );
		$this->assertStringNotContainsString( 'eo-ai-disclosure', (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, AiNote::META, true ) );

		$this->save_note( true, 'any' );
		$this->save_doc( $task->id, array( self::ai_paragraph( 3 ) ) );
		$this->assertStringContainsString( 'eo-ai-disclosure', (string) get_post_field( 'post_content', $post_id ) );

		$this->save_note( false, 'any' );
		$this->save_doc( $task->id, array( self::ai_paragraph( 2 ) ) );
		$this->assertStringNotContainsString( 'eo-ai-disclosure', (string) get_post_field( 'post_content', $post_id ) );
		$this->assertSame( '1', get_post_meta( $post_id, AiNote::META, true ) );
	}

	/**
	 * The task's own choice wins and is logged.
	 *
	 * @covers TC-AI-016d
	 */
	public function test_task_choice_wins(): void {
		$this->save_note( true, 'share' );
		$task = $this->sponsored_task();

		$always = $this->call( 'PUT', '/tasks/' . $task->id . '/ai-disclosure', array( 'disclosure' => 'always' ) );
		$this->assert_status( 200, $always );
		$this->assertTrue( $always->get_data()['note_will_show'] );
		$this->save_doc( $task->id, array( self::paragraph( 'Body.' ) ) );
		$this->assertStringContainsString( 'eo-ai-disclosure', (string) get_post_field( 'post_content', (int) $task->post_id ) );

		$this->assertFalse( $this->call( 'PUT', '/tasks/' . $task->id . '/ai-disclosure', array( 'disclosure' => 'never' ) )->get_data()['note_will_show'] );
		$this->assertSame( 2, $this->activity_count( 'ai.disclosure_changed' ) );
		$this->assert_status( 400, $this->call( 'PUT', '/tasks/' . $task->id . '/ai-disclosure', array( 'disclosure' => 'sometimes' ) ) );
	}

	// Helpers.

	/**
	 * A rule body matching category `sponsored`.
	 *
	 * @param string $mode `check` or `insert`.
	 * @param string $text Note.
	 * @return array<string, mixed>
	 */
	private function rule_body( string $mode, string $text ): array {
		return array(
			'name'     => 'Sponsored note',
			'when'     => array(
				'match' => 'any',
				'rules' => array(
					array(
						'field' => 'category',
						'value' => array( 'sponsored' ),
					),
				),
			),
			'text'     => $text,
			'mode'     => $mode,
			'position' => 'end',
		);
	}

	/**
	 * A task whose linked post is in the Sponsored category.
	 *
	 * @param list<array<string, mixed>> $checklist Checklist rules.
	 */
	private function sponsored_task( array $checklist = array() ): Task {
		$workflow = $this->workflow( $checklist );
		$pick     = static fn(): int => $workflow;
		add_filter( 'eorb_workflow_for_task', $pick );
		$task     = $this->container()->get( TaskService::class )->create( array( 'title' => 'Lumen partnership' ) );
		remove_filter( 'eorb_workflow_for_task', $pick );
		$this->assertNotNull( $task->post_id );
		wp_set_post_categories( (int) $task->post_id, array( $this->category ) );

		return $this->task( $task->id );
	}

	/**
	 * A Draft → Approval set.
	 *
	 * @param list<array<string, mixed>> $checklist Checklist.
	 */
	private function workflow( array $checklist ): int {
		$response = $this->call(
			'POST',
			'/workflows',
			array(
				'name'     => 'Disclosures ' . wp_generate_password( 4, false ),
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

		return (int) $response->get_data()['id'];
	}

	/**
	 * Save the task's doc (the sync writes the post).
	 *
	 * @param int                        $task_id Task.
	 * @param list<array<string, mixed>> $blocks  Blocks.
	 */
	private function save_doc( int $task_id, array $blocks ): void {
		$user = get_current_user_id();
		wp_set_current_user( $this->admin );
		$this->container()->get( TaskRepository::class )->forget();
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
						'content' => $blocks,
					),
					'expected_version' => $content->get_data()['version'],
				)
			)
		);
		wp_set_current_user( $user );
	}

	/**
	 * Set a task's AI share (as provenance would).
	 *
	 * @param int $task_id Task.
	 * @param int $share   Percent.
	 */
	private function set_ai( int $task_id, int $share ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		$wpdb->update(
			$wpdb->prefix . 'eorb_tasks',
			array(
				'ai_assisted' => 1,
				'ai_share'    => $share,
			),
			array( 'id' => $task_id )
		);
		$this->container()->get( TaskRepository::class )->forget();
	}

	/**
	 * Save the AI-use note.
	 *
	 * @param bool   $enabled On.
	 * @param string $when    `share` or `any`.
	 */
	private function save_note( bool $enabled, string $when ): void {
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/settings/brand-rules',
				array(
					'values' => array(
						'ai_note' => array(
							'enabled'       => $enabled,
							'when'          => $when,
							'min_share_pct' => 10,
						),
					),
				)
			)
		);
	}

	/**
	 * A paragraph of 100 characters with $share of them AI-marked: saving it recomputes the
	 * task's AI share from the marks (ProvenanceRecorder).
	 *
	 * @param int $share Percent.
	 * @return array<string, mixed>
	 */
	private static function ai_paragraph( int $share ): array {
		return array(
			'type'    => 'paragraph',
			'content' => array(
				array(
					'type' => 'text',
					'text' => str_repeat( 'w', 100 - $share ),
				),
				array(
					'type'  => 'text',
					'text'  => str_repeat( 'a', $share ),
					'marks' => array(
						array(
							'type'  => 'eoAi',
							'attrs' => array( 'pid' => 'p1' ),
						),
					),
				),
			),
		);
	}

	/**
	 * A paragraph node.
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
	 * Activity entries of an action.
	 *
	 * @param string $action Action.
	 */
	private function activity_count( string $action ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s', $wpdb->prefix . 'eorb_activity', $action ) );
	}

	/**
	 * Disclosure check rows of a task.
	 *
	 * @param int $task_id Task.
	 */
	private function check_rows( int $task_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE task_id = %d AND check_key = %s', $wpdb->prefix . 'eorb_check_results', $task_id, 'disclosures' ) );
	}

	/**
	 * A REST call.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $params Params.
	 */
	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		$server   = rest_get_server();
		$response = rest_ensure_response( $server->dispatch( $request ) );

		// As WP_REST_Server::serve_request() does for real requests.
		return apply_filters( 'rest_post_dispatch', $response, $server, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
	}

	/**
	 * Assert a status.
	 *
	 * @param int              $status   Status.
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
	 * The container.
	 */
	private function container(): Container {
		return Plugin::instance()->container();
	}
}
