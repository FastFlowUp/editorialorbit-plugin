<?php
/**
 * `submit-for-review` / `eorb_submit_for_review`: run **Submit for review** (EO-AGT-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * `POST /tasks/{id}/run/submit` as the person: the same required-field checks, the automatic
 * brand-voice check on submit (EO-AI-014) and notifications. When something is missing nothing
 * changes and the agent gets the list.
 */
final class SubmitForReviewAbility extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'submit-for-review';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Submit for review', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Submit a task for review, as Submit for review does in EditorialOrbit. When required fields are missing nothing changes and "missing" lists them.';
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
		return __( 'submit tasks for review', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task' => self::task_ref(),
			'note' => array(
				'type'      => 'string',
				'maxLength' => 1000,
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
				'task'    => self::task_summary_schema(),
				'missing' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			array( 'task', 'missing' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_view_plan' );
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
		if ( isset( $args['note'] ) && '' !== trim( (string) $args['note'] ) ) {
			$body['comment'] = (string) $args['note'];
		}

		$response = $this->rest->dispatch( 'POST', '/tasks/' . $id . '/run/submit', $body );
		if ( $response->is_error() ) {
			$error   = RestBridge::error_of( $response, true );
			$missing = self::missing( $error->data['missing'] ?? array() );
			if ( array() !== $missing ) {
				throw new AbilityError(
					$error->error_code,
					/* translators: %s: comma-separated list of what is missing. */
					sprintf( __( 'Nothing changed. Missing: %s', 'editorialorbit' ), implode( ', ', $missing ) ),
					'refused',
					array( 'missing' => $missing )
				);
			}
			throw $error;
		}

		$summary = RestBridge::summary( $this->rest->task( $id ) );

		return new AbilityResult(
			array(
				'task'    => $summary,
				'missing' => array(),
			),
			/* translators: %s: task reference. */
			sprintf( __( '%s is submitted for review.', 'editorialorbit' ), $summary['ref'] ),
			$id
		);
	}

	/**
	 * What is missing, in words.
	 *
	 * @param mixed $missing `data.missing` of the refusal.
	 * @return list<string>
	 */
	public static function missing( $missing ): array {
		$out = array();
		foreach ( is_array( $missing ) ? $missing : array() as $item ) {
			$out[] = is_array( $item ) ? (string) ( $item['label'] ?? $item['name'] ?? $item['key'] ?? '' ) : (string) $item;
		}

		return array_values( array_filter( $out ) );
	}
}
