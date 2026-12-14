<?php
/**
 * Fixed-window rate limits for agents (agents.md §7, EO-AGT-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Counters live in the object cache when one persists, else in transients
 * (`eorb_agt_rl_{scope}_{id}_{window}`, TTL = window). Every call counts against the site limit,
 * refused or not.
 */
class RateLimiter {

	public const GROUP = 'eorb_agents';

	/**
	 * Failed sign-ins per IP in 5 minutes before the IP waits 15 minutes.
	 */
	public const AUTH_FAILURES = 20;

	/**
	 * Registrations per IP an hour.
	 */
	public const REGISTRATIONS = 10;

	/**
	 * Rate-limited calls of one agent in an hour that notify administrators (once).
	 */
	public const NOTIFY_AT = 10;

	/**
	 * Clock.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the limiter.
	 *
	 * @param AgentsSettings $settings Settings.
	 * @param Closure|null   $clock  Clock (tests).
	 */
	public function __construct( private AgentsSettings $settings, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Count a call and say whether it may run.
	 *
	 * @param int    $agent_id Connection (0: none).
	 * @param bool   $write    Whether the ability writes.
	 * @param string $ability  Ability.
	 * @return array{allowed: bool, limit: string|null, retry_after: int, remaining: int, reset: int, max: int}
	 */
	public function hit( int $agent_id, bool $write, string $ability ): array {
		$limits = $this->settings->limits();
		$now    = ( $this->clock )();
		$minute = (int) floor( $now / 60 );
		$hour   = (int) floor( $now / 3600 );

		$site   = $this->incr( 'site', 0, 'm' . $minute, 60 );
		$agent  = $this->incr( 'agent', $agent_id, 'm' . $minute, 60 );
		$out    = array(
			'allowed'     => true,
			'limit'       => null,
			'retry_after' => 0,
			'remaining'   => max( 0, $limits['calls_per_min'] - $agent ),
			'reset'       => 60 - ( $now % 60 ),
			'max'         => $limits['calls_per_min'],
		);
		$refuse = static function ( string $limit, int $retry ) use ( &$out ): void {
			$out['allowed']     = false;
			$out['limit']       = $limit;
			$out['retry_after'] = max( 1, $retry );
		};

		if ( $site > $limits['site_calls_per_min'] ) {
			$refuse( 'site_calls_per_min', 60 - ( $now % 60 ) );
		} elseif ( $agent > $limits['calls_per_min'] ) {
			$refuse( 'calls_per_min', 60 - ( $now % 60 ) );
		} elseif ( $write ) {
			$writes = $this->incr( 'writes', $agent_id, 'h' . $hour, 3600 );
			if ( $writes > $limits['writes_per_hour'] ) {
				$refuse( 'writes_per_hour', 3600 - ( $now % 3600 ) );
			} elseif ( 'create-task' === $ability ) {
				/**
				 * Filters how many tasks one agent may create in an hour (EO-AGT-010).
				 *
				 * @param int $max Default from the settings (20).
				 */
				$max     = (int) apply_filters( 'eorb_agent_creates_per_hour', $limits['creates_per_hour'] );
				$creates = $this->incr( 'creates', $agent_id, 'h' . $hour, 3600 );
				if ( $creates > $max ) {
					$refuse( 'creates_per_hour', 3600 - ( $now % 3600 ) );
				}
			}
		}

		return $out;
	}

	/**
	 * Count one rate-limited call; true on the one that should notify administrators.
	 *
	 * @param int $agent_id Connection.
	 */
	public function note_limited( int $agent_id ): bool {
		$hour = (int) floor( ( $this->clock )() / 3600 );

		return self::NOTIFY_AT === $this->incr( 'limited', $agent_id, 'h' . $hour, 3600 );
	}

	/**
	 * Whether an IP is waiting after too many failed sign-ins; counts a failure when asked.
	 *
	 * @param string $ip     Address.
	 * @param bool   $failed Count a failure now.
	 */
	public function auth_blocked( string $ip, bool $failed = false ): bool {
		$key = 'eorb_agt_rl_block_' . md5( $ip );
		if ( false !== $this->get( $key ) ) {
			return true;
		}
		if ( ! $failed ) {
			return false;
		}
		$window = (int) floor( ( $this->clock )() / 300 );
		if ( $this->incr( 'authfail', crc32( $ip ), 'f' . $window, 300 ) >= self::AUTH_FAILURES ) {
			$this->set( $key, 1, 15 * MINUTE_IN_SECONDS );
			return true;
		}

		return false;
	}

	/**
	 * Count a registration from an IP; false over 10 an hour.
	 *
	 * @param string $ip Address.
	 */
	public function registration_allowed( string $ip ): bool {
		$hour = (int) floor( ( $this->clock )() / 3600 );

		return $this->incr( 'register', crc32( $ip ), 'h' . $hour, 3600 ) <= self::REGISTRATIONS;
	}

	/**
	 * Increment a counter and return its new value.
	 *
	 * @param string $scope  Scope.
	 * @param int    $id     ID.
	 * @param string $window Window key.
	 * @param int    $ttl    Seconds.
	 */
	private function incr( string $scope, int $id, string $window, int $ttl ): int {
		$key = sprintf( 'eorb_agt_rl_%s_%d_%s', $scope, $id, $window );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, $ttl );
			$value = wp_cache_incr( $key, 1, self::GROUP );

			return is_int( $value ) ? $value : 1;
		}
		$value = (int) get_transient( $key ) + 1;
		set_transient( $key, $value, $ttl );

		return $value;
	}

	/**
	 * Read a flag.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	private function get( string $key ) {
		return wp_using_ext_object_cache() ? wp_cache_get( $key, self::GROUP ) : get_transient( $key );
	}

	/**
	 * Set a flag.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   Seconds.
	 */
	private function set( string $key, $value, int $ttl ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $key, $value, self::GROUP, $ttl );
			return;
		}
		set_transient( $key, $value, $ttl );
	}
}
