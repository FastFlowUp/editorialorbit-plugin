<?php
/**
 * Workflows, their immutable versions and steps (`eorb_workflows`, `eorb_workflow_versions`, `eorb_steps`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Templates;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for workflow templates. Saving never edits a version: add_version() writes a
 * new version with its own step rows and moves the workflow's pointer (EO-WF-009, R79).
 */
class WorkflowRepository extends Repository {

	/**
	 * Steps read in this request, by version.
	 *
	 * @var array<int, list<Step>>
	 */
	private array $steps_cache = array();

	/**
	 * One workflow (deleted ones excluded).
	 *
	 * @param int $id Workflow ID.
	 */
	public function find( int $id ): ?Workflow {
		if ( $id <= 0 ) {
			return null;
		}

		// Kept only for a read-only request, until the next write (ReadMemo).
		return ReadMemo::remember(
			$this->table( 'workflows' ) . ':' . $id,
			function () use ( $id ): ?Workflow {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, must be current.
				$row = $this->db->get_row(
					$this->db->prepare( 'SELECT * FROM %i WHERE id = %d AND deleted_at IS NULL', $this->table( 'workflows' ), $id ),
					ARRAY_A
				);

				return is_array( $row ) ? Workflow::from_row( $row ) : null;
			}
		);
	}

	/**
	 * The built-in "Review and approve" workflow, if installed.
	 */
	public function find_builtin(): ?Workflow {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, must be current.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE is_builtin = 1 AND deleted_at IS NULL ORDER BY id ASC LIMIT 1', $this->table( 'workflows' ) ),
			ARRAY_A
		);

		return is_array( $row ) ? Workflow::from_row( $row ) : null;
	}

	/**
	 * The workflow flagged as default, if any.
	 */
	public function find_default(): ?Workflow {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, must be current.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE is_default = 1 AND is_active = 1 AND deleted_at IS NULL ORDER BY id ASC LIMIT 1', $this->table( 'workflows' ) ),
			ARRAY_A
		);

		return is_array( $row ) ? Workflow::from_row( $row ) : null;
	}

	/**
	 * Every workflow, by name.
	 *
	 * @param bool $active_only Only active ones.
	 * @return list<Workflow>
	 */
	public function all( bool $active_only = false ): array {
		$sql = $active_only
			? 'SELECT * FROM %i WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name ASC, id ASC'
			: 'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY name ASC, id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- one of two constant queries.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $this->table( 'workflows' ) ), ARRAY_A );

		return array_values( array_map( array( Workflow::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Workflows whose current version has a step that mentions a team (R79).
	 *
	 * @param int $team_id Team ID.
	 * @return list<int> Workflow IDs.
	 */
	public function ids_using_team( int $team_id ): array {
		$like = '%' . $this->db->esc_like( '"team"' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT DISTINCT w.id, s.assignees, s.reviewers, s.escalate_to FROM %i s INNER JOIN %i w ON w.current_version_id = s.workflow_version_id
				WHERE w.deleted_at IS NULL AND ( s.assignees LIKE %s OR s.reviewers LIKE %s OR s.escalate_to LIKE %s )',
				$this->table( 'steps' ),
				$this->table( 'workflows' ),
				$like,
				$like,
				$like
			),
			ARRAY_A
		);

		$ids = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$json = (string) $row['assignees'] . (string) $row['reviewers'] . (string) $row['escalate_to'];
			if ( 1 === preg_match( '/"type"\s*:\s*"team"\s*,\s*"value"\s*:\s*"?' . $team_id . '"?\s*[,}]/', $json ) ) {
				$ids[] = (int) $row['id'];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * A version's settings JSON (`reset_approval_on_edit`, `business_days`, `checklist`).
	 *
	 * @param int $version_id Version row.
	 * @return array<string, mixed>
	 */
	public function version_settings( int $version_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- immutable row.
		$json     = $this->db->get_var( $this->db->prepare( 'SELECT settings FROM %i WHERE id = %d', $this->table( 'workflow_versions' ), $version_id ) );
		$settings = Json::decode_or( is_string( $json ) ? $json : null, array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * A version's number and description.
	 *
	 * @param int $version_id Version row.
	 * @return array{version: int, name: string, description: string}|null
	 */
	public function version( int $version_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- immutable row.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT version, name, description FROM %i WHERE id = %d', $this->table( 'workflow_versions' ), $version_id ), ARRAY_A );

		return is_array( $row ) ? array(
			'version'     => (int) $row['version'],
			'name'        => (string) $row['name'],
			'description' => (string) $row['description'],
		) : null;
	}

	/**
	 * The row ID of a workflow's version by its number, or null.
	 *
	 * @param int $workflow_id Workflow.
	 * @param int $number      Version number.
	 */
	public function version_id( int $workflow_id, int $number ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- immutable row.
		$id = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND version = %d', $this->table( 'workflow_versions' ), $workflow_id, $number ) );

		return null === $id ? null : (int) $id;
	}

	/**
	 * The steps of a version, in order.
	 *
	 * @param int $version_id Version row.
	 * @return list<Step>
	 */
	public function steps( int $version_id ): array {
		if ( ! isset( $this->steps_cache[ $version_id ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- versions are immutable; cached per request above.
			$rows = $this->db->get_results(
				$this->db->prepare( 'SELECT * FROM %i WHERE workflow_version_id = %d ORDER BY position ASC, id ASC', $this->table( 'steps' ), $version_id ),
				ARRAY_A
			);

			$this->steps_cache[ $version_id ] = array_values( array_map( array( Step::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
		}

		return $this->steps_cache[ $version_id ];
	}

	/**
	 * Create a workflow identity (no version yet).
	 *
	 * @param string $name       Name.
	 * @param bool   $is_default Default.
	 * @param bool   $is_builtin Built-in.
	 * @param int    $created_by Creator.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert_workflow( string $name, bool $is_default, bool $is_builtin, int $created_by ): int {
		$now = $this->now();

		return $this->insert_row(
			'workflows',
			array(
				'name'            => $name,
				'current_version' => 0,
				'is_default'      => $is_default ? 1 : 0,
				'is_active'       => 1,
				'is_builtin'      => $is_builtin ? 1 : 0,
				'created_by'      => $created_by,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Write a new version with its steps and make it current. Earlier versions stay as they are.
	 *
	 * @param int                        $workflow_id Workflow.
	 * @param string                     $name        Name of the workflow at this version.
	 * @param string                     $description Description.
	 * @param array<string, mixed>       $settings    Version settings.
	 * @param list<array<string, mixed>> $steps       Step definitions (see Step::to_definition()).
	 * @param int                        $created_by  Who saved it.
	 * @return int The new version row ID.
	 * @throws DatabaseException When a write fails.
	 */
	public function add_version( int $workflow_id, string $name, string $description, array $settings, array $steps, int $created_by ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$latest = (int) $this->db->get_var( $this->db->prepare( 'SELECT MAX(version) FROM %i WHERE workflow_id = %d', $this->table( 'workflow_versions' ), $workflow_id ) );
		$number = $latest + 1;
		$now    = $this->now();

		$version_id = $this->insert_row(
			'workflow_versions',
			array(
				'workflow_id' => $workflow_id,
				'version'     => $number,
				'name'        => $name,
				'description' => $description,
				'settings'    => Json::encode( $settings ),
				'created_by'  => $created_by,
				'created_at'  => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);

		foreach ( array_values( $steps ) as $position => $step ) {
			$this->insert_row(
				'steps',
				array(
					'workflow_version_id'    => $version_id,
					'position'               => $position,
					'step_key'               => (string) $step['step_key'],
					'name'                   => (string) $step['name'],
					'description'            => (string) ( $step['description'] ?? '' ),
					'assignees'              => Json::encode( $step['assignees'] ?? array() ),
					'assignee_locked'        => empty( $step['assignee_locked'] ) ? 0 : 1,
					'actions'                => Json::encode( $step['actions'] ?? array() ),
					'required_fields'        => Json::encode( $step['required_fields'] ?? array() ),
					'is_approval'            => empty( $step['is_approval'] ) ? 0 : 1,
					'due_offset_days'        => isset( $step['due_offset_days'] ) ? (int) $step['due_offset_days'] : null,
					'due_mode'               => (string) ( $step['due_mode'] ?? 'after_start' ),
					'require_skip_comment'   => empty( $step['require_skip_comment'] ) ? 0 : 1,
					'escalate_to'            => Json::encode( $step['escalate_to'] ?? array() ),
					'escalation_delay_days'  => isset( $step['escalation_delay_days'] ) ? max( 0, (int) $step['escalation_delay_days'] ) : 1,
					'reviewers'              => isset( $step['reviewers'] ) && is_array( $step['reviewers'] ) && array() !== $step['reviewers'] ? Json::encode( $step['reviewers'] ) : null,
					'review_mode'            => 'any' === ( $step['review_mode'] ?? 'all' ) ? 'any' : 'all',
					'min_distinct_approvers' => 2 === (int) ( $step['min_distinct_approvers'] ?? 1 ) ? 2 : 1,
					// The step's "Only when…" rule (Pro, EO-WF-037); `condition` in the API.
					'run_condition'          => isset( $step['condition'] ) && is_array( $step['condition'] ) && array() !== $step['condition'] ? Json::encode( $step['condition'] ) : null,
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update(
			$this->table( 'workflows' ),
			array(
				'name'               => $name,
				'current_version_id' => $version_id,
				'current_version'    => $number,
				'updated_at'         => $now,
			),
			array( 'id' => $workflow_id ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Workflow version update failed: ' . $this->db->last_error ) );
		}

		return $version_id;
	}

	/**
	 * Change a workflow's flags (`is_active`, `is_default`).
	 *
	 * @param int                 $id      Workflow ID.
	 * @param array<string, bool> $changes `is_active` and/or `is_default`.
	 * @throws DatabaseException When the update fails.
	 */
	public function update_flags( int $id, array $changes ): void {
		$data   = array();
		$format = array();
		foreach ( array( 'is_active', 'is_default' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = $changes[ $key ] ? 1 : 0;
				$format[]     = '%d';
			}
		}
		if ( array() === $data ) {
			return;
		}
		$data['updated_at'] = $this->now();
		$format[]           = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'workflows' ), $data, array( 'id' => $id ), $format, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Workflow update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Make one workflow the only default (EO-WF-014).
	 *
	 * @param int $id Workflow ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function make_default( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, one statement.
		$result = $this->db->query(
			(string) $this->db->prepare( 'UPDATE %i SET is_default = IF( id = %d, 1, 0 ) WHERE deleted_at IS NULL', $this->table( 'workflows' ), $id )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Workflow default update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Soft-delete a workflow; its versions and steps stay for runs and history.
	 *
	 * @param int $id Workflow ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function soft_delete( int $id ): void {
		$now = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update(
			$this->table( 'workflows' ),
			array(
				'is_default' => 0,
				'is_active'  => 0,
				'deleted_at' => $now,
				'updated_at' => $now,
			),
			array( 'id' => $id ),
			array( '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Workflow delete failed: ' . $this->db->last_error ) );
		}
	}
}
