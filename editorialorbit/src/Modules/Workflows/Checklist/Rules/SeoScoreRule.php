<?php
/**
 * Checklist rule "SEO score at least OK" (EO-WF-033, EO-WF-015; M3-T38).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Plugin;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the last SEO analysis saved with the task's editor content (`eorb_contents.analysis`,
 * written by the Write tab's `yoastseo` worker with each save, R475). `seo_score` is `good`,
 * `ok` or `needs_improvement`; null when no focus keyphrase is set. Posts without editor
 * content (detached, block editor) have no analysis, so the rule fails with a sentence.
 */
final class SeoScoreRule extends BaseRule {

	/**
	 * Scores that pass.
	 */
	public const PASSING = array( 'good', 'ok' );

	/**
	 * Reads the analysis of a task: `fn( int $task_id ): ?array`. Tests swap it.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $reader = null;

	/**
	 * Key.
	 */
	public function key(): string {
		return 'seo_score';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'SEO score at least OK', 'editorialorbit' );
	}

	/**
	 * What to do.
	 */
	public function fix(): string {
		return __( 'Open the SEO panel on the Write tab and fix the problems it lists.', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		unset( $args );
		$analysis = null === $subject->task ? null : self::analysis( $subject->task->id );
		if ( null === $analysis ) {
			return ChecklistOutcome::fail( __( 'No SEO score yet. Open the Write tab so the SEO checks can run.', 'editorialorbit' ) );
		}

		$score = $analysis['seo_score'] ?? null;
		if ( ! is_string( $score ) || '' === $score ) {
			return ChecklistOutcome::fail( __( 'Add a focus keyphrase in the SEO panel to get an SEO score.', 'editorialorbit' ) );
		}

		return in_array( $score, self::PASSING, true )
			? ChecklistOutcome::pass()
			: ChecklistOutcome::fail( __( 'The SEO score needs improvement.', 'editorialorbit' ) );
	}

	/**
	 * Replace how the analysis is read (tests); null restores the default.
	 *
	 * @param \Closure|null $reader `fn( int $task_id ): ?array`.
	 */
	public static function set_reader( ?\Closure $reader ): void {
		self::$reader = $reader;
	}

	/**
	 * The stored analysis of a task's content, or null.
	 *
	 * @param int $task_id Task.
	 * @return array<string, mixed>|null
	 */
	private static function analysis( int $task_id ): ?array {
		if ( null !== self::$reader ) {
			$value = ( self::$reader )( $task_id );

			return is_array( $value ) ? $value : null;
		}

		try {
			$content = Plugin::instance()->container()->get( ContentRepository::class )->find_by_task( $task_id );
		} catch ( Throwable $error ) {
			return null;
		}

		return null !== $content && is_array( $content->analysis ) ? $content->analysis : null;
	}
}
