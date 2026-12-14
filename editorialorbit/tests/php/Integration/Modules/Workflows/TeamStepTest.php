<?php
/**
 * Steps assigned to a team (M1-T61): the step run records the team and its members are
 * notified when the step starts.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Teams\TeamService;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Plugin;

/**
 * EO-SET-016 (team assignee, "assigned" on step start), EO-WF-021.
 */
final class TeamStepTest extends WorkflowsTestCase {

	/**
	 * Notified user IDs for an event on a task.
	 *
	 * @param string $event   Event key.
	 * @param int    $task_id Task.
	 * @return list<int>
	 */
	private function notified( string $event, int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE event_type = %s AND task_id = %d ORDER BY user_id', $wpdb->prefix . 'eorb_notifications', $event, $task_id ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * `assignee_team_id` of the task's step runs, by step key.
	 *
	 * @param int $task_id Task.
	 * @return array<string, int|null>
	 */
	private function team_columns( int $task_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.step_key, sr.assignee_team_id FROM %i sr INNER JOIN %i s ON s.id = sr.step_id WHERE sr.task_id = %d ORDER BY sr.id',
				$wpdb->prefix . 'eorb_step_runs',
				$wpdb->prefix . 'eorb_steps',
				$task_id
			)
		);

		$columns = array();
		foreach ( $rows as $row ) {
			$columns[ (string) $row->step_key ] = null === $row->assignee_team_id ? null : (int) $row->assignee_team_id;
		}

		return $columns;
	}

	/**
	 * Assign both steps of the default workflow to the team only.
	 *
	 * @param int $team_id Team.
	 */
	private function assign_steps_to( int $team_id ): void {
		$repo        = Plugin::instance()->container()->get( WorkflowRepository::class );
		$workflow_id = $this->workflows()->default_workflow_id();
		$workflow    = $repo->find( $workflow_id );
		$this->assertNotNull( $workflow );

		$steps = array_map( static fn( $step ): array => $step->to_definition(), $repo->steps( (int) $workflow->current_version_id ) );
		foreach ( array_keys( $steps ) as $index ) {
			$steps[ $index ]['assignees'] = array(
				array(
					'type'  => 'team',
					'value' => $team_id,
				),
			);
		}
		$this->workflows()->publish_version( $workflow_id, $steps );
	}

	/**
	 * A team step: `eorb_step_runs.assignee_team_id` is set; every member gets `assigned`
	 * when a working step starts; on an approval step only members who can approve are told.
	 *
	 * @covers TC-SET-016d
	 */
	public function test_team_members_are_notified_when_the_step_starts(): void {
		$approver = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );
		$legal    = self::factory()->user->create( array( 'role' => 'author' ) );
		$outsider = self::factory()->user->create( array( 'role' => 'eorb_approver' ) );

		$this->sign_in( 'administrator' );
		$team = Plugin::instance()->container()->get( TeamService::class )->create( 'Lumen Legal', '', array( $approver, $legal ) );
		$this->assign_steps_to( $team->id );

		$this->sign_in( 'author' );
		$id = $this->make_task();

		$this->assertSame(
			array(
				'draft'    => $team->id,
				'approval' => $team->id,
			),
			$this->team_columns( $id )
		);
		$expected = array( $approver, $legal );
		sort( $expected );
		$this->assertSame( $expected, $this->notified( 'assigned', $id ), 'Every member is told the first step started.' );
		$this->assertNotContains( $outsider, $this->notified( 'assigned', $id ) );

		// Either member can act on the team's step; someone outside it can't.
		wp_set_current_user( $legal );
		$this->assertTrue( current_user_can( 'eorb_act_on_step', $id ) );
		wp_set_current_user( $outsider );
		$this->assertFalse( current_user_can( 'eorb_act_on_step', $id ) );

		wp_set_current_user( $legal );
		$this->workflows()->submit( $this->task( $id ) );

		$this->assertSame( array( $approver ), $this->notified( 'submitted_for_review', $id ), 'Approval step: only members who can approve.' );
	}
}
