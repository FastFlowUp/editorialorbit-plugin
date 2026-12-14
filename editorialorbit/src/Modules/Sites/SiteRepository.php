<?php
/**
 * SQL for `eorb_sites` and the cached structure of each site.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The main site's own row (`is_local = 1`, "Main site (this site)") is made by ensure_local() on
 * activation and listed first. A site's structure (categories, tags, authors, post types) from
 * the last `eorb_site_structure_sync` is kept in the option `eorb_site_structure_{id}` (not
 * autoloaded), since the table has no column for it (R330).
 */
class SiteRepository extends Repository {

	/**
	 * Columns a caller may write.
	 *
	 * @var list<string>
	 */
	private const COLUMNS = array( 'url', 'name', 'environment', 'is_local', 'icon_url', 'api_url', 'site_uuid', 'key_id', 'public_key', 'connector_version', 'protocol_version', 'status', 'seo_plugin', 'capabilities', 'settings', 'health', 'last_seen_at', 'last_sync_at', 'paired_at', 'revoked_at', 'locale', 'environment_reported', 'install_id' );

	/**
	 * One site.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Site {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'sites' ), $id ), ARRAY_A );

		return is_array( $row ) ? Site::from_row( $row ) : null;
	}

	/**
	 * Several sites, by ID.
	 *
	 * @param array $ids IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int, Site>
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; integers only.
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE id IN ({$list})", $this->table( 'sites' ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$sites = array();
		foreach ( $rows ?? array() as $row ) {
			$site               = Site::from_row( $row );
			$sites[ $site->id ] = $site;
		}

		return $sites;
	}

	/**
	 * The site with the same address (scheme, `www.` and trailing slash ignored).
	 *
	 * @param string $url Address.
	 */
	public function find_by_url( string $url ): ?Site {
		$wanted = Identity::normalise( $url );
		foreach ( $this->all() as $site ) {
			if ( Identity::normalise( $site->url ) === $wanted ) {
				return $site;
			}
		}

		return null;
	}

	/**
	 * The site holding a key.
	 *
	 * @param string $key_id Key ID.
	 */
	public function find_by_key_id( string $key_id ): ?Site {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE key_id = %s', $this->table( 'sites' ), $key_id ), ARRAY_A );

		return is_array( $row ) ? Site::from_row( $row ) : null;
	}

	/**
	 * Every site, the main site first, then by name.
	 *
	 * @param array{status?: string, environment?: string} $filters Filters.
	 * @return list<Site>
	 */
	public function all( array $filters = array() ): array {
		$where = array( '1=1' );
		$args  = array( $this->table( 'sites' ) );
		if ( isset( $filters['status'] ) && '' !== $filters['status'] ) {
			$where[] = 'status = %s';
			$args[]  = $filters['status'];
		}
		if ( isset( $filters['environment'] ) && '' !== $filters['environment'] ) {
			$where[] = 'environment = %s';
			$args[]  = $filters['environment'];
		}
		$sql = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY is_local DESC, name ASC, id ASC';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; placeholders only.
		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$args ), ARRAY_A );

		return array_values( array_map( array( Site::class, 'from_row' ), $rows ?? array() ) );
	}

	/**
	 * Sites with a working pairing (not the main site).
	 *
	 * @return list<Site>
	 */
	public function connected(): array {
		return array_values( array_filter( $this->all(), static fn( Site $site ): bool => $site->is_connected() ) );
	}

	/**
	 * The main site's own row.
	 */
	public function local(): ?Site {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE is_local = 1 ORDER BY id LIMIT 1', $this->table( 'sites' ) ), ARRAY_A );

		return is_array( $row ) ? Site::from_row( $row ) : null;
	}

	/**
	 * Make (or refresh) the main site's row: "Main site (this site)". Its locale is this site's
	 * `get_locale()` (EO-CORE-016).
	 */
	public function ensure_local(): Site {
		$url    = untrailingslashit( home_url() );
		$name   = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$icon   = get_site_icon_url( 64 );
		$fields = array(
			'url'      => $url,
			'name'     => $name,
			'icon_url' => '' === $icon ? null : $icon,
			'status'   => Site::STATUS_PAIRED,
			'locale'   => substr( get_locale(), 0, 20 ),
		);

		$local = $this->local();
		if ( null === $local ) {
			$id = $this->insert_row(
				'sites',
				$fields + array(
					'is_local'    => 1,
					'environment' => 'production',
					'paired_at'   => $this->now(),
					'created_at'  => $this->now(),
				)
			);

			return $this->find( $id ) ?? $this->local_or_fail();
		}

		if ( $local->url !== $url || $local->name !== $name || $local->icon_url !== $fields['icon_url'] || $local->locale !== $fields['locale'] ) {
			$this->update( $local->id, $fields );
			return $this->find( $local->id ) ?? $local;
		}

		return $local;
	}

	/**
	 * Add a site.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int New ID.
	 */
	public function create( array $data ): int {
		$row               = array_intersect_key( $data, array_flip( self::COLUMNS ) );
		$row['created_at'] = $this->now();

		return $this->insert_row( 'sites', self::encode( $row ) );
	}

	/**
	 * Change a site.
	 *
	 * @param int                  $id      ID.
	 * @param array<string, mixed> $changes Columns.
	 */
	public function update( int $id, array $changes ): void {
		$row = array_intersect_key( $changes, array_flip( self::COLUMNS ) );
		if ( array() === $row ) {
			return;
		}
		$this->db->update( $this->table( 'sites' ), self::encode( $row ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
	}

	/**
	 * Connected sites that count against the plan's limit: not the main site, not removed or
	 * revoked, and (unless `$count_local`) not on a local test address (R47c).
	 *
	 * @param bool $count_local Count `localhost`, `*.local` and `*.test` too.
	 * @return list<Site> Oldest first.
	 */
	public function counted( bool $count_local ): array {
		$sites = array_filter(
			$this->all(),
			static fn( Site $site ): bool => ! $site->is_local
				&& ! in_array( $site->status, array( Site::STATUS_REMOVED, Site::STATUS_REVOKED ), true )
				&& ( $count_local || ! Site::is_local_address( $site->url ) )
		);
		usort( $sites, static fn( Site $a, Site $b ): int => $a->id <=> $b->id );

		return array_values( $sites );
	}

	/**
	 * The site's cached structure.
	 *
	 * @param int $id Site.
	 * @return array<string, mixed>
	 */
	public function structure( int $id ): array {
		$stored = get_option( 'eorb_site_structure_' . $id, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Keep a site's structure.
	 *
	 * @param int                  $id        Site.
	 * @param array<string, mixed> $structure Structure.
	 */
	public function save_structure( int $id, array $structure ): void {
		update_option( 'eorb_site_structure_' . $id, $structure, false );
	}

	/**
	 * The main site's row, which must exist after an insert.
	 *
	 * @throws \EditorialOrbit\Core\Database\DatabaseException When it doesn't.
	 */
	private function local_or_fail(): Site {
		$local = $this->local();
		if ( null === $local ) {
			throw new \EditorialOrbit\Core\Database\DatabaseException( 'The main site row could not be created.' );
		}

		return $local;
	}

	/**
	 * Arrays to JSON.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, string|int|float|null>
	 */
	private static function encode( array $row ): array {
		foreach ( array( 'capabilities', 'settings', 'health' ) as $json ) {
			if ( isset( $row[ $json ] ) && is_array( $row[ $json ] ) ) {
				$row[ $json ] = Json::encode( $row[ $json ] );
			}
		}
		foreach ( $row as $key => $value ) {
			if ( is_bool( $value ) ) {
				$row[ $key ] = $value ? 1 : 0;
			} elseif ( ! is_scalar( $value ) && null !== $value ) {
				$row[ $key ] = Json::encode( $value );
			}
		}

		/**
		 * Scalars only now.
		 *
		 * @var array<string, string|int|float|null> $row
		 */
		return $row;
	}
}
