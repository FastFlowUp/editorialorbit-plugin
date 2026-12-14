<?php
/**
 * `eorb_daily_digest`: the daily 08:00 run that carries operational admin alerts (jobs.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications\Jobs;

use EditorialOrbit\Core\Notifications\Notifier;

defined( 'ABSPATH' ) || exit;

/**
 * Runs once per site day (option `eorb_digest_sent` holds the last date). Modules contribute
 * their sections on `eorb_daily_digest_run` and send them through the Notifier as admin alerts
 * (`storage_errors` from Storage, `asset_expiring` from Library Pro), only for items not yet
 * notified. Per-user activity digests are Later (CORE scope).
 */
class DailyDigestJob {

	public const HOOK       = 'eorb_daily_digest';
	public const TIME       = '08:00';
	public const OPTION     = 'eorb_digest_sent';
	public const RUN_ACTION = 'eorb_daily_digest_run';

	/**
	 * The notifier, handed to the sections.
	 *
	 * @var Notifier
	 */
	private Notifier $notifier;

	/**
	 * Build the job.
	 *
	 * @param Notifier $notifier The notifier.
	 */
	public function __construct( Notifier $notifier ) {
		$this->notifier = $notifier;
	}

	/**
	 * Run today's digest unless it already ran.
	 *
	 * @param array<string, mixed> $payload `{date?}` (`Y-m-d`, site time); today when absent.
	 * @return bool Whether the sections ran.
	 */
	public function run( array $payload = array() ): bool {
		$date = isset( $payload['date'] ) && is_string( $payload['date'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $payload['date'] )
			? $payload['date']
			: wp_date( 'Y-m-d' );

		if ( get_option( self::OPTION ) === $date ) {
			return false;
		}
		update_option( self::OPTION, $date, false );

		/**
		 * Fires once a day for the admin alert sections of the daily digest.
		 *
		 * @param string   $date     Site date, `Y-m-d`.
		 * @param Notifier $notifier Send each section with `$notifier->notify( 'storage_errors', … )`.
		 */
		do_action( 'eorb_daily_digest_run', (string) $date, $this->notifier );

		return true;
	}
}
