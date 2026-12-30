<?php
/**
 * Job `eorb_publish_target_push`: send one target to its site (M2-T40, EO-HUB-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesClient;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\SyncEventRepository;
use EditorialOrbit\Support\RemoteData;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\Support\Dates;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Actions: `upsert` (create or update the post there), `unschedule` (the approval reset took a
 * scheduled copy back, R18), `unpublish` (the target was removed with "Unpublish it there").
 *
 * An upsert waits in `eorb_settings_sites.waiting` while publishing is paused, is skipped while
 * the task isn't approved, when updates were stopped with "Keep the site's version", and when the
 * content hash is unchanged. A site that can't be reached is tried again after 1 min, 5 min,
 * 30 min, 2 h and 12 h; then, or at once for a refusal, the target is `failed`, the problem goes
 * to Integration Health and the task's publisher and watchers get `publish_target_failed`.
 *
 * Publishing relay (EO-CLD-010, R612): when EditorialOrbit Cloud's relay is on and in the plan,
 * the signed request goes to the cloud (`eorb_sites_relay_publication`) instead of the site; the
 * target waits ("Waiting to deliver to … (attempt n)") until `eorb_relay_delivery_updated` says
 * it was delivered or failed. Without the relay, or when the cloud refuses or can't be reached,
 * the site is called directly as before.
 *
 * @phpstan-import-type Outcome from SitesClient
 */
class Pusher {

	/**
	 * Build the job.
	 *
	 * @param PublishTargetRepository $targets  Targets.
	 * @param SiteRepository          $sites    Sites.
	 * @param TaskRepository          $tasks    Tasks.
	 * @param PayloadBuilder          $payloads Payloads.
	 * @param GateCheck               $gate     Approval check.
	 * @param SitesSettings           $settings Settings.
	 * @param SitesClient             $client   Client.
	 * @param SiteService             $site_svc Site service.
	 * @param IntegrationHealth       $health   Integration Health.
	 * @param PublishTargetService    $service  Targets (History).
	 * @param SyncEventRepository     $events   Sync events.
	 * @param JobScheduler|null       $jobs     Jobs (retries).
	 * @param Notifier|null           $notifier Notifications.
	 * @param WatcherRepository|null  $watchers Watchers.
	 * @param EnvironmentRule|null    $rule     Staging never publishes to production.
	 */
	public function __construct(
		private PublishTargetRepository $targets,
		private SiteRepository $sites,
		private TaskRepository $tasks,
		private PayloadBuilder $payloads,
		private GateCheck $gate,
		private SitesSettings $settings,
		private SitesClient $client,
		private SiteService $site_svc,
		private IntegrationHealth $health,
		private PublishTargetService $service,
		private SyncEventRepository $events,
		private ?JobScheduler $jobs = null,
		private ?Notifier $notifier = null,
		private ?WatcherRepository $watchers = null,
		private ?EnvironmentRule $rule = null
	) {
	}

	/**
	 * Run one push.
	 *
	 * @param mixed $payload `{target_id, action, attempt}`.
	 * @return string `live`, `scheduled`, `draft`, `skipped`, `waiting`, `retry`, `failed`.
	 */
	public function run( $payload ): string {
		$payload   = is_array( $payload ) ? $payload : array();
		$target_id = (int) ( $payload['target_id'] ?? 0 );
		$action    = in_array( $payload['action'] ?? 'upsert', array( 'upsert', 'unschedule', 'unpublish' ), true ) ? (string) ( $payload['action'] ?? 'upsert' ) : 'upsert';
		$attempt   = max( 1, (int) ( $payload['attempt'] ?? 1 ) );

		$target = $this->targets->find( $target_id );
		$site   = null === $target || null === $target->site_id ? null : $this->sites->find( $target->site_id );
		$task   = null === $target ? null : $this->tasks->get( $target->task_id );
		if ( null === $target || null === $site || null === $task ) {
			return 'skipped';
		}

		if ( 'upsert' === $action ) {
			return $this->upsert( $target, $site, $task, $attempt );
		}

		return $this->take_back( $target, $site, $task, $action, $attempt );
	}

	/**
	 * Create or update the post on the site.
	 *
	 * @param PublishTarget $target  Target.
	 * @param Site          $site    Site.
	 * @param Task          $task    Task.
	 * @param int           $attempt Attempt.
	 */
	private function upsert( PublishTarget $target, Site $site, Task $task, int $attempt ): string {
		if ( PublishTarget::REMOVED === $target->status || ! $target->sync_from_master ) {
			return $this->done( $target, 'skipped' );
		}
		if ( $this->settings->is_paused() ) {
			$this->settings->add_waiting( $target->id );
			return 'waiting';
		}
		if ( ! $this->gate->passed( $task ) ) {
			return $this->done( $target, 'skipped' );
		}

		if ( null !== $this->rule && $this->rule->blocks( $site ) ) {
			return $this->blocked( $target, $site, $task );
		}

		$missing = $this->payloads->missing_post_type( $site, $task );
		if ( null !== $missing ) {
			// Never send it as another type (R580): fail at once with a message that says why.
			$object = get_post_type_object( $missing );
			$label  = null !== $object ? (string) $object->labels->singular_name : $missing;
			return $this->failed(
				$target,
				$site,
				$task,
				'upsert',
				$attempt,
				array(
					'kind'    => 'rejected',
					'status'  => 400,
					'code'    => 'eorb_post_type_missing',
					/* translators: 1: site name, 2: post type label. */
					'message' => sprintf( __( '%1$s has no “%2$s” post type, so nothing was sent. Add the post type on that site, or remove it from Where to publish.', 'editorialorbit' ), $site->label(), $label ),
					'data'    => null,
				)
			);
		}

		$payload = $this->payloads->build( $target, $site, $task );
		$hash    = (string) $payload['content_hash'];
		// "Try again" after "Featured image didn't reach …" sends the same payload again (R791).
		$retry = in_array( 'media_failed', array_column( (array) ( $target->overrides['_warnings'] ?? array() ), 'code' ), true );
		if ( ! $retry && $hash === $target->content_hash && in_array( $target->status, array( PublishTarget::LIVE, PublishTarget::SCHEDULED ), true ) ) {
			return $this->done( $target, 'skipped' );
		}

		$remote   = $target->remote_key();
		$schedule = isset( $payload['schedule'] ) && is_string( $payload['schedule'] ) ? $payload['schedule'] : null;
		$relayed  = $this->relay( $target, $site, 'upsert', 'PUT', MasterClient::PUBLICATIONS . $remote, $payload, array(), $hash, $schedule );
		if ( null !== $relayed ) {
			return $relayed;
		}
		$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->put_publication( $ref, $remote, $payload ) );
		if ( 'ok' !== $outcome['kind'] ) {
			return $this->failed( $target, $site, $task, 'upsert', $attempt, $outcome );
		}

		return $this->landed( $target, $site, $task, is_array( $outcome['data'] ) ? $outcome['data'] : array(), $hash, $schedule );
	}

	/**
	 * The site took the publication (directly or through the relay): record it.
	 *
	 * @param PublishTarget        $target   Target.
	 * @param Site                 $site     Site.
	 * @param Task                 $task     Task.
	 * @param array<string, mixed> $data     The site's answer.
	 * @param string               $hash     Content hash sent.
	 * @param string|null          $schedule The payload's schedule.
	 */
	private function landed( PublishTarget $target, Site $site, Task $task, array $data, string $hash, ?string $schedule ): string {
		$remote_st = (string) ( $data['status'] ?? 'publish' );
		$status    = match ( $remote_st ) {
			'publish', 'private' => PublishTarget::LIVE,
			'future'             => PublishTarget::SCHEDULED,
			default              => PublishTarget::DRAFT,
		};
		$warnings  = array_values( array_filter( is_array( $data['warnings'] ?? null ) ? $data['warnings'] : array(), 'is_array' ) );
		$overrides = $target->overrides;
		unset( $overrides['_unscheduled'], $overrides['_warnings'], $overrides['_relay'], $overrides['_failure'] );
		if ( array() !== $warnings ) {
			$overrides['_warnings'] = array_map(
				static fn( array $w ): array => array(
					'code'  => RemoteData::text( $w['code'] ?? '', 100 ),
					'field' => RemoteData::text( $w['field'] ?? '', 100 ),
				),
				$warnings
			);
		}

		$now  = Dates::now_utc();
		$url  = is_string( $data['url'] ?? null ) ? esc_url_raw( $data['url'] ) : $target->permalink;
		$when = null !== $schedule ? gmdate( 'Y-m-d H:i:s', (int) strtotime( $schedule ) ) : null;
		$this->targets->update(
			$target->id,
			array(
				'status'         => $status,
				'remote_id'      => isset( $data['post_id'] ) ? (int) $data['post_id'] : $target->remote_id,
				'remote_url'     => $url,
				'permalink'      => $url,
				'published_at'   => PublishTarget::LIVE === $status ? ( $target->published_at ?? $now ) : $target->published_at,
				'scheduled_at'   => PublishTarget::SCHEDULED === $status ? $when : null,
				'content_hash'   => $hash,
				'last_pushed_at' => $now,
				'last_error'     => null,
				'overrides'      => $overrides,
			)
		);
		$this->sites->update( $site->id, array( 'last_sync_at' => $now ) );
		$this->events->record(
			$site->id,
			$target->id,
			'out',
			'publication.upsert',
			wp_generate_uuid4(),
			array(
				'content_hash' => $hash,
				'status'       => $remote_st,
			),
			'done'
		);

		// A copy that went out also ends an earlier "not sent: staging" for it (R589).
		$this->health->clear( array( 'push_rejected', 'slug_conflict', 'media_failed', 'seo_write_failed', 'environment_blocked' ), $site->id, $target->id );
		$this->health->clear( array( 'site_unreachable', 'site_unpaired' ), $site->id );
		// The site takes posts again, so an earlier refusal about the site itself is over (R744).
		$this->health->clear_site_level( array( 'push_rejected' ), $site->id );
		foreach ( $warnings as $warning ) {
			$this->warning( (string) ( $warning['code'] ?? '' ), $warning, $site, $task, $target, $data );
		}

		$result = PublishTarget::SCHEDULED === $status ? 'scheduled' : ( PublishTarget::LIVE === $status ? 'live' : 'draft' );
		if ( true !== ( $data['unchanged'] ?? false ) ) {
			$this->service->log_target(
				'target.synced',
				$task,
				$site,
				$target->id,
				array(
					'result' => $result,
					'url'    => $url,
				)
			);
		}

		return $this->done( $this->targets->find( $target->id ) ?? $target, $result );
	}

	/**
	 * Take a copy back on the site: `unschedule` (to draft) or `unpublish` (removed target).
	 *
	 * @param PublishTarget $target  Target.
	 * @param Site          $site    Site.
	 * @param Task          $task    Task.
	 * @param string        $action  Action.
	 * @param int           $attempt Attempt.
	 */
	private function take_back( PublishTarget $target, Site $site, Task $task, string $action, int $attempt ): string {
		if ( ! $target->has_remote_post() ) {
			return 'skipped';
		}
		if ( $this->settings->is_paused() && 'unschedule' !== $action ) {
			$this->settings->add_waiting( $target->id );
			return 'waiting';
		}

		$remote  = $target->remote_key();
		$relayed = $this->relay( $target, $site, $action, 'DELETE', MasterClient::PUBLICATIONS . $remote, null, array( 'mode' => 'unpublish' ), '', null );
		if ( null !== $relayed ) {
			return $relayed;
		}
		$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->delete_publication( $ref, $remote, 'unpublish' ) );
		if ( 'ok' !== $outcome['kind'] && 404 !== $outcome['status'] ) {
			return $this->failed( $target, $site, $task, $action, $attempt, $outcome );
		}

		return $this->taken_back( $target, $site, $action );
	}

	/**
	 * The site took the copy back: record it.
	 *
	 * @param PublishTarget $target Target.
	 * @param Site          $site   Site.
	 * @param string        $action `unschedule` or `unpublish`.
	 */
	private function taken_back( PublishTarget $target, Site $site, string $action ): string {
		if ( 'unschedule' === $action ) {
			$overrides                 = $target->overrides;
			$overrides['_unscheduled'] = true;
			unset( $overrides['_relay'] );
			$this->targets->update(
				$target->id,
				array(
					'status'       => PublishTarget::DRAFT,
					'scheduled_at' => null,
					'content_hash' => null,
					'overrides'    => $overrides,
				)
			);
		} else {
			$overrides = $target->overrides;
			unset( $overrides['_relay'] );
			$this->targets->update(
				$target->id,
				array(
					'content_hash' => null,
					'overrides'    => $overrides,
				)
			);
		}
		$this->events->record( $site->id, $target->id, 'out', 'publication.' . $action, wp_generate_uuid4(), array(), 'done' );

		return $this->done( $this->targets->find( $target->id ) ?? $target, 'draft' );
	}

	/**
	 * Hand the signed request to EditorialOrbit Cloud's relay (R612). Null: no relay (not
	 * connected, off, not in the plan, the site isn't connected to the same organisation, or
	 * the cloud can't be reached), so the caller sends it directly.
	 *
	 * @param PublishTarget             $target   Target.
	 * @param Site                      $site     Site.
	 * @param string                    $action   `upsert`, `unschedule` or `unpublish`.
	 * @param string                    $method   HTTP method.
	 * @param string                    $route    Route on the site.
	 * @param array<string, mixed>|null $body     Body.
	 * @param array<string, mixed>      $query    Query.
	 * @param string                    $hash     Content hash (upsert).
	 * @param string|null               $schedule Payload schedule (upsert).
	 */
	private function relay( PublishTarget $target, Site $site, string $action, string $method, string $route, ?array $body, array $query, string $hash, ?string $schedule ): ?string {
		$ref  = $site->ref();
		$uuid = is_array( $ref ) ? (string) ( $ref['site_uuid'] ?? '' ) : '';
		if ( null === $ref || '' === $uuid || ! $site->is_connected() || ! has_filter( 'eorb_sites_relay_publication' ) ) {
			return null;
		}
		try {
			$request = $this->client->client()->prepare( $method, $ref, $route, $body, $query );
		} catch ( RuntimeException $error ) {
			unset( $error );
			return null;
		}
		$signed    = (string) ( $request['headers']['X-EO-Nonce'] ?? wp_generate_uuid4() );
		$reference = 'pt' . $target->id . '-' . $action . '-' . ( '' !== $hash ? substr( $hash, 0, 16 ) . '-' : '' ) . substr( hash( 'sha256', $signed ), 0, 16 );

		/**
		 * Hands a signed publication to EditorialOrbit Cloud's publishing relay (EO-CLD-010).
		 * Return the relay's delivery `{id, status, attempts}`, or null to publish directly.
		 *
		 * @param array|null $delivery    Null.
		 * @param array      $publication `{reference, target_site_uuid, target_site_url, request: {method, path, query, headers, body}}`.
		 * @param int        $target_id   Publish target ID.
		 */
		$delivery = apply_filters(
			'eorb_sites_relay_publication',
			null,
			array(
				'reference'        => $reference,
				'target_site_uuid' => $uuid,
				'target_site_url'  => $site->url,
				'request'          => $request,
			),
			$target->id
		);
		if ( ! is_array( $delivery ) || ! is_string( $delivery['id'] ?? null ) || 'failed' === ( $delivery['status'] ?? '' ) ) {
			return null;
		}

		$overrides           = $target->overrides;
		$overrides['_relay'] = array(
			'id'           => $delivery['id'],
			'action'       => $action,
			'status'       => sanitize_key( (string) ( $delivery['status'] ?? 'queued' ) ),
			'attempts'     => (int) ( $delivery['attempts'] ?? 0 ),
			'last_error'   => null,
			'content_hash' => $hash,
			'schedule'     => $schedule,
			'since'        => Dates::now_utc(),
		);
		$this->targets->update(
			$target->id,
			array(
				'overrides'  => $overrides,
				'last_error' => null,
			)
		);
		$this->events->record( $site->id, $target->id, 'out', 'publication.relayed', $delivery['id'], array( 'action' => $action ), 'done' );

		return 'relaying';
	}

	/**
	 * `eorb_relay_delivery_updated`: the relay delivered, failed or is still trying (R612).
	 *
	 * @param int                  $target_id Target.
	 * @param array<string, mixed> $delivery  `{id, status, attempts, last_status, last_error, response?}`.
	 * @return string `live`, `scheduled`, `draft`, `relaying`, `failed` or `skipped`.
	 */
	public function relay_result( int $target_id, array $delivery ): string {
		$target = $this->targets->find( $target_id );
		$relay  = null === $target ? null : ( $target->overrides['_relay'] ?? null );
		if ( null === $target || ! is_array( $relay ) || ( $relay['id'] ?? null ) !== ( $delivery['id'] ?? '' ) ) {
			return 'skipped';
		}
		$site = null === $target->site_id ? null : $this->sites->find( $target->site_id );
		$task = $this->tasks->get( $target->task_id );
		if ( null === $site || null === $task ) {
			return 'skipped';
		}

		$action   = (string) ( $relay['action'] ?? 'upsert' );
		$status   = sanitize_key( (string) ( $delivery['status'] ?? '' ) );
		$attempts = max( 1, (int) ( $delivery['attempts'] ?? 1 ) );
		$code     = (int) ( $delivery['last_status'] ?? 0 );

		if ( in_array( $status, array( 'delivered', 'collected' ), true ) || ( 'failed' === $status && 404 === $code && 'upsert' !== $action ) ) {
			if ( 'upsert' !== $action ) {
				return $this->taken_back( $target, $site, $action );
			}
			$data = json_decode( (string) ( $delivery['response'] ?? '' ), true );
			return $this->landed( $target, $site, $task, is_array( $data ) ? $data : array(), (string) ( $relay['content_hash'] ?? '' ), is_string( $relay['schedule'] ?? null ) ? $relay['schedule'] : null );
		}

		$message = RemoteData::text( $delivery['last_error'] ?? '', 1000 );
		if ( 'failed' === $status ) {
			$overrides = $target->overrides;
			unset( $overrides['_relay'] );
			$this->targets->update( $target->id, array( 'overrides' => $overrides ) );
			$fresh = $this->targets->find( $target->id ) ?? $target;
			return $this->failed(
				$fresh,
				$site,
				$task,
				$action,
				$attempts,
				array(
					'kind'    => 'rejected',
					'status'  => $code > 0 ? $code : 502,
					'code'    => 'eorb_relay_failed',
					/* translators: %s: site name. */
					'message' => '' !== $message ? $message : sprintf( __( 'The relay couldn’t deliver to %s within 24 hours.', 'editorialorbit' ), $site->label() ),
					'data'    => null,
				)
			);
		}

		$relay['status']     = $status;
		$relay['attempts']   = (int) ( $delivery['attempts'] ?? 0 );
		$relay['last_error'] = '' !== $message ? mb_substr( $message, 0, 500 ) : null;
		$overrides           = $target->overrides;
		$overrides['_relay'] = $relay;
		$this->targets->update( $target->id, array( 'overrides' => $overrides ) );

		return 'relaying';
	}

	/**
	 * A failed push: retry when the site couldn't be reached, else fail.
	 *
	 * @param PublishTarget $target  Target.
	 * @param Site          $site    Site.
	 * @param Task          $task    Task.
	 * @param string        $action  Action.
	 * @param int           $attempt Attempt.
	 * @param array         $outcome Outcome.
	 * @phpstan-param Outcome $outcome
	 */
	private function failed( PublishTarget $target, Site $site, Task $task, string $action, int $attempt, array $outcome ): string {
		$message = '' !== $outcome['message'] ? $outcome['message'] : $outcome['code'];
		if ( 'unreachable' === $outcome['kind'] ) {
			// The card shows this; the transport error stays in Integration Health's detail (R585).
			$message = __( 'It didn’t answer. Try again when it’s back online.', 'editorialorbit' );
		}
		if ( 'eorb_staging_to_production' === $outcome['code'] ) {
			return $this->blocked( $target, $site, $task ); // The site refused it too (TC-HUB-019d, 019f).
		}
		if ( 'eorb_master_move_pending' === $outcome['code'] ) {
			$this->targets->update( $target->id, array( 'last_error' => mb_substr( $message, 0, 1000 ) ) );
			$this->health->record(
				'repair_approval_pending',
				array(
					'site_id' => $site->id,
					/* translators: %s: site name. */
					'message' => sprintf( __( 'Waiting for %s to approve this site’s new address.', 'editorialorbit' ), $site->label() ),
					'detail'  => array( 'code' => $outcome['code'] ),
				)
			);
			return 'waiting';
		}
		if ( 'unreachable' === $outcome['kind'] && $attempt <= count( SiteJobs::BACKOFF ) && null !== $this->jobs ) {
			$this->targets->update( $target->id, array( 'last_error' => mb_substr( $message, 0, 1000 ) ) );
			SiteJobs::push( $this->jobs, $target->id, $action, $attempt + 1, SiteJobs::BACKOFF[ $attempt - 1 ] );
			return 'retry';
		}

		// The card says whether the site never answered or refused the post (R740).
		$overrides             = $target->overrides;
		$overrides['_failure'] = 'unreachable' === $outcome['kind'] ? 'unreachable' : 'rejected';
		$this->targets->update(
			$target->id,
			array(
				'status'     => 'upsert' === $action ? PublishTarget::FAILED : $target->status,
				'last_error' => mb_substr( $message, 0, 1000 ),
				'overrides'  => $overrides,
			)
		);
		$this->site_svc->record_failure( $site, $outcome, $task->id, $target->id );
		$this->events->record( $site->id, $target->id, 'out', 'publication.' . $action, wp_generate_uuid4(), array( 'code' => $outcome['code'] ), 'failed' );
		$this->service->log_target(
			'target.failed',
			$task,
			$site,
			$target->id,
			array(
				'code'     => $outcome['code'],
				'attempts' => $attempt,
			)
		);

		if ( null !== $this->notifier ) {
			$recipients = array_keys( null === $this->watchers ? array() : $this->watchers->watchers( 'task', $task->id ) );
			if ( null !== $task->assignee_id ) {
				$recipients[] = $task->assignee_id;
			}
			$post = null === $task->post_id ? null : get_post( $task->post_id );
			if ( null !== $post ) {
				$recipients[] = (int) $post->post_author;
			}
			$this->notifier->notify(
				'publish_target_failed',
				array_values( array_unique( array_filter( $recipients ) ) ),
				array(
					'actor_id' => 0,
					'task_id'  => $task->id,
					'link'     => 'admin.php?page=eorb-task&id=' . $task->id . '&tab=publish',
					'vars'     => array(
						'task'        => $task->display_title(),
						'target_site' => $site->label(),
						'n'           => $attempt,
					),
				)
			);
		}

		return $this->done( $this->targets->find( $target->id ) ?? $target, 'failed' );
	}

	/**
	 * Not sent: this main site isn't production and the site is (EO-HUB-019).
	 *
	 * @param PublishTarget $target Target.
	 * @param Site          $site   Site.
	 * @param Task          $task   Task.
	 */
	private function blocked( PublishTarget $target, Site $site, Task $task ): string {
		$this->targets->update(
			$target->id,
			array(
				'status'     => PublishTarget::BLOCKED,
				'last_error' => __( 'Not sent: this is a staging site.', 'editorialorbit' ),
			)
		);
		$this->health->record(
			'environment_blocked',
			array(
				'site_id'   => $site->id,
				'task_id'   => $task->id,
				'target_id' => $target->id,
				/* translators: %s: site name. */
				'message'   => sprintf( __( 'Not sent to %s: this is a staging site, and it’s a production site.', 'editorialorbit' ), $site->label() ),
				'detail'    => array( 'master_environment' => null === $this->rule ? '' : $this->rule->master_environment() ),
			)
		);

		return $this->done( $this->targets->find( $target->id ) ?? $target, 'blocked' );
	}

	/**
	 * Raise a publication warning in Integration Health (§11).
	 *
	 * @param string               $code    Warning code.
	 * @param array<string, mixed> $warning Warning.
	 * @param Site                 $site    Site.
	 * @param Task                 $task    Task.
	 * @param PublishTarget        $target  Target.
	 * @param array<string, mixed> $data    Answer.
	 */
	private function warning( string $code, array $warning, Site $site, Task $task, PublishTarget $target, array $data ): void {
		$message = match ( $code ) {
			/* translators: 1: slug, 2: site name. */
			'slug_conflict'    => sprintf( __( 'The address was taken on %2$s, so the post was saved as %1$s.', 'editorialorbit' ), (string) ( $data['slug'] ?? '' ), $site->label() ),
			/* translators: %s: site name. */
			'media_failed'     => sprintf( __( 'The featured image didn’t reach %s. The post went without it.', 'editorialorbit' ), $site->label() ),
			/* translators: %s: site name. */
			'seo_write_failed' => sprintf( __( 'Search titles and descriptions couldn’t be saved on %s.', 'editorialorbit' ), $site->label() ),
			/* translators: %s: site name. */
			'mapping_broken'   => sprintf( __( 'A category or author you matched doesn’t exist on %s, so its default was used.', 'editorialorbit' ), $site->label() ),
			default            => '',
		};
		if ( '' === $message ) {
			return;
		}

		$this->health->record(
			$code,
			array(
				'site_id'   => $site->id,
				'task_id'   => $task->id,
				'target_id' => $target->id,
				'message'   => $message,
				'detail'    => array(
					'field'   => (string) ( $warning['field'] ?? '' ),
					'message' => (string) ( $warning['message'] ?? '' ),
				),
			)
		);
	}

	/**
	 * Fire `eorb_publish_target_synced` and answer.
	 *
	 * @param PublishTarget $target Target.
	 * @param string        $result Result.
	 */
	private function done( PublishTarget $target, string $result ): string {
		/**
		 * Fires after a push to a site.
		 *
		 * @param PublishTarget $target The target after the push.
		 * @param string        $result `live`, `scheduled`, `draft`, `failed` or `skipped`.
		 */
		do_action( 'eorb_publish_target_synced', $target, $result );

		return $result;
	}
}
