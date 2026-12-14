<?php
/**
 * Step runs (`eorb_step_runs`).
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
 * The only SQL for step runs. Rows are append-only history apart from their own state.
 */
class StepRunRepository extends Repository {

	/**
	 * Step statuses that are still open.
	 *
	 * @var list<string>
	 */
	public const OPEN = array( StepRun::NOT_STARTED, StepRun::IN_PROGRESS );

	/**
	 * Columns a write may set, with formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'run_id'               => '%d',
		'step_id'              => '%d',
		'task_id'              => '%d',
		'attempt'              => '%d',
		'status'               => '%s',
		'assignee_id'          => '%d',
		'assignee_role'        => '%s',
		'assignee_team_id'     => '%d',
		'started_at'           => '%s',
		'due_at'               => '%s',
		'completed_at'         => '%s',
		'completed_by'         => '%d',
		'skipped_reason'       => '%s',
		'sent_back_to_step_id' => '%d',
		'comment_id'           => '%d',
		'self_approved'        => '%d',
		'origin'               => '%s',
	);

	/**
	 * One step run.
	 *
	 * @param int $id Step run ID.
	 */
	public function find( int $id ): ?StepRun {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'step_runs' ), $id ), ARRAY_A );

		return is_array( $row ) ? StepRun::from_row( $row ) : null;
	}

	/**
	 * The latest attempt of every step of a run, by step ID.
	 *
	 * @param int $run_id Run ID.
	 * @return array<int, StepRun>
	 */
	public function latest_for_run( int $run_id ): array {
		// Kept only for a read-only request, until the next write (ReadMemo). A list's runs
		// are read together on the first miss.
		$key = $this->table( 'step_runs' ) . ':latest:' . $run_id;
		if ( ReadMemo::active() && ! ReadMemo::has( $key ) ) {
			$this->prime_latest( ReadMemo::hinted( 'runs' ) );
		}

		return ReadMemo::remember(
			$key,
			function () use ( $run_id ): array {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate must read current state.
				$rows = $this->db->get_results(
					$this->db->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY attempt ASC, id ASC', $this->table( 'step_runs' ), $run_id ),
					ARRAY_A
				);

				$latest = array();
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$step_run                     = StepRun::from_row( $row );
					$latest[ $step_run->step_id ] = $step_run;
				}

				return $latest;
			}
		);
	}

	/**
	 * Read the latest step runs of many runs in one query into the read memo (inside a read
	 * scope).
	 *
	 * @param int[] $run_ids Run IDs.
	 */
	private function prime_latest( array $run_ids ): void {
		$prefix = $this->table( 'step_runs' ) . ':latest:';
		$ids    = array_values( array_filter( array_map( 'intval', $run_ids ), static fn( int $id ): bool => $id > 0 && ! ReadMemo::has( $prefix . $id ) ) );

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; kept in the read memo only.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE run_id IN ($placeholders) ORDER BY attempt ASC, id ASC", $this->table( 'step_runs' ), ...$chunk ), ARRAY_A );

			$latest = array_fill_keys( $chunk, array() );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$step_run = StepRun::from_row( $row );
				$latest[ $step_run->run_id ][ $step_run->step_id ] = $step_run;
			}
			foreach ( $latest as $id => $steps ) {
				ReadMemo::put( $prefix . $id, $steps );
			}
		}
	}

	/**
	 * Insert a step run.
	 *
	 * @param array<string, string|int|null> $data Column => value.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $data ): int {
		$data = array_filter( array_intersect_key( $data, self::COLUMNS ), static fn( $value ): bool => null !== $value );

		return $this->insert_row( 'step_runs', $data, array_values( array_intersect_key( self::COLUMNS, $data ) ) );
	}

	/**
	 * Decide a step run only while it is still in progress, in one conditional `UPDATE`: when
	 * two people (or a double click) decide the same step at once, exactly one call returns true.
	 *
	 * @param int                            $id      Step run ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function claim( int $id, array $changes ): bool {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		$format  = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row conditional write.
		$result = $this->db->update(
			$this->table( 'step_runs' ),
			$changes,
			array(
				'id'     => $id,
				'status' => StepRun::IN_PROGRESS,
			),
			$format,
			array( '%d', '%s' )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of step run %d failed: %s', $id, $this->db->last_error ) ) );
		}

		return $result > 0;
	}

	/**
	 * Update a step run (null writes NULL).
	 *
	 * @param int                            $id      Step run ID.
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
		$result = $this->db->update( $this->table( 'step_runs' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of step run %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}
}
