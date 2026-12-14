<?php
/**
 * "Where to publish": a task's copies on other sites (M2-T38…T41, T45, T58).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Previews\PreviewRepository;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedTargets;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesClient;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Workflows\Editor\HoldRelease;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * Adding a site to a task creates a target with that site's mapping defaults; a staging site is
 * never added by default (EO-HUB-017). Overrides follow the task until set, and keep their value
 * when the task changes (EO-HUB-011). Removing asks whether to leave or unpublish the post there
 * (EO-HUB-010). Pushes run in the background (SiteJobs::PUSH) and only when the main site's
 * approval check passed and publishing isn't paused (EO-HUB-006, EO-HUB-016).
 *
 * @phpstan-import-type Effective from PayloadBuilder
 */
class PublishTargetService {

	/**
	 * Build the service.
	 *
	 * @param PublishTargetRepository $targets   Targets.
	 * @param SiteRepository          $sites     Sites.
	 * @param PayloadBuilder          $payloads  Payloads.
	 * @param GateCheck               $gate      Approval check.
	 * @param SitesSettings           $settings  Settings.
	 * @param SitesClient             $client    Client.
	 * @param SiteService             $site_svc  Site service (failures).
	 * @param ActivityLogger|null     $activity  Activity log.
	 * @param JobScheduler|null       $jobs      Jobs.
	 * @param PreviewRepository|null  $previews  Preview copy rows.
	 * @param CanonicalParams|null    $canonical Allowed canonical parameters.
	 * @param EnvironmentRule|null    $rule      Staging never publishes to production.
	 * @param FeedTargets|null        $feeds     Feeds as destinations (Feeds module, M4-T33).
	 * @param HoldRelease|null        $release   Releases a refresh task's held content (M4-T43).
	 */
	public function __construct(
		private PublishTargetRepository $targets,
		private SiteRepository $sites,
		private PayloadBuilder $payloads,
		private GateCheck $gate,
		private SitesSettings $settings,
		private SitesClient $client,
		private SiteService $site_svc,
		private ?ActivityLogger $activity = null,
		private ?JobScheduler $jobs = null,
		private ?PreviewRepository $previews = null,
		private ?CanonicalParams $canonical = null,
		private ?EnvironmentRule $rule = null,
		private ?FeedTargets $feeds = null,
		private ?HoldRelease $release = null
	) {
	}

	/**
	 * A task's targets in the REST shape (`GET /tasks/{id}/targets`).
	 *
	 * @param Task $task Task.
	 * @return list<array<string, mixed>>
	 */
	public function list( Task $task ): array {
		$targets  = $this->targets->for_task( $task->id );
		$sites    = $this->sites->find_many( array_values( array_filter( array_map( static fn( PublishTarget $t ): int => (int) $t->site_id, $targets ) ) ) );
		$approved = $this->gate->passed( $task );
		$out      = array();
		foreach ( $targets as $target ) {
			$site = $sites[ (int) $target->site_id ] ?? null;
			if ( null === $site ) {
				continue;
			}
			$out[] = $this->shape( $target, $site, $task, $approved );
		}
		if ( null !== $this->feeds ) {
			$out = array_merge( $out, $this->feeds->cards( $task, $approved ) );
		}

		return $out;
	}

	/**
	 * One target in the REST shape.
	 *
	 * @param PublishTarget $target   Target.
	 * @param Site          $site     Site.
	 * @param Task          $task     Task.
	 * @param bool|null     $approved Whether the task passed its approval check (read when null).
	 * @return array<string, mixed>
	 */
	public function shape( PublishTarget $target, Site $site, Task $task, ?bool $approved = null ): array {
		$approved  = $approved ?? $this->gate->passed( $task );
		$effective = $this->payloads->effective( $target, $site, $task );
		$has_time  = null !== $effective['scheduled_at'];
		$structure = $this->sites->structure( $site->id );

		return array(
			'id'                => $target->id,
			'target_type'       => $target->target_type,
			'display_status'    => PublishTarget::REMOVED !== $target->status && null !== $this->rule && $this->rule->blocks( $site ) ? PublishTarget::BLOCKED : ( null !== $target->relay() ? 'relaying' : $target->display_status( $approved, $has_time ) ),
			'site'              => array(
				'id'          => $site->id,
				'name'        => $site->label(),
				'host'        => $site->host(),
				'url'         => $site->url,
				'icon_url'    => $site->icon_url,
				'environment' => $site->environment,
				'is_local'    => $site->is_local,
				'seo_plugin'  => $site->seo_plugin,
				'status'      => $site->status,
				'timezone'    => (string) ( $site->health['timezone'] ?? '' ),
			),
			'overrides'         => (object) $target->public_overrides(),
			'seo_overrides'     => (object) $target->seo_overrides,
			'canonical'         => $target->canonical,
			'effective'         => $effective,
			'names'             => array(
				'author'     => self::name_of( $structure['authors'] ?? null, $effective['author'] ),
				'categories' => array_values( array_filter( array_map( static fn( int $id ) => self::name_of( $structure['categories'] ?? null, $id ), $effective['categories'] ) ) ),
			),
			'status'            => $target->status,
			'permalink'         => $target->permalink,
			'remote_url'        => $target->remote_url,
			'remote_id'         => $target->remote_id,
			'published_at'      => Dates::to_iso( $target->published_at ),
			'scheduled_at'      => Dates::to_iso( $target->scheduled_at ),
			'last_pushed_at'    => Dates::to_iso( $target->last_pushed_at ),
			'last_error'        => $target->last_error,
			'failure'           => in_array( $target->overrides['_failure'] ?? null, array( 'unreachable', 'rejected' ), true ) ? $target->overrides['_failure'] : null,
			'warnings'          => $this->warnings( $target, $task ),
			'relay'             => null === $target->relay() ? null : array(
				'status'     => (string) ( $target->relay()['status'] ?? 'queued' ),
				'attempts'   => (int) ( $target->relay()['attempts'] ?? 0 ),
				'last_error' => is_string( $target->relay()['last_error'] ?? null ) ? $target->relay()['last_error'] : null,
			),
			'needs_update'      => in_array( $target->status, array( PublishTarget::LIVE, PublishTarget::SCHEDULED ), true ) && null !== $target->content_hash && $this->hash_now( $target, $site, $task ) !== $target->content_hash,
			'drift'             => $target->drift(),
			'sync_from_master'  => $target->sync_from_master,
			'locale'            => $target->locale,
			'translation_group' => $target->translation_group,
		);
	}

	/**
	 * The warnings the site sent with its last answer. A `field_ignored` warning for a custom
	 * field (`meta.{key}`) also carries the field's `label` (the key when the field is gone),
	 * so the card can say which fields the site didn't save (R780).
	 *
	 * @param PublishTarget $target Target.
	 * @param Task          $task   Task.
	 * @return list<array<string, string>>
	 */
	private function warnings( PublishTarget $target, Task $task ): array {
		$stored = is_array( $target->overrides['_warnings'] ?? null ) ? array_values( array_filter( $target->overrides['_warnings'], 'is_array' ) ) : array();
		$labels = null;
		$out    = array();
		foreach ( $stored as $warning ) {
			$warning = array(
				'code'  => (string) ( $warning['code'] ?? '' ),
				'field' => (string) ( $warning['field'] ?? '' ),
			);
			if ( 'field_ignored' === $warning['code'] ) {
				$labels         ??= $this->payloads->field_labels( $task );
				$key              = str_starts_with( $warning['field'], 'meta.' ) ? substr( $warning['field'], 5 ) : $warning['field'];
				$warning['label'] = $labels[ $key ] ?? $key;
			}
			$out[] = $warning;
		}

		return $out;
	}

	/**
	 * Add or change targets (`PUT /tasks/{id}/targets`). Omitted targets are kept.
	 *
	 * @param Task                       $task    Task.
	 * @param list<array<string, mixed>> $inputs  `{site_id, overrides?, seo_overrides?, canonical?}`.
	 * @param bool                       $publish Whether the user may change a live target's schedule.
	 * @return list<array<string, mixed>> The task's targets.
	 * @throws RestError `400 rest_invalid_param`, `404`, `409 eorb_slug_in_use`.
	 */
	public function save( Task $task, array $inputs, bool $publish ): array {
		foreach ( $inputs as $index => $input ) {
			if ( 'feed' === ( $input['target_type'] ?? 'site' ) ) {
				if ( null === $this->feeds ) {
					throw new RestError( 'rest_invalid_param', __( 'Feeds are turned off.', 'editorialorbit' ), 400, array( 'params' => array( "targets[{$index}].feed_id" => __( 'Feeds are turned off.', 'editorialorbit' ) ) ) );
				}
				$this->feeds->add( $task, (int) ( $input['feed_id'] ?? 0 ), $this->gate->passed( $task ), $this->settings->is_paused(), (int) $index );
				continue;
			}
			$site_id = (int) ( $input['site_id'] ?? 0 );
			$site    = $this->sites->find( $site_id );
			if ( null === $site || $site->is_local || ! $site->is_connected() ) {
				throw new RestError( 'rest_invalid_param', __( 'That site isn’t connected.', 'editorialorbit' ), 400, array( 'params' => array( "targets[{$index}].site_id" => __( 'That site isn’t connected.', 'editorialorbit' ) ) ) );
			}

			$existing  = $this->targets->find_for_site( $task->id, $site_id );
			$overrides = null === $existing || PublishTarget::REMOVED === $existing->status ? array() : $existing->overrides;
			if ( array_key_exists( 'overrides', $input ) && is_array( $input['overrides'] ) ) {
				$overrides = $this->clean_overrides( $overrides, $input['overrides'], $index, $existing, $publish );
			}
			$seo = null === $existing || PublishTarget::REMOVED === $existing->status ? array() : $existing->seo_overrides;
			if ( array_key_exists( 'seo_overrides', $input ) && is_array( $input['seo_overrides'] ) ) {
				$seo = $this->clean_seo( $seo, $input['seo_overrides'], $index );
			}
			$canonical = self::canonical_input( $input['canonical'] ?? null );

			if ( isset( $overrides['slug'] ) && ( null === $existing || ( $existing->overrides['slug'] ?? null ) !== $overrides['slug'] ) ) {
				$this->check_slug( $site, (string) $overrides['slug'], $existing );
			}

			$defaults = $site->effective_settings( $this->settings->defaults() );
			if ( null === $existing ) {
				$id = $this->targets->create(
					array(
						'task_id'           => $task->id,
						'target_type'       => 'site',
						'site_id'           => $site_id,
						'overrides'         => $overrides,
						'seo_overrides'     => $seo,
						'status'            => PublishTarget::DRAFT,
						'canonical'         => $canonical ?? (string) $defaults['canonical'],
						'locale'            => $site->locale,
						'translation_group' => $task->translation_group,
					)
				);
				$this->log_target( 'target.added', $task, $site, $id );
			} elseif ( PublishTarget::REMOVED === $existing->status ) {
				$this->targets->update(
					$existing->id,
					array(
						'overrides'        => $overrides,
						'seo_overrides'    => $seo,
						'status'           => PublishTarget::DRAFT,
						'removed_at'       => null,
						'sync_from_master' => 1,
						'drift_state'      => 'none',
						'drift_detail'     => null,
						'canonical'        => $canonical ?? (string) $defaults['canonical'],
						'content_hash'     => null,
					)
				);
				$this->log_target( 'target.added', $task, $site, $existing->id );
			} else {
				$changes = array(
					'overrides'     => $overrides,
					'seo_overrides' => $seo,
				);
				if ( null !== $canonical ) {
					$changes['canonical'] = $canonical;
				}
				$this->targets->update( $existing->id, $changes );
			}
		}

		return $this->list( $task );
	}

	/**
	 * Remove a target (`DELETE /tasks/{id}/targets/{target_id}`): leave the post on the site, or
	 * unpublish it there (EO-HUB-010).
	 *
	 * @param Task          $task   Task.
	 * @param PublishTarget $target Target.
	 * @param string        $remote `keep` or `unpublish`.
	 */
	public function remove( Task $task, PublishTarget $target, string $remote ): void {
		if ( 'feed' === $target->target_type ) {
			$this->feeds?->remove( $task, $target->id, (int) $target->feed_id );
			return;
		}
		$site = null === $target->site_id ? null : $this->sites->find( $target->site_id );
		$this->targets->update(
			$target->id,
			array(
				'status'     => PublishTarget::REMOVED,
				'removed_at' => Dates::now_utc(),
			)
		);
		if ( 'unpublish' === $remote && $target->has_remote_post() && null !== $this->jobs ) {
			SiteJobs::push( $this->jobs, $target->id, 'unpublish' );
		}
		if ( null !== $site ) {
			$this->log_target( 'target.removed', $task, $site, $target->id, array( 'remote' => $remote ) );
		}
	}

	/**
	 * "Update on site" (`POST …/sync`): queue a push after the checks. A refresh task's held
	 * content (`hold_sync`) is released to the post on this site first, so the push carries
	 * it and later saves sync again (M4-T43); that needs the refresh task's own approval check.
	 *
	 * @param Task          $task   Task.
	 * @param PublishTarget $target Target.
	 * @throws RestError `409 eorb_publishing_paused`, `409 eorb_publish_gate`, `409 eorb_sync_kept_site`, `403 eorb_publish_gate` (held refresh task not approved).
	 */
	public function queue_sync( Task $task, PublishTarget $target ): void {
		if ( $this->settings->is_paused() ) {
			throw new RestError( 'eorb_publishing_paused', __( 'Publishing is paused for EditorialOrbit content.', 'editorialorbit' ), 409 );
		}
		if ( ! $this->gate->passed( $task ) ) {
			throw new RestError( 'eorb_publish_gate', __( 'This task isn’t approved yet. It goes to this site once it’s approved.', 'editorialorbit' ), 409 );
		}
		$site = null === $target->site_id ? null : $this->sites->find( $target->site_id );
		if ( null !== $site && null !== $this->rule && $this->rule->blocks( $site ) ) {
			throw new RestError( 'eorb_staging_to_production', __( 'Not sent: this is a staging site.', 'editorialorbit' ), 409 );
		}
		if ( ! $target->sync_from_master ) {
			throw new RestError( 'eorb_sync_kept_site', __( 'You kept the site’s version. Choose Resume updates first.', 'editorialorbit' ), 409 );
		}
		if ( null !== $this->release && $this->release->is_held( $task ) ) {
			$this->release->release( $task, get_current_user_id(), null === $site ? 'site' : 'site:' . $site->id );
		}
		if ( null !== $this->jobs ) {
			SiteJobs::push( $this->jobs, $target->id, 'upsert' );
		}
	}

	/**
	 * Push every target of a task that should go out (the task was published or scheduled here).
	 *
	 * @param Task $task Task.
	 * @return int Queued.
	 */
	public function queue_all( Task $task ): int {
		$queued = 0;
		foreach ( $this->targets->for_task( $task->id ) as $target ) {
			if ( ! $target->sync_from_master || PublishTarget::OUT_OF_SYNC === $target->status || null === $this->jobs ) {
				continue;
			}
			SiteJobs::push( $this->jobs, $target->id, 'upsert' );
			++$queued;
		}

		return $queued;
	}

	/**
	 * The approval reset (R18): take scheduled copies back on their sites (TC-HUB-013c).
	 *
	 * @param Task $task Task.
	 * @return int Queued.
	 */
	public function queue_unschedule( Task $task ): int {
		$queued = 0;
		foreach ( $this->targets->scheduled_for_task( $task->id ) as $target ) {
			if ( null !== $this->jobs ) {
				SiteJobs::push( $this->jobs, $target->id, 'unschedule' );
				++$queued;
			}
		}

		return $queued;
	}

	/**
	 * Preview on a connected site (`POST …/preview` and `…/preview-link`, EO-HUB-003, EO-HUB-018).
	 *
	 * @param Task          $task   Task.
	 * @param PublishTarget $target Target.
	 * @param bool          $share  Share preview link (logged).
	 * @return array{preview_url: string, expires_at: string}
	 * @throws RestError `502 eorb_site_unreachable`.
	 */
	public function preview( Task $task, PublishTarget $target, bool $share ): array {
		$site = null === $target->site_id ? null : $this->sites->find( $target->site_id );
		if ( null === $site ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		$payload = $this->payloads->build( $target, $site, $task, true );
		$key     = $this->settings->master_id() . ':' . $task->id;
		$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->put_preview( $ref, $key, $payload ) );
		$data    = is_array( $outcome['data'] ) ? $outcome['data'] : array();

		if ( 'ok' !== $outcome['kind'] || ! is_string( $data['preview_url'] ?? null ) ) {
			$this->site_svc->record_failure( $site, $outcome, $task->id, $target->id, 'preview_failed' );
			throw new RestError(
				'eorb_site_unreachable',
				/* translators: %s: site name. */
				sprintf( __( 'Couldn’t reach %s', 'editorialorbit' ), $site->label() ),
				502,
				array( 'detail' => $outcome['message'] )
			);
		}

		$now = Dates::now_utc();
		$this->previews?->save( $task->id, $site->id, (int) ( $data['post_id'] ?? 0 ), (string) ( $payload['content_hash'] ?? '' ), $now, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );

		$expires = is_string( $data['expires_at'] ?? null ) ? $data['expires_at'] : gmdate( DATE_ATOM, time() + HOUR_IN_SECONDS );
		if ( $share ) {
			$this->activity?->log(
				'preview.link_copied',
				'task',
				$task->id,
				array(
					'task_id' => $task->id,
					'meta'    => array(
						'site_id'    => $site->id,
						'site_name'  => $site->label(),
						'expires_at' => $expires,
					),
				)
			);
		}

		return array(
			'preview_url' => (string) $data['preview_url'],
			'expires_at'  => $expires,
		);
	}

	/**
	 * Settle a "Changed on the site" target (`POST …/resolve`, EO-HUB-014).
	 *
	 * @param Task          $task   Task.
	 * @param PublishTarget $target Target.
	 * @param string        $winner `master` (overwrite the site's post) or `site` (keep it).
	 * @return array<string, mixed> The target.
	 * @throws RestError `409` when it isn't out of sync; `502` when the site can't be reached.
	 */
	public function resolve( Task $task, PublishTarget $target, string $winner ): array {
		$site = null === $target->site_id ? null : $this->sites->find( $target->site_id );
		if ( null === $site ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}
		if ( PublishTarget::OUT_OF_SYNC !== $target->status && 'none' === $target->drift_state ) {
			throw new RestError( 'eorb_not_out_of_sync', __( 'This copy matches EditorialOrbit. There’s nothing to sort out.', 'editorialorbit' ), 409 );
		}

		if ( 'master' === $winner ) {
			$payload = $this->payloads->build( $target, $site, $task );
			$remote  = $target->remote_key();
			$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->resolve( $ref, $remote, 'master', $payload ) );
			if ( 'ok' !== $outcome['kind'] ) {
				$this->site_svc->record_failure( $site, $outcome, $task->id, $target->id );
				throw new RestError(
					'eorb_site_unreachable',
					/* translators: %s: site name. */
					sprintf( __( 'Couldn’t reach %s', 'editorialorbit' ), $site->label() ),
					502
				);
			}
			$this->targets->update(
				$target->id,
				array(
					'status'            => null !== $target->scheduled_at && strtotime( $target->scheduled_at . ' UTC' ) > time() ? PublishTarget::SCHEDULED : PublishTarget::LIVE,
					'drift_state'       => 'none',
					'drift_detail'      => null,
					'drift_detected_at' => null,
					'content_hash'      => (string) $payload['content_hash'],
					'last_pushed_at'    => Dates::now_utc(),
					'sync_from_master'  => 1,
				)
			);
		} else {
			$this->targets->update(
				$target->id,
				array(
					'status'            => PublishTarget::LIVE,
					'drift_state'       => 'none',
					'drift_detected_at' => null,
					'sync_from_master'  => 0,
				)
			);
		}

		$this->site_svc_clear_drift( $site, $target );
		$this->log_target( 'target.resolved', $task, $site, $target->id, array( 'winner' => $winner ) );

		$fresh = $this->targets->find( $target->id ) ?? $target;

		return $this->shape( $fresh, $site, $task );
	}

	/**
	 * "Resume updates" (`POST …/resume-sync`).
	 *
	 * @param Task          $task   Task.
	 * @param PublishTarget $target Target.
	 * @return array<string, mixed>
	 * @throws RestError `409` when updates already go out.
	 */
	public function resume_sync( Task $task, PublishTarget $target ): array {
		if ( $target->sync_from_master ) {
			throw new RestError( 'eorb_sync_on', __( 'Updates already go to this site.', 'editorialorbit' ), 409 );
		}
		$this->targets->update( $target->id, array( 'sync_from_master' => 1 ) );
		$site  = $this->sites->find( (int) $target->site_id );
		$fresh = $this->targets->find( $target->id ) ?? $target;

		return null === $site ? array() : $this->shape( $fresh, $site, $task );
	}

	/**
	 * The content hash the target would send now.
	 *
	 * @param PublishTarget $target Target.
	 * @param Site          $site   Site.
	 * @param Task          $task   Task.
	 */
	public function hash_now( PublishTarget $target, Site $site, Task $task ): string {
		return (string) ( $this->payloads->build( $target, $site, $task )['content_hash'] ?? '' );
	}

	/**
	 * Clean override input; `featured_media` needs `featured_alt` (R66), the canonical keeps only
	 * allowed parameters, a live target's schedule needs `eorb_publish`.
	 *
	 * @param array<string, mixed> $current  Current overrides.
	 * @param array<string, mixed> $input    New values (null removes, "Reset to task value").
	 * @param int                  $index    Position in the request.
	 * @param PublishTarget|null   $existing The target.
	 * @param bool                 $publish  User has `eorb_publish`.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_overrides( array $current, array $input, int $index, ?PublishTarget $existing, bool $publish ): array {
		$errors = array();
		$out    = $current;
		unset( $out['_unscheduled'] );

		foreach ( $input as $key => $value ) {
			if ( ! in_array( $key, PublishTarget::OVERRIDE_KEYS, true ) ) {
				continue;
			}
			if ( null === $value || '' === $value || ( array() === $value && ! in_array( $key, array( 'categories', 'tags' ), true ) ) ) {
				unset( $out[ $key ] );
				if ( 'featured_media' === $key ) {
					unset( $out['featured_alt'], $out['featured_caption'] );
				}
				continue;
			}
			switch ( $key ) {
				case 'title':
				case 'excerpt':
				case 'featured_alt':
				case 'featured_caption':
					$out[ $key ] = 'excerpt' === $key || 'featured_caption' === $key ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
					break;
				case 'slug':
					$slug = sanitize_title( (string) $value );
					if ( '' === $slug || strlen( $slug ) > 200 ) {
						$errors[ "targets[{$index}].overrides.slug" ] = __( 'Use letters, numbers and dashes.', 'editorialorbit' );
					}
					$out['slug'] = $slug;
					break;
				case 'author':
				case 'featured_media':
					$out[ $key ] = max( 0, (int) $value );
					break;
				case 'categories':
					$out['categories'] = array_values( array_filter( array_map( 'intval', (array) $value ) ) );
					break;
				case 'tags':
					$out['tags'] = array_values( array_filter( array_map( static fn( $t ) => is_int( $t ) ? $t : sanitize_text_field( (string) $t ), (array) $value ) ) );
					break;
				case 'scheduled_at':
					$time = strtotime( (string) $value );
					if ( false === $time ) {
						$errors[ "targets[{$index}].overrides.scheduled_at" ] = __( 'Choose a date and time.', 'editorialorbit' );
						break;
					}
					if ( null !== $existing && PublishTarget::LIVE === $existing->status && ! $publish ) {
						$errors[ "targets[{$index}].overrides.scheduled_at" ] = __( 'Only people who can publish can move a live post.', 'editorialorbit' );
						break;
					}
					$out['scheduled_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $time );
					break;
				case 'canonical':
					$url = esc_url_raw( (string) $value );
					if ( '' === $url ) {
						$errors[ "targets[{$index}].overrides.canonical" ] = __( 'Enter a full address.', 'editorialorbit' );
						break;
					}
					$clean = null === $this->canonical ? array(
						'url'     => $url,
						'removed' => array(),
					) : $this->canonical->clean( $url );
					if ( array() !== $clean['removed'] ) {
						/* translators: %s: query parameter names. */
						$errors[ "targets[{$index}].overrides.canonical" ] = sprintf( __( 'Parameter not allowed: %s', 'editorialorbit' ), implode( ', ', $clean['removed'] ) );
						break;
					}
					$out['canonical'] = $clean['url'];
					break;
			}
		}

		if ( isset( $out['featured_media'] ) && (int) $out['featured_media'] > 0 ) {
			$alt = trim( (string) ( $out['featured_alt'] ?? '' ) );
			if ( ! wp_attachment_is_image( (int) $out['featured_media'] ) ) {
				$errors[ "targets[{$index}].overrides.featured_media" ] = __( 'Choose an image.', 'editorialorbit' );
			} elseif ( '' === $alt || mb_strlen( $alt ) > 250 ) {
				$errors[ "targets[{$index}].overrides.featured_alt" ] = __( 'Describe the image for people who can’t see it.', 'editorialorbit' );
			}
		} else {
			unset( $out['featured_media'], $out['featured_alt'], $out['featured_caption'] );
		}

		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some options need fixing.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		return $out;
	}

	/**
	 * Clean SEO overrides (EO-HUB-012).
	 *
	 * @param array<string, mixed> $current Current.
	 * @param array<string, mixed> $input   New values (null removes).
	 * @param int                  $index   Position.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param` for a canonical with parameters that aren't allowed.
	 */
	private function clean_seo( array $current, array $input, int $index ): array {
		$out = $current;
		foreach ( $input as $key => $value ) {
			if ( ! in_array( $key, PublishTarget::SEO_KEYS, true ) ) {
				continue;
			}
			if ( null === $value || '' === $value ) {
				unset( $out[ $key ] );
				continue;
			}
			if ( 'og' === $key ) {
				$og        = is_array( $value ) ? $value : array();
				$out['og'] = array_filter(
					array(
						'title'       => isset( $og['title'] ) ? sanitize_text_field( (string) $og['title'] ) : null,
						'description' => isset( $og['description'] ) ? sanitize_textarea_field( (string) $og['description'] ) : null,
						'image_id'    => isset( $og['image_id'] ) ? (int) $og['image_id'] : null,
					),
					static fn( $v ): bool => null !== $v && '' !== $v && 0 !== $v
				);
				continue;
			}
			if ( 'canonical' === $key ) {
				$url   = esc_url_raw( (string) $value );
				$clean = null === $this->canonical ? array(
					'url'     => $url,
					'removed' => array(),
				) : $this->canonical->clean( $url );
				if ( '' === $url || array() !== $clean['removed'] ) {
					throw new RestError(
						'rest_invalid_param',
						__( 'Some options need fixing.', 'editorialorbit' ),
						400,
						array(
							'params' => array(
								/* translators: %s: query parameter names. */
								"targets[{$index}].seo_overrides.canonical" => '' === $url ? __( 'Enter a full address.', 'editorialorbit' ) : sprintf( __( 'Parameter not allowed: %s', 'editorialorbit' ), implode( ', ', $clean['removed'] ) ),
							),
						)
					);
				}
				$out['canonical'] = $clean['url'];
				continue;
			}
			$out[ $key ] = 'description' === $key ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
		}

		return $out;
	}

	/**
	 * Refuse a slug the site already uses for another post (`409 eorb_slug_in_use`, EO-HUB-011).
	 * Reads the site's published addresses; when the site can't be reached the push reports a
	 * `slug_conflict` instead.
	 *
	 * @param Site               $site     Site.
	 * @param string             $slug     Slug.
	 * @param PublishTarget|null $existing The target.
	 * @throws RestError `409 eorb_slug_in_use` with `data.suggested`.
	 */
	private function check_slug( Site $site, string $slug, ?PublishTarget $existing ): void {
		$used = array();
		for ( $page = 1; $page <= 5; $page++ ) {
			$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->structure( $ref, array( 'canonicals' ), $page ) );
			if ( 'ok' !== $outcome['kind'] || ! is_array( $outcome['data'] ) ) {
				return;
			}
			foreach ( is_array( $outcome['data']['canonicals'] ?? null ) ? $outcome['data']['canonicals'] : array() as $row ) {
				if ( ! is_array( $row ) || ( null !== $existing && (int) ( $row['post_id'] ?? 0 ) === (int) $existing->remote_id ) ) {
					continue;
				}
				$path                      = trim( (string) wp_parse_url( (string) ( $row['url'] ?? '' ), PHP_URL_PATH ), '/' );
				$used[ basename( $path ) ] = true;
			}
			$pages = (int) ( $outcome['data']['total_pages']['canonicals'] ?? 1 );
			if ( $page >= $pages ) {
				break;
			}
		}
		if ( ! isset( $used[ $slug ] ) ) {
			return;
		}

		$n = 2;
		while ( isset( $used[ $slug . '-' . $n ] ) && $n < 100 ) {
			++$n;
		}
		$suggested = $slug . '-' . $n;
		throw new RestError(
			'eorb_slug_in_use',
			/* translators: %s: the slug WordPress will use. */
			sprintf( __( 'Web address in use; it will be saved as %s', 'editorialorbit' ), $suggested ),
			409,
			array( 'suggested' => $suggested )
		);
	}

	/**
	 * Clear the informational "Changed on the site" problem of a target.
	 *
	 * @param Site          $site   Site.
	 * @param PublishTarget $target Target.
	 */
	private function site_svc_clear_drift( Site $site, PublishTarget $target ): void {
		( new \EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationErrorRepository() )->resolve_open( array( 'drift_detected' ), $site->id, $target->id );
	}

	/**
	 * Write a target event to the task's History with the site's name (EO-HUB-013).
	 *
	 * @param string               $action    Action.
	 * @param Task                 $task      Task.
	 * @param Site                 $site      Site.
	 * @param int                  $target_id Target.
	 * @param array<string, mixed> $meta      More.
	 */
	public function log_target( string $action, Task $task, Site $site, int $target_id, array $meta = array() ): void {
		$this->activity?->log(
			$action,
			'task',
			$task->id,
			array(
				'task_id' => $task->id,
				'meta'    => array(
					'target_id' => $target_id,
					'site_id'   => $site->id,
					'site_name' => $site->label(),
					'site'      => $site->label(),
				) + $meta,
			)
		);
	}

	/**
	 * A task's "Original page address" policy: the site setting's values (`self`, `master`,
	 * `custom`, settings-schema.md, R562). `source`, the old name for `master`, is still read.
	 *
	 * @param mixed $value Input.
	 * @return string|null The policy, or null when absent or unknown.
	 */
	private static function canonical_input( $value ): ?string {
		if ( 'source' === $value ) {
			return 'master';
		}

		return in_array( $value, SitesSettings::CANONICALS, true ) ? (string) $value : null;
	}

	/**
	 * A name in a structure list.
	 *
	 * @param mixed    $items List.
	 * @param int|null $id    ID.
	 */
	private static function name_of( $items, ?int $id ): ?string {
		if ( null === $id || ! is_array( $items ) ) {
			return null;
		}
		foreach ( $items as $item ) {
			if ( is_array( $item ) && (int) ( $item['id'] ?? 0 ) === $id ) {
				return (string) ( $item['name'] ?? '' );
			}
		}

		return null;
	}
}
