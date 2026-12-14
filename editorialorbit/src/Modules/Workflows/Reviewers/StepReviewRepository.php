<?php
/**
 * Reviewer rows of running approval steps (`eorb_step_reviews`, EO-WF-036).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for reviewer rows. The table is in the free schema (data-model.md §3.43).
 */
class StepReviewRepository extends Repository {

	/**
	 * Columns a write may set, with formats.
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		'step_run_id'  => '%d',
		'reviewer_key' => '%s',
		'name'         => '%s',
		'assignee'     => '%s',
		'status'       => '%s',
		'decided_by'   => '%d',
		'decided_at'   => '%s',
		'comment_id'   => '%d',
		'content_hash' => '%s',
		'rule_result'  => '%s',
		'created_at'   => '%s',
		'updated_at'   => '%s',
	);

	/**
	 * The rows of one step run, in the order they were added (the step's reviewer order).
	 *
	 * @param int $step_run_id Step run.
	 * @return list<StepReview>
	 */
	public function for_step_run( int $step_run_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate must read current state.
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i WHERE step_run_id = %d ORDER BY id ASC', $this->table( 'step_reviews' ), $step_run_id ),
			ARRAY_A
		);

		return array_values( array_map( array( StepReview::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Add a reviewer row to a step run; an existing row for the key is kept.
	 *
	 * @param int                  $step_run_id  Step run.
	 * @param string               $reviewer_key Reviewer key.
	 * @param string               $name         Reviewer name.
	 * @param array<string, mixed> $assignee     `{type, value}`.
	 * @param string               $rule_result  `applies`, `skipped` or `unknown`.
	 * @throws DatabaseException When the insert fails.
	 */
	public function add( int $step_run_id, string $reviewer_key, string $name, array $assignee, string $rule_result = StepReview::RULE_APPLIES ): void {
		$now = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- idempotent insert (UNIQUE run_reviewer).
		$result = $this->db->query(
			(string) $this->db->prepare(
				'INSERT IGNORE INTO %i (step_run_id, reviewer_key, name, assignee, status, rule_result, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)',
				$this->table( 'step_reviews' ),
				$step_run_id,
				substr( $reviewer_key, 0, 64 ),
				mb_substr( $name, 0, 100 ),
				Json::encode( $assignee ),
				StepReview::RULE_SKIPPED === $rule_result ? StepReview::NOT_NEEDED : StepReview::PENDING,
				$rule_result,
				$now,
				$now
			)
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Insert into step_reviews failed: %s', $this->db->last_error ) ) );
		}
	}

	/**
	 * Update one row (null writes NULL); `updated_at` is set.
	 *
	 * @param int                            $id      Row ID.
	 * @param array<string, string|int|null> $changes Column => value.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $changes ): void {
		$changes = array_intersect_key( $changes, self::COLUMNS );
		if ( array() === $changes ) {
			return;
		}
		$changes['updated_at'] = $this->now();

		$format = array();
		foreach ( array_keys( $changes ) as $column ) {
			$format[] = self::COLUMNS[ $column ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$result = $this->db->update( $this->table( 'step_reviews' ), $changes, array( 'id' => $id ), $format, array( '%d' ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Update of step review %d failed: %s', $id, $this->db->last_error ) ) );
		}
	}

	/**
	 * Put every decision of the run's closed attempts back to Waiting (Ask for changes, send
	 * back, withdraw and approval resets, R18): `approved` rows, and rows that weren't needed
	 * because "Any one of them" was met, become `pending` again on every step run of the run
	 * that is neither approved nor in progress now (a running attempt keeps its own rows). Rows whose own rule didn't match and the row that asked for
	 * changes keep their state.
	 *
	 * @param int $run_id Run.
	 * @return int Rows reset.
	 * @throws DatabaseException When the update fails.
	 */
	public function reset_run( int $run_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- one statement for every attempt of the run.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i r INNER JOIN %i s ON s.id = r.step_run_id
				SET r.status = %s, r.decided_by = NULL, r.decided_at = NULL, r.content_hash = NULL, r.updated_at = %s
				WHERE s.run_id = %d AND s.status NOT IN ( %s, %s )
				AND ( r.status = %s OR ( r.status = %s AND r.rule_result <> %s ) )',
				$this->table( 'step_reviews' ),
				$this->table( 'step_runs' ),
				StepReview::PENDING,
				$this->now(),
				$run_id,
				'approved',
				'in_progress',
				StepReview::APPROVED,
				StepReview::NOT_NEEDED,
				StepReview::RULE_SKIPPED
			)
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Reset of step reviews for run %d failed: %s', $run_id, $this->db->last_error ) ) );
		}

		return (int) $result;
	}
}
