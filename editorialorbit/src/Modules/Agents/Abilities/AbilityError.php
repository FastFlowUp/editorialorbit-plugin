<?php
/**
 * A refusal or failure an agent sees as a tool result with `isError: true` (agents.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the same plain message the UI shows, its code (`eorb_forbidden`, `eorb_publish_gate`, …)
 * and whether it counts as a refusal (`refused`) or a failure (`error`) in the call log.
 */
final class AbilityError extends RuntimeException {

	/**
	 * Build the error.
	 *
	 * @param string               $error_code Machine-readable code.
	 * @param string               $text       Plain message.
	 * @param string               $result     `refused` or `error`.
	 * @param array<string, mixed> $data       Extra data for the agent (e.g. `missing`).
	 */
	public function __construct( public readonly string $error_code, string $text, public readonly string $result = 'refused', public readonly array $data = array() ) {
		parent::__construct( $text );
	}

	/**
	 * "Task not found", the same answer for a missing task and one the person can't view.
	 */
	public static function task_not_found(): self {
		return new self( 'eorb_not_found', __( 'Task not found', 'editorialorbit' ) );
	}
}
