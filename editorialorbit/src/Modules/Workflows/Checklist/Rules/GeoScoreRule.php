<?php
/**
 * Checklist rule "AI search readiness at least N" (EO-AI-012, EO-WF-015; M4-T36).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Geo\GeoService;
use EditorialOrbit\Plugin;
use InvalidArgumentException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments `{min}` (0–100, default 50 = OK). Reads the AI search readiness result for the
 * task's current content hash (`eorb_check_results`, `check_key = geo`), computing it when
 * missing; works with the AI module off. Tasks without editor content fail with a sentence.
 */
final class GeoScoreRule extends BaseRule {

	/**
	 * The lowest score when none is set (the start of OK).
	 */
	public const DEFAULT_MIN = 50;

	/**
	 * Reads the score of a task: `fn( int $task_id ): ?int`. Tests swap it.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $reader = null;

	/**
	 * Key.
	 */
	public function key(): string {
		return 'geo_score';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'AI search readiness', 'editorialorbit' );
	}

	/**
	 * "AI search readiness at least 50".
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string {
		/* translators: %d: lowest score, 0–100. */
		return sprintf( __( 'AI search readiness at least %d', 'editorialorbit' ), self::min( $args ) );
	}

	/**
	 * One score.
	 */
	public function args_type(): string {
		return 'score';
	}

	/**
	 * `{min}`, a whole number from 0 to 100.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When it's not a whole number from 0 to 100.
	 */
	public function clean_args( array $args ): array {
		$value = $args['min'] ?? null;
		if ( null === $value || '' === $value ) {
			return array( 'min' => self::DEFAULT_MIN );
		}
		if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 || (int) $value > 100 ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "60" and 60.0 are whole numbers.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
			throw new InvalidArgumentException( __( 'Use a whole number from 0 to 100.', 'editorialorbit' ) );
		}

		return array( 'min' => (int) $value );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		$score = null === $subject->task ? null : self::score( $subject->task->id );
		if ( null === $score ) {
			return ChecklistOutcome::fail( __( 'No AI search readiness score yet. Write the post in EditorialOrbit so the checks can run.', 'editorialorbit' ) );
		}
		$min = self::min( $args );

		return $score >= $min
			? ChecklistOutcome::pass()
			/* translators: 1: score, 2: lowest score. */
			: ChecklistOutcome::fail( sprintf( __( 'AI search readiness is %1$d; it needs at least %2$d.', 'editorialorbit' ), $score, $min ) );
	}

	/**
	 * Replace how the score is read (tests); null restores the default.
	 *
	 * @param \Closure|null $reader `fn( int $task_id ): ?int`.
	 */
	public static function set_reader( ?\Closure $reader ): void {
		self::$reader = $reader;
	}

	/**
	 * The lowest score from clean arguments.
	 *
	 * @param array<string, mixed> $args Arguments.
	 */
	private static function min( array $args ): int {
		return isset( $args['min'] ) && is_int( $args['min'] ) ? $args['min'] : self::DEFAULT_MIN;
	}

	/**
	 * The task's current score, or null.
	 *
	 * @param int $task_id Task.
	 */
	private static function score( int $task_id ): ?int {
		if ( null !== self::$reader ) {
			$value = ( self::$reader )( $task_id );

			return is_int( $value ) ? $value : null;
		}
		try {
			$container = Plugin::instance()->container();
			$task      = $container->get( \EditorialOrbit\Modules\Plan\Tasks\TaskRepository::class )->get( $task_id );
			$result    = null === $task ? null : $container->get( GeoService::class )->for_task( $task );
		} catch ( Throwable $error ) {
			return null;
		}

		return is_array( $result ) && is_int( $result['score'] ?? null ) ? $result['score'] : null;
	}
}
