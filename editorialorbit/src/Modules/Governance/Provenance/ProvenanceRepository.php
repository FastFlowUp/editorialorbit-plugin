<?php
/**
 * `eorb_ai_provenance` and the task's AI columns (EO-AI-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Provenance;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Metadata only: task, content version, feature, part, characters, who accepted it (or the
 * agent and the person it acts for), provider, model and time. Never a prompt or an answer.
 *
 * @phpstan-type Record array{id: int, task_id: int, content_version: int, feature: string, part: string, chars: int, accepted_by: int, agent_client_id: int|null, provider: string, model: string, attachment_id: int|null, created_at: string}
 */
class ProvenanceRepository extends Repository {

	/**
	 * Add a record.
	 *
	 * @param array{task_id: int, content_version?: int, feature: string, part: string, chars?: int, accepted_by: int, agent_client_id?: int|null, provider?: string, model?: string, usage_id?: int|null, attachment_id?: int|null} $row Row.
	 * @return int ID.
	 */
	public function record( array $row ): int {
		return $this->insert_row(
			'ai_provenance',
			array(
				'task_id'         => $row['task_id'],
				'content_version' => (int) ( $row['content_version'] ?? 0 ),
				'feature'         => substr( $row['feature'], 0, 32 ),
				'part'            => substr( $row['part'], 0, 16 ),
				'chars'           => max( 0, (int) ( $row['chars'] ?? 0 ) ),
				'accepted_by'     => $row['accepted_by'],
				'agent_client_id' => $row['agent_client_id'] ?? null,
				'provider'        => substr( (string) ( $row['provider'] ?? '' ), 0, 20 ),
				'model'           => substr( (string) ( $row['model'] ?? '' ), 0, 64 ),
				'usage_id'        => $row['usage_id'] ?? null,
				'attachment_id'   => ! empty( $row['attachment_id'] ) ? (int) $row['attachment_id'] : null,
				'created_at'      => $this->now(),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s' )
		);
	}

	/**
	 * A task's records, newest first.
	 *
	 * @param int $task_id Task.
	 * @return list<Record>
	 */
	public function for_task( int $task_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE task_id = %d ORDER BY id DESC', $this->table( 'ai_provenance' ), $task_id ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'id'              => (int) $row['id'],
				'task_id'         => (int) $row['task_id'],
				'content_version' => (int) $row['content_version'],
				'feature'         => (string) $row['feature'],
				'part'            => (string) $row['part'],
				'chars'           => (int) $row['chars'],
				'accepted_by'     => (int) $row['accepted_by'],
				'agent_client_id' => null !== $row['agent_client_id'] ? (int) $row['agent_client_id'] : null,
				'provider'        => (string) $row['provider'],
				'model'           => (string) $row['model'],
				'attachment_id'   => null !== $row['attachment_id'] ? (int) $row['attachment_id'] : null,
				'created_at'      => (string) $row['created_at'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Whether any task had AI help (the Plan's AI-assisted filter and AI share column show).
	 */
	public function any_assisted(): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE ai_assisted = 1 LIMIT 1', $this->table( 'tasks' ) ) );
	}

	/**
	 * Set the task's `ai_assisted` and `ai_share` (without touching `updated_at`).
	 *
	 * @param int  $task_id  Task.
	 * @param bool $assisted AI help accepted.
	 * @param int  $share    Percent of marked text, 0–100.
	 */
	public function set_task( int $task_id, bool $assisted, int $share ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$this->db->update(
			$this->table( 'tasks' ),
			array(
				'ai_assisted' => $assisted ? 1 : 0,
				'ai_share'    => max( 0, min( 100, $share ) ),
			),
			array( 'id' => $task_id ),
			array( '%d', '%d' ),
			array( '%d' )
		);
	}
}
