<?php
/**
 * `eorb_sso_group_recalc`: roles and teams of people whose groups changed (sso.md §10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\Identity\EffectiveGroups;
use EditorialOrbit\Modules\Sso\Identity\GroupMapper;
use EditorialOrbit\Modules\Sso\Support\SsoLog;

defined( 'ABSPATH' ) || exit;

/**
 * Up to 200 people are recalculated in the request; more are split into batches of 200, one
 * job each (payload `{connection_id, scope, user_ids[]}`). Recalculating is idempotent.
 */
class GroupRecalcJob {

	public const HOOK  = 'eorb_sso_group_recalc';
	public const BATCH = 200;

	/**
	 * Collaborators.
	 *
	 * @var array{connections: ConnectionResolver, groups: EffectiveGroups, mapper: GroupMapper, jobs: JobScheduler|null}
	 */
	private array $deps;

	/**
	 * Build.
	 *
	 * @param ConnectionResolver $connections Connections.
	 * @param EffectiveGroups    $groups      Groups.
	 * @param GroupMapper        $mapper      Rules.
	 * @param JobScheduler|null  $jobs        Jobs.
	 */
	public function __construct( ConnectionResolver $connections, EffectiveGroups $groups, GroupMapper $mapper, ?JobScheduler $jobs ) {
		$this->deps = array(
			'connections' => $connections,
			'groups'      => $groups,
			'mapper'      => $mapper,
			'jobs'        => $jobs,
		);
	}

	/**
	 * Recalculate people now (≤200) or in batches.
	 *
	 * @param Connection      $connection Connection.
	 * @param array<int, int> $user_ids   People.
	 * @return int Batches queued (0 when done inline).
	 */
	public function recalculate( Connection $connection, array $user_ids ): int {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( count( $user_ids ) <= self::BATCH || null === $this->deps['jobs'] || ! $this->deps['jobs']->is_ready() ) {
			$this->run_for( $connection, $user_ids );
			return 0;
		}
		$batches = array_chunk( $user_ids, self::BATCH );
		foreach ( $batches as $batch ) {
			$this->deps['jobs']->enqueue_async(
				self::HOOK,
				array(
					'connection_id' => $connection->id(),
					'scope'         => $connection->scope(),
					'user_ids'      => $batch,
				),
				'sso'
			);
		}

		return count( $batches );
	}

	/**
	 * The job callback.
	 *
	 * @param mixed $payload Payload.
	 */
	public function handle( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}
		$connection = $this->deps['connections']->by_id( (int) ( $payload['connection_id'] ?? 0 ), (string) ( $payload['scope'] ?? 'site' ) );
		if ( null === $connection ) {
			return;
		}
		$this->run_for( $connection, array_slice( array_map( 'intval', (array) ( $payload['user_ids'] ?? array() ) ), 0, self::BATCH ) );
	}

	/**
	 * Apply the rules to each person.
	 *
	 * @param Connection      $connection Connection.
	 * @param array<int, int> $user_ids   People.
	 */
	private function run_for( Connection $connection, array $user_ids ): void {
		foreach ( $user_ids as $user_id ) {
			$groups = $this->deps['groups']->for_user( $connection, $user_id );
			$this->deps['mapper']->apply(
				$connection,
				$user_id,
				$groups,
				false,
				array(
					'actor_label' => SsoLog::ACTOR_SCIM,
					'actor_id'    => 0,
				)
			);
		}
	}
}
