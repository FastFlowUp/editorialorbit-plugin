<?php
/**
 * Meta capabilities against real users, roles and posts, with fake task, campaign and team lookups.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Capabilities;

use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignFacts;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\StepAssignment;
use EditorialOrbit\Core\Capabilities\Lookups\TaskFacts;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use WP_UnitTestCase;

/**
 * The capabilities.md §3 rules for the six meta capabilities of M1-T09.
 */
final class MetaCapsTest extends WP_UnitTestCase {

	/**
	 * Tasks by ID.
	 *
	 * @var array<int, TaskFacts>
	 */
	private array $tasks = array();

	/**
	 * Campaigns by ID.
	 *
	 * @var array<int, CampaignFacts>
	 */
	private array $campaigns = array();

	/**
	 * Team ID => member user IDs.
	 *
	 * @var array<int, list<int>>
	 */
	private array $teams = array();

	/**
	 * The filter callback added for this test.
	 *
	 * @var callable
	 */
	private $filter;

	public function set_up(): void {
		parent::set_up();
		( new RoleInstaller( new Capabilities() ) )->install();

		$test         = $this;
		$meta         = new MetaCaps(
			new class( $test ) implements TaskLookup {
				public function __construct( private MetaCapsTest $test ) {}
				public function find( int $id ): ?TaskFacts {
					return $this->test->task( $id );
				}
			},
			new class( $test ) implements CampaignLookup {
				public function __construct( private MetaCapsTest $test ) {}
				public function find( int $id ): ?CampaignFacts {
					return $this->test->campaign( $id );
				}
			},
			new class( $test ) implements TeamMembership {
				public function __construct( private MetaCapsTest $test ) {}
				public function is_member( int $user_id, int $team_id ): bool {
					return $this->test->in_team( $user_id, $team_id );
				}
			}
		);
		$this->filter = static fn( $caps, $cap, $user_id, $args ) => $meta->map( (array) $caps, (string) $cap, (int) $user_id, (array) $args );
		add_filter( 'map_meta_cap', $this->filter, 20, 4 );
	}

	public function tear_down(): void {
		remove_filter( 'map_meta_cap', $this->filter, 20 );
		parent::tear_down();
		wp_roles()->for_site();
	}

	public function task( int $id ): ?TaskFacts {
		return $this->tasks[ $id ] ?? null;
	}

	public function campaign( int $id ): ?CampaignFacts {
		return $this->campaigns[ $id ] ?? null;
	}

	public function in_team( int $user_id, int $team_id ): bool {
		return in_array( $user_id, $this->teams[ $team_id ] ?? array(), true );
	}

	/**
	 * Plan rule 6: a Contributor can't see another author's task they aren't on.
	 * Meta-capability part of TC-PLAN-001f (the route part lands with GET /tasks).
	 */
	public function test_view_task(): void {
		$contrib  = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$author_b = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$draft    = self::factory()->post->create(
			array(
				'post_author' => $author_b,
				'post_status' => 'draft',
			)
		);

		$this->tasks[1] = new TaskFacts( 1, $author_b, $draft );
		$this->assertFalse( user_can( $contrib, 'eorb_view_task', 1 ) );
		$this->assertTrue( user_can( $author_b, 'eorb_view_task', 1 ), 'reads own post' );
		$this->assertTrue( user_can( $editor, 'eorb_view_task', 1 ), 'eorb_edit_all_tasks' );

		$this->tasks[2] = new TaskFacts( 2, $author_b, $draft, $contrib );
		$this->assertTrue( user_can( $contrib, 'eorb_view_task', 2 ), 'task assignee' );

		$this->tasks[3] = new TaskFacts( 3, $author_b, $draft, null, null, array( new StepAssignment( $contrib ) ) );
		$this->assertTrue( user_can( $contrib, 'eorb_view_task', 3 ), 'step assignee in the current run' );

		$this->assertFalse( user_can( $editor, 'eorb_view_task', 99 ), 'unknown task' );
		$this->assertFalse( user_can( $editor, 'eorb_view_task' ), 'no object ID' );

		$subscriber     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->tasks[4] = new TaskFacts( 4, $subscriber );
		$this->assertFalse( user_can( $subscriber, 'eorb_view_task', 4 ), 'still needs eorb_view_plan' );
	}

	/**
	 * Linked post: edit_post; no post: creator or assignee; or eorb_edit_all_tasks.
	 * Meta-capability part of TC-PLAN-003j (the route part lands with PATCH /tasks).
	 */
	public function test_edit_task(): void {
		$contrib = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$post    = self::factory()->post->create( array( 'post_author' => $author ) );

		$this->tasks[1] = new TaskFacts( 1, $author, $post, $contrib );
		$this->assertFalse( user_can( $contrib, 'eorb_edit_task', 1 ), 'assignee of a task whose published post they cannot edit' );
		$this->assertTrue( user_can( $author, 'eorb_edit_task', 1 ) );
		$this->assertTrue( user_can( $editor, 'eorb_edit_task', 1 ) );

		$this->tasks[2] = new TaskFacts( 2, $author, null, $contrib );
		$this->assertTrue( user_can( $contrib, 'eorb_edit_task', 2 ), 'no post: assignee' );
		$this->assertTrue( user_can( $author, 'eorb_edit_task', 2 ), 'no post: creator' );
	}

	/**
	 * Current step assignee: user, team member, role holder, or the task author; approval steps need eorb_approve.
	 * Meta-capability part of TC-SET-016d (team steps).
	 */
	public function test_act_on_step(): void {
		$author         = self::factory()->user->create( array( 'role' => 'author' ) );
		$approver       = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$legal          = self::factory()->user->create( array( 'role' => 'author' ) );
		$outsider       = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor         = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->teams[3] = array( $approver, $legal );

		$this->tasks[1] = new TaskFacts( 1, $author, null, null, new StepAssignment( null, 3 ) );
		$this->assertTrue( user_can( $approver, 'eorb_act_on_step', 1 ), 'team member' );
		$this->assertTrue( user_can( $legal, 'eorb_act_on_step', 1 ), 'team member' );
		$this->assertFalse( user_can( $outsider, 'eorb_act_on_step', 1 ) );
		$this->assertTrue( user_can( $editor, 'eorb_act_on_step', 1 ), 'eorb_edit_all_tasks' );

		$this->tasks[2] = new TaskFacts( 2, $author, null, null, new StepAssignment( null, 3, null, false, true ) );
		$this->assertTrue( user_can( $approver, 'eorb_act_on_step', 2 ) );
		$this->assertFalse( user_can( $legal, 'eorb_act_on_step', 2 ), 'team membership never grants eorb_approve' );

		$this->tasks[3] = new TaskFacts( 3, $author, null, null, new StepAssignment( null, null, null, true ) );
		$this->assertTrue( user_can( $author, 'eorb_act_on_step', 3 ), 'task author step' );
		$this->assertFalse( user_can( $outsider, 'eorb_act_on_step', 3 ) );

		$this->tasks[4] = new TaskFacts( 4, $author, null, null, new StepAssignment( null, null, 'eorb_approver', false, true ) );
		$this->assertTrue( user_can( $approver, 'eorb_act_on_step', 4 ), 'Approver role step' );
		$this->assertFalse( user_can( $outsider, 'eorb_act_on_step', 4 ) );

		$this->tasks[5] = new TaskFacts( 5, $author );
		$this->assertFalse( user_can( $author, 'eorb_act_on_step', 5 ), 'no current step' );
	}

	/**
	 * Assigned approver of the current approval step; never one's own work unless manage_options.
	 */
	public function test_approve_task(): void {
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other    = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$post     = self::factory()->post->create( array( 'post_author' => $author ) );

		$this->tasks[1] = new TaskFacts( 1, $author, $post, null, new StepAssignment( $approver, null, null, false, true ) );
		$this->assertTrue( user_can( $approver, 'eorb_approve_task', 1 ) );
		$this->assertFalse( user_can( $other, 'eorb_approve_task', 1 ), 'not assigned' );
		$this->assertTrue( user_can( $admin, 'eorb_approve_task', 1 ), 'R90: administrators approve any approval step' );

		$this->tasks[2] = new TaskFacts( 2, $approver, null, null, new StepAssignment( $approver, null, null, false, true ) );
		$this->assertFalse( user_can( $approver, 'eorb_approve_task', 2 ), 'own task' );

		$own_post       = self::factory()->post->create( array( 'post_author' => $approver ) );
		$this->tasks[3] = new TaskFacts( 3, $author, $own_post, null, new StepAssignment( $approver, null, null, false, true ) );
		$this->assertFalse( user_can( $approver, 'eorb_approve_task', 3 ), 'own post' );

		$this->tasks[4] = new TaskFacts( 4, $admin, null, null, new StepAssignment( $admin, null, null, false, true ) );
		$this->assertTrue( user_can( $admin, 'eorb_approve_task', 4 ), 'manage_options may self-approve (logged)' );

		$this->tasks[5] = new TaskFacts( 5, $author, null, null, new StepAssignment( $approver ) );
		$this->assertFalse( user_can( $approver, 'eorb_approve_task', 5 ), 'not an approval step' );
	}

	/**
	 * Members (users or roles), the owner, or eorb_manage_campaigns.
	 */
	public function test_view_campaign(): void {
		$owner   = self::factory()->user->create( array( 'role' => 'author' ) );
		$member  = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$by_role = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$other   = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->campaigns[5] = new CampaignFacts( 5, $owner, array( $member ), array( 'eorb_approver' ) );

		$this->assertTrue( user_can( $owner, 'eorb_view_campaign', 5 ) );
		$this->assertTrue( user_can( $member, 'eorb_view_campaign', 5 ) );
		$this->assertTrue( user_can( $by_role, 'eorb_view_campaign', 5 ) );
		$this->assertTrue( user_can( $editor, 'eorb_view_campaign', 5 ), 'eorb_manage_campaigns' );
		$this->assertFalse( user_can( $other, 'eorb_view_campaign', 5 ) );
		$this->assertFalse( user_can( $editor, 'eorb_view_campaign', 6 ), 'unknown campaign' );
	}

	/**
	 * The last step's assignee, or eorb_edit_all_tasks.
	 */
	public function test_reopen_run(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$last   = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->tasks[1] = new TaskFacts( 1, $author, null, null, null, array(), new StepAssignment( $last ) );

		$this->assertTrue( user_can( $last, 'eorb_reopen_run', 1 ) );
		$this->assertTrue( user_can( $editor, 'eorb_reopen_run', 1 ) );
		$this->assertFalse( user_can( $author, 'eorb_reopen_run', 1 ) );
	}
}
