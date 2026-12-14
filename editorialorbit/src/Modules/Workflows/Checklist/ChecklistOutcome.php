<?php
/**
 * The outcome of one checklist rule (EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

defined( 'ABSPATH' ) || exit;

/**
 * `pass`, `fail` or `skipped` (the rule couldn't be checked; it never blocks), with a short
 * detail sentence ("1,182 words", "2 images have no alt text").
 */
final class ChecklistOutcome {

	public const PASS    = 'pass';
	public const FAIL    = 'fail';
	public const SKIPPED = 'skipped';

	/**
	 * Build an outcome.
	 *
	 * @param string $status `pass`, `fail` or `skipped`.
	 * @param string $detail Short sentence for people.
	 */
	private function __construct( public readonly string $status, public readonly string $detail ) {}

	/**
	 * The rule passed.
	 *
	 * @param string $detail Detail.
	 */
	public static function pass( string $detail = '' ): self {
		return new self( self::PASS, $detail );
	}

	/**
	 * The rule failed.
	 *
	 * @param string $detail Detail.
	 */
	public static function fail( string $detail = '' ): self {
		return new self( self::FAIL, $detail );
	}

	/**
	 * The rule couldn't be checked.
	 *
	 * @param string $detail Detail.
	 */
	public static function skipped( string $detail = '' ): self {
		return new self( self::SKIPPED, $detail );
	}

	/**
	 * Whether it counts as passed (skipped rules never block).
	 */
	public function passed(): bool {
		return self::FAIL !== $this->status;
	}
}
