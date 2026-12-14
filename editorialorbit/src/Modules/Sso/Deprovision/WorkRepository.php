<?php
/**
 * Reads a person's open work for hand-over (EO-SSO-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Deprovision;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads only; changes go through TaskRepository, StepRunRepository and CampaignRepository.
 * Open task = not archived and not published. Current step = a not-started or in-progress step
 * run of an active run.
 */
class WorkRepository extends Repository {

	/**
	 * Open tasks assigned to a user.
	 *
	 * @param int $user_id User.
	 * @return list<array{id: int, title: string, campaign_id: int}>
	 */
	public function open_tasks( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; must be current.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id, title, campaign_id FROM %i WHERE assignee_id = %d AND archived_at IS NULL AND status <> 'published' ORDER BY id", $this->table( 'tasks' ), $user_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'title'       => (string) $row['title'],
				'campaign_id' => (int) $row['campaign_id'],
			);
		}

		return $out;
	}

	/**
	 * Current step runs assigned to a user.
	 *
	 * @param int $user_id User.
	 * @return list<array{id: int, task_id: int, step_id: int, assignee_team_id: int}>
	 */
	public function open_step_runs( int $user_id ): array {
		$statuses = "'" . implode( "','", StepRunRepository::OPEN ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; $statuses is a constant list.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT sr.id, sr.task_id, sr.step_id, sr.assignee_team_id FROM %i sr INNER JOIN %i r ON r.id = sr.run_id WHERE sr.assignee_id = %d AND r.status = 'active' AND sr.status IN ($statuses) ORDER BY sr.id", $this->table( 'step_runs' ), $this->table( 'workflow_runs' ), $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'               => (int) $row['id'],
				'task_id'          => (int) $row['task_id'],
				'step_id'          => (int) $row['step_id'],
				'assignee_team_id' => (int) $row['assignee_team_id'],
			);
		}

		return $out;
	}

	/**
	 * The team of a task's current step: the step run's team, else the first team in the
	 * step's assignees. 0 when none.
	 *
	 * @param int $task_id Task.
	 */
	public function current_step_team( int $task_id ): int {
		$statuses = "'" . implode( "','", StepRunRepository::OPEN ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; $statuses is a constant list.
		$row = $this->db->get_row( $this->db->prepare( "SELECT sr.assignee_team_id, s.assignees FROM %i sr INNER JOIN %i r ON r.id = sr.run_id LEFT JOIN %i s ON s.id = sr.step_id WHERE sr.task_id = %d AND r.status = 'active' AND sr.status IN ($statuses) ORDER BY sr.id DESC LIMIT 1", $this->table( 'step_runs' ), $this->table( 'workflow_runs' ), $this->table( 'steps' ), $task_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $row ) ) {
			return 0;
		}
		if ( (int) $row['assignee_team_id'] > 0 ) {
			return (int) $row['assignee_team_id'];
		}
		$assignees = is_string( $row['assignees'] ) ? json_decode( $row['assignees'], true ) : null;
		foreach ( is_array( $assignees ) ? $assignees : array() as $assignee ) {
			if ( is_array( $assignee ) && 'team' === ( $assignee['type'] ?? '' ) && (int) ( $assignee['value'] ?? 0 ) > 0 ) {
				return (int) $assignee['value'];
			}
		}

		return 0;
	}

	/**
	 * Live campaigns a user owns.
	 *
	 * @param int $user_id User.
	 * @return list<int>
	 */
	public function owned_campaigns( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE owner_id = %d AND deleted_at IS NULL ORDER BY id', $this->table( 'campaigns' ), $user_id ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * A campaign's owner, or 0.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function campaign_owner( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT owner_id FROM %i WHERE id = %d AND deleted_at IS NULL', $this->table( 'campaigns' ), $campaign_id ) );
	}

	/**
	 * Count of open tasks and current steps (for the deactivate response).
	 *
	 * @param int $user_id User.
	 */
	public function count_open( int $user_id ): int {
		$tasks = array_column( $this->open_tasks( $user_id ), 'id' );
		$steps = array_column( $this->open_step_runs( $user_id ), 'task_id' );

		return count( array_unique( array_merge( $tasks, $steps ) ) );
	}
}
