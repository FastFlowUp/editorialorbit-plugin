<?php
/**
 * Job names of the Sites module (jobs.md "Sites", group `editorialorbit-sites`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Per-object jobs are queued with `unique = false` (Action Scheduler's unique is per hook, not
 * per payload) and cancel their own earlier copy with unschedule_matching().
 */
final class SiteJobs {

	public const MODULE          = 'sites';
	public const PUSH            = 'eorb_publish_target_push';
	public const RESUME          = 'eorb_publish_resume';
	public const HEALTH_POLL     = 'eorb_site_health_poll';
	public const STRUCTURE_SYNC  = 'eorb_site_structure_sync';
	public const WEBHOOK_PROCESS = 'eorb_webhook_process';

	/**
	 * Push retries (jobs.md): 1 min, 5 min, 30 min, 2 h, 12 h; then `failed`.
	 */
	public const BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Queue a push of one target.
	 *
	 * @param JobScheduler $jobs      Scheduler.
	 * @param int          $target_id Target.
	 * @param string       $action    `upsert`, `unschedule` or `unpublish`.
	 * @param int          $attempt   Attempt (1 for the first).
	 * @param int          $delay     Seconds from now.
	 */
	public static function push( JobScheduler $jobs, int $target_id, string $action = 'upsert', int $attempt = 1, int $delay = 0 ): void {
		if ( 1 === $attempt ) {
			$jobs->unschedule_matching(
				self::PUSH,
				array(
					'target_id' => $target_id,
					'action'    => $action,
				),
				self::MODULE
			);
		}
		$jobs->schedule_single(
			time() + max( 0, $delay ),
			self::PUSH,
			array(
				'target_id' => $target_id,
				'action'    => $action,
				'attempt'   => $attempt,
			),
			self::MODULE,
			false
		);
	}

	/**
	 * Seconds between a pairing and its first structure sync: the site saves the pairing only
	 * after the main site has answered it (R583).
	 */
	public const AFTER_PAIRING = 30;

	/**
	 * Queue one site's structure sync.
	 *
	 * @param JobScheduler $jobs    Scheduler.
	 * @param int          $site_id Site.
	 * @param int          $delay   Seconds to wait first.
	 */
	public static function structure( JobScheduler $jobs, int $site_id, int $delay = 0 ): void {
		$jobs->unschedule_matching( self::STRUCTURE_SYNC, array( 'site_id' => $site_id ), self::MODULE );
		$jobs->schedule_single( time() + max( 0, $delay ), self::STRUCTURE_SYNC, array( 'site_id' => $site_id ), self::MODULE, false );
	}
}
