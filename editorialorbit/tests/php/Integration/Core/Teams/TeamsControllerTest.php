<?php
/**
 * Teams routes, rules, hooks and activity against WordPress (M1-T60).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Teams;

use EditorialOrbit\Core\Activity\ActivityServiceProvider;
use EditorialOrbit\Core\Capabilities\Lookups\NullTaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\StepAssignment;
use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Core\Teams\TeamsServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-SET-016 (R47b).
 */
final class TeamsControllerTest extends RestTestCase {

	/**
	 * Fake tasks by ID.
	 *
	 * @var array<int, TaskFacts>
	 */
	public static array $tasks = array();

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Approver in "Lumen Legal".
	 *
	 * @var int
	 */
	private int $approver;

	/**
	 * Second approver in "Lumen Legal".
	 *
	 * @var int
	 */
	private int $legal;

	public function set_up(): void {
		parent::set_up();
		ActivityControllerTest::boot_providers( array( ActivityServiceProvider::class, TeamsServiceProvider::class ) );

		$container = Plugin::instance()->container();
		$container->singleton(
			TaskLookup::class,
			static fn(): TaskLookup => new class() implements TaskLookup {
				public function find( int $id ): ?TaskFacts {
					return TeamsControllerTest::$tasks[ $id ] ?? null;
				}
			}
		);
		ActivityControllerTest::rebind_meta_caps( $container );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$this->legal    = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		$container = Plugin::instance()->container();
		$container->singleton( TaskLookup::class, static fn(): TaskLookup => new NullTaskLookup() );
		ActivityControllerTest::rebind_meta_caps( $container );
		self::$tasks = array();
		parent::tear_down();
	}

	/**
	 * Create "Lumen Legal" with the two approvers.
	 *
	 * @return array<string, mixed>
	 */
	private function create_legal(): array {
		$response = $this->call(
			'POST',
			'/teams',
			array(
				'name'        => 'Lumen Legal',
				'description' => 'Legal sign-off',
				'member_ids'  => array( $this->approver, $this->legal ),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Actions logged for a team, oldest first.
	 *
	 * @param int $team_id Team ID.
	 * @return list<string>
	 */
	private function actions( int $team_id ): array {
		global $wpdb;

		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT action FROM %i WHERE object_type = 'team' AND object_id = %d ORDER BY id",
				$wpdb->prefix . 'eorb_activity',
				$team_id
			)
		);
	}

	/**
	 * Creating a team stores it with members and logs it.
	 *
	 * @covers TC-SET-016
	 */
	public function test_creating_a_team_stores_it_with_members_and_logs_it(): void {
		global $wpdb;

		$team = $this->create_legal();

		$this->assertSame( 'Lumen Legal', $team['name'] );
		$this->assertSame( 'lumen-legal', $team['slug'] );
		$this->assertSame( 2, $team['member_count'] );
		$this->assertEqualsCanonicalizing( array( $this->approver, $this->legal ), wp_list_pluck( $team['members'], 'id' ) );
		$this->assertSame(
			'2',
			$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE team_id = %d', $wpdb->prefix . 'eorb_team_members', $team['id'] ) )
		);
		$this->assertSame( array( 'team.created', 'team.members_changed' ), $this->actions( $team['id'] ) );

		$list = $this->call( 'GET', '/teams' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertContains( 'Lumen Legal', wp_list_pluck( $list->get_data(), 'name' ) );
	}

	/**
	 * Empty and 101-character names: 400. A duplicate name: 409 `eorb_team_exists` (rest-api.md;
	 * TC-SET-016b says 400, raised as an open question). An unknown member: 400. Nothing stored.
	 *
	 * @covers TC-SET-016b
	 */
	public function test_invalid_teams_and_members_are_refused_and_nothing_is_stored(): void {
		global $wpdb;

		$team  = $this->create_legal();
		$count = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eorb_teams' ) );
		$teams = $count();

		$duplicate = $this->call( 'POST', '/teams', array( 'name' => 'lumen legal' ) );
		$this->assertSame( 409, $duplicate->get_status() );
		$this->assertSame( 'eorb_team_exists', $duplicate->get_data()['code'] );

		$empty = $this->call( 'POST', '/teams', array( 'name' => '   ' ) );
		$this->assertSame( 400, $empty->get_status() );
		$this->assertArrayHasKey( 'name', $empty->get_data()['data']['params'] );

		$this->assertSame( 400, $this->call( 'POST', '/teams', array( 'name' => str_repeat( 'a', 101 ) ) )->get_status() );
		$this->assertSame( 201, $this->call( 'POST', '/teams', array( 'name' => str_repeat( 'b', 100 ) ) )->get_status() );

		$bad_member = $this->call(
			'POST',
			'/teams',
			array(
				'name'       => 'Ghosts',
				'member_ids' => array( 999999 ),
			)
		);
		$this->assertSame( 400, $bad_member->get_status() );
		$this->assertSame( 'eorb_member_invalid', $bad_member->get_data()['code'] );
		$this->assertSame( (string) ( (int) $teams + 1 ), $count(), 'only the 100-character team was added' );

		$put = $this->call( 'PUT', '/teams/' . $team['id'] . '/members', array( 'member_ids' => array( $this->approver, 999999 ) ) );
		$this->assertSame( 400, $put->get_status() );
		$this->assertSame( 'eorb_member_invalid', $put->get_data()['code'] );
		$this->assertSame( array( 999999 ), $put->get_data()['data']['invalid'] );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( 400, $this->call( 'PUT', '/teams/' . $team['id'] . '/members', array( 'member_ids' => array( $subscriber ) ) )->get_status() );
		$this->assertEqualsCanonicalizing(
			array( $this->approver, $this->legal ),
			Plugin::instance()->container()->get( TeamRepository::class )->member_ids( $team['id'] )
		);
	}

	/**
	 * A team is not a WordPress role.
	 *
	 * @covers TC-SET-016c
	 */
	public function test_a_team_is_not_a_wordpress_role(): void {
		$this->create_legal();

		$this->assertNull( get_role( 'lumen-legal' ) );
		$this->assertNull( get_role( 'Lumen Legal' ) );
		$this->assertNotContains( 'Lumen Legal', wp_roles()->get_names() );
		$this->assertSame( array( 'eorb_approver' ), get_userdata( $this->legal )->roles );
	}

	/**
	 * A step assigned to the team can be completed by any member with the capability; a
	 * non-member with the same role can't (back end of TC-SET-016d).
	 *
	 * @covers TC-SET-016d
	 */
	public function test_members_act_on_a_team_step_and_others_dont(): void {
		$team        = $this->create_legal();
		$writer      = self::factory()->user->create( array( 'role' => 'author' ) );
		$outsider    = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		self::$tasks = array( 41 => self::task_at_team_step( 41, $writer, $team['id'] ) );

		$this->assertTrue( user_can( $this->approver, 'eorb_act_on_step', 41 ) );
		$this->assertTrue( user_can( $this->legal, 'eorb_act_on_step', 41 ) );
		$this->assertFalse( user_can( $outsider, 'eorb_act_on_step', 41 ) );
		$this->assertInstanceOf( TeamRepository::class, Plugin::instance()->container()->get( TeamMembership::class ) );
	}

	/**
	 * Deleting a team in use needs a replacement.
	 *
	 * @covers TC-SET-016f
	 */
	public function test_deleting_a_team_in_use_needs_a_replacement(): void {
		global $wpdb;

		$team                      = $this->create_legal();
		[ $step_id, $step_run_id ] = $this->assign_team_to_a_step( $team['id'] );

		$refused = $this->call( 'DELETE', '/teams/' . $team['id'] );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'eorb_team_in_use', $refused->get_data()['code'] );
		$used_by = $refused->get_data()['data']['used_by'];
		$this->assertSame( 1, $used_by['open_steps'] );
		$this->assertSame( 'Legal review', $used_by['workflows'][0]['step'] );
		$this->assertNotNull( Plugin::instance()->container()->get( TeamRepository::class )->find( $team['id'] ) );

		$detail = $this->call( 'GET', '/teams/' . $team['id'] );
		$this->assertSame( $used_by, $detail->get_data()['used_by'] );

		$this->assertSame(
			400,
			$this->call(
				'DELETE',
				'/teams/' . $team['id'],
				array(
					'replacement' => array(
						'type'  => 'team',
						'value' => $team['id'],
					),
				)
			)->get_status(),
			'a team can\'t replace itself'
		);

		$fired   = did_action( 'eorb_team_deleted' );
		$deleted = $this->call(
			'DELETE',
			'/teams/' . $team['id'],
			array(
				'replacement' => array(
					'type'  => 'user',
					'value' => $this->approver,
				),
			)
		);

		$this->assertSame( 200, $deleted->get_status(), (string) wp_json_encode( $deleted->get_data() ) );
		$this->assertSame(
			array(
				'deleted'          => true,
				'reassigned_steps' => 2,
			),
			$deleted->get_data()
		);
		$this->assertSame( $fired + 1, did_action( 'eorb_team_deleted' ) );

		$run = $wpdb->get_row( $wpdb->prepare( 'SELECT assignee_id, assignee_team_id FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_step_runs', $step_run_id ), ARRAY_A );
		$this->assertSame( (string) $this->approver, $run['assignee_id'] );
		$this->assertNull( $run['assignee_team_id'] );

		$assignees = $wpdb->get_var( $wpdb->prepare( 'SELECT assignees FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_steps', $step_id ) );
		$this->assertSame(
			array(
				array(
					'type'  => 'user',
					'value' => $this->approver,
				),
			),
			json_decode( (string) $assignees, true )
		);

		$this->assertNotNull(
			$wpdb->get_var( $wpdb->prepare( 'SELECT deleted_at FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_teams', $team['id'] ) ),
			'soft-deleted'
		);
		$this->assertSame( 404, $this->call( 'GET', '/teams/' . $team['id'] )->get_status() );
		$this->assertContains( 'team.deleted', $this->actions( $team['id'] ) );
		$this->assertSame( array(), Plugin::instance()->container()->get( TeamRepository::class )->member_ids( $team['id'] ) );
	}

	public function test_a_team_not_in_use_is_deleted_without_a_replacement(): void {
		$team = $this->create_legal();

		$response = $this->call( 'DELETE', '/teams/' . $team['id'] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['reassigned_steps'] );
		$this->assertFalse( Plugin::instance()->container()->get( TeamRepository::class )->is_member( $this->approver, $team['id'] ) );

		// The name is free again; the deleted team keeps its slug.
		$again = $this->call( 'POST', '/teams', array( 'name' => 'Lumen Legal' ) );
		$this->assertSame( 201, $again->get_status() );
		$this->assertSame( 'lumen-legal-2', $again->get_data()['slug'] );
	}

	/**
	 * Editors cant write and authors read without emails.
	 *
	 * @covers TC-SET-016g
	 */
	public function test_editors_cant_write_and_authors_read_without_emails(): void {
		$this->create_legal();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$post = $this->call( 'POST', '/teams', array( 'name' => 'Editors' ) );
		$this->assertSame( 403, $post->get_status() );
		$this->assertSame( 'rest_forbidden', $post->get_data()['code'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$list = $this->call( 'GET', '/teams', array( 'include_members' => true ) );
		$this->assertSame( 200, $list->get_status() );
		$json = (string) wp_json_encode( $list->get_data() );
		$this->assertStringNotContainsString( '@example.org', $json );
		$this->assertStringNotContainsString( 'email', $json );
		$this->assertSame( array( 'id', 'name', 'avatar' ), array_keys( $list->get_data()[0]['members'][0] ) );
		$this->assertArrayNotHasKey( 'members', $this->call( 'GET', '/teams' )->get_data()[0] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/teams' )->get_status() );
	}

	/**
	 * Removing a member is logged announced and takes their approval away.
	 *
	 * @covers TC-SET-016h
	 */
	public function test_removing_a_member_is_logged_announced_and_takes_their_approval_away(): void {
		$team        = $this->create_legal();
		$writer      = self::factory()->user->create( array( 'role' => 'author' ) );
		self::$tasks = array( 41 => self::task_at_team_step( 41, $writer, $team['id'] ) );

		$this->assertTrue( user_can( $this->legal, 'eorb_approve_task', 41 ) );

		$fired    = did_action( 'eorb_team_members_changed' );
		$response = $this->call( 'PUT', '/teams/' . $team['id'] . '/members', array( 'member_ids' => array( $this->approver ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['added'] );
		$this->assertSame( array( $this->legal ), $response->get_data()['removed'] );
		$this->assertSame( 1, $response->get_data()['member_count'] );
		$this->assertSame( $fired + 1, did_action( 'eorb_team_members_changed' ) );
		$this->assertSame( array( 'team.created', 'team.members_changed', 'team.members_changed' ), $this->actions( $team['id'] ) );

		$this->assertFalse( user_can( $this->legal, 'eorb_approve_task', 41 ) );
		$this->assertTrue( user_can( $this->approver, 'eorb_approve_task', 41 ) );
	}

	public function test_rename_keeps_the_slug_and_logs_the_change(): void {
		$team = $this->create_legal();
		$this->call( 'POST', '/teams', array( 'name' => 'Brand' ) );

		$renamed = $this->call( 'PATCH', '/teams/' . $team['id'], array( 'name' => 'Lumen Legal EMEA' ) );
		$this->assertSame( 200, $renamed->get_status() );
		$this->assertSame( 'Lumen Legal EMEA', $renamed->get_data()['name'] );
		$this->assertSame( 'lumen-legal', $renamed->get_data()['slug'] );
		$this->assertContains( 'team.updated', $this->actions( $team['id'] ) );

		$this->assertSame( 409, $this->call( 'PATCH', '/teams/' . $team['id'], array( 'name' => 'brand' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'PATCH', '/teams/999999', array( 'name' => 'Nope' ) )->get_status() );
	}

	/**
	 * The inventory rule for these routes before they join Plugin.php: signed out 401,
	 * subscriber 401 or 403, even without parameters.
	 *
	 * @covers TC-CORE-SEC-01
	 */
	public function test_teams_and_activity_routes_refuse_signed_out_users_and_subscribers(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$routes     = array(
			array( 'GET', '/activity' ),
			array( 'GET', '/teams' ),
			array( 'POST', '/teams' ),
			array( 'GET', '/teams/1' ),
			array( 'PATCH', '/teams/1' ),
			array( 'DELETE', '/teams/1' ),
			array( 'PUT', '/teams/1/members' ),
		);

		foreach ( $routes as [ $method, $path ] ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_get_server()->dispatch( new \WP_REST_Request( $method, '/editorialorbit/v1' . $path ) )->get_status(), "signed out: $method $path" );

			wp_set_current_user( $subscriber );
			$this->assertSame( 403, rest_get_server()->dispatch( new \WP_REST_Request( $method, '/editorialorbit/v1' . $path ) )->get_status(), "subscriber: $method $path" );
		}
	}

	public function test_a_deleted_user_leaves_their_teams(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$team = $this->create_legal();

		wp_delete_user( $this->legal );

		$this->assertSame( array( $this->approver ), Plugin::instance()->container()->get( TeamRepository::class )->member_ids( $team['id'] ) );
	}

	/**
	 * A task whose current step is an approval step assigned to the team.
	 *
	 * @param int $id      Task ID.
	 * @param int $writer  Creator.
	 * @param int $team_id Team ID.
	 */
	private static function task_at_team_step( int $id, int $writer, int $team_id ): TaskFacts {
		$step = new StepAssignment( null, $team_id, null, false, true );

		return new TaskFacts( $id, $writer, null, $writer, $step, array( $step ) );
	}

	/**
	 * An active workflow whose "Legal review" step is assigned to the team, and an active run
	 * whose step run is open and assigned to it.
	 *
	 * @param int $team_id Team ID.
	 * @return array{0: int, 1: int} Step ID and step run ID.
	 */
	private function assign_team_to_a_step( int $team_id ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflows',
			array(
				'name'       => 'Blog — 3 steps',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$workflow_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflow_versions',
			array(
				'workflow_id' => $workflow_id,
				'version'     => 1,
				'name'        => 'Blog — 3 steps',
				'created_at'  => $now,
			)
		);
		$version_id = (int) $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'eorb_workflows', array( 'current_version_id' => $version_id ), array( 'id' => $workflow_id ) );

		$wpdb->insert(
			$wpdb->prefix . 'eorb_steps',
			array(
				'workflow_version_id' => $version_id,
				'position'            => 1,
				'step_key'            => 'legal-review',
				'name'                => 'Legal review',
				'assignees'           => (string) wp_json_encode(
					array(
						array(
							'type'  => 'team',
							'value' => $team_id,
						),
					)
				),
				'is_approval'         => 1,
			)
		);
		$step_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'eorb_workflow_runs',
			array(
				'task_id'             => 41,
				'workflow_id'         => $workflow_id,
				'workflow_version_id' => $version_id,
				'status'              => 'active',
				'started_at'          => $now,
			)
		);
		$run_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'eorb_step_runs',
			array(
				'run_id'           => $run_id,
				'step_id'          => $step_id,
				'task_id'          => 41,
				'status'           => 'in_progress',
				'assignee_team_id' => $team_id,
			)
		);

		return array( $step_id, (int) $wpdb->insert_id );
	}
}
