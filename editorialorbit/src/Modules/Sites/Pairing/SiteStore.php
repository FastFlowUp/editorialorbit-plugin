<?php
/**
 * MasterStore (connector-core) over the Sites tables (M2-T33, M2-T34).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Pairing;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Support\RemoteData;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterStore;

defined( 'ABSPATH' ) || exit;

/**
 * Pairing completes on the row the code was issued for: the row takes the site's key, UUID, REST
 * root, address (as the site reports it), versions and SEO plugin, becomes `paired`, and a first
 * health check and structure sync are queued. A re-pair of the same row replaces the key, so the
 * old `key_id` stops working (TC-HUB-001j). Only connected rows answer site_key().
 */
class SiteStore implements MasterStore {

	/**
	 * Build the store.
	 *
	 * @param SitesSettings          $settings Settings.
	 * @param SiteRepository         $sites    Sites.
	 * @param PairingCodeRepository  $codes    Codes.
	 * @param ActivityLogger|null    $activity Activity log.
	 * @param JobScheduler|null      $jobs     Jobs.
	 * @param IntegrationHealth|null $health   Integration Health.
	 */
	public function __construct(
		private SitesSettings $settings,
		private SiteRepository $sites,
		private PairingCodeRepository $codes,
		private ?ActivityLogger $activity = null,
		private ?JobScheduler $jobs = null,
		private ?IntegrationHealth $health = null
	) {
	}

	/**
	 * The main site's key pair.
	 */
	public function master_keys(): KeyPair {
		return $this->settings->master_keys();
	}

	/**
	 * The main site's identity.
	 *
	 * @return array{master_id: string, master_url: string, master_name: string, api: string}
	 */
	public function master_identity(): array {
		return $this->settings->identity();
	}

	/**
	 * Lowest connector-core accepted.
	 */
	public function min_connector_core(): ?string {
		return $this->settings->min_connector_core();
	}

	/**
	 * Remember an issued code.
	 *
	 * @param string $nonce   Nonce.
	 * @param int    $expires Expiry.
	 * @param mixed  $site_id Site row.
	 */
	public function add_code( string $nonce, int $expires, mixed $site_id ): void {
		$this->codes->add( $nonce, $expires, is_numeric( $site_id ) ? (int) $site_id : 0 );
	}

	/**
	 * A code.
	 *
	 * @param string $nonce Nonce.
	 * @return array{site_id: mixed, expires: int, used: bool}|null
	 */
	public function find_code( string $nonce ): ?array {
		$code = $this->codes->find( $nonce );
		if ( null === $code ) {
			return null;
		}

		// A code for a row that is gone can't pair.
		$site = $this->sites->find( $code['site_id'] );
		if ( null === $site || $site->is_local || Site::STATUS_REMOVED === $site->status ) {
			return null;
		}

		return $code;
	}

	/**
	 * Spend a code.
	 *
	 * @param string $nonce Nonce.
	 */
	public function spend_code( string $nonce ): bool {
		return $this->codes->spend( $nonce );
	}

	/**
	 * Store the site that completed pairing.
	 *
	 * @param mixed                $site_id    Row.
	 * @param array<string, mixed> $site       Validated pair/complete body.
	 * @param string               $public_key Raw public key.
	 * @return string|int `hub_id`.
	 */
	public function complete_site( mixed $site_id, array $site, string $public_key ): string|int {
		$site     = (array) RemoteData::clean( $site ); // The other site's own words: cleaned before any of them is kept.
		$id       = is_numeric( $site_id ) ? (int) $site_id : 0;
		$existing = $this->sites->find( $id );
		$repaired = null !== $existing && null !== $existing->paired_at;
		$now      = gmdate( 'Y-m-d H:i:s' );
		$hub_url  = untrailingslashit( esc_url_raw( (string) ( $site['hub_url'] ?? '' ) ) );
		$acts_as  = is_array( $site['acts_as'] ?? null ) ? $site['acts_as'] : array();
		$changes  = array(
			'api_url'           => esc_url_raw( (string) ( $site['hub_api'] ?? '' ) ),
			'site_uuid'         => substr( (string) ( $site['site_uuid'] ?? '' ), 0, 36 ),
			'key_id'            => KeyPair::key_id( $public_key ),
			'public_key'        => Base64Url::encode( $public_key ),
			'connector_version' => substr( (string) ( $site['connector_version'] ?? '' ), 0, 20 ),
			'protocol_version'  => (int) ( $site['protocol'] ?? 1 ),
			'status'            => Site::STATUS_PAIRED,
			'seo_plugin'        => in_array( $site['seo_plugin'] ?? null, array( 'yoast', 'rank_math' ), true ) ? $site['seo_plugin'] : null,
			'icon_url'          => is_string( $site['hub_icon_url'] ?? null ) && '' !== $site['hub_icon_url'] ? esc_url_raw( $site['hub_icon_url'] ) : null,
			'locale'            => is_string( $site['locale'] ?? null ) ? substr( $site['locale'], 0, 20 ) : null,
			'capabilities'      => array(
				'plugin'                 => (string) ( $site['plugin'] ?? '' ),
				'connector_core_version' => (string) ( $site['connector_core_version'] ?? '' ),
				'acts_as'                => array(
					'id'   => (int) ( $acts_as['id'] ?? 0 ),
					'name' => (string) ( $acts_as['name'] ?? '' ),
				),
			),
			'paired_at'         => $now,
			'last_seen_at'      => $now,
			'revoked_at'        => null,
		);
		if ( '' !== $hub_url && ( null === $existing || $existing->url !== $hub_url ) && null === $this->other_with_url( $hub_url, $id ) ) {
			$changes['url'] = $hub_url;
		}
		if ( null !== $existing && '' === trim( $existing->name ) ) {
			$changes['name'] = mb_substr( (string) ( $site['hub_name'] ?? '' ), 0, 191 );
		}

		$this->sites->update( $id, $changes );
		$this->codes->forget_site( $id );
		$this->health?->clear( array( 'site_unpaired', 'site_unreachable', 'site_url_changed' ), $id );
		$this->health?->clear_site_level( array( 'push_rejected' ), $id ); // Connected again (R744).

		$this->activity?->log(
			'site.paired',
			'site',
			$id,
			array(
				'source' => 'hub',
				'meta'   => array(
					'site_name' => null === $existing ? $hub_url : $existing->label(),
					'url'       => $hub_url,
					'repaired'  => $repaired,
				),
			)
		);

		if ( null !== $this->jobs ) {
			SiteJobs::structure( $this->jobs, $id, SiteJobs::AFTER_PAIRING );
		}

		return $id;
	}

	/**
	 * A connected site's public key.
	 *
	 * @param string $key_id Key ID.
	 */
	public function site_key( string $key_id ): ?string {
		$site = $this->sites->find_by_key_id( $key_id );

		return null !== $site && $site->is_connected() ? $site->public_key_raw() : null;
	}

	/**
	 * A site revoked its pairing (`DELETE /pairing` on the site, or the Connector was deleted).
	 *
	 * @param string $key_id Key ID.
	 * @param string $reason Reason.
	 */
	public function revoke_site( string $key_id, string $reason ): void {
		$site = $this->sites->find_by_key_id( $key_id );
		if ( null === $site ) {
			return;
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
		$this->activity?->log(
			'site.removed',
			'site',
			$site->id,
			array(
				'source' => 'hub',
				'meta'   => array(
					'site_name' => $site->label(),
					'by'        => 'site',
					'reason'    => RemoteData::text( $reason, 200 ),
				),
			)
		);
		$this->health?->record(
			'site_unpaired',
			array(
				'site_id' => $site->id,
				/* translators: %s: site name. */
				'message' => sprintf( __( '%s disconnected from this site. Connect it again to keep publishing there.', 'editorialorbit' ), $site->label() ),
				'detail'  => array(
					'by'     => 'site',
					'reason' => mb_substr( $reason, 0, 200 ),
				),
			)
		);
	}

	/**
	 * Another row with the same address.
	 *
	 * @param string $url Address.
	 * @param int    $id  This row.
	 */
	private function other_with_url( string $url, int $id ): ?Site {
		$found = $this->sites->find_by_url( $url );

		return null !== $found && $found->id !== $id ? $found : null;
	}
}
