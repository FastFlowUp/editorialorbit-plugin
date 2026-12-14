<?php
/**
 * Add, re-pair and remove sites (M2-T34, EO-HUB-008).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Pairing;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Mappings\MappingRepository;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesClient;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterEndpoints;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * A new site starts `pending` with a pairing code (10 minutes, single use) and a connect link
 * for the other site's Settings › Main site screen. There is no limit on how many sites
 * connect (ADR-024: quotas apply only to cloud services).
 *
 * @phpstan-type Pairing array{code: string, connect_url: string, connect_url_plugin: string, expires_at: string}
 */
class PairingService {

	/**
	 * Build the service.
	 *
	 * @param SiteRepository          $sites    Sites.
	 * @param SiteStore               $store    MasterStore.
	 * @param SitesSettings           $settings Settings.
	 * @param PublishTargetRepository $targets  Targets.
	 * @param MappingRepository       $mappings Mappings.
	 * @param SitesClient             $client   Client.
	 * @param IntegrationHealth       $health   Integration Health.
	 * @param ActivityLogger|null     $activity Activity log.
	 */
	public function __construct(
		private SiteRepository $sites,
		private SiteStore $store,
		private SitesSettings $settings,
		private PublishTargetRepository $targets,
		private MappingRepository $mappings,
		private SitesClient $client,
		private IntegrationHealth $health,
		private ?ActivityLogger $activity = null
	) {
	}

	/**
	 * The endpoints over this store (pairing codes, pair/complete, revoke, webhook checks).
	 */
	public function endpoints(): MasterEndpoints {
		return new MasterEndpoints( $this->store, new NonceStore() );
	}

	/**
	 * `{used, limit}` for `X-EO-Site-Limit`. There is no limit on connected sites: quotas
	 * apply only to cloud services (ADR-024), so `limit` is always null (unlimited).
	 *
	 * @return array{used: int, limit: int|null}
	 */
	public function usage(): array {
		return array(
			'used'  => count( $this->sites->counted( false ) ),
			'limit' => null,
		);
	}

	/**
	 * Add a site (`POST /sites`).
	 *
	 * @param string $url         Address.
	 * @param string $name        Display name.
	 * @param string $environment `production` or `staging`.
	 * @return array{site: Site, pairing: Pairing}
	 * @throws RestError `400`, `409 eorb_site_exists`, `400 eorb_weak_salts`.
	 */
	public function add( string $url, string $name, string $environment ): array {
		$url = self::clean_url( $url );
		if ( null === $url ) {
			throw new RestError( 'rest_invalid_param', __( 'Enter the site’s address, starting with https://.', 'editorialorbit' ), 400, array( 'params' => array( 'url' => __( 'Enter the site’s address, starting with https://.', 'editorialorbit' ) ) ) );
		}
		if ( ! $this->settings->can_store_keys() ) {
			throw new RestError( 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY in wp-config.php first, so the connection keys can be stored safely.', 'editorialorbit' ), 400 );
		}

		$local = $this->sites->local();
		if ( null !== $local && \EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity::normalise( $local->url ) === \EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity::normalise( $url ) ) {
			throw new RestError( 'eorb_site_exists', __( 'That’s this site. It’s always in Where to publish.', 'editorialorbit' ), 409, array( 'params' => array( 'url' => __( 'That’s this site.', 'editorialorbit' ) ) ) );
		}

		$existing = $this->sites->find_by_url( $url );
		if ( null !== $existing && Site::STATUS_REMOVED !== $existing->status ) {
			throw new RestError( 'eorb_site_exists', __( 'That site is already in the list.', 'editorialorbit' ), 409, array( 'params' => array( 'url' => __( 'That site is already in the list.', 'editorialorbit' ) ) ) );
		}

		$environment = in_array( $environment, Site::ENVIRONMENTS, true ) ? $environment : 'production';
		$name        = mb_substr( trim( wp_strip_all_tags( $name ) ), 0, 191 );
		$fields      = array(
			'url'                  => $url,
			'name'                 => $name,
			'environment'          => $environment,
			'status'               => Site::STATUS_PENDING,
			'settings'             => array(),
			'key_id'               => null,
			'public_key'           => null,
			'api_url'              => null,
			'site_uuid'            => null,
			'paired_at'            => null,
			'revoked_at'           => null,
			'last_seen_at'         => null,
			'last_sync_at'         => null,
			'health'               => array(),
			'environment_reported' => null,
		);

		if ( null !== $existing ) {
			// Added again after it was removed: the same row, so History keeps its name.
			$this->sites->update( $existing->id, $fields );
			$this->mappings->delete_site( $existing->id );
			$id = $existing->id;
		} else {
			$id = $this->sites->create( $fields );
		}

		$site = $this->sites->find( $id );
		if ( null === $site ) {
			throw new RestError( 'eorb_site_failed', __( 'The site couldn’t be added. Try again.', 'editorialorbit' ), 500 );
		}

		$this->activity?->log(
			'site.added',
			'site',
			$id,
			array(
				'meta' => array(
					'site_name'   => $site->label(),
					'url'         => $url,
					'environment' => $environment,
				),
			)
		);

		return array(
			'site'    => $site,
			'pairing' => $this->issue( $site ),
		);
	}

	/**
	 * A new code for a site (`POST /sites/{id}/pairing-code`, Re-pair). Earlier unspent codes stop
	 * working.
	 *
	 * @param Site $site Site.
	 * @return Pairing
	 * @throws RestError `409` for the main site.
	 */
	public function issue( Site $site ): array {
		if ( $site->is_local ) {
			throw new RestError( 'eorb_site_is_local', __( 'This site doesn’t need connecting.', 'editorialorbit' ), 409 );
		}

		try {
			$this->store->master_keys();
		} catch ( RuntimeException $error ) {
			throw new RestError( 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY in wp-config.php first, so the connection keys can be stored safely.', 'editorialorbit' ), 400 );
		}

		$codes = new PairingCodeRepository();
		$codes->forget_site( $site->id );
		$codes->purge( time() );
		$issued = $this->endpoints()->issue_code( $site->id );
		$base   = trailingslashit( $site->url ) . 'wp-admin/';

		return array(
			'code'               => $issued['code'],
			'connect_url'        => add_query_arg(
				array(
					'page'      => 'editorialorbit-connector',
					'eorb_pair' => rawurlencode( $issued['code'] ),
				),
				$base . 'options-general.php'
			),
			'connect_url_plugin' => add_query_arg(
				array(
					'page'      => 'eorb-settings',
					'tab'       => 'sites',
					'eorb_pair' => rawurlencode( $issued['code'] ),
				),
				$base . 'admin.php'
			),
			'expires_at'         => gmdate( DATE_ATOM, $issued['expires'] ),
		);
	}

	/**
	 * Remove a site (`DELETE /sites/{id}`): tell it (best effort), mark its targets removed, keep
	 * its posts there (EO-HUB-008).
	 *
	 * @param Site $site Site.
	 * @return array{revoked: bool, targets_removed: int, site_notified: bool}
	 * @throws RestError `409` for the main site.
	 */
	public function remove( Site $site ): array {
		if ( $site->is_local ) {
			throw new RestError( 'eorb_site_is_local', __( 'This site can’t be removed. It’s the main site.', 'editorialorbit' ), 409 );
		}

		$notified = false;
		if ( $site->is_connected() ) {
			$outcome  = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->revoke( $ref, 'removed' ) );
			$notified = 'ok' === $outcome['kind'];
		}

		$removed = $this->targets->remove_for_site( $site->id );
		$this->sites->update(
			$site->id,
			array(
				'status'     => Site::STATUS_REMOVED,
				'key_id'     => null,
				'public_key' => null,
				'revoked_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		( new PairingCodeRepository() )->forget_site( $site->id );
		$this->health->clear( array_keys( IntegrationHealth::CODES ), $site->id );

		$this->activity?->log(
			'site.removed',
			'site',
			$site->id,
			array(
				'meta' => array(
					'site_name'       => $site->label(),
					'by'              => 'master',
					'targets_removed' => $removed,
					'site_notified'   => $notified,
				),
			)
		);

		return array(
			'revoked'         => true,
			'targets_removed' => $removed,
			'site_notified'   => $notified,
		);
	}

	/**
	 * A clean address: http(s) with a host, no query or fragment, no trailing slash. `http://` is
	 * accepted only for local test addresses.
	 *
	 * @param string $url Typed address.
	 */
	public static function clean_url( string $url ): ?string {
		$url = trim( $url );
		// Another scheme (`file://`, `gopher://`) is refused, not read as a host name (R701).
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) && ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! isset( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$clean  = $scheme . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( 'http' === $scheme && ! Site::is_local_address( $clean ) ) {
			return null;
		}

		return strlen( $clean ) > 191 ? null : $clean;
	}
}
