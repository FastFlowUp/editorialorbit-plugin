<?php
/**
 * `publish-task` / `eorb_publish_task`: schedule or publish as the person, when the site allows
 * agents to (off by default, EO-AGT-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * `PATCH /tasks/{id}` with `status: scheduled|published` (and `planned_at`), through the same
 * transition and approval check as the screens: a failing blocking rule refuses with its message.
 */
final class PublishTaskAbility extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'publish-task';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Schedule or publish a task', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Publish an approved task now, or schedule it for a time (ISO 8601). The approval check applies exactly as for a person.';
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
		return __( 'schedule or publish', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task' => self::task_ref(),
			'when' => array(
				'type' => 'string',
				'enum' => array( 'now', 'scheduled' ),
			),
			'at'   => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'task', 'when' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::object(
			array(
				'task'    => self::task_summary_schema(),
				'targets' => array(
					'type'  => 'array',
					'items' => self::object(
						array(
							'site'   => array( 'type' => 'string' ),
							'status' => array( 'type' => 'string' ),
						),
						array( 'site', 'status' )
					),
				),
			),
			array( 'task', 'targets' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_publish' ) && user_can( $user, 'publish_posts' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws InvalidArguments When an argument can't be used.
	 */
	public function execute( array $args ): AbilityResult {
		$task = $this->rest->task( $args['task'] );
		$id   = (int) $task['id'];
		$body = array( 'status' => 'now' === $args['when'] ? 'published' : 'scheduled' );
		if ( 'scheduled' === $args['when'] ) {
			if ( ! isset( $args['at'] ) ) {
				throw new InvalidArguments( 'at', 'Give the time to publish at.' );
			}
			$body['planned_at'] = (string) $args['at'];
		}

		$updated = $this->rest->call( 'PATCH', '/tasks/' . $id, $body, true );
		$fresh   = is_array( $updated ) ? $updated : $this->rest->task( $id );
		$targets = array();
		foreach ( is_array( $fresh['targets'] ?? null ) ? $fresh['targets'] : array() as $target ) {
			if ( is_array( $target ) ) {
				$targets[] = array(
					'site'   => (string) ( $target['site_name'] ?? '' ),
					'status' => (string) ( $target['status'] ?? '' ),
				);
			}
		}
		$summary = RestBridge::summary( $fresh );

		return new AbilityResult(
			array(
				'task'    => $summary,
				'targets' => $targets,
			),
			'published' === $summary['status']
				/* translators: %s: task reference. */
				? sprintf( __( 'Published %s.', 'editorialorbit' ), $summary['ref'] )
				/* translators: %s: task reference. */
				: sprintf( __( 'Scheduled %s.', 'editorialorbit' ), $summary['ref'] ),
			$id
		);
	}
}
