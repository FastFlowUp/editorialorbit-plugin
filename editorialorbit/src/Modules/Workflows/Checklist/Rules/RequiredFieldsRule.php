<?php
/**
 * Checklist rule "Required custom fields" (EO-WF-015, R174).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages become REST errors sent as JSON; screens escape them.

/**
 * Arguments `{fields: [field key]}`: each field needs a value. Empty fields are found the same
 * way as fields required at a step (`eorb_step_required_fields`, EO-WF-020).
 */
final class RequiredFieldsRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'required_fields';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Required custom fields', 'editorialorbit' );
	}

	/**
	 * "Fields filled in: Customer quote".
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string {
		$names  = ChecklistFeature::field_names();
		$fields = is_array( $args['fields'] ?? null ) ? $args['fields'] : array();
		$list   = array_map( static fn( $key ): string => $names[ (string) $key ] ?? (string) $key, $fields );

		/* translators: %s: field names, comma-separated. */
		return array() === $list ? $this->name() : sprintf( __( 'Fields filled in: %s', 'editorialorbit' ), implode( ', ', $list ) );
	}

	/**
	 * Custom fields.
	 */
	public function args_type(): string {
		return 'fields';
	}

	/**
	 * Fixed on the Details tab.
	 */
	public function fix(): string {
		return 'details';
	}

	/**
	 * `{fields: [key]}`, each an existing field.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When none is chosen or one doesn't exist.
	 */
	public function clean_args( array $args ): array {
		$names  = ChecklistFeature::field_names();
		$fields = is_array( $args['fields'] ?? null ) ? array_values( array_unique( array_filter( $args['fields'], 'is_string' ) ) ) : array();
		if ( array() === $fields ) {
			throw new InvalidArgumentException( __( 'Choose at least one field.', 'editorialorbit' ) );
		}
		foreach ( $fields as $key ) {
			if ( ! isset( $names[ $key ] ) ) {
				throw new InvalidArgumentException( __( 'Choose fields that exist.', 'editorialorbit' ) );
			}
		}

		return array( 'fields' => $fields );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$fields = is_array( $args['fields'] ?? null ) ? array_values( $args['fields'] ) : array();
		if ( null === $subject->task || array() === $fields ) {
			return ChecklistOutcome::pass();
		}

		/** This filter is documented in editorialorbit/src/Modules/Workflows/Runs/WorkflowService.php */
		$required = apply_filters(
			'eorb_step_required_fields',
			array(
				'labels' => array(),
				'fields' => $fields,
			),
			null,
			$subject->task
		);
		$missing  = array();
		foreach ( is_array( $required ) && is_array( $required['missing'] ?? null ) ? $required['missing'] : array() as $item ) {
			if ( is_array( $item ) && 'field' === ( $item['type'] ?? '' ) ) {
				$missing[] = (string) ( $item['label'] ?? $item['key'] ?? '' );
			}
		}

		/* translators: %s: field names, comma-separated. */
		return array() === $missing ? ChecklistOutcome::pass() : ChecklistOutcome::fail( sprintf( __( 'Missing: %s', 'editorialorbit' ), implode( ', ', $missing ) ) );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
