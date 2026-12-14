<?php
/**
 * Which connections a site uses: its own, or the network's (R55b, sso.md §12).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

use EditorialOrbit\Modules\Sso\SsoSettings;

defined( 'ABSPATH' ) || exit;

/**
 * A site uses its own active connections when `network_mode = own` (or on a single site);
 * otherwise, when the network has an active connection, the network's. Network connections
 * are read only on multisite and only when the main site has the tables.
 */
class ConnectionResolver {

	/**
	 * Site connections.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $site;

	/**
	 * Network connections.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $network;

	/**
	 * Settings.
	 *
	 * @var SsoSettings
	 */
	private SsoSettings $settings;

	/**
	 * Build.
	 *
	 * @param ConnectionRepository $site     Site connections.
	 * @param ConnectionRepository $network  Network connections.
	 * @param SsoSettings          $settings Settings.
	 */
	public function __construct( ConnectionRepository $site, ConnectionRepository $network, SsoSettings $settings ) {
		$this->site     = $site;
		$this->network  = $network;
		$this->settings = $settings;
	}

	/**
	 * Whether the network's connections apply to this site.
	 */
	public function uses_network(): bool {
		if ( ! is_multisite() || ! $this->network_table_ready() ) {
			return false;
		}
		if ( 'own' === $this->settings->network_mode() && SsoSettings::network()['allow_site_override'] ) {
			return false;
		}

		return array() !== $this->network->active();
	}

	/**
	 * Active connections people can sign in with here, in button order.
	 *
	 * @return list<Connection>
	 */
	public function active(): array {
		if ( SsoSettings::disabled_by_constant() ) {
			return array();
		}

		return $this->uses_network() ? $this->network->active() : $this->site->active();
	}

	/**
	 * A connection by slug that may be used here (active or not, for test sign-in).
	 *
	 * @param string $slug Slug.
	 */
	public function by_slug( string $slug ): ?Connection {
		$site = $this->site->find_by_slug( $slug );
		if ( null !== $site ) {
			return $site;
		}

		return is_multisite() && $this->network_table_ready() ? $this->network->find_by_slug( $slug ) : null;
	}

	/**
	 * A connection by ID and scope.
	 *
	 * @param int    $id    ID.
	 * @param string $scope `site` or `network`.
	 */
	public function by_id( int $id, string $scope = 'site' ): ?Connection {
		if ( 'network' === $scope ) {
			return is_multisite() && $this->network_table_ready() ? $this->network->find( $id ) : null;
		}

		return $this->site->find( $id );
	}

	/**
	 * A connection by its identity-link ID.
	 *
	 * @param int $link_id `Connection::link_id()`.
	 */
	public function by_link_id( int $link_id ): ?Connection {
		return $link_id > Connection::NETWORK_LINK_OFFSET
			? $this->by_id( $link_id - Connection::NETWORK_LINK_OFFSET, 'network' )
			: $this->by_id( $link_id, 'site' );
	}

	/**
	 * Whether a connection may be used to sign in on this site right now.
	 *
	 * @param Connection $connection Connection.
	 */
	public function usable( Connection $connection ): bool {
		foreach ( $this->active() as $active ) {
			if ( $active->id() === $connection->id() && $active->scope() === $connection->scope() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Site connections repository.
	 */
	public function site(): ConnectionRepository {
		return $this->site;
	}

	/**
	 * Network connections repository.
	 */
	public function network(): ConnectionRepository {
		return $this->network;
	}

	/**
	 * Whether the main site's connections table exists.
	 */
	private function network_table_ready(): bool {
		return (int) get_network_option( null, 'eorb_sso_network_db_version', 0 ) > 0;
	}
}
