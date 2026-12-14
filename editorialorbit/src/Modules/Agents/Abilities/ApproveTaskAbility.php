<?php
/**
 * `approve-task` / `eorb_approve_task`: approve as the person, when the site allows agents to
 * (off by default, EO-AGT-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /tasks/{id}/run/approve`: the gate, the self-approval rule and the 8-second Undo (R51e)
 * apply as for a person; History reads "Approved by {person} through {agent}" because the
 * activity entry carries the agent (agents.md §6).
 */
final class ApproveTaskAbility extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'approve-task';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Approve a task', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Approve the current step of a task you are an approver for. Every rule a person follows applies: you can\'t approve your own work, the approval check still runs and the approval can be undone for 8 seconds.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function kind(): string {
		return 'write';
	}

	/**
	 * {@inheritDoc}
	 */
	public function refusal_phrase(): string {
		return __( 'approve tasks', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task'         => self::task_ref(),
			'reviewer_key' => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'task' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::object(
			array(
				'task'       => self::task_summary_schema(),
				'undo_until' => array( 'type' => array( 'string', 'null' ) ),
			),
			array( 'task', 'undo_until' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_approve' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 */
	public function execute( array $args ): AbilityResult {
		$task = $this->rest->task( $args['task'] );
		$id   = (int) $task['id'];
		$body = array();
		if ( isset( $args['reviewer_key'] ) ) {
			$body['reviewer_key'] = (string) $args['reviewer_key'];
		}

		$result = $this->rest->call( 'POST', '/tasks/' . $id . '/run/approve', $body, true );
		$fresh  = is_array( $result ) && is_array( $result['task'] ?? null ) ? $result['task'] : $this->rest->task( $id );
		$until  = is_array( $result ) && is_string( $result['undo_expires_at'] ?? null ) ? $result['undo_expires_at'] : null;

		return new AbilityResult(
			array(
				'task'       => RestBridge::summary( $fresh ),
				'undo_until' => $until,
			),
			/* translators: %s: task reference. */
			sprintf( __( 'Approved %s. It can be undone for a few seconds in EditorialOrbit.', 'editorialorbit' ), (string) $task['ref'] ),
			$id
		);
	}
}
