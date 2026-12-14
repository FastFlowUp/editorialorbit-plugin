<?php
/**
 * What an ability returns: structured output, a short text summary and the task it touched.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * The structured output matches the ability's output schema (MCP `structuredContent`).
 */
final class AbilityResult {

	/**
	 * Build the result.
	 *
	 * @param array<string, mixed> $data    Structured output.
	 * @param string               $summary One or two sentences for `content[0].text`.
	 * @param int|null             $task_id Task the call was about (call log).
	 */
	public function __construct( public readonly array $data, public readonly string $summary, public readonly ?int $task_id = null ) {
	}
}
