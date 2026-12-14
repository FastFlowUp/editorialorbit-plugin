<?php
/**
 * Workflow runs (`eorb_workflow_runs`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Runs;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for runs.
 */
class RunRepository extends Repository {

	/**
	 * Columns a write may set, with formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'task_id'               => '%d',
		'workflow_id'           => '%d',
		'workflow_version_id'   => '%d',
		'status'                => '%s',
		'current_step_id'       => '%d',
		'gate_state'            => '%s',
		'approved_content_hash' => '%s',
		'approved_at'           => '%s',
		'override_token'        => '%s',
		'override_expires_at'   => '%s',
		'override_by'           => '%d',
		'override_reason'       => '%s',
		'fallback_free'         => '%d',
		'started_at'            => '%s',
		'completed_at'          => '%s',
		'closed_at'             => '%s',
		'closed_reason'         => '%s',
	);

	/**
	 * One run.
	 *
	 * @param int $id Run ID.
	 */
	public function find( int $id ): ?Run {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate must read current state.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'workflow_runs' ), $id ), ARRAY_A );

		return is_array( $row ) ? Run::from_row( $row ) : null;
	}

	/**
	 * The task's latest run that isn't closed.
	 *
	 * @param int $task_id Task ID.
	 */
	public function open_for_task( int $task_id ): ?Run {
		// Kept only for a read-only request, until the next write (ReadMemo). A list's tasks
		// are read together on the first miss.
		$key = $this->table( 'workflow_runs' ) . ':open:' . $task_id;
		if ( ReadMemo::active() && ! ReadMemo::has( $key ) ) {
			$this->prime_open( ReadMemo::hinted( 'tasks' ) );
		}

		return ReadMemo::remember(
			$key,
			function () use ( $task_id ): ?Run {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate must read current state.
				$row = $this->db->get_row(
					$this->db->prepare( "SELECT * FROM %i WHERE task_id = %d AND status <> 'closed' ORDER BY id DESC LIMIT 1", $this->table( 'workflow_runs' ), $task_id ),
					ARRAY_A
				);

				return is_array( $row ) ? Run::from_row( $row ) : null;
			}
		);
	}

	/**
	 * Read the open runs of many tasks in one query into the read memo (inside a read scope).
	 *
	 * @param int[] $task_ids Task IDs.
	 */
	private function prime_open( array $task_ids ): void {
		$prefix = $this->table( 'workflow_runs' ) . ':open:';
		$ids    = array_values( array_filter( array_map( 'intval', $task_ids ), static fn( int $id ): bool => $id > 0 && ! ReadMemo::has( $prefix . $id ) ) );

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; kept in the read memo only.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE status <> 'closed' AND task_id IN ($placeholders) ORDER BY id DESC", $this->table( 'workflow_runs' ), ...$chunk ), ARRAY_A );

			$found = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$run = Run::from_row( $row );
				if ( ! isset( $found[ $run->task_id ] ) ) {
					$found[ $run->task_id ] = $run;
				}
			}
			foreach ( $chunk as $id ) {
				ReadMemo::put( $prefix . $id, $found[ $id ] ?? null );
			}
			ReadMemo::hint( 'runs', array_map( static fn( Run $run ): int => $run->id, $found ) );
		}
	}

	/**
	 * Active runs pinned to versions of a workflow.
	 *
	 * @param int $workflow_id Workflow.
	 * @return list<Run>
	 */
	public function active_for_workflow( int $workflow_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM %i WHERE workflow_id = %d AND status = 'active' ORDER BY id", $this->table( 'workflow_runs' ), $workflow_id ),
			ARRAY_A
		);

		return array_values( array_map( array( Run::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Who scheduled a task's post (`eorb_tasks.scheduled_by`; the Task object doesn't carry it).
	 *
	 * @param int $task_id Task ID.
	 */
	public function scheduled_by( int $task_id ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$value = $this->db->get_var( $this->db->prepare( 'SELECT scheduled_by FROM %i WHERE id = %d', $this->table( 'tasks' ), $task_id ) );

		return null === $value ? null : (int) $value;
	}

	/**
	 * Insert a run.
	 *
	 * @param array<string, string|int|null> $data Column => value.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$data = array_filter( array_intersect_key( $data, self::COLUMNS ), static fn( $value ): bool => null !== $value );

		return $this->insert_row( 'workflow_runs', $data, array_values( array_intersect_key( self::COLUMNS, $data ) ) );
	}

	/**
	 * Update a run (null writes NULL).
	 *
	 * @param int                            $id      Run ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( array() === $changes ) {
			return;
		}

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'workflow_runs' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of run %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * Consume a one-time override pass: only one request can (R19).
	 *
	 * @param int    $id    Run ID.
	 * @param string $token The pass.
	 * @return bool Whether this call consumed it.
	 */
	public function consume_override( int $id, string $token ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic compare-and-set.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET gate_state = %s, override_token = NULL WHERE id = %d AND override_token = %s',
				$this->table( 'workflow_runs' ),
				Run::GATE_OVERRIDDEN,
				$id,
				$token
			)
		);

		return 1 === $result;
	}
}
