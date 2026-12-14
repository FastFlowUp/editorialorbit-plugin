<?php
/**
 * Checklist rule "Required labels" (EO-WF-015).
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
 * Arguments `{types: [label type slug]}`: each type needs at least one label on the task.
 */
final class RequiredLabelsRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'required_labels';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Required labels', 'editorialorbit' );
	}

	/**
	 * "Labels set: Content pillar, Audience".
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string {
		$names = ChecklistFeature::label_type_names();
		$types = is_array( $args['types'] ?? null ) ? $args['types'] : array();
		$list  = array_map( static fn( $slug ): string => $names[ (string) $slug ] ?? (string) $slug, $types );

		/* translators: %s: label type names, comma-separated. */
		return array() === $list ? $this->name() : sprintf( __( 'Labels set: %s', 'editorialorbit' ), implode( ', ', $list ) );
	}

	/**
	 * Label types.
	 */
	public function args_type(): string {
		return 'label_types';
	}

	/**
	 * Fixed on the Details tab.
	 */
	public function fix(): string {
		return 'details';
	}

	/**
	 * `{types: [slug]}`, each an existing label type.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When none is chosen or one doesn't exist.
	 */
	public function clean_args( array $args ): array {
		$names = ChecklistFeature::label_type_names();
		$types = is_array( $args['types'] ?? null ) ? array_values( array_unique( array_filter( $args['types'], 'is_string' ) ) ) : array();
		if ( array() === $types ) {
			throw new InvalidArgumentException( __( 'Choose at least one label type.', 'editorialorbit' ) );
		}
		foreach ( $types as $slug ) {
			if ( ! isset( $names[ $slug ] ) ) {
				throw new InvalidArgumentException( __( 'Choose label types that exist.', 'editorialorbit' ) );
			}
		}

		return array( 'types' => $types );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$labels  = $subject->labels();
		$names   = ChecklistFeature::label_type_names();
		$missing = array();
		foreach ( is_array( $args['types'] ?? null ) ? $args['types'] : array() as $slug ) {
			if ( empty( $labels[ (string) $slug ] ) ) {
				$missing[] = $names[ (string) $slug ] ?? (string) $slug;
			}
		}

		/* translators: %s: label type names, comma-separated. */
		return array() === $missing ? ChecklistOutcome::pass() : ChecklistOutcome::fail( sprintf( __( 'Missing: %s', 'editorialorbit' ), implode( ', ', $missing ) ) );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
