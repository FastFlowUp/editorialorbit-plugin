<?php
/**
 * One AI result (providers.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Decoded, schema-valid data plus usage.
 */
final class AiResult {

	/**
	 * Build it.
	 *
	 * @param array<string, mixed> $data        Decoded JSON.
	 * @param AiUsage              $usage       Tokens and cost.
	 * @param string               $model       Model used.
	 * @param int                  $duration_ms Duration.
	 */
	public function __construct(
		public readonly array $data,
		public readonly AiUsage $usage,
		public readonly string $model,
		public readonly int $duration_ms,
	) {}
}
