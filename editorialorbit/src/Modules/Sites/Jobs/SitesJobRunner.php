<?php
/**
 * The Sites module's background jobs (jobs.md "Sites", M2-T36, T40, T41, T43, T45).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Jobs;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Modules\Sites\Pairing\PairingCodeRepository;
use EditorialOrbit\Modules\Sites\Pause;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesClient;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\SyncEventRepository;
use EditorialOrbit\Modules\Sites\Targets\Drift;
use EditorialOrbit\Modules\Sites\Targets\Pusher;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;

defined( 'ABSPATH' ) || exit;

/**
 * - `eorb_site_health_poll` (hourly): health of every connected site, then the events it sent
 *   since the last one received (missed webhooks, so drift is found within the hour), and old
 *   pairing codes dropped.
 * - `eorb_site_structure_sync` `{site_id}`: categories, tags, authors, broken mappings.
 * - `eorb_publish_target_push` `{target_id, action, attempt}`: Pusher.
 * - `eorb_webhook_process` `{sync_event_id}`: Drift.
 * - `eorb_publish_resume`: Pause::resume().
 * - `eorb_preview_cleanup` (the free plugin's hourly job, remote branch): copies on connected
 *   sites 24 h after their last preview are deleted there (`DELETE /connector/previews/{key}`).
 */
class SitesJobRunner extends Repository {

	/**
	 * Build the runner.
	 *
	 * @param SiteRepository                                   $sites    Sites.
	 * @param SiteService                                      $service  Health and structure.
	 * @param SitesClient                                      $client   Client.
	 * @param SyncEventRepository                              $events   Sync events.
	 * @param Drift                                            $drift    Webhook processing.
	 * @param Pusher                                           $pusher   Pushes.
	 * @param Pause                                            $pause    Pause.
	 * @param SitesSettings                                    $settings Settings.
	 * @param \EditorialOrbit\Modules\Sites\InstanceHooks|null $instance Moves (repair approval).
	 */
	public function __construct(
		private SiteRepository $sites,
		private SiteService $service,
		private SitesClient $client,
		private SyncEventRepository $events,
		private Drift $drift,
		private Pusher $pusher,
		private Pause $pause,
		private SitesSettings $settings,
		private ?\EditorialOrbit\Modules\Sites\InstanceHooks $instance = null
	) {
		parent::__construct();
	}

	/**
	 * `eorb_site_health_poll`.
	 *
	 * @return array{checked: int, events: int}
	 */
	public function health_poll(): array {
		$checked = 0;
		$events  = 0;
		foreach ( $this->sites->connected() as $site ) {
			$outcome = $this->service->check_health( $site );
			++$checked;
			if ( 'ok' !== $outcome['kind'] ) {
				continue;
			}
			$fresh   = $this->sites->find( $site->id ) ?? $site;
			$events += $this->pull_events( $fresh );
			$this->instance?->check_moved( $fresh );
		}
		( new PairingCodeRepository() )->purge( time() );

		return array(
			'checked' => $checked,
			'events'  => $events,
		);
	}

	/**
	 * Pull the events a site sent after the last one received here.
	 *
	 * @param Site $site Site.
	 * @return int New events.
	 */
	public function pull_events( Site $site ): int {
		$new = 0;
		for ( $round = 0; $round < 10; $round++ ) {
			$since   = $this->events->last_in_event_id( $site->id );
			$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->events( $ref, $since ) );
			if ( 'ok' !== $outcome['kind'] || ! is_array( $outcome['data'] ) ) {
				break;
			}
			$list  = array_values( array_filter( $outcome['data'], 'is_array' ) );
			$added = 0;
			foreach ( $list as $envelope ) {
				if ( $this->drift->receive( $site, $envelope ) ) {
					++$added;
				}
			}
			$new += $added;
			if ( count( $list ) < 100 || 0 === $added ) {
				break;
			}
		}

		return $new;
	}

	/**
	 * `eorb_site_structure_sync`.
	 *
	 * @param mixed $payload `{site_id}`.
	 */
	public function structure_sync( $payload ): void {
		$site_id = is_array( $payload ) ? (int) ( $payload['site_id'] ?? 0 ) : 0;
		$site    = $this->sites->find( $site_id );
		if ( null === $site || ! $site->is_connected() ) {
			return;
		}
		$this->service->check_health( $site );
		$fresh = $this->sites->find( $site_id );
		if ( null !== $fresh && $fresh->is_connected() ) {
			$this->service->sync_structure( $fresh );
		}
	}

	/**
	 * `eorb_publish_target_push`.
	 *
	 * @param mixed $payload Payload.
	 */
	public function push( $payload ): void {
		$this->pusher->run( $payload );
	}

	/**
	 * `eorb_webhook_process`.
	 *
	 * @param mixed $payload `{sync_event_id}`.
	 */
	public function webhook_process( $payload ): void {
		$this->drift->process( is_array( $payload ) ? (int) ( $payload['sync_event_id'] ?? 0 ) : 0 );
	}

	/**
	 * `eorb_publish_resume`.
	 */
	public function resume(): void {
		$this->pause->resume();
	}

	/**
	 * `eorb_preview_cleanup`, remote branch.
	 *
	 * @return int Copies deleted.
	 */
	public function preview_cleanup(): int {
		$table = $this->table( 'preview_copies' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- job batch.
		$rows    = $this->db->get_results( $this->db->prepare( 'SELECT id, task_id, site_id FROM %i WHERE site_id > 0 AND deleted_at IS NULL AND cleanup_at <= %s ORDER BY cleanup_at LIMIT 100', $table, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		$deleted = 0;
		$master  = $this->settings->master_id();
		foreach ( $rows ?? array() as $row ) {
			$site = $this->sites->find( (int) $row['site_id'] );
			$done = true;
			if ( null !== $site && $site->is_connected() ) {
				$key     = $master . ':' . (int) $row['task_id'];
				$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->delete_preview( $ref, $key ) );
				$done    = 'ok' === $outcome['kind'] || 404 === $outcome['status'] || 'unpaired' === $outcome['kind'];
			}
			if ( $done ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- job batch.
				$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET deleted_at = %s WHERE id = %d', $table, gmdate( 'Y-m-d H:i:s' ), (int) $row['id'] ) );
				++$deleted;
			}
		}

		return $deleted;
	}
}
