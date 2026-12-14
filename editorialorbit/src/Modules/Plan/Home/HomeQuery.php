<?php
/**
 * The task lists behind Home (EO-PLAN-038, EO-PLAN-010): My work, My team's work, Watching
 * and Waiting for your approval; and the campaign titles of Recently viewed (EO-PLAN-039).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Home;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Core\Statuses\StatusRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for Home. Step-based rules read `eorb_workflow_runs` and `eorb_step_runs`
 * (data-model §3.7, §3.8) directly: a task's current step is the open step run
 * (`not_started` or `in_progress`) of its active run (`eorb_tasks.current_run_id`, run
 * `status = active`) whose `step_id` is the run's `current_step_id`. Until the Workflows
 * module writes runs, a task without an active run falls back to its own fields: the task
 * assignee stands in for the current step's assignee, and In review for a pending approval.
 * Once runs exist the same queries pick them up with no change here.
 *
 * Every fragment below is `array{0: string, 1: list<mixed>}`: SQL and its placeholder values
 * in order, so pieces compose without counting placeholders.
 *
 * @phpstan-type Audience array{user_id: int, roles: list<string>, team_ids: list<int>, team_user_ids: list<int>, can_approve: bool}
 * @phpstan-type Fragment array{0: string, 1: list<mixed>}
 */
class HomeQuery extends Repository {

	public const TABS = array( 'my_work', 'team', 'watching', 'approvals' );

	/**
	 * Step run statuses that count as open.
	 */
	private const OPEN_STEP = "('not_started','in_progress')";

	/**
	 * Task IDs of a tab, in Home order (rest-api.md `GET /home`). Archived tasks are left out;
	 * visibility (Plan rule 6) is checked by the caller.
	 *
	 * @param string $tab      `my_work`, `team`, `watching` or `approvals`.
	 * @param array  $who      Who is asking: user, roles, teams, team members, approver or not.
	 * @param string $week_end End of this week, UTC (`Y-m-d H:i:s`), for the order.
	 * @phpstan-param Audience $who
	 * @return list<int>
	 */
	public function task_ids( string $tab, array $who, string $week_end ): array {
		switch ( $tab ) {
			case 'my_work':
				return $this->run( $this->my_work( $who ), $this->due_order( $week_end ) );
			case 'team':
				$where = $this->team( $who );
				return null === $where ? array() : $this->run( $where, $this->due_order( $week_end ) );
			case 'watching':
				return $this->run( $this->watching( $who ), $this->due_order( $week_end ) );
			case 'approvals':
				if ( ! $who['can_approve'] ) {
					return array();
				}
				return $this->run( $this->approval( $who ), $this->oldest_first() );
		}

		return array();
	}

	/**
	 * Titles of live (not deleted) campaigns, by ID (Recently viewed, EO-PLAN-039).
	 *
	 * @param array<int, int> $ids Campaign IDs.
	 * @return array<int, string>
	 */
	public function campaign_titles( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from the list.
		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, title FROM %i WHERE deleted_at IS NULL AND id IN (' . self::placeholders( $ids, '%d' ) . ')', $this->table( 'campaigns' ), ...$ids ), ARRAY_A );

		$titles = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$titles[ (int) $row['id'] ] = (string) $row['title'];
		}

		return $titles;
	}

	/**
	 * My work (EO-PLAN-010): I'm the current step's assignee, the approver of a pending
	 * approval, or the author of a Draft (Needs changes included). Published tasks are done.
	 *
	 * @phpstan-param Audience $who
	 * @phpstan-return Fragment
	 * @param array $who Who is asking.
	 */
	private function my_work( array $who ): array {
		$user = $who['user_id'];

		// A step assigned to the task author ("type: author") is stored without an assignee.
		$author_step = array( '(sr.assignee_id IS NULL AND sr.assignee_team_id IS NULL AND sr.assignee_role IS NULL AND t.created_by = %d)', array( $user ) );

		$any = array(
			$this->open_step( self::any_of( array( $this->assigned_to( $who ), $author_step ) ), false ),
			self::all_of( array( $this->no_run(), array( 't.assignee_id = %d', array( $user ) ) ) ),
			array( "(t.status = 'draft' AND t.created_by = %d)", array( $user ) ),
		);
		if ( $who['can_approve'] ) {
			$any[] = $this->approval( $who );
		}

		return self::all_of( array( $this->live_and_open(), self::any_of( $any ) ) );
	}

	/**
	 * My team's work (EO-PLAN-038, R47b): the current step is assigned to a team I'm in, or
	 * to a person from `eorb_home_team_user_ids` (members of my teams, me left out). Null when
	 * I have no team.
	 *
	 * @phpstan-param Audience $who
	 * @phpstan-return Fragment|null
	 * @param array $who Who is asking.
	 */
	private function team( array $who ): ?array {
		if ( array() === $who['team_ids'] && array() === $who['team_user_ids'] ) {
			return null;
		}

		$step = array();
		$any  = array();
		if ( array() !== $who['team_ids'] ) {
			$step[] = array( 'sr.assignee_team_id IN (' . self::placeholders( $who['team_ids'], '%d' ) . ')', $who['team_ids'] );
		}
		if ( array() !== $who['team_user_ids'] ) {
			$in     = 'IN (' . self::placeholders( $who['team_user_ids'], '%d' ) . ')';
			$step[] = array( 'sr.assignee_id ' . $in, $who['team_user_ids'] );
			$any[]  = self::all_of( array( $this->no_run(), array( 't.assignee_id ' . $in, $who['team_user_ids'] ) ) );
		}
		$any[] = $this->open_step( self::any_of( $step ), false );

		return self::all_of( array( $this->live_and_open(), self::any_of( $any ) ) );
	}

	/**
	 * Watching (EO-PLAN-036): tasks I watch (`eorb_watchers`, `source <> 'off'`).
	 *
	 * @phpstan-param Audience $who
	 * @phpstan-return Fragment
	 * @param array $who Who is asking.
	 */
	private function watching( array $who ): array {
		return array(
			"t.archived_at IS NULL AND t.id IN (SELECT w.object_id FROM %i w WHERE w.object_type = 'task' AND w.user_id = %d AND w.source <> 'off')",
			array( $this->table( 'watchers' ), $who['user_id'] ),
		);
	}

	/**
	 * Waiting for your approval (R48): the current step is an approval step assigned to me;
	 * without a run, a task In review that I didn't create (no self-approval, WF rule 6).
	 *
	 * @phpstan-param Audience $who
	 * @phpstan-return Fragment
	 * @param array $who Who is asking.
	 */
	private function approval( array $who ): array {
		$fallback = self::all_of(
			array(
				$this->no_run(),
				array( 't.status = %s AND t.created_by <> %d', array( StatusRegistry::IN_REVIEW, $who['user_id'] ) ),
			)
		);

		return self::all_of(
			array(
				array( 't.archived_at IS NULL', array() ),
				self::any_of( array( $this->open_step( $this->assigned_to( $who ), true ), $fallback ) ),
			)
		);
	}

	/**
	 * Not archived and not published.
	 *
	 * @phpstan-return Fragment
	 */
	private function live_and_open(): array {
		return array( 't.archived_at IS NULL AND t.status <> %s', array( StatusRegistry::PUBLISHED ) );
	}

	/**
	 * `EXISTS` an open current step run of the task's active run matching a condition on `sr`.
	 *
	 * @phpstan-param Fragment $condition
	 * @phpstan-return Fragment
	 * @param array $condition Condition on `sr`.
	 * @param bool  $approval  Only approval steps (`eorb_steps.is_approval`).
	 */
	private function open_step( array $condition, bool $approval ): array {
		$sql    = 'EXISTS (SELECT 1 FROM %i sr INNER JOIN %i r ON r.id = sr.run_id AND r.current_step_id = sr.step_id';
		$values = array( $this->table( 'step_runs' ), $this->table( 'workflow_runs' ) );
		if ( $approval ) {
			$sql     .= ' INNER JOIN %i s ON s.id = sr.step_id AND s.is_approval = 1';
			$values[] = $this->table( 'steps' );
		}
		$sql .= " WHERE r.id = t.current_run_id AND r.status = 'active' AND sr.status IN " . self::OPEN_STEP . ' AND ' . $condition[0] . ')';

		return array( $sql, array_merge( $values, $condition[1] ) );
	}

	/**
	 * "The step run is assigned to me": as a person, through one of my teams, or a role I have.
	 *
	 * @phpstan-param Audience $who
	 * @phpstan-return Fragment
	 * @param array $who Who is asking.
	 */
	private function assigned_to( array $who ): array {
		$parts = array( array( 'sr.assignee_id = %d', array( $who['user_id'] ) ) );
		if ( array() !== $who['team_ids'] ) {
			$parts[] = array( 'sr.assignee_team_id IN (' . self::placeholders( $who['team_ids'], '%d' ) . ')', $who['team_ids'] );
		}
		if ( array() !== $who['roles'] ) {
			$parts[] = array( 'sr.assignee_role IN (' . self::placeholders( $who['roles'], '%s' ) . ')', $who['roles'] );
		}

		return self::any_of( $parts );
	}

	/**
	 * The task has no active run.
	 *
	 * @phpstan-return Fragment
	 */
	private function no_run(): array {
		return array(
			"NOT EXISTS (SELECT 1 FROM %i nr WHERE nr.id = t.current_run_id AND nr.status = 'active')",
			array( $this->table( 'workflow_runs' ) ),
		);
	}

	/**
	 * Home order: Overdue, Due this week, Later, No due date (EO-PLAN-010); Needs changes
	 * first inside each group (M1-T30); then by due date.
	 *
	 * @phpstan-return Fragment
	 * @param string $week_end End of this week, UTC.
	 */
	private function due_order( string $week_end ): array {
		return array(
			'CASE WHEN t.is_overdue = 1 OR t.due_at < %s THEN 0 WHEN t.due_at < %s THEN 1 WHEN t.due_at IS NOT NULL THEN 2 ELSE 3 END ASC, t.is_sent_back DESC, t.due_at ASC',
			array( $this->now(), $week_end ),
		);
	}

	/**
	 * Approvals order: the open step that started longest ago first (task update time without a run).
	 *
	 * @phpstan-return Fragment
	 */
	private function oldest_first(): array {
		return array(
			'COALESCE((SELECT MAX(so.started_at) FROM %i so WHERE so.run_id = t.current_run_id AND so.status IN ' . self::OPEN_STEP . '), t.updated_at) ASC',
			array( $this->table( 'step_runs' ) ),
		);
	}

	/**
	 * Run an ID query.
	 *
	 * @phpstan-param Fragment $where
	 * @phpstan-param Fragment $order
	 * @param array $where WHERE fragment.
	 * @param array $order ORDER BY fragment.
	 * @return list<int>
	 */
	private function run( array $where, array $order ): array {
		$sql  = 'SELECT t.id FROM %i t WHERE ' . $where[0] . ' ORDER BY ' . $order[0] . ', t.id ASC';
		$args = array_merge( array( $this->table( 'tasks' ) ), $where[1], $order[1] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- every value is a placeholder.
		// @phpstan-ignore-next-line argument.type -- the SQL is built from literal parts; values are placeholders.
		$ids = $this->db->get_col( $this->db->prepare( $sql, ...$args ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * `(a OR b …)`.
	 *
	 * @phpstan-param list<Fragment> $parts
	 * @phpstan-return Fragment
	 * @param array $parts Fragments.
	 */
	private static function any_of( array $parts ): array {
		return self::join( $parts, ' OR ' );
	}

	/**
	 * `(a AND b …)`.
	 *
	 * @phpstan-param list<Fragment> $parts
	 * @phpstan-return Fragment
	 * @param array $parts Fragments.
	 */
	private static function all_of( array $parts ): array {
		return self::join( $parts, ' AND ' );
	}

	/**
	 * Join fragments.
	 *
	 * @phpstan-param list<Fragment> $parts
	 * @phpstan-return Fragment
	 * @param array  $parts Fragments.
	 * @param string $glue  ` OR ` or ` AND `.
	 */
	private static function join( array $parts, string $glue ): array {
		$sql    = array();
		$values = array();
		foreach ( $parts as $part ) {
			$sql[]  = $part[0];
			$values = array_merge( $values, $part[1] );
		}

		return array( '(' . implode( $glue, $sql ) . ')', $values );
	}

	/**
	 * `%d,%d,…` for a list.
	 *
	 * @param array<int, mixed> $values Values.
	 * @param string            $format `%d` or `%s`.
	 */
	private static function placeholders( array $values, string $format ): string {
		return implode( ',', array_fill( 0, count( $values ), $format ) );
	}
}
