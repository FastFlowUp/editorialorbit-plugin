<?php
/**
 * One checklist rule (EO-WF-015; overview.md §2 "the free plugin owns the contracts").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * A rule a workflow's checklist can list. Rules are registered by class name through
 * `eorb_checklist_rules` (hooks.md §1.3) and built without arguments, so everything they
 * read comes in the ChecklistSubject. Pro ships the built-in rules (featured image, alt
 * text, excerpt, word count, required labels and fields, brief attached, focus keyword).
 */
interface ChecklistRule {

	/**
	 * The stored key, e.g. `word_count` (`^[a-z0-9_]{1,40}$`).
	 */
	public function key(): string;

	/**
	 * The rule's name in the builder's picker ("Word count").
	 */
	public function name(): string;

	/**
	 * The line people see for one configured rule ("Between 600 and 2,000 words").
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string;

	/**
	 * What the builder asks for: `none`, `range` (`min`, `max`), `score` (`min`, 0–100),
	 * `label_types` (`types[]`) or `fields` (`fields[]`).
	 */
	public function args_type(): string;

	/**
	 * Check and normalise the arguments sent by the builder.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed> Clean arguments.
	 * @throws InvalidArgumentException With a plain message when they're wrong.
	 */
	public function clean_args( array $args ): array;

	/**
	 * Whether the rule can be checked on this site (e.g. an SEO plugin is active). A rule
	 * that isn't available is shown as skipped and never blocks (TC-WF-015f).
	 */
	public function available(): bool;

	/**
	 * Where the fix is: `write`, `details` or `` (no link).
	 */
	public function fix(): string;

	/**
	 * Evaluate the rule.
	 *
	 * @param ChecklistSubject     $subject What is checked.
	 * @param array<string, mixed> $args    Clean arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome;
}
