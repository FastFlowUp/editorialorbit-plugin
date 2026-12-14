<?php
/**
 * Fixed-window counters for every sign-in action (auth.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth\Limits;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Counters live in transients (the object cache when present, else `wp_options` with autoload
 * off), named `eorb_auth_rl_{scope}_{hash}`. The hash is `sha256( value . wp_salt( 'nonce' ) )`,
 * so stored names never contain an IP address, a username or an email (TC-AUTH-007g).
 *
 * Other sign-in flows (forgot password, sign-in links, invites, two-step, SSO lookup) use
 * attempt() with a limit name from limits().
 */
final class RateLimiter {

	/**
	 * Transient prefix of every counter.
	 */
	public const PREFIX = 'eorb_auth_rl_';

	/**
	 * Limit names with their default count and window in seconds (auth.md §6). The account+IP
	 * sign-in limit comes from Settings › Sign-in › Lockout instead (`lockout.attempts`).
	 *
	 * @var array<string, array{limit: int, window: int}>
	 */
	public const DEFAULTS = array(
		'login_ip'              => array(
			'limit'  => 20,
			'window' => 900,
		),
		'lost_password_account' => array(
			'limit'  => 3,
			'window' => 3600,
		),
		'lost_password_ip'      => array(
			'limit'  => 10,
			'window' => 3600,
		),
		'sign_in_link_email'    => array(
			'limit'  => 3,
			'window' => 900,
		),
		'sign_in_link_ip'       => array(
			'limit'  => 10,
			'window' => 3600,
		),
		'token_ip'              => array(
			'limit'  => 10,
			'window' => 900,
		),
		'two_step_account'      => array(
			'limit'  => 10,
			'window' => 3600,
		),
		'sso_email_ip'          => array(
			'limit'  => 20,
			'window' => 900,
		),
	);

	/**
	 * Short scope per limit name, used in the transient name.
	 *
	 * @var array<string, string>
	 */
	private const SCOPES = array(
		'login_ip'              => 'ip',
		'lost_password_account' => 'lp',
		'lost_password_ip'      => 'lpip',
		'sign_in_link_email'    => 'ml',
		'sign_in_link_ip'       => 'mlip',
		'token_ip'              => 'tk',
		'two_step_account'      => '2s',
		'sso_email_ip'          => 'sd',
	);

	/**
	 * Returns the current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Filtered limits, built on first use.
	 *
	 * @var array<string, array{limit: int, window: int}>|null
	 */
	private ?array $limits = null;

	/**
	 * Build the limiter.
	 *
	 * @param Closure|null $clock Returns the current Unix time (tests move it).
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * The current Unix time.
	 */
	public function now(): int {
		return ( $this->clock )();
	}

	/**
	 * Every named limit after the `eorb_auth_rate_limits` filter. A filter may lower a limit;
	 * it can't raise it above four times the default.
	 *
	 * @return array<string, array{limit: int, window: int}>
	 */
	public function limits(): array {
		if ( null !== $this->limits ) {
			return $this->limits;
		}

		/**
		 * Filters the sign-in rate limits (auth.md §14).
		 *
		 * @param array<string, array{limit: int, window: int}> $limits Limit name => count and window in seconds.
		 */
		$filtered = (array) apply_filters( 'eorb_auth_rate_limits', self::DEFAULTS );

		$limits = array();
		foreach ( self::DEFAULTS as $name => $default ) {
			$limit = self::number( $filtered[ $name ] ?? null, $default['limit'] );

			$limits[ $name ] = array(
				'limit'  => max( 1, min( $default['limit'] * 4, $limit ) ),
				'window' => $default['window'],
			);
		}

		$this->limits = $limits;

		return $limits;
	}

	/**
	 * One named limit.
	 *
	 * @param string $name Limit name from DEFAULTS.
	 * @return array{limit: int, window: int}
	 */
	public function limit( string $name ): array {
		$limits = $this->limits();

		return $limits[ $name ] ?? array(
			'limit'  => 1,
			'window' => 900,
		);
	}

	/**
	 * Count one attempt against a named limit.
	 *
	 * @param string $name  Limit name from DEFAULTS.
	 * @param string $value What is counted (an IP group, a user ID, an email).
	 * @return bool Whether the attempt is within the limit (false = refuse it).
	 */
	public function attempt( string $name, string $value ): bool {
		$limit = $this->limit( $name );
		$count = $this->hit( self::SCOPES[ $name ] ?? $name, $value, $limit['window'] );

		return $count <= $limit['limit'];
	}

	/**
	 * Whether a named limit is already used up, without counting.
	 *
	 * @param string $name  Limit name from DEFAULTS.
	 * @param string $value What is counted.
	 */
	public function is_exhausted( string $name, string $value ): bool {
		$limit = $this->limit( $name );

		return $this->count( self::SCOPES[ $name ] ?? $name, $value ) >= $limit['limit'];
	}

	/**
	 * Add one to a counter, starting a new window when the last one ended.
	 *
	 * @param string $scope  Short scope (`ua`, `ip`, …).
	 * @param string $value  What is counted.
	 * @param int    $window Window length in seconds.
	 * @return int The count in the current window, this attempt included.
	 */
	public function hit( string $scope, string $value, int $window ): int {
		$key   = $this->key( $scope, $value );
		$now   = $this->now();
		$entry = $this->read( $key );

		if ( null === $entry || $entry['start'] + $window <= $now ) {
			$entry = array(
				'count' => 0,
				'start' => $now,
			);
		}

		++$entry['count'];

		set_transient( $key, $entry, max( 1, $entry['start'] + $window - $now ) );

		return $entry['count'];
	}

	/**
	 * The count in the current window.
	 *
	 * @param string $scope Short scope.
	 * @param string $value What is counted.
	 */
	public function count( string $scope, string $value ): int {
		$entry = $this->read( $this->key( $scope, $value ) );

		return null === $entry ? 0 : $entry['count'];
	}

	/**
	 * Reset a counter.
	 *
	 * @param string $scope Short scope.
	 * @param string $value What is counted.
	 */
	public function clear( string $scope, string $value ): void {
		delete_transient( $this->key( $scope, $value ) );
	}

	/**
	 * The transient name of a counter.
	 *
	 * @param string $scope Short scope.
	 * @param string $value What is counted.
	 */
	public function key( string $scope, string $value ): string {
		return self::PREFIX . $scope . '_' . self::hash( $value );
	}

	/**
	 * Salted SHA-256 of a value, so stored names carry no raw IP address or email.
	 *
	 * @param string $value Value.
	 */
	public static function hash( string $value ): string {
		return hash( 'sha256', $value . wp_salt( 'nonce' ) );
	}

	/**
	 * The `limit` of a filtered row, or the default.
	 *
	 * @param mixed $row      Filtered row.
	 * @param int   $fallback Default.
	 */
	private static function number( $row, int $fallback ): int {
		if ( ! is_array( $row ) || ! isset( $row['limit'] ) || ! is_numeric( $row['limit'] ) ) {
			return $fallback;
		}

		return (int) $row['limit'];
	}

	/**
	 * A stored counter, or null.
	 *
	 * @param string $key Transient name.
	 * @return array{count: int, start: int}|null
	 */
	private function read( string $key ): ?array {
		$entry = get_transient( $key );

		if ( ! is_array( $entry ) || ! isset( $entry['count'], $entry['start'] ) ) {
			return null;
		}

		return array(
			'count' => (int) $entry['count'],
			'start' => (int) $entry['start'],
		);
	}
}
