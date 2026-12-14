<?php
/**
 * `eorb_check_results`: the stored result of each check on a task's content (EO-AI-014,
 * EO-SET-015, EO-SET-018, EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Checks;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * A row: `check_key` (`brand_voice`, `blocked_terms`, `disclosures`, `geo`, `checklist`),
 * `run_trigger` (`submit`, `approve`, `manual`, `agent`; `save` for the AI search readiness
 * checks, which run on every save), `status` (`ok`, `issues`, `failed`,
 * `queued`), the content version and hash it ran on, the number of issues and the result as
 * JSON. The content hash lets the same content skip a second run (TC-AI-014e).
 *
 * @phpstan-type CheckRow array{id: int, task_id: int, check: string, status: string, score: int|null, issues: int, result: mixed, trigger: string, content_version: int, content_hash: string, run_by: int, created_at: string}
 */
class CheckResultsRepository extends Repository {

	public const CHECKS   = array( 'brand_voice', 'blocked_terms', 'disclosures', 'geo', 'checklist' );
	public const TRIGGERS = array( 'submit', 'approve', 'manual', 'agent', 'save' );

	/**
	 * Store one result.
	 *
	 * @param int      $task_id         Task.
	 * @param string   $check           Check key.
	 * @param string   $trigger         Trigger.
	 * @param string   $status          `ok`, `issues`, `failed`, `queued`.
	 * @param int      $issues          Number of issues.
	 * @param mixed    $result          Result (JSON).
	 * @param int      $content_version Content version.
	 * @param string   $content_hash    Content hash.
	 * @param int      $user_id         Who ran it (0 for the system).
	 * @param int|null $score           Score, when the check has one.
	 * @param int|null $agent_client_id Agent.
	 * @return int Row ID.
	 */
	public function record( int $task_id, string $check, string $trigger, string $status, int $issues, $result, int $content_version, string $content_hash, int $user_id, ?int $score = null, ?int $agent_client_id = null ): int {
		return $this->insert_row(
			'check_results',
			array(
				'task_id'         => $task_id,
				'content_version' => $content_version,
				'content_hash'    => substr( $content_hash, 0, 64 ),
				'check_key'       => substr( $check, 0, 20 ),
				'run_trigger'     => in_array( $trigger, self::TRIGGERS, true ) ? $trigger : 'manual',
				'status'          => substr( $status, 0, 10 ),
				'score'           => $score,
				'issues'          => max( 0, $issues ),
				'result'          => Json::encode( $result ),
				'run_by'          => $user_id,
				'agent_client_id' => $agent_client_id,
				'created_at'      => $this->now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%s' )
		);
	}

	/**
	 * The latest row of a check on a task.
	 *
	 * @param int    $task_id Task.
	 * @param string $check   Check key.
	 * @return CheckRow|null
	 */
	public function latest( int $task_id, string $check ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d AND check_key = %s ORDER BY id DESC LIMIT 1', $this->table( 'check_results' ), $task_id, $check ),
			ARRAY_A
		);

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The latest finished row (`ok` or `issues`) of a check for a content hash.
	 *
	 * @param int    $task_id Task.
	 * @param string $check   Check key.
	 * @param string $hash    Content hash.
	 * @return CheckRow|null
	 */
	public function finished_for_hash( int $task_id, string $check, string $hash ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT * FROM %i WHERE task_id = %d AND check_key = %s AND content_hash = %s AND status IN ('ok','issues') ORDER BY id DESC LIMIT 1",
				$this->table( 'check_results' ),
				$task_id,
				$check,
				$hash
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The latest row of each check on a task.
	 *
	 * @param int $task_id Task.
	 * @return list<CheckRow>
	 */
	public function latest_each( int $task_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT r.* FROM %i r INNER JOIN (SELECT check_key, MAX(id) AS id FROM %i WHERE task_id = %d GROUP BY check_key) m ON m.id = r.id ORDER BY r.check_key',
				$this->table( 'check_results' ),
				$this->table( 'check_results' ),
				$task_id
			),
			ARRAY_A
		);

		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Every row of a task (oldest first), for the approval record.
	 *
	 * @param int $task_id Task.
	 * @return list<CheckRow>
	 */
	public function all_for_task( int $task_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d ORDER BY id ASC', $this->table( 'check_results' ), $task_id ),
			ARRAY_A
		);

		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Delete a task's rows (the task was deleted).
	 *
	 * @param int $task_id Task.
	 */
	public function delete_for_task( int $task_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$this->db->delete( $this->table( 'check_results' ), array( 'task_id' => $task_id ), array( '%d' ) );
	}

	/**
	 * A row in the REST shape.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return CheckRow
	 */
	private static function shape( array $row ): array {
		return array(
			'id'              => (int) $row['id'],
			'task_id'         => (int) $row['task_id'],
			'check'           => (string) $row['check_key'],
			'status'          => (string) $row['status'],
			'score'           => null !== $row['score'] ? (int) $row['score'] : null,
			'issues'          => (int) $row['issues'],
			'result'          => Json::decode_or( is_string( $row['result'] ) ? $row['result'] : null, null ),
			'trigger'         => (string) $row['run_trigger'],
			'content_version' => (int) $row['content_version'],
			'content_hash'    => (string) $row['content_hash'],
			'run_by'          => (int) $row['run_by'],
			'created_at'      => (string) $row['created_at'],
		);
	}
}
