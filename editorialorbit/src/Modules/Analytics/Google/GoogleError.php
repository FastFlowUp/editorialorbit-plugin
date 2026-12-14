<?php
/**
 * A failed Google API call.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries Google's status and reason so the sync can decide: retry with backoff (429, 5xx,
 * `RESOURCE_EXHAUSTED`), stop and ask to reconnect (`invalid_grant`, 401/403 on the token or a
 * revoked service account, EO-ANA-010), or give up on this request.
 */
final class GoogleError extends RuntimeException {

	/**
	 * Build the error.
	 *
	 * @param string $message   Google's message (shown to admins).
	 * @param int    $status    HTTP status (0 for a network error).
	 * @param string $reason    Google's reason or error code (`invalid_grant`, `PERMISSION_DENIED`, …).
	 * @param bool   $reconnect Whether the credentials no longer work.
	 */
	public function __construct( string $message, public readonly int $status = 0, public readonly string $reason = '', public readonly bool $reconnect = false ) {
		parent::__construct( $message );
	}

	/**
	 * Whether trying again later may work (rate limits, quota, server errors, network).
	 */
	public function is_retryable(): bool {
		return ! $this->reconnect && ( 0 === $this->status || 429 === $this->status || $this->status >= 500 || 'RESOURCE_EXHAUSTED' === $this->reason );
	}
}
