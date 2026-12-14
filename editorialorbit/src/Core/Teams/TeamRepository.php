<?php
/**
 * Teams and their members (`eorb_teams`, `eorb_team_members`, R47b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Teams;

use EditorialOrbit\Core\Capabilities\Lookups\TeamMembership;
use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for teams, including where a team is used as a step assignee
 * (`eorb_step_runs.assignee_team_id`, `eorb_steps.assignees` / `reviewers` / `escalate_to`).
 * Also answers TeamMembership for `eorb_act_on_step` (capabilities.md §3).
 *
 * @phpstan-type Replacement array{type: string, value: int}
 * @phpstan-type Usage array{workflows: list<array{id: int, name: string, step: string}>, open_steps: int}
 */
class TeamRepository extends Repository implements TeamMembership {

	/**
	 * Step run statuses that count as open.
	 *
	 * @var list<string>
	 */
	private const OPEN_STEP_STATUSES = array( 'not_started', 'in_progress' );

	/**
	 * One team.
	 *
	 * @param int  $id           Team ID.
	 * @param bool $with_deleted Also return a soft-deleted team.
	 */
	public function find( int $id, bool $with_deleted = false ): ?Team {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'teams' ), $id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) || ( ! $with_deleted && null !== $row['deleted_at'] ) ) {
			return null;
		}

		return self::hydrate( $row, $this->member_ids( $id ) );
	}

	/**
	 * Live teams by name, optionally matching a search, with their member IDs.
	 *
	 * @param string $search   Text in the name ('' for all).
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Teams per page.
	 * @return list<Team>
	 */
	public function search( string $search, int $page, int $per_page ): array {
		$table  = $this->table( 'teams' );
		$offset = max( 0, ( $page - 1 ) * $per_page );

		if ( '' === $search ) {
			$sql = $this->db->prepare(
				'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY name ASC, id ASC LIMIT %d OFFSET %d',
				$table,
				$per_page,
				$offset
			);
		} else {
			$sql = $this->db->prepare(
				'SELECT * FROM %i WHERE deleted_at IS NULL AND name LIKE %s ORDER BY name ASC, id ASC LIMIT %d OFFSET %d',
				$table,
				'%' . $this->db->esc_like( $search ) . '%',
				$per_page,
				$offset
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $this->db->get_results( (string) $sql, ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$members = $this->members_of( array_map( static fn( array $row ): int => (int) $row['id'], $rows ) );

		$teams = array();
		foreach ( $rows as $row ) {
			$teams[] = self::hydrate( $row, $members[ (int) $row['id'] ] ?? array() );
		}

		return $teams;
	}

	/**
	 * How many live teams match a search.
	 *
	 * @param string $search Text in the name ('' for all).
	 */
	public function count( string $search ): int {
		$table = $this->table( 'teams' );

		if ( '' === $search ) {
			$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE deleted_at IS NULL', $table );
		} else {
			$sql = $this->db->prepare(
				'SELECT COUNT(*) FROM %i WHERE deleted_at IS NULL AND name LIKE %s',
				$table,
				'%' . $this->db->esc_like( $search ) . '%'
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) $this->db->get_var( (string) $sql );
	}

	/**
	 * Whether a live team other than `$except_id` has this name (case-insensitive).
	 *
	 * @param string $name      Name.
	 * @param int    $except_id Team to ignore (0 for none).
	 */
	public function name_taken( string $name, int $except_id = 0 ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uniqueness check before a write.
		$id = $this->db->get_var(
			$this->db->prepare(
				'SELECT id FROM %i WHERE deleted_at IS NULL AND LOWER(name) = LOWER(%s) AND id <> %d LIMIT 1',
				$this->table( 'teams' ),
				$name,
				$except_id
			)
		);

		return null !== $id;
	}

	/**
	 * Who holds a slug, deleted teams included (the unique key covers them too).
	 *
	 * @param string $slug Slug.
	 * @return array{id: int, deleted: bool}|null
	 */
	public function slug_owner( string $slug ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uniqueness check before a write.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT id, deleted_at FROM %i WHERE slug = %s', $this->table( 'teams' ), $slug ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'      => (int) $row['id'],
			'deleted' => null !== $row['deleted_at'],
		);
	}

	/**
	 * Add a team.
	 *
	 * @param string $name        Name.
	 * @param string $slug        Free slug.
	 * @param string $description Description.
	 * @param int    $created_by  User ID.
	 * @return int Team ID.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( string $name, string $slug, string $description, int $created_by ): int {
		$now = $this->now();

		return $this->insert_row(
			'teams',
			array(
				'name'        => $name,
				'slug'        => $slug,
				'description' => $description,
				'created_by'  => $created_by,
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Change the name and/or description. The slug never changes.
	 *
	 * @param int                   $id     Team ID.
	 * @param array<string, string> $fields `name` and/or `description`.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $fields ): void {
		$data = array_intersect_key( $fields, array_flip( array( 'name', 'description' ) ) );

		$data['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$result = $this->db->update( $this->table( 'teams' ), $data, array( 'id' => $id ), null, array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Team update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Soft-delete a team and remove its member rows (data-model.md §3.42).
	 *
	 * @param int $id Team ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function soft_delete( int $id ): void {
		$now = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$result = $this->db->update(
			$this->table( 'teams' ),
			array(
				'deleted_at' => $now,
				'updated_at' => $now,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Team delete failed: ' . $this->db->last_error ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- member rows of one team.
		$this->db->delete( $this->table( 'team_members' ), array( 'team_id' => $id ), array( '%d' ) );
	}

	/**
	 * A team's member IDs, ascending.
	 *
	 * @param int $team_id Team ID.
	 * @return list<int>
	 */
	public function member_ids( int $team_id ): array {
		return $this->members_of( array( $team_id ) )[ $team_id ] ?? array();
	}

	/**
	 * Add members (existing ones are left as they are).
	 *
	 * @param int   $team_id  Team ID.
	 * @param int[] $user_ids Users.
	 * @param int   $added_by Who added them.
	 * @throws DatabaseException When an insert fails.
	 */
	public function add_members( int $team_id, array $user_ids, int $added_by ): void {
		$now = $this->now();

		foreach ( $user_ids as $user_id ) {
			$this->insert_row(
				'team_members',
				array(
					'team_id'  => $team_id,
					'user_id'  => $user_id,
					'added_by' => $added_by,
					'added_at' => $now,
				),
				array( '%d', '%d', '%d', '%s' )
			);
		}
	}

	/**
	 * Remove members.
	 *
	 * @param int   $team_id  Team ID.
	 * @param int[] $user_ids Users.
	 */
	public function remove_members( int $team_id, array $user_ids ): void {
		foreach ( $user_ids as $user_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one member row.
			$this->db->delete(
				$this->table( 'team_members' ),
				array(
					'team_id' => $team_id,
					'user_id' => $user_id,
				),
				array( '%d', '%d' )
			);
		}
	}

	/**
	 * The live teams a user belongs to.
	 *
	 * @param int $user_id User ID.
	 * @return list<int>
	 */
	public function team_ids_for_user( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- membership must be current.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT m.team_id FROM %i m INNER JOIN %i t ON t.id = m.team_id WHERE m.user_id = %d AND t.deleted_at IS NULL ORDER BY m.team_id',
				$this->table( 'team_members' ),
				$this->table( 'teams' ),
				$user_id
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Whether the user belongs to the live team (TeamMembership, `eorb_act_on_step`).
	 *
	 * @param int $user_id User ID.
	 * @param int $team_id Team ID.
	 */
	public function is_member( int $user_id, int $team_id ): bool {
		if ( $user_id <= 0 || $team_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- permission checks must see removals at once.
		$found = $this->db->get_var(
			$this->db->prepare(
				'SELECT 1 FROM %i m INNER JOIN %i t ON t.id = m.team_id WHERE m.user_id = %d AND m.team_id = %d AND t.deleted_at IS NULL',
				$this->table( 'team_members' ),
				$this->table( 'teams' ),
				$user_id,
				$team_id
			)
		);

		return null !== $found;
	}

	/**
	 * Where a team is a step assignee: steps of the current version of active workflows
	 * (assignee, reviewer or escalation), and open step runs of active runs.
	 *
	 * @param int $team_id Team ID.
	 * @return Usage
	 */
	public function usage( int $team_id ): array {
		$workflows = array();
		foreach ( $this->workflow_steps_with_teams() as $step ) {
			if ( self::replace_team( $step, $team_id, null ) !== $step ) {
				$workflows[] = array(
					'id'   => $step['workflow_id'],
					'name' => $step['workflow_name'],
					'step' => $step['name'],
				);
			}
		}

		return array(
			'workflows'  => $workflows,
			'open_steps' => $this->count_open_steps( $team_id ),
		);
	}

	/**
	 * Move a team's step assignments to a person or another team.
	 *
	 * @param int   $team_id     Team being deleted.
	 * @param array $replacement `{type: user|team, value: int}`.
	 * @phpstan-param Replacement $replacement
	 * @return int Steps reassigned: workflow steps plus open step runs.
	 * @throws DatabaseException When an update fails.
	 */
	public function reassign( int $team_id, array $replacement ): int {
		$count = 0;

		foreach ( $this->workflow_steps_with_teams() as $step ) {
			$changed = self::replace_team( $step, $team_id, $replacement );
			if ( $changed === $step ) {
				continue;
			}

			$data = array();
			foreach ( array( 'assignees', 'reviewers', 'escalate_to' ) as $column ) {
				if ( $changed[ $column ] !== $step[ $column ] ) {
					$data[ $column ] = Json::encode( $changed[ $column ] );
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
			$result = $this->db->update( $this->table( 'steps' ), $data, array( 'id' => $step['id'] ), null, array( '%d' ) );
			if ( false === $result ) {
				throw new DatabaseException( esc_html( 'Step reassignment failed: ' . $this->db->last_error ) );
			}
			++$count;
		}

		$statuses = "'" . implode( "','", self::OPEN_STEP_STATUSES ) . "'";

		if ( 'team' === $replacement['type'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $statuses is a constant list.
			$result = $this->db->query(
				(string) $this->db->prepare(
					"UPDATE %i sr INNER JOIN %i r ON r.id = sr.run_id SET sr.assignee_team_id = %d WHERE sr.assignee_team_id = %d AND r.status = 'active' AND sr.status IN ($statuses)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$this->table( 'step_runs' ),
					$this->table( 'workflow_runs' ),
					$replacement['value'],
					$team_id
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $statuses is a constant list.
			$result = $this->db->query(
				(string) $this->db->prepare(
					"UPDATE %i sr INNER JOIN %i r ON r.id = sr.run_id SET sr.assignee_id = %d, sr.assignee_team_id = NULL WHERE sr.assignee_team_id = %d AND r.status = 'active' AND sr.status IN ($statuses)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$this->table( 'step_runs' ),
					$this->table( 'workflow_runs' ),
					$replacement['value'],
					$team_id
				)
			);
		}

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Step run reassignment failed: ' . $this->db->last_error ) );
		}

		return $count + (int) $result;
	}

	/**
	 * Remove a deleted user from every team.
	 *
	 * @param int $user_id User ID.
	 * @return list<int> Teams the user was in.
	 */
	public function remove_user( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- membership must be current.
		$team_ids = $this->db->get_col(
			$this->db->prepare( 'SELECT team_id FROM %i WHERE user_id = %d', $this->table( 'team_members' ), $user_id )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the user's member rows.
		$this->db->delete( $this->table( 'team_members' ), array( 'user_id' => $user_id ), array( '%d' ) );

		return array_values( array_map( 'intval', $team_ids ) );
	}

	/**
	 * Replace `{type: team, value: $team_id}` in a step's assignee lists.
	 *
	 * With `$replacement` null, matching entries are removed instead; the result then differs
	 * from the input exactly when the team is used. Values are compared as integers.
	 *
	 * @param array      $step        Step with decoded `assignees`, `reviewers`, `escalate_to`.
	 * @param int        $team_id     Team ID.
	 * @param array|null $replacement `{type, value}` or null.
	 * @phpstan-param array{id: int, name: string, workflow_id: int, workflow_name: string, assignees: array<mixed>|null, reviewers: array<mixed>|null, escalate_to: array<mixed>|null} $step
	 * @phpstan-param Replacement|null $replacement
	 * @phpstan-return array{id: int, name: string, workflow_id: int, workflow_name: string, assignees: array<mixed>|null, reviewers: array<mixed>|null, escalate_to: array<mixed>|null}
	 */
	public static function replace_team( array $step, int $team_id, ?array $replacement ): array {
		$is_team = static fn( $entry ): bool => is_array( $entry )
			&& 'team' === ( $entry['type'] ?? null )
			&& is_numeric( $entry['value'] ?? null )
			&& (int) $entry['value'] === $team_id;

		$swap_list = static function ( ?array $entries ) use ( $is_team, $replacement ): ?array {
			if ( null === $entries ) {
				return null;
			}
			$out = array();
			foreach ( $entries as $entry ) {
				if ( $is_team( $entry ) ) {
					if ( null !== $replacement && ! in_array( $replacement, $out, true ) ) {
						$out[] = $replacement;
					}
					continue;
				}
				$out[] = $entry;
			}

			return $out === $entries ? $entries : $out;
		};

		$step['assignees']   = $swap_list( $step['assignees'] );
		$step['escalate_to'] = $swap_list( $step['escalate_to'] );

		if ( null !== $step['reviewers'] ) {
			$reviewers = $step['reviewers'];
			foreach ( $reviewers as $index => $reviewer ) {
				if ( is_array( $reviewer ) && $is_team( $reviewer['assignee'] ?? null ) ) {
					$reviewers[ $index ]['assignee'] = $replacement;
				}
			}
			$step['reviewers'] = $reviewers;
		}

		return $step;
	}

	/**
	 * Steps of the current version of every active workflow that mention any team.
	 *
	 * @return list<array{id: int, name: string, workflow_id: int, workflow_name: string, assignees: array<mixed>|null, reviewers: array<mixed>|null, escalate_to: array<mixed>|null}>
	 */
	private function workflow_steps_with_teams(): array {
		$like = '%' . $this->db->esc_like( '"team"' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- usage must be current before a delete.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT s.id, s.name, s.assignees, s.reviewers, s.escalate_to, w.id AS workflow_id, w.name AS workflow_name
				FROM %i s INNER JOIN %i w ON w.current_version_id = s.workflow_version_id
				WHERE w.deleted_at IS NULL AND w.is_active = 1
				AND ( s.assignees LIKE %s OR s.reviewers LIKE %s OR s.escalate_to LIKE %s )
				ORDER BY w.name ASC, s.position ASC',
				$this->table( 'steps' ),
				$this->table( 'workflows' ),
				$like,
				$like,
				$like
			),
			ARRAY_A
		);

		$list = static function ( $json ): ?array {
			$value = Json::decode_or( is_string( $json ) ? $json : null, null );

			return is_array( $value ) ? $value : null;
		};

		$steps = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$steps[] = array(
				'id'            => (int) $row['id'],
				'name'          => (string) $row['name'],
				'workflow_id'   => (int) $row['workflow_id'],
				'workflow_name' => (string) $row['workflow_name'],
				'assignees'     => $list( $row['assignees'] ),
				'reviewers'     => $list( $row['reviewers'] ),
				'escalate_to'   => $list( $row['escalate_to'] ),
			);
		}

		return $steps;
	}

	/**
	 * Open step runs of active runs assigned to the team.
	 *
	 * @param int $team_id Team ID.
	 */
	private function count_open_steps( int $team_id ): int {
		$statuses = "'" . implode( "','", self::OPEN_STEP_STATUSES ) . "'";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- usage must be current before a delete.
		return (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM %i sr INNER JOIN %i r ON r.id = sr.run_id WHERE sr.assignee_team_id = %d AND r.status = 'active' AND sr.status IN ($statuses)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $statuses is a constant list.
				$this->table( 'step_runs' ),
				$this->table( 'workflow_runs' ),
				$team_id
			)
		);
	}

	/**
	 * Member IDs for several teams in one query.
	 *
	 * @param int[] $team_ids Team IDs.
	 * @return array<int, list<int>>
	 */
	private function members_of( array $team_ids ): array {
		$team_ids = array_values( array_unique( array_filter( array_map( 'intval', $team_ids ) ) ) );
		if ( array() === $team_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $team_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- membership must be current.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT team_id, user_id FROM %i WHERE team_id IN ($placeholders) ORDER BY team_id, user_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
				$this->table( 'team_members' ),
				...$team_ids
			),
			ARRAY_A
		);

		$members = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$members[ (int) $row['team_id'] ][] = (int) $row['user_id'];
		}

		return $members;
	}

	/**
	 * Build a Team from a row.
	 *
	 * @param array<string, mixed> $row        Row.
	 * @param int[]                $member_ids Member IDs.
	 */
	private static function hydrate( array $row, array $member_ids ): Team {
		return new Team(
			(int) $row['id'],
			(string) $row['name'],
			(string) $row['slug'],
			(string) ( $row['description'] ?? '' ),
			(int) $row['created_by'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
			null === $row['deleted_at'] ? null : (string) $row['deleted_at'],
			$member_ids
		);
	}
}
