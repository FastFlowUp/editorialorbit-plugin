<?php
/**
 * `create-task` / `eorb_create_task`: a task made exactly as from **+ New › Task** (EO-AGT-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * `POST /tasks` (default steps, the person as owner, this site as where to publish; "Require a
 * campaign" and templates apply through the route's hooks), then the labels with
 * `PATCH /tasks/{id}` and the brief notes as the brief's objective with `PUT /tasks/{id}/brief`.
 * The task's origin is `agent`. When the labels are refused, the new task is removed again so
 * nothing is left half made.
 */
final class CreateTaskAbility extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'create-task';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Create a task', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Create a task as you would with + New › Task: title (required), due date, campaign, labels by label type, brief notes and a template. Returns its reference and link. It is never published by this.';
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
		return __( 'create tasks', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'title'       => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 200,
			),
			'due_at'      => array(
				'type'   => 'string',
				'format' => 'date',
			),
			'campaign'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'labels'      => array(
				'type'                 => 'object',
				'description'          => 'Label type slug → label names or slugs, e.g. {"content_type": ["Guide"]}.',
				'additionalProperties' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			'brief_notes' => array(
				'type'      => 'string',
				'maxLength' => 5000,
			),
			'template'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'title' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::task_summary_schema();
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_create_tasks' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 * @throws InvalidArguments When an argument can't be used.
	 */
	public function execute( array $args ): AbilityResult {
		$body = array( 'title' => trim( (string) $args['title'] ) );
		if ( '' === $body['title'] ) {
			throw new InvalidArguments( 'title', 'Give the task a title.' );
		}
		if ( isset( $args['due_at'] ) ) {
			$body['due_at'] = (string) $args['due_at'] . 'T17:00:00';
		}
		if ( isset( $args['campaign'] ) ) {
			$body['campaign_id'] = (int) $args['campaign'];
		}
		if ( isset( $args['template'] ) ) {
			$body['template_id'] = (int) $args['template'];
		}

		$created = $this->rest->call( 'POST', '/tasks', $body );
		$id      = is_array( $created ) ? (int) ( $created['id'] ?? 0 ) : 0;
		if ( $id <= 0 ) {
			throw new AbilityError( 'eorb_create_failed', __( 'The task couldn\'t be created.', 'editorialorbit' ), 'error' );
		}

		if ( isset( $args['labels'] ) && is_array( $args['labels'] ) && array() !== $args['labels'] ) {
			$labels = array();
			foreach ( $args['labels'] as $type => $names ) {
				$labels[ (string) $type ] = array_map( 'sanitize_title', array_map( 'strval', (array) $names ) );
			}
			$patched = $this->rest->dispatch( 'PATCH', '/tasks/' . $id, array( 'labels' => $labels ) );
			if ( $patched->is_error() ) {
				$this->rest->dispatch( 'DELETE', '/tasks/' . $id, array( 'force' => true ) );
				$error = RestBridge::error_of( $patched, false );
				throw $error; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON to agents.
			}
		}

		$notes = trim( (string) ( $args['brief_notes'] ?? '' ) );
		if ( '' !== $notes && $this->rest->has_route( '/tasks/(?P<id>\d+)/brief' ) ) {
			$this->rest->dispatch( 'PUT', '/tasks/' . $id . '/brief', array( 'sections' => array( 'objective' => sanitize_textarea_field( $notes ) ) ) );
		}

		$summary = RestBridge::summary( $this->rest->task( $id ) );

		return new AbilityResult(
			$summary,
			/* translators: 1: reference, 2: title, 3: link. */
			sprintf( __( 'Created %1$s "%2$s": %3$s', 'editorialorbit' ), $summary['ref'], $summary['title'], $summary['url'] ),
			$id
		);
	}
}
