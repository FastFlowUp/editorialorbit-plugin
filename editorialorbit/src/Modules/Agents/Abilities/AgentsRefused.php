<?php
/**
 * A refusal of the whole call (kill switch, rate limit, internal error): an HTTP status, not a
 * tool result (agents.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * `403 eorb_agents_off`, `429 eorb_agent_rate_limited` (with `limit`, `retry_after`) or
 * `500 eorb_internal_error` (the message is the reference ID).
 */
final class AgentsRefused extends RuntimeException {

	/**
	 * Build the refusal.
	 *
	 * @param string               $error_code Code.
	 * @param string               $text       Message.
	 * @param int                  $status     HTTP status.
	 * @param array<string, mixed> $data       Extra data.
	 */
	public function __construct( public readonly string $error_code, string $text, public readonly int $status, public readonly array $data = array() ) {
		parent::__construct( $text );
	}
}
