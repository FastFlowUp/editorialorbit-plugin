<?php
/**
 * Checklist rule "Word count between X and Y" (EO-WF-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages become REST errors sent as JSON; screens escape them.

/**
 * Arguments `{min?, max?}` (at least one; whole numbers up to 100,000). Words are counted the
 * way the editor's strip counts them.
 */
final class WordCountRule extends BaseRule {

	/**
	 * Highest number accepted.
	 */
	public const MAX = 100000;

	/**
	 * Key.
	 */
	public function key(): string {
		return 'word_count';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'Word count', 'editorialorbit' );
	}

	/**
	 * "Between 600 and 2,000 words", "At least 600 words", "Up to 2,000 words".
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string {
		$min = isset( $args['min'] ) && is_int( $args['min'] ) ? $args['min'] : null;
		$max = isset( $args['max'] ) && is_int( $args['max'] ) ? $args['max'] : null;

		if ( null !== $min && null !== $max ) {
			/* translators: 1: fewest words, 2: most words. */
			return sprintf( __( 'Between %1$s and %2$s words', 'editorialorbit' ), number_format_i18n( $min ), number_format_i18n( $max ) );
		}
		if ( null !== $min ) {
			/* translators: %s: fewest words. */
			return sprintf( __( 'At least %s words', 'editorialorbit' ), number_format_i18n( $min ) );
		}
		if ( null !== $max ) {
			/* translators: %s: most words. */
			return sprintf( __( 'Up to %s words', 'editorialorbit' ), number_format_i18n( $max ) );
		}

		return $this->name();
	}

	/**
	 * A range.
	 */
	public function args_type(): string {
		return 'range';
	}

	/**
	 * `{min?, max?}`.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When neither is set or they're out of order.
	 */
	public function clean_args( array $args ): array {
		$clean = array();
		foreach ( array( 'min', 'max' ) as $key ) {
			$value = $args[ $key ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 || (int) $value > self::MAX ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "600" and 600.0 are whole numbers.
				/* translators: %s: highest number. */
				throw new InvalidArgumentException( sprintf( __( 'Use a whole number from 0 to %s.', 'editorialorbit' ), number_format_i18n( self::MAX ) ) );
			}
			$clean[ $key ] = (int) $value;
		}

		if ( array() === $clean ) {
			throw new InvalidArgumentException( __( 'Set the fewest words, the most words, or both.', 'editorialorbit' ) );
		}
		if ( isset( $clean['min'], $clean['max'] ) && $clean['min'] > $clean['max'] ) {
			throw new InvalidArgumentException( __( 'The fewest words must be less than the most words.', 'editorialorbit' ) );
		}

		return $clean;
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$words = $subject->word_count();
		$min   = isset( $args['min'] ) && is_int( $args['min'] ) ? $args['min'] : null;
		$max   = isset( $args['max'] ) && is_int( $args['max'] ) ? $args['max'] : null;
		/* translators: %s: number of words. */
		$count = sprintf( _n( '%s word', '%s words', $words, 'editorialorbit' ), number_format_i18n( $words ) );

		if ( null !== $min && $words < $min ) {
			/* translators: 1: "1,182 words", 2: words still needed. */
			return ChecklistOutcome::fail( sprintf( __( '%1$s. Add %2$s more.', 'editorialorbit' ), $count, number_format_i18n( $min - $words ) ) );
		}
		if ( null !== $max && $words > $max ) {
			/* translators: 1: "1,950 words", 2: words to remove. */
			return ChecklistOutcome::fail( sprintf( __( '%1$s. Remove %2$s.', 'editorialorbit' ), $count, number_format_i18n( $words - $max ) ) );
		}

		return ChecklistOutcome::pass( $count );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
