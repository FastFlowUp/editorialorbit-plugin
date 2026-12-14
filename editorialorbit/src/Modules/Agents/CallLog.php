<?php
/**
 * The 30-day agent call log, `eorb_agent_calls` (EO-AGT-009, data-model.md A3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * One row per `tools/call` or Abilities API execution, including reads, refusals and rate-limited
 * calls. Never arguments or content.
 *
 * @phpstan-type CallRow array{at: string, ability: string, channel: string, result: string, error_code: string|null, duration_ms: int, task_id: int|null, user_id: int, agent_client_id: int}
 */
class CallLog extends Repository {

	public const RESULTS  = array( 'ok', 'refused', 'error', 'rate_limited' );
	public const KEEP_DAY = 30;

	/**
	 * Write one call and fire `eorb_agent_call`.
	 *
	 * @param AgentClient|null $client     Connection (null: a WordPress abilities call without one).
	 * @param int              $user_id    Person.
	 * @param string           $ability    Ability name (or the tool name asked for).
	 * @param string           $channel    `mcp` or `abilities`.
	 * @param string           $result     One of RESULTS.
	 * @param string|null      $error_code Error code when not ok.
	 * @param int              $duration   Milliseconds.
	 * @param int|null         $task_id    Task the call was about.
	 * @param string|null      $session_id Mcp-Session-Id (legacy clients).
	 */
	public function record( ?AgentClient $client, int $user_id, string $ability, string $channel, string $result, ?string $error_code, int $duration, ?int $task_id = null, ?string $session_id = null ): void {
		try {
			$this->insert_row(
				'agent_calls',
				array(
					'agent_client_id' => null === $client ? 0 : $client->id,
					'user_id'         => $user_id,
					'ability'         => mb_substr( $ability, 0, 64 ),
					'channel'         => 'abilities' === $channel ? 'abilities' : 'mcp',
					'result'          => in_array( $result, self::RESULTS, true ) ? $result : 'error',
					'error_code'      => null === $error_code ? null : mb_substr( $error_code, 0, 64 ),
					'duration_ms'     => max( 0, $duration ),
					'task_id'         => null !== $task_id && $task_id > 0 ? $task_id : null,
					'session_id'      => null !== $session_id && 1 === preg_match( '/^[a-f0-9]{32}$/', $session_id ) ? $session_id : null,
					'created_at'      => $this->now(),
				)
			);
		} catch ( \Throwable $error ) {
			unset( $error ); // The call itself already happened; a lost log row mustn't break it.
		}

		$user = get_userdata( $user_id );

		/**
		 * Fires after an agent call is logged (hooks.md).
		 *
		 * @param string           $ability     Ability.
		 * @param AgentClient|null $client      Connection.
		 * @param \WP_User|false   $user        Person.
		 * @param string           $result      `ok`, `refused`, `error`, `rate_limited`.
		 * @param int              $duration_ms Milliseconds.
		 */
		do_action( 'eorb_agent_call', $ability, $client, $user, $result, $duration );
	}

	/**
	 * The latest calls of a connection.
	 *
	 * @param int $agent_client_id Connection.
	 * @param int $limit           At most 50.
	 * @phpstan-return list<CallRow>
	 */
	public function recent( int $agent_client_id, int $limit = 50 ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE agent_client_id = %d ORDER BY id DESC LIMIT %d',
				$this->table( 'agent_calls' ),
				$agent_client_id,
				max( 1, min( 50, $limit ) )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'at'              => (string) $row['created_at'],
				'ability'         => (string) $row['ability'],
				'channel'         => (string) $row['channel'],
				'result'          => (string) $row['result'],
				'error_code'      => isset( $row['error_code'] ) ? (string) $row['error_code'] : null,
				'duration_ms'     => (int) $row['duration_ms'],
				'task_id'         => isset( $row['task_id'] ) ? (int) $row['task_id'] : null,
				'user_id'         => (int) $row['user_id'],
				'agent_client_id' => (int) $row['agent_client_id'],
			);
		}

		return $out;
	}

	/**
	 * Calls in the last 7 days per connection.
	 *
	 * @param int[] $ids Connections.
	 * @return array<int, int>
	 */
	public function counts_7d( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		$rows = $this->db->get_results(
			$this->db->prepare(
				// @phpstan-ignore-next-line argument.type
				"SELECT agent_client_id, COUNT(*) AS n FROM %i WHERE agent_client_id IN ({$list}) AND created_at >= %s GROUP BY agent_client_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
				$this->table( 'agent_calls' ),
				gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		$out = array_fill_keys( $ids, 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['agent_client_id'] ] = (int) $row['n'];
		}

		return $out;
	}

	/**
	 * Delete rows older than 30 days, 5,000 at a time (`eorb_agent_calls_prune`).
	 *
	 * @param int|null $now Clock (tests).
	 */
	public function prune( ?int $now = null ): int {
		$before = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::KEEP_DAY * DAY_IN_SECONDS );
		$done   = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE created_at < %s LIMIT 5000', $this->table( 'agent_calls' ), $before ) );

		return is_int( $done ) ? $done : 0;
	}
}
