<?php
/**
 * Token use and cost of one AI call (providers.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * `cost_usd` is null when the provider can't report it (wp_core).
 */
final class AiUsage {

	/**
	 * Build it.
	 *
	 * @param int        $input_tokens  Input tokens.
	 * @param int        $output_tokens Output tokens.
	 * @param float|null $cost_usd      Cost in US dollars.
	 */
	public function __construct(
		public readonly int $input_tokens,
		public readonly int $output_tokens,
		public readonly ?float $cost_usd = null,
	) {}
}
