<?php
/**
 * `eorb_sso_reassign_work`: hands a turned-off person's open work on (sso.md §10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Jobs;

use EditorialOrbit\Modules\Sso\Deprovision\WorkReassigner;

defined( 'ABSPATH' ) || exit;

/**
 * Payload `{user_id, actor_id, reassign_to: {type, id}|null}`.
 */
class ReassignWorkJob {

	/**
	 * Reassigner.
	 *
	 * @var WorkReassigner
	 */
	private WorkReassigner $reassigner;

	/**
	 * Build.
	 *
	 * @param WorkReassigner $reassigner Reassigner.
	 */
	public function __construct( WorkReassigner $reassigner ) {
		$this->reassigner = $reassigner;
	}

	/**
	 * The job callback.
	 *
	 * @param mixed $payload Payload.
	 */
	public function handle( $payload ): void {
		if ( ! is_array( $payload ) || (int) ( $payload['user_id'] ?? 0 ) <= 0 ) {
			return;
		}
		$target = $payload['reassign_to'] ?? null;
		$target = is_array( $target ) && in_array( $target['type'] ?? '', array( 'user', 'team' ), true ) && (int) ( $target['id'] ?? 0 ) > 0
			? array(
				'type' => (string) $target['type'],
				'id'   => (int) $target['id'],
			)
			: null;
		$this->reassigner->run( (int) $payload['user_id'], $target, (int) ( $payload['actor_id'] ?? 0 ) );
	}
}
