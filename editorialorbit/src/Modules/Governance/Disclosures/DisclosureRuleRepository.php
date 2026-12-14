<?php
/**
 * Reads and writes `eorb_disclosure_rules` (EO-SET-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the repository is the only place that queries these tables; rules are cached per request below.

/**
 * Deleted rules are kept with `deleted_at` (their inserted blocks are removed on each post's
 * next update) and left out of every list. Also writes the disclosure check results
 * (`eorb_check_results.check_key = disclosures`) and counts the open tasks a rule applies to.
 */
final class DisclosureRuleRepository extends Repository {

	/**
	 * Live rules of this request, in list order.
	 *
	 * @var list<DisclosureRule>|null
	 */
	private ?array $cache = null;

	/**
	 * Live rules in list order.
	 *
	 * @return list<DisclosureRule>
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$rows        = $this->db->get_results(
				$this->db->prepare( 'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY sort ASC, id ASC', $this->table( 'disclosure_rules' ) ),
				ARRAY_A
			);
			$this->cache = array_values( array_map( array( DisclosureRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() ) );
		}

		return $this->cache;
	}

	/**
	 * One live rule, or null.
	 *
	 * @param int $id Rule ID.
	 */
	public function find( int $id ): ?DisclosureRule {
		foreach ( $this->all() as $rule ) {
			if ( $rule->id === $id ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Add a rule at the end of the list.
	 *
	 * @param array<string, mixed> $data `name`, `when`, `text`, `mode`, `position`, `created_by`.
	 * @return int New ID.
	 */
	public function insert( array $data ): int {
		$now         = $this->now();
		$sort        = (int) $this->db->get_var( $this->db->prepare( 'SELECT COALESCE(MAX(sort), 0) + 1 FROM %i', $this->table( 'disclosure_rules' ) ) );
		$id          = $this->insert_row(
			'disclosure_rules',
			array(
				'name'       => (string) $data['name'],
				'slug'       => $this->unique_slug( (string) $data['name'] ),
				'when_rules' => Json::encode( $data['when'] ),
				'text'       => (string) $data['text'],
				'mode'       => (string) $data['mode'],
				'position'   => (string) $data['position'],
				'sort'       => min( 65535, $sort ),
				'active'     => 1,
				'created_by' => (int) ( $data['created_by'] ?? 0 ),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		$this->cache = null;

		return $id;
	}

	/**
	 * Change a rule (the slug stays, so blocks already added can still be found).
	 *
	 * @param int                  $id      Rule ID.
	 * @param array<string, mixed> $changes Any of `name`, `when`, `text`, `mode`, `position`, `active`.
	 */
	public function update( int $id, array $changes ): void {
		$data = array();
		foreach ( array( 'name', 'text', 'mode', 'position' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$data[ $key ] = (string) $changes[ $key ];
			}
		}
		if ( array_key_exists( 'when', $changes ) ) {
			$data['when_rules'] = Json::encode( $changes['when'] );
		}
		if ( array_key_exists( 'active', $changes ) ) {
			$data['active'] = $changes['active'] ? 1 : 0;
		}
		$data['updated_at'] = $this->now();

		$this->db->update( $this->table( 'disclosure_rules' ), $data, array( 'id' => $id ) );
		$this->cache = null;
	}

	/**
	 * Soft-delete a rule.
	 *
	 * @param int $id Rule ID.
	 */
	public function delete( int $id ): void {
		$now = $this->now();
		$this->db->update(
			$this->table( 'disclosure_rules' ),
			array(
				'deleted_at' => $now,
				'updated_at' => $now,
				'active'     => 0,
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d' ),
			array( '%d' )
		);
		$this->cache = null;
	}

	/**
	 * Put the live rules in this order; IDs left out keep their place after the listed ones.
	 *
	 * @param array $ids Rule IDs.
	 * @phpstan-param list<int> $ids
	 */
	public function reorder( array $ids ): void {
		$order = array_values( array_unique( array_map( 'intval', $ids ) ) );
		foreach ( $this->all() as $rule ) {
			if ( ! in_array( $rule->id, $order, true ) ) {
				$order[] = $rule->id;
			}
		}
		$this->transaction(
			function () use ( $order ): void {
				foreach ( $order as $index => $id ) {
					$this->db->update( $this->table( 'disclosure_rules' ), array( 'sort' => $index + 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
				}
			}
		);
		$this->cache = null;
	}

	/**
	 * IDs of open tasks (not completed, not archived), newest first, at most `$limit`.
	 *
	 * @param int $limit Most IDs.
	 * @return list<int>
	 */
	public function open_task_ids( int $limit = 2000 ): array {
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT id FROM %i WHERE completed_at IS NULL AND archived_at IS NULL ORDER BY id DESC LIMIT %d',
				$this->table( 'tasks' ),
				max( 1, $limit )
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Store a disclosure check result (`check_key = disclosures`), unless the latest result of
	 * the task is for the same content and says the same.
	 *
	 * @param int                  $task_id      Task.
	 * @param int                  $version      Content version.
	 * @param string               $content_hash Content hash.
	 * @param string               $trigger      `submit`, `approve`, `manual`.
	 * @param array<string, mixed> $result       `{rules: [...]}`.
	 * @param int                  $missing      Missing notes.
	 * @param int                  $user_id      Who ran it.
	 */
	public function record_check( int $task_id, int $version, string $content_hash, string $trigger, array $result, int $missing, int $user_id ): void {
		$json = Json::encode( $result );
		$last = $this->db->get_row(
			$this->db->prepare(
				'SELECT content_hash, result, run_trigger FROM %i WHERE task_id = %d AND check_key = %s ORDER BY id DESC LIMIT 1',
				$this->table( 'check_results' ),
				$task_id,
				'disclosures'
			),
			ARRAY_A
		);
		if ( is_array( $last ) && $last['content_hash'] === $content_hash && $last['result'] === $json && $last['run_trigger'] === $trigger ) {
			return;
		}

		$this->insert_row(
			'check_results',
			array(
				'task_id'         => $task_id,
				'content_version' => $version,
				'content_hash'    => substr( $content_hash, 0, 64 ),
				'check_key'       => 'disclosures',
				'run_trigger'     => substr( $trigger, 0, 10 ),
				'status'          => $missing > 0 ? 'issues' : 'ok',
				'issues'          => $missing,
				'result'          => $json,
				'run_by'          => $user_id,
				'created_at'      => $this->now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Store a task's AI-use note choice (`eorb_tasks.ai_disclosure`, EO-AI-016).
	 *
	 * @param int    $task_id Task.
	 * @param string $choice  `auto`, `always` or `never`.
	 */
	public function set_ai_disclosure( int $task_id, string $choice ): void {
		$this->db->update(
			$this->table( 'tasks' ),
			array(
				'ai_disclosure' => $choice,
				'updated_at'    => $this->now(),
			),
			array( 'id' => $task_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * A slug from the name that no rule (deleted or not) uses yet.
	 *
	 * @param string $name Name.
	 */
	private function unique_slug( string $name ): string {
		$base = substr( sanitize_title( $name ), 0, 90 );
		$base = '' === $base ? 'disclosure' : $base;
		$slug = $base;
		for ( $i = 2; $i < 1000; $i++ ) {
			$taken = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE slug = %s', $this->table( 'disclosure_rules' ), $slug ) );
			if ( null === $taken ) {
				return $slug;
			}
			$slug = $base . '-' . $i;
		}

		return $base . '-' . wp_generate_password( 6, false, false );
	}

	/**
	 * Forget the cached list (tests).
	 */
	public function forget(): void {
		$this->cache = null;
	}
}
// phpcs:enable
