<?php
/**
 * Fixed-window rate limits and short locks in transients (security.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * `hit( 'eorb_rl_ai_u_7', 10 )` counts one request in the current 60-second window and says
 * whether it is allowed; `retry_after()` is the seconds left in that window. `lock()` takes a
 * named lock for a while (one in-flight AI call per user and feature) and `unlock()` frees it.
 *
 * Transients are good enough here: an object cache makes them exact, and without one a race
 * can let one extra request through, which the monthly cap still bounds.
 */
final class RateLimiter {

	/**
	 * Window length in seconds.
	 */
	public const WINDOW = 60;

	/**
	 * Current Unix time (tests swap it).
	 *
	 * @var Closure
	 * @phpstan-var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the limiter.
	 *
	 * @param Closure|null $clock `fn(): int`.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Count one request against `$key`; false when the limit is already used up (not counted).
	 *
	 * @param string $key   Transient key (≤ 172 characters).
	 * @param int    $limit Requests allowed per window.
	 */
	public function hit( string $key, int $limit ): bool {
		$now   = ( $this->clock )();
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || $now - (int) $state['start'] >= self::WINDOW ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $state['count'] >= $limit ) {
			return false;
		}

		$state['count'] = (int) $state['count'] + 1;
		set_transient( $key, $state, self::WINDOW );

		return true;
	}

	/**
	 * Seconds until the window of `$key` ends (at least 1).
	 *
	 * @param string $key Transient key.
	 */
	public function retry_after( string $key ): int {
		$state = get_transient( $key );
		if ( ! is_array( $state ) || ! isset( $state['start'] ) ) {
			return 1;
		}

		return max( 1, self::WINDOW - ( ( $this->clock )() - (int) $state['start'] ) );
	}

	/**
	 * Take a lock; false when someone holds it.
	 *
	 * @param string $key     Transient key.
	 * @param int    $seconds How long the lock lasts at most.
	 */
	public function lock( string $key, int $seconds ): bool {
		$held = get_transient( $key );
		if ( false !== $held && (int) $held > ( $this->clock )() ) {
			return false;
		}
		set_transient( $key, ( $this->clock )() + $seconds, $seconds );

		return true;
	}

	/**
	 * Free a lock.
	 *
	 * @param string $key Transient key.
	 */
	public function unlock( string $key ): void {
		delete_transient( $key );
	}
}
