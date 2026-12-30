<?php
/**
 * "Ask for a brief first" per post type (`eorb_settings_workflows.require_brief`, EO-BRF-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

/**
 * With the setting on for a task's post type, a task without a brief can't change status
 * (`PATCH /tasks/{id}`, board drag: `409 eorb_transition_invalid`), can't be submitted or have
 * its step completed (`missing[]` of the step), and can't start drafting (`409
 * eorb_brief_incomplete`). Each refusal lists `{type: brief, key: brief, label: Brief}` and
 * says "Add a brief first". Hooked only while the Briefs module is on, so turning Briefs off
 * stops the check and keeps the briefs (BRF rule 5).
 */
class RequireBrief {

	/**
	 * Settings option of the Steps tab (settings-schema.md §3).
	 */
	private const OPTION = 'eorb_settings_workflows';

	/**
	 * Whether the post type asks for a brief first.
	 *
	 * @param string $post_type Post type.
	 */
	public function required_for( string $post_type ): bool {
		$settings = get_option( self::OPTION, array() );
		$map      = is_array( $settings ) && isset( $settings['require_brief'] ) && is_array( $settings['require_brief'] ) ? $settings['require_brief'] : array();

		return ! empty( $map[ $post_type ] );
	}

	/**
	 * The missing brief, as a `missing[]` item, or an empty list.
	 *
	 * @param Task $task Task.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	public function missing( Task $task ): array {
		if ( $task->has_brief || ! $this->required_for( $task->post_type ) ) {
			return array();
		}

		return array( self::item() );
	}

	/**
	 * The `missing[]` item for "no brief".
	 *
	 * @return array{type: string, key: string, label: string}
	 */
	public static function item(): array {
		return array(
			'type'  => 'brief',
			'key'   => 'brief',
			'label' => __( 'Brief', 'editorialorbit' ),
		);
	}

	/**
	 * "Add a brief first".
	 */
	public static function message(): string {
		return __( 'Add a brief first.', 'editorialorbit' );
	}

	/**
	 * `eorb_step_required_fields` (priority 20, after the module's fields): add the brief to what the
	 * step is missing, for Submit and Complete step.
	 *
	 * @param mixed $required `labels[]`, `fields[]`, `missing[]`.
	 * @param mixed $step     Step.
	 * @param mixed $task     Task.
	 * @return mixed
	 */
	public function step_required_fields( $required, $step, $task ) {
		unset( $step );
		if ( ! $task instanceof Task ) {
			return $required;
		}

		$missing = $this->missing( $task );
		if ( array() === $missing ) {
			return $required;
		}

		$required            = is_array( $required ) ? $required : array();
		$required['missing'] = array_merge( isset( $required['missing'] ) && is_array( $required['missing'] ) ? $required['missing'] : array(), $missing );

		return $required;
	}

	/**
	 * `eorb_status_change_missing`: refuse a status change of a task without a brief.
	 *
	 * @param mixed $missing What is missing so far.
	 * @param mixed $task    Task.
	 * @param mixed $status  New status.
	 * @return mixed
	 */
	public function status_change_missing( $missing, $task, $status ) {
		unset( $status );
		if ( ! $task instanceof Task ) {
			return $missing;
		}

		$add = $this->missing( $task );
		if ( array() === $add ) {
			return $missing;
		}

		foreach ( $add as $index => $item ) {
			$add[ $index ]['message'] = self::message();
		}

		return array_merge( is_array( $missing ) ? $missing : array(), $add );
	}
}
