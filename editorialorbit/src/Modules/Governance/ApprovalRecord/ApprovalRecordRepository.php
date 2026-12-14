<?php
/**
 * Read-only queries behind the approval record (EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only report queries; each runs once per export.

/**
 * Everything comes from append-only data: `eorb_activity`, `eorb_content_versions` (the
 * fingerprint is SHA-256 of the stored doc), `eorb_check_results`, `eorb_ai_provenance` and
 * `eorb_comments`. Nothing here writes.
 *
 * @phpstan-type ActivityRow array{id: int, action: string, actor_id: int, actor_label: string|null, after: array<string, mixed>, meta: array<string, mixed>, created_at: string}
 * @phpstan-type VersionRow array{version: int, created_at: string, sha256: string, step_event: string|null}
 */
final class ApprovalRecordRepository extends Repository {

	/**
	 * Activity actions that are decisions or belong in the record.
	 */
	public const ACTIONS = array(
		'step.approved',
		'step.self_approved',
		'step.review_approved',
		'step.changes_requested',
		'step.review_changes_requested',
		'step.review_not_needed',
		'step.completed',
		'step.approval_undone',
		'step.skipped',
		'step.skipped_by_rule',
		'step.sent_back',
		'gate.overridden',
		'target.synced',
	);

	/**
	 * The task's record entries, oldest first.
	 *
	 * @param int $task_id Task.
	 * @return list<ActivityRow>
	 */
	public function activity( int $task_id ): array {
		$placeholders = implode( ',', array_fill( 0, count( self::ACTIONS ), '%s' ) );
		$rows         = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, action, actor_id, actor_label, after_value, meta, created_at FROM %i WHERE task_id = %d AND action IN ($placeholders) ORDER BY created_at ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				array_merge( array( $this->table( 'activity' ), $task_id ), self::ACTIONS )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$after = Json::decode_or( is_string( $row['after_value'] ) ? $row['after_value'] : null, array() );
			$meta  = Json::decode_or( is_string( $row['meta'] ) ? $row['meta'] : null, array() );
			$out[] = array(
				'id'          => (int) $row['id'],
				'action'      => (string) $row['action'],
				'actor_id'    => (int) $row['actor_id'],
				'actor_label' => is_string( $row['actor_label'] ) ? $row['actor_label'] : null,
				'after'       => is_array( $after ) ? $after : array(),
				'meta'        => is_array( $meta ) ? $meta : array(),
				'created_at'  => (string) $row['created_at'],
			);
		}

		return $out;
	}

	/**
	 * The task's content versions with their fingerprints, oldest first.
	 *
	 * @param int $task_id Task.
	 * @return list<VersionRow>
	 */
	public function versions( int $task_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT v.version, v.created_at, v.step_event, SHA2(v.doc, 256) AS sha256 FROM %i v INNER JOIN %i c ON c.id = v.content_id WHERE c.task_id = %d ORDER BY v.version ASC',
				$this->table( 'content_versions' ),
				$this->table( 'contents' ),
				$task_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'version'    => (int) $row['version'],
				'created_at' => (string) $row['created_at'],
				'sha256'     => strtolower( (string) $row['sha256'] ),
				'step_event' => is_string( $row['step_event'] ) ? $row['step_event'] : null,
			);
		}

		return $out;
	}

	/**
	 * The latest check result per check (`check_key`).
	 *
	 * @param int $task_id Task.
	 * @return list<array{check_key: string, status: string, score: int|null, issues: int, run_trigger: string, content_version: int, created_at: string}>
	 */
	public function checks( int $task_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT r.check_key, r.status, r.score, r.issues, r.run_trigger, r.content_version, r.created_at FROM %i r INNER JOIN (SELECT check_key, MAX(id) AS id FROM %i WHERE task_id = %d GROUP BY check_key) latest ON latest.id = r.id ORDER BY r.check_key ASC',
				$this->table( 'check_results' ),
				$this->table( 'check_results' ),
				$task_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'check_key'       => (string) $row['check_key'],
				'status'          => (string) $row['status'],
				'score'           => null === $row['score'] ? null : (int) $row['score'],
				'issues'          => (int) $row['issues'],
				'run_trigger'     => (string) $row['run_trigger'],
				'content_version' => (int) $row['content_version'],
				'created_at'      => (string) $row['created_at'],
			);
		}

		return $out;
	}

	/**
	 * The AI provenance records of a task, oldest first (metadata only).
	 *
	 * @param int $task_id Task.
	 * @return list<array{feature: string, part: string, chars: int, accepted_by: int, provider: string, model: string, content_version: int, created_at: string}>
	 */
	public function provenance( int $task_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT feature, part, chars, accepted_by, provider, model, content_version, created_at FROM %i WHERE task_id = %d ORDER BY id ASC',
				$this->table( 'ai_provenance' ),
				$task_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'feature'         => (string) $row['feature'],
				'part'            => (string) $row['part'],
				'chars'           => (int) $row['chars'],
				'accepted_by'     => (int) $row['accepted_by'],
				'provider'        => (string) $row['provider'],
				'model'           => (string) $row['model'],
				'content_version' => (int) $row['content_version'],
				'created_at'      => (string) $row['created_at'],
			);
		}

		return $out;
	}

	/**
	 * The task's comments (not deleted), oldest first.
	 *
	 * @param int $task_id Task.
	 * @return list<array{author_id: int, author_label: string|null, body: string, created_at: string}>
	 */
	public function comments( int $task_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT author_id, author_label, body, created_at FROM %i WHERE task_id = %d AND deleted_at IS NULL ORDER BY created_at ASC, id ASC LIMIT 500',
				$this->table( 'comments' ),
				$task_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'author_id'    => (int) $row['author_id'],
				'author_label' => is_string( $row['author_label'] ) ? $row['author_label'] : null,
				'body'         => (string) $row['body'],
				'created_at'   => (string) $row['created_at'],
			);
		}

		return $out;
	}

	/**
	 * A user's approval record exports that haven't expired, newest first.
	 *
	 * @param int $user_id User.
	 * @return list<int> Export IDs.
	 */
	public function export_ids( int $user_id ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT id FROM %i WHERE user_id = %d AND type = %s AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id DESC LIMIT 20',
				$this->table( 'exports' ),
				$user_id,
				'approval_record',
				$this->now()
			)
		);

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ); // @phpstan-ignore ternary.elseUnreachable
	}

	/**
	 * Tasks with a decision in a date range, oldest decision first.
	 *
	 * @param string         $from        UTC start (inclusive).
	 * @param string         $to          UTC end (exclusive).
	 * @param list<int>|null $only        Limit to these task IDs (campaign or label filter), null for all.
	 * @param int            $after_id    Task ID cursor: only IDs above it.
	 * @param int            $limit       Most IDs.
	 * @return list<int>
	 */
	public function task_ids_with_decisions( string $from, string $to, ?array $only, int $after_id, int $limit ): array {
		if ( null !== $only && array() === $only ) {
			return array();
		}
		$decisions    = array_values( array_diff( self::ACTIONS, array( 'target.synced' ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $decisions ), '%s' ) );
		$args         = array_merge( array( $this->table( 'activity' ) ), $decisions, array( $from, $to, $after_id ) );
		$filter       = '';
		if ( null !== $only ) {
			$filter = ' AND task_id IN (' . implode( ',', array_fill( 0, count( $only ), '%d' ) ) . ')';
			$args   = array_merge( $args, array_map( 'intval', $only ) );
		}
		$args[] = max( 1, $limit );

		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT DISTINCT task_id FROM %i WHERE action IN ($placeholders) AND created_at >= %s AND created_at < %s AND task_id > %d$filter ORDER BY task_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				$args
			)
		);

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ); // @phpstan-ignore ternary.elseUnreachable
	}
}
// phpcs:enable
