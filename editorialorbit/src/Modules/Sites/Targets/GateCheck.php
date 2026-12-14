<?php
/**
 * Whether the main site's own approval check lets a task go to other sites (EO-HUB-006).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A task may go out when its post on this site is published or scheduled (the gate already let
 * it through), or when the gate would let it publish now. Who presses the button is checked by
 * the route (`eorb_publish`), and Pause by the push itself, so `no_publish_cap` and
 * `publishing_paused` don't count here. Without a linked post the task's run decides.
 */
class GateCheck {

	/**
	 * Reasons that don't stop other sites.
	 */
	private const IGNORED = array( GateResult::NO_PUBLISH_CAP, 'publishing_paused' );

	/**
	 * Build the check.
	 *
	 * @param PublishGate|null   $gate The free plugin's gate.
	 * @param RunRepository|null $runs Runs.
	 */
	public function __construct( private ?PublishGate $gate = null, private ?RunRepository $runs = null ) {
	}

	/**
	 * Whether the task passed its approval check.
	 *
	 * @param Task $task Task.
	 */
	public function passed( Task $task ): bool {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( $post instanceof WP_Post && in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			return true;
		}

		if ( $post instanceof WP_Post && null !== $this->gate ) {
			$result = $this->gate->evaluate( $post, 0, 'cron' );
			if ( ! $result->applies ) {
				return true;
			}

			return array() === array_diff( $result->reasons(), self::IGNORED );
		}

		$run = null === $this->runs ? null : $this->runs->open_for_task( $task->id );

		return null !== $run && in_array( $run->gate_state, array( Run::GATE_PASSED, Run::GATE_PASSED_IMPORTED, Run::GATE_OVERRIDDEN ), true );
	}
}
