<?php
/**
 * Rate limits, the per-user lock and the monthly cap, checked before every provider call
 * (security.md §4, EO-AI-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use Closure;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors).

/**
 * `check()` refuses before any provider call:
 * 1. one call in flight per user and feature (`eorb_ai_lock_{user}_{feature}`, 65 s) →
 *    `409 eorb_ai_busy`;
 * 2. 10 calls a minute per user, 60 per site (settings) → `429 eorb_rate_limited` with
 *    `retry_after`, logged `refused_rate`;
 * 3. the month's usage (site timezone) at or over the cap → `402 eorb_ai_cap_reached`
 *    "This month's AI limit has been reached", logged `refused_cap`.
 *
 * `after_call()` warns people who manage integrations once a month at 80% (option
 * `eorb_ai_cap_warned` holds the month) and fires `eorb_ai_cap_threshold`.
 */
class SpendGuard {

	public const WARNED_OPTION = 'eorb_ai_cap_warned';

	/**
	 * Build the guard.
	 *
	 * @param AiSettings      $settings Settings.
	 * @param UsageRepository $usage    Usage log.
	 * @param RateLimiter     $limiter  Rate limiter.
	 * @param Notifier|null   $notifier Notifications.
	 * @param Closure|null    $clock    `fn(): int` now.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct(
		private AiSettings $settings,
		private UsageRepository $usage,
		private RateLimiter $limiter,
		private ?Notifier $notifier = null,
		private ?Closure $clock = null
	) {
	}

	/**
	 * This month in the site timezone, `YYYY-MM`.
	 */
	public function month(): string {
		return (string) wp_date( 'Y-m', null !== $this->clock ? ( $this->clock )() : time() );
	}

	/**
	 * `{type, value, used, pct}` for this month.
	 *
	 * @param string|null $month `YYYY-MM`, this month when null.
	 * @return array{type: string, value: float, used: float, pct: int}
	 */
	public function cap( ?string $month = null ): array {
		$type   = $this->settings->cap_type();
		$value  = $this->settings->cap_value();
		$totals = $this->usage->month_totals( $month ?? $this->month() );
		$used   = 'tokens' === $type ? (float) $totals['tokens'] : (float) $totals['cost'];
		$pct    = 'none' !== $type && $value > 0 ? (int) floor( $used / $value * 100 ) : 0;

		return array(
			'type'  => $type,
			'value' => $value,
			'used'  => 'tokens' === $type ? $used : round( $used, 2 ),
			'pct'   => $pct,
		);
	}

	/**
	 * Whether the cap is used up.
	 */
	public function cap_reached(): bool {
		$cap = $this->cap();

		return 'none' !== $cap['type'] && $cap['used'] >= $cap['value'];
	}

	/**
	 * Refuse when the user may not call now. Takes the lock; release() frees it.
	 *
	 * @param string   $feature  Feature.
	 * @param int      $user_id  User.
	 * @param string   $provider Provider (for the log).
	 * @param int|null $post_id  Post.
	 * @param int|null $task_id  Task.
	 * @throws RestError `409 eorb_ai_busy`, `429 eorb_rate_limited`, `402 eorb_ai_cap_reached`.
	 */
	public function check( string $feature, int $user_id, string $provider, ?int $post_id = null, ?int $task_id = null ): void {
		$refused = function ( string $status, string $code ) use ( $feature, $user_id, $provider, $post_id, $task_id ): void {
			$this->usage->record(
				array(
					'user_id'    => $user_id,
					'feature'    => $feature,
					'provider'   => $provider,
					'status'     => $status,
					'error_code' => $code,
					'post_id'    => $post_id,
					'task_id'    => $task_id,
				),
				$this->month()
			);
		};

		$user_key = 'eorb_rl_ai_u_' . $user_id;
		if ( ! $this->limiter->hit( $user_key, $this->settings->rate_limit_user() ) ) {
			$refused( 'refused_rate', 'eorb_rate_limited' );
			throw new RestError( 'eorb_rate_limited', __( 'That\'s a lot of AI requests in a minute. Try again shortly.', 'editorialorbit' ), 429, array( 'retry_after' => $this->limiter->retry_after( $user_key ) ) );
		}
		if ( ! $this->limiter->hit( 'eorb_rl_ai_site', $this->settings->rate_limit_site() ) ) {
			$refused( 'refused_rate', 'eorb_rate_limited' );
			throw new RestError( 'eorb_rate_limited', __( 'This site is making a lot of AI requests right now. Try again shortly.', 'editorialorbit' ), 429, array( 'retry_after' => $this->limiter->retry_after( 'eorb_rl_ai_site' ) ) );
		}

		if ( $this->cap_reached() ) {
			$refused( 'refused_cap', 'eorb_ai_cap_reached' );
			throw new RestError( 'eorb_ai_cap_reached', __( 'This month\'s AI limit has been reached.', 'editorialorbit' ), 402 );
		}

		if ( ! $this->limiter->lock( self::lock_key( $user_id, $feature ), 65 ) ) {
			throw new RestError( 'eorb_ai_busy', __( 'This is already running. Wait for it to finish.', 'editorialorbit' ), 409 );
		}
	}

	/**
	 * Free the per-user lock.
	 *
	 * @param string $feature Feature.
	 * @param int    $user_id User.
	 */
	public function release( string $feature, int $user_id ): void {
		$this->limiter->unlock( self::lock_key( $user_id, $feature ) );
	}

	/**
	 * After a billed call: the 80% warning, once a month.
	 */
	public function after_call(): void {
		$cap = $this->cap();
		if ( 'none' === $cap['type'] || $cap['pct'] < 80 ) {
			return;
		}
		$month = $this->month();
		if ( get_option( self::WARNED_OPTION ) === $month ) {
			return;
		}
		update_option( self::WARNED_OPTION, $month, false );

		/**
		 * Fires once a month when AI use reaches 80% of the cap.
		 *
		 * @param int    $pct   Percent used.
		 * @param string $month `YYYY-MM`.
		 */
		do_action( 'eorb_ai_cap_threshold', $cap['pct'], $month );

		if ( null !== $this->notifier ) {
			$this->notifier->notify(
				'ai_cap_80',
				$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
				array(
					'actor_id'    => 0,
					'object_type' => 'settings',
					'object_id'   => 0,
					'capability'  => 'eorb_manage_integrations',
					'link'        => 'admin.php?page=eorb-settings&tab=ai',
					'vars'        => array( 'pct' => (string) $cap['pct'] ),
				)
			);
		}
	}

	/**
	 * The lock key.
	 *
	 * @param int    $user_id User.
	 * @param string $feature Feature.
	 */
	private static function lock_key( int $user_id, string $feature ): string {
		return 'eorb_ai_lock_' . $user_id . '_' . $feature;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
