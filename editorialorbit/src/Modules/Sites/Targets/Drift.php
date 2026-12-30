<?php
/**
 * "Changed on the site": webhooks and pulled events from sites (M2-T41, EO-HUB-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SyncEventRepository;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\RemoteData;

defined( 'ABSPATH' ) || exit;

/**
 * `drift_state`: `edited`, `unpublished`, `trashed` (data-model.md). A drifted target becomes
 * `out_of_sync`, its `drift_detail` says what happened, who and when, the task's assignee and
 * watchers get `site_post_changed`, History gets `target.drift`, and Integration Health an
 * informational `drift_detected`. Nothing is overwritten: a person chooses (HUB rule 8).
 * `post.published` (a scheduled copy went live there) is not drift.
 */
class Drift {

	/**
	 * Build the processor.
	 *
	 * @param PublishTargetRepository $targets  Targets.
	 * @param SiteRepository          $sites    Sites.
	 * @param TaskRepository          $tasks    Tasks.
	 * @param SyncEventRepository     $events   Sync events.
	 * @param IntegrationHealth       $health   Integration Health.
	 * @param PublishTargetService    $service  Targets (History).
	 * @param JobScheduler|null       $jobs     Jobs.
	 * @param Notifier|null           $notifier Notifications.
	 * @param WatcherRepository|null  $watchers Watchers.
	 */
	public function __construct(
		private PublishTargetRepository $targets,
		private SiteRepository $sites,
		private TaskRepository $tasks,
		private SyncEventRepository $events,
		private IntegrationHealth $health,
		private PublishTargetService $service,
		private ?JobScheduler $jobs = null,
		private ?Notifier $notifier = null,
		private ?WatcherRepository $watchers = null
	) {
	}

	/**
	 * Store an event from a site once (by `event_id`) and queue its processing.
	 *
	 * @param Site                 $site     Site.
	 * @param array<string, mixed> $envelope Webhook envelope.
	 * @return bool Whether it was new.
	 */
	public function receive( Site $site, array $envelope ): bool {
		$envelope = (array) RemoteData::clean( $envelope );
		$event_id = (string) ( $envelope['event_id'] ?? '' );
		$event    = (string) ( $envelope['event'] ?? '' );
		if ( '' === $event_id || '' === $event ) {
			return false;
		}

		$id = $this->events->record( $site->id, null, 'in', $event, $event_id, $envelope );
		if ( null === $id ) {
			return false;
		}
		$this->sites->update( $site->id, array( 'last_seen_at' => Dates::now_utc() ) );

		if ( null !== $this->jobs ) {
			$this->jobs->schedule_single( time(), SiteJobs::WEBHOOK_PROCESS, array( 'sync_event_id' => $id ), SiteJobs::MODULE, false );
		} else {
			$this->process( $id );
		}

		return true;
	}

	/**
	 * Job `eorb_webhook_process`: apply one stored event.
	 *
	 * @param int $sync_event_id Event row.
	 */
	public function process( int $sync_event_id ): void {
		$row = $this->events->find( $sync_event_id );
		if ( null === $row || 'pending' !== $row['status'] ) {
			return; // Processed already.
		}
		$site = $this->sites->find( $row['site_id'] );
		if ( null === $site ) {
			$this->events->finish( $sync_event_id, 'skipped' );
			return;
		}

		$envelope = $row['payload'];
		$data     = is_array( $envelope['data'] ?? null ) ? $envelope['data'] : array();

		switch ( $row['event'] ) {
			case 'post.updated':
				$this->drift( $site, $data, 'edited', $sync_event_id );
				break;
			case 'post.unpublished':
				$this->drift( $site, $data, 'unpublished', $sync_event_id );
				break;
			case 'post.trashed':
			case 'post.deleted':
				$this->drift( $site, $data, 'trashed', $sync_event_id );
				break;
			case 'post.published':
				$this->went_live( $site, $data );
				$this->events->finish( $sync_event_id, 'done' );
				break;
			case 'structure.changed':
				if ( null !== $this->jobs ) {
					SiteJobs::structure( $this->jobs, $site->id );
				}
				$this->events->finish( $sync_event_id, 'done' );
				break;
			case 'health.changed':
				$health = is_array( $data['health'] ?? null ) ? $data['health'] : array();
				if ( 'deactivated' === ( $health['status'] ?? '' ) ) {
					$this->sites->update( $site->id, array( 'status' => Site::STATUS_OFFLINE ) );
				} elseif ( null !== $this->jobs ) {
					// Its own payload: the hourly check with an empty one is always queued already.
					$this->jobs->enqueue_async( SiteJobs::HEALTH_POLL, array( 'trigger' => 'site' ), SiteJobs::MODULE );
				}
				$this->events->finish( $sync_event_id, 'done' );
				break;
			default:
				$this->events->finish( $sync_event_id, 'skipped' );
		}
	}

	/**
	 * Mark a target changed on the site.
	 *
	 * @param Site                 $site          Site.
	 * @param array<string, mixed> $data          Event data.
	 * @param string               $state         Drift state.
	 * @param int                  $sync_event_id Event row.
	 */
	private function drift( Site $site, array $data, string $state, int $sync_event_id ): void {
		$target = $this->target_of( $site, $data );
		if ( null === $target || PublishTarget::REMOVED === $target->status ) {
			$this->events->finish( $sync_event_id, 'skipped' );
			return;
		}
		$task = $this->tasks->get( $target->task_id );
		if ( null === $task ) {
			$this->events->finish( $sync_event_id, 'skipped' );
			return;
		}

		$editor = is_array( $data['editor'] ?? null ) ? $data['editor'] : array();
		$stamp  = is_string( $data['modified_at'] ?? null ) ? strtotime( $data['modified_at'] ) : false;
		$when   = (string) Dates::to_iso( gmdate( 'Y-m-d H:i:s', false === $stamp ? time() : $stamp ) );
		$detail = array(
			'event'  => $state,
			'what'   => match ( $state ) {
				'unpublished' => 'status',
				'trashed'     => 'trashed',
				default       => 'content',
			},
			'editor' => array(
				'id'   => (int) ( $editor['id'] ?? 0 ),
				'name' => (string) ( $editor['name'] ?? '' ),
			),
			'at'     => $when,
			'url'    => is_string( $data['url'] ?? null ) ? esc_url_raw( $data['url'] ) : $target->permalink,
		);

		$this->targets->update(
			$target->id,
			array(
				'status'            => PublishTarget::OUT_OF_SYNC,
				'drift_state'       => $state,
				'drift_detail'      => $detail,
				'drift_detected_at' => Dates::now_utc(),
			)
		);
		$this->service->log_target( 'target.drift', $task, $site, $target->id, array( 'state' => $state ) + array( 'editor' => $detail['editor']['name'] ) );
		$this->health->record(
			'drift_detected',
			array(
				'site_id'   => $site->id,
				'task_id'   => $task->id,
				'target_id' => $target->id,
				'message'   => '' !== $detail['editor']['name']
					/* translators: 1: person, 2: site name. */
					? sprintf( __( '%1$s changed the post on %2$s.', 'editorialorbit' ), $detail['editor']['name'], $site->label() )
					/* translators: %s: site name. */
					: sprintf( __( 'Someone changed the post on %s.', 'editorialorbit' ), $site->label() ),
				'detail'    => $detail,
			)
		);

		if ( null !== $this->notifier ) {
			$recipients = array_keys( null === $this->watchers ? array() : $this->watchers->watchers( 'task', $task->id ) );
			if ( null !== $task->assignee_id ) {
				$recipients[] = $task->assignee_id;
			}
			$this->notifier->notify(
				'site_post_changed',
				array_values( array_unique( array_filter( $recipients ) ) ),
				array(
					'actor_id' => 0,
					'task_id'  => $task->id,
					'link'     => 'admin.php?page=eorb-task&id=' . $task->id . '&tab=publish',
					'vars'     => array(
						'task'        => $task->display_title(),
						'target_site' => $site->label(),
						'editor_name' => '' !== $detail['editor']['name'] ? $detail['editor']['name'] : __( 'Someone', 'editorialorbit' ),
						'time'        => wp_date( (string) get_option( 'time_format' ), (int) strtotime( $when ) ),
					),
				)
			);
		}

		$fresh = $this->targets->find( $target->id ) ?? $target;
		/**
		 * Fires when a target's post was changed on its site.
		 *
		 * @param PublishTarget        $target The target, now out of sync.
		 * @param array<string, mixed> $detail What changed, who and when.
		 */
		do_action( 'eorb_publish_target_drift', $fresh, $detail );

		$this->events->finish( $sync_event_id, 'done' );
	}

	/**
	 * A scheduled copy went live on the site.
	 *
	 * @param Site                 $site Site.
	 * @param array<string, mixed> $data Event data.
	 */
	private function went_live( Site $site, array $data ): void {
		$target = $this->target_of( $site, $data );
		if ( null === $target || PublishTarget::REMOVED === $target->status || PublishTarget::OUT_OF_SYNC === $target->status ) {
			return;
		}
		$at = is_string( $data['published_at'] ?? null ) ? strtotime( $data['published_at'] ) : false;
		$this->targets->update(
			$target->id,
			array(
				'status'       => PublishTarget::LIVE,
				'published_at' => gmdate( 'Y-m-d H:i:s', false === $at ? time() : $at ),
				'scheduled_at' => null,
				'permalink'    => is_string( $data['url'] ?? null ) ? esc_url_raw( $data['url'] ) : $target->permalink,
				'remote_url'   => is_string( $data['url'] ?? null ) ? esc_url_raw( $data['url'] ) : $target->remote_url,
			)
		);
	}

	/**
	 * The target an event is about: by its remote key (`pt_{id}`) on this site, else by the post ID.
	 *
	 * @param Site                 $site Site.
	 * @param array<string, mixed> $data Event data.
	 */
	private function target_of( Site $site, array $data ): ?PublishTarget {
		$id = PublishTarget::id_from_remote_key( (string) ( $data['remote_id'] ?? '' ) );
		if ( $id > 0 ) {
			$target = $this->targets->find( $id );
			if ( null !== $target && $target->site_id === $site->id ) {
				return $target;
			}
		}
		$post_id = (int) ( $data['post_id'] ?? 0 );
		if ( $post_id > 0 ) {
			foreach ( $this->targets->for_site( $site->id ) as $target ) {
				if ( $target->remote_id === $post_id ) {
					return $target;
				}
			}
		}

		return null;
	}
}
