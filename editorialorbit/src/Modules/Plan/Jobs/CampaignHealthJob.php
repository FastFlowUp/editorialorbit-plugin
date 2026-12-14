<?php
/**
 * `eorb_campaign_health_recalc`: recalculate campaign health (EO-PLAN-027, EO-PLAN-020, jobs.md).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignHealth;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Two ways in, one hook, group `editorialorbit-plan`:
 *
 * - **Per campaign** `{campaign_id}`, 60 s after a change of a task's status, due date,
 *   campaigns or archiving (debounced: each new change cancels the campaign's pending run
 *   and queues it again, `unique = false` plus JobScheduler::unschedule_matching(), as
 *   jobs.md §1 asks for per-object jobs). Moving or deleting a sub-campaign queues the old
 *   and new parents. The run recalculates the campaign and its ancestors and clears a manual
 *   setting (it wins only until the tasks change).
 * - **Daily** `{}` at 02:00 site time for date-driven changes; it keeps manual settings. The
 *   first time the daily run is scheduled, one full run is queued at once too, so campaigns
 *   saved before this job existed show a worked-out health.
 *
 * A change of a campaign's own dates recalculates it at once (CampaignHealth, no job), so
 * the PATCH answer carries the new health.
 */
class CampaignHealthJob {

	public const HOOK   = 'eorb_campaign_health_recalc';
	public const MODULE = 'plan';
	public const TIME   = '02:00';

	/**
	 * Debounce delay for the per-campaign run, in seconds.
	 */
	public const DELAY = 60;

	/**
	 * Task fields whose change can move a campaign's health.
	 *
	 * @var list<string>
	 */
	public const TASK_FIELDS = array( 'due_at', 'status', 'campaign_id', 'linked_campaign_ids', 'archived_at' );

	/**
	 * Health rules.
	 *
	 * @var CampaignHealth
	 */
	private CampaignHealth $health;

	/**
	 * Campaign storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Job queue.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $scheduler;

	/**
	 * Campaigns already queued in this request.
	 *
	 * @var array<int, true>
	 */
	private array $queued = array();

	/**
	 * Build the job.
	 *
	 * @param CampaignHealth     $health    Health rules.
	 * @param CampaignRepository $campaigns Campaign storage.
	 * @param JobScheduler       $scheduler Job queue.
	 */
	public function __construct( CampaignHealth $health, CampaignRepository $campaigns, JobScheduler $scheduler ) {
		$this->health    = $health;
		$this->campaigns = $campaigns;
		$this->scheduler = $scheduler;
	}

	/**
	 * Run the job.
	 *
	 * @param array<string, mixed> $payload `{campaign_id}`, or `{}` for every campaign.
	 * @return array<int, string> Campaign ID => new health, for the campaigns whose value changed.
	 */
	public function run( array $payload ): array {
		$campaign_id = isset( $payload['campaign_id'] ) && is_numeric( $payload['campaign_id'] ) ? (int) $payload['campaign_id'] : 0;
		$this->campaigns->forget();

		if ( $campaign_id > 0 ) {
			return $this->health->recalculate( $campaign_id, true );
		}

		return $this->health->recalculate_all();
	}

	/**
	 * Queue the per-campaign run, 60 s from now, replacing a pending one.
	 *
	 * @param int[] $campaign_ids Campaigns.
	 */
	public function queue( array $campaign_ids ): void {
		foreach ( array_unique( array_map( 'intval', $campaign_ids ) ) as $campaign_id ) {
			if ( $campaign_id <= 0 || isset( $this->queued[ $campaign_id ] ) ) {
				continue;
			}
			$this->queued[ $campaign_id ] = true;

			$payload = array( 'campaign_id' => $campaign_id );
			$this->scheduler->unschedule_matching( self::HOOK, $payload, self::MODULE );
			$this->scheduler->schedule_single( time() + self::DELAY, self::HOOK, $payload, self::MODULE, false );
		}
	}

	/**
	 * Keep the daily run scheduled; the first time, also run once now.
	 */
	public function ensure_recurring(): void {
		$first = ! $this->scheduler->has_pending( self::HOOK, self::MODULE );

		$this->scheduler->schedule_daily( self::HOOK, self::TIME, self::MODULE );
		if ( $first ) {
			$this->scheduler->schedule_single( time(), self::HOOK, array(), self::MODULE, false );
		}
	}

	/**
	 * `eorb_task_status_changed`.
	 *
	 * @param Task $task The task.
	 */
	public function task_status_changed( Task $task ): void {
		$this->queue( $this->campaigns_of( $task ) );
	}

	/**
	 * `eorb_task_created`: a task created straight into a campaign.
	 *
	 * @param Task $task The task.
	 */
	public function task_created( Task $task ): void {
		if ( null !== $task->campaign_id ) {
			$this->queue( array( $task->campaign_id ) );
		}
	}

	/**
	 * `eorb_task_archived`.
	 *
	 * @param Task $task The task.
	 */
	public function task_archived( Task $task ): void {
		$this->queue( $this->campaigns_of( $task ) );
	}

	/**
	 * `eorb_task_updated`: a change of due date, status or campaigns; for a campaign change,
	 * the campaigns the task left too.
	 *
	 * @param Task                 $task    The task, after the change.
	 * @param array<string, mixed> $changes Field => [old, new].
	 */
	public function task_updated( Task $task, array $changes ): void {
		if ( array() === array_intersect_key( $changes, array_flip( self::TASK_FIELDS ) ) ) {
			return;
		}

		$ids = $this->campaigns_of( $task );
		foreach ( array( 'campaign_id', 'linked_campaign_ids' ) as $key ) {
			if ( ! isset( $changes[ $key ] ) || ! is_array( $changes[ $key ] ) ) {
				continue;
			}
			foreach ( $changes[ $key ] as $side ) {
				foreach ( is_array( $side ) ? $side : array( $side ) as $id ) {
					if ( is_numeric( $id ) ) {
						$ids[] = (int) $id;
					}
				}
			}
		}

		$this->queue( $ids );
	}

	/**
	 * `eorb_campaign_moved`: the old and new parents' roll-ups changed.
	 *
	 * @param Campaign $campaign   The campaign.
	 * @param int|null $old_parent Old parent.
	 * @param int|null $new_parent New parent.
	 */
	public function campaign_moved( Campaign $campaign, ?int $old_parent, ?int $new_parent ): void {
		$this->queue( array_filter( array( (int) $old_parent, (int) $new_parent ) ) );
	}

	/**
	 * `eorb_campaign_deleted`: the parent's roll-up changed.
	 *
	 * @param Campaign $campaign The deleted campaign.
	 */
	public function campaign_deleted( Campaign $campaign ): void {
		if ( null !== $campaign->parent_id ) {
			$this->queue( array( $campaign->parent_id ) );
		}
	}

	/**
	 * `eorb_campaign_saved`: new dates can change the health at once (manual settings stay).
	 *
	 * @param Campaign $campaign The campaign.
	 * @param bool     $created  Just created.
	 */
	public function campaign_saved( Campaign $campaign, bool $created ): void {
		if ( ! $created ) {
			$this->health->recalculate( $campaign->id, false );
		}
	}

	/**
	 * The task's primary and linked campaigns.
	 *
	 * @param Task $task The task.
	 * @return list<int>
	 */
	private function campaigns_of( Task $task ): array {
		$ids = $this->campaigns->linked_ids( array( $task->id ) )[ $task->id ] ?? array();
		if ( null !== $task->campaign_id ) {
			$ids[] = $task->campaign_id;
		}

		return array_values( array_unique( $ids ) );
	}
}
