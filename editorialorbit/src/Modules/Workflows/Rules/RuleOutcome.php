<?php
/**
 * The answer of a rule for one task (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * `applies` (no rule, or it matched), `skipped` (it didn't: the step is skipped or the reviewer
 * row shows "Not needed", with `reason`) or `unknown` (a condition names something deleted:
 * treated as `applies`, fail closed, WF rule 17). Same values as `eorb_step_reviews.rule_result`.
 */
final class RuleOutcome {

	public const APPLIES = 'applies';
	public const SKIPPED = 'skipped';
	public const UNKNOWN = 'unknown';

	/**
	 * Build the outcome.
	 *
	 * @param string   $result  `applies`, `skipped` or `unknown`.
	 * @param string   $reason  "Rule didn't match: Content type isn't Product claims" when skipped, else ''.
	 * @param string[] $missing What couldn't be checked, in words ("label type content_type"), when unknown.
	 */
	public function __construct(
		public readonly string $result,
		public readonly string $reason = '',
		public readonly array $missing = array()
	) {}

	/**
	 * No rule, or it matched.
	 */
	public static function applies(): self {
		return new self( self::APPLIES );
	}

	/**
	 * Whether the step runs or the reviewer is asked (`applies` and `unknown`).
	 */
	public function applies_to_task(): bool {
		return self::SKIPPED !== $this->result;
	}
}
