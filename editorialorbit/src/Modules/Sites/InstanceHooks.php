<?php
/**
 * The Sites module's part of copies and moves of this site (M2-T52, M2-T54, R59).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Pairing\PairingCodeRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;

defined( 'ABSPATH' ) || exit;

/**
 * - `eorb_instance_marked` `copy`: this copy forgets its pairings and keys, on both sides, here
 *   only (the sites still trust the original): the main site's key pair and ID go, connected
 *   rows become `revoked` without telling the sites, and the destination pairing is deleted
 *   (TC-CORE-019b, TC-CORE-019m). There's no license activation before M5.
 * - `eorb_instance_marked` `moved`: every connected site is asked to approve the new address
 *   (`eorb_master_moved_notify`, 5 tries: 1 min, 5 min, 30 min, 2 h, 12 h). The hourly health
 *   check reads `GET /connector/master-moved/status` and raises or clears
 *   `repair_approval_pending` (EO-HUB-020).
 * - `eorb_instance_paused_counts`: connected sites waiting while safe mode is on.
 * - `eorb_page_banner`: `pause` while Pause all publishing is on, unless a more severe banner
 *   already claims the page (R62c).
 */
class InstanceHooks {

	public const NOTIFY = 'eorb_master_moved_notify';

	/**
	 * Build the hooks.
	 *
	 * @param SitesSettings     $settings Settings.
	 * @param SiteRepository    $sites    Sites.
	 * @param SitesClient       $client   Client.
	 * @param IntegrationHealth $health   Integration Health.
	 * @param JobScheduler|null $jobs     Jobs.
	 */
	public function __construct(
		private SitesSettings $settings,
		private SiteRepository $sites,
		private SitesClient $client,
		private IntegrationHealth $health,
		private ?JobScheduler $jobs = null
	) {
	}

	/**
	 * `eorb_instance_marked`.
	 *
	 * @param mixed $role `copy` or `moved`.
	 * @param mixed $old  Identity before.
	 * @param mixed $after Identity after.
	 */
	public function marked( $role, $old = array(), $after = array() ): void {
		if ( 'copy' === $role ) {
			$this->forget_pairings();
			return;
		}
		if ( 'moved' !== $role ) {
			return;
		}

		$old   = is_array( $old ) ? $old : array();
		$after = is_array( $after ) ? $after : array();
		$ids   = array();
		foreach ( $this->sites->connected() as $site ) {
			$caps                 = $site->capabilities;
			$caps['move_pending'] = true;
			$this->sites->update( $site->id, array( 'capabilities' => $caps ) );
			$ids[] = $site->id;
		}
		if ( array() === $ids || null === $this->jobs ) {
			return;
		}
		$this->jobs->schedule_single(
			time(),
			self::NOTIFY,
			array(
				'site_ids' => $ids,
				'old_url'  => (string) ( $old['url'] ?? '' ),
				'new_url'  => (string) ( $after['url'] ?? home_url() ),
				'attempt'  => 1,
			),
			SiteJobs::MODULE,
			false
		);
	}

	/**
	 * Job `eorb_master_moved_notify`: tell each site the new address (signed with the key it
	 * already trusts); sites that couldn't be told are tried again later.
	 *
	 * @param mixed $payload `{site_ids, old_url, new_url, attempt}`.
	 * @return int Sites told.
	 */
	public function notify( $payload ): int {
		$payload = is_array( $payload ) ? $payload : array();
		$attempt = max( 1, (int) ( $payload['attempt'] ?? 1 ) );
		$body    = array(
			'master_id'   => $this->settings->master_id(),
			'old_url'     => (string) ( $payload['old_url'] ?? '' ),
			'new_url'     => (string) ( $payload['new_url'] ?? home_url() ),
			'install_id'  => (string) ( get_option( 'eorb_instance', array() )['install_id'] ?? '' ),
			'environment' => (string) ( get_option( 'eorb_instance', array() )['environment'] ?? 'production' ),
		);
		$told    = 0;
		$retry   = array();
		foreach ( array_map( 'intval', (array) ( $payload['site_ids'] ?? array() ) ) as $id ) {
			$site = $this->sites->find( $id );
			if ( null === $site || ! $site->is_connected() ) {
				continue;
			}
			$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->master_moved( $ref, $body ) );
			if ( 'ok' === $outcome['kind'] ) {
				++$told;
				continue;
			}
			$retry[] = $id;
		}

		if ( array() !== $retry && $attempt <= count( SiteJobs::BACKOFF ) && null !== $this->jobs ) {
			$this->jobs->schedule_single(
				time() + SiteJobs::BACKOFF[ $attempt - 1 ],
				self::NOTIFY,
				array( 'site_ids' => $retry ) + $payload + array( 'attempt' => $attempt + 1 ),
				SiteJobs::MODULE,
				false
			);
		}

		return $told;
	}

	/**
	 * Hourly: whether a site approved the new address yet.
	 *
	 * @param Site $site Site.
	 */
	public function check_moved( Site $site ): void {
		if ( true !== ( $site->capabilities['move_pending'] ?? false ) ) {
			return;
		}
		$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->master_moved_status( $ref ) );
		if ( 'ok' !== $outcome['kind'] || ! is_array( $outcome['data'] ) ) {
			return;
		}
		if ( true === ( $outcome['data']['pending'] ?? false ) ) {
			$this->health->record(
				'repair_approval_pending',
				array(
					'site_id' => $site->id,
					/* translators: %s: site name. */
					'message' => sprintf( __( 'Waiting for %s to approve this site’s new address.', 'editorialorbit' ), $site->label() ),
				)
			);
			return;
		}

		$caps = $site->capabilities;
		unset( $caps['move_pending'] );
		$this->sites->update( $site->id, array( 'capabilities' => $caps ) );
		$this->health->clear( array( 'repair_approval_pending' ), $site->id );
	}

	/**
	 * `eorb_instance_paused_counts`: connected sites that wait while this site is paused.
	 *
	 * @param mixed $counts Counts.
	 * @return mixed
	 */
	public function paused_counts( $counts ) {
		if ( is_array( $counts ) ) {
			$counts['connected_sites'] = count( $this->sites->connected() );
		}

		return $counts;
	}

	/**
	 * `eorb_page_banner` (early): Pause all publishing claims the page when nothing else does.
	 *
	 * @param mixed $banner Banner so far.
	 * @return mixed
	 */
	public function page_banner( $banner ) {
		return ( null === $banner || '' === $banner ) && $this->settings->is_paused() ? 'pause' : $banner;
	}

	/**
	 * This copy forgets its pairings and keys, without telling the sites.
	 */
	private function forget_pairings(): void {
		$stored = $this->settings->all();
		unset( $stored['master_keys'], $stored['master_id'], $stored['waiting'] );
		update_option( SitesSettings::OPTION, $stored, false );

		foreach ( $this->sites->all() as $site ) {
			if ( $site->is_local || ( null === $site->key_id && Site::STATUS_PENDING !== $site->status ) ) {
				continue;
			}
			$this->sites->update(
				$site->id,
				array(
					'status'     => Site::STATUS_REVOKED,
					'key_id'     => null,
					'public_key' => null,
					'revoked_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			( new PairingCodeRepository() )->forget_site( $site->id );
		}

		$connector = Connector::instance();
		if ( null !== $connector && $connector->settings->is_paired() ) {
			$connector->settings->delete_pairing();
		}
	}
}
