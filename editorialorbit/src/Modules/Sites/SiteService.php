<?php
/**
 * Health, structure and mappings of connected sites (M2-T36, M2-T37).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\Mappings\MappingRepository;
use EditorialOrbit\Support\RemoteData;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Health: check_health() updates `eorb_sites.health`, `status`, `seo_plugin`, versions, locale and the
 * reported environment, and raises or clears `site_unreachable`, `site_unpaired`,
 * `site_url_changed` and `connector_outdated`. sync_structure() caches categories, tags, authors
 * and post types, then flags mappings whose term or author no longer exists (`broken_mappings`,
 * `mapping_broken`, EO-HUB-009).
 *
 * @phpstan-import-type Outcome from SitesClient
 * @phpstan-type Broken array{type: string, id: int, remote_taxonomy?: string, remote_id: int}
 */
class SiteService {

	/**
	 * Build the service.
	 *
	 * @param SiteRepository      $sites    Sites.
	 * @param MappingRepository   $mappings Mappings.
	 * @param SitesClient         $client   Client.
	 * @param IntegrationHealth   $health   Integration Health.
	 * @param SitesSettings       $settings Settings.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct(
		private SiteRepository $sites,
		private MappingRepository $mappings,
		private SitesClient $client,
		private IntegrationHealth $health,
		private SitesSettings $settings,
		private ?ActivityLogger $activity = null
	) {
	}

	/**
	 * Ask a site how it is and record the answer.
	 *
	 * @param Site $site Site.
	 * @return Outcome
	 */
	public function check_health( Site $site ): array {
		$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->health( $ref ) );
		$now     = gmdate( 'Y-m-d H:i:s' );

		if ( 'ok' === $outcome['kind'] && is_array( $outcome['data'] ) ) {
			$health = $outcome['data'];
			// The clone rule on the signed body too (EO-HUB-017).
			$reported_url  = is_string( $health['home_url'] ?? null ) ? $health['home_url'] : '';
			$reported_uuid = is_string( $health['site_uuid'] ?? null ) ? $health['site_uuid'] : '';
			if ( ( '' !== $reported_url && Identity::url_changed( $site->url, $reported_url ) ) || ( '' !== $reported_uuid && null !== $site->site_uuid && $reported_uuid !== $site->site_uuid ) ) {
				$outcome = array(
					'kind'    => 'url_changed',
					'status'  => 401,
					'code'    => 'eorb_site_url_changed',
					'message' => __( 'This site’s address changed; connect it again.', 'editorialorbit' ),
					'data'    => array( 'home_url' => $reported_url ),
				);
			}
		}

		if ( 'ok' !== $outcome['kind'] ) {
			$this->record_failure( $site, $outcome, null, null );
			return $outcome;
		}

		$health   = is_array( $outcome['data'] ) ? (array) RemoteData::clean( $outcome['data'] ) : array();
		$core     = (string) ( $health['connector_core_version'] ?? '' );
		$outdated = true === ( $health['outdated'] ?? false ) || ( '' !== $core && version_compare( $core, $this->settings->min_connector_core(), '<' ) );
		$changes  = array(
			'health'            => array_intersect_key( $health, array_flip( array( 'wp_version', 'php_version', 'connector_core_version', 'plugin_version', 'plugin', 'permalink_structure', 'seo_plugin', 'acf', 'languages', 'locale', 'timezone', 'workflows_on', 'time', 'home_url', 'outdated', 'min_connector_core', 'environment', 'install_id', 'safe_mode', 'features' ) ) ) + array(
				'outdated'   => $outdated,
				'checked_at' => (string) Dates::to_iso( $now ),
			),
			'status'            => $outdated ? Site::STATUS_OUTDATED : Site::STATUS_PAIRED,
			'seo_plugin'        => in_array( $health['seo_plugin'] ?? null, array( 'yoast', 'rank_math' ), true ) ? $health['seo_plugin'] : null,
			'connector_version' => substr( (string) ( $health['plugin_version'] ?? $site->connector_version ), 0, 20 ),
			'last_seen_at'      => $now,
		);
		if ( is_string( $health['locale'] ?? null ) && '' !== $health['locale'] ) {
			$changes['locale'] = substr( $health['locale'], 0, 20 );
		}
		if ( is_string( $health['environment'] ?? null ) && '' !== $health['environment'] ) {
			$changes['environment_reported'] = substr( $health['environment'], 0, 12 );
		}
		if ( is_string( $health['install_id'] ?? null ) && 36 === strlen( $health['install_id'] ) ) {
			$changes['install_id'] = $health['install_id'];
		}
		$this->sites->update( $site->id, $changes );
		$this->health->clear( array( 'site_unreachable', 'site_unpaired', 'site_url_changed', 'site_in_safe_mode' ), $site->id );

		if ( $outdated ) {
			$this->health->record(
				'connector_outdated',
				array(
					'site_id' => $site->id,
					/* translators: 1: site name, 2: version. */
					'message' => sprintf( __( 'Update EditorialOrbit on %1$s. Its connection is version %2$s.', 'editorialorbit' ), $site->label(), '' !== $core ? $core : '?' ),
					'detail'  => array(
						'connector_core_version' => $core,
						'min_connector_core'     => $this->settings->min_connector_core(),
					),
				)
			);
		} else {
			$this->health->clear( array( 'connector_outdated' ), $site->id );
		}

		return $outcome;
	}

	/**
	 * Read a site's categories, tags, authors and post types and keep them.
	 *
	 * @param Site $site Site.
	 * @return array{outcome: Outcome, broken: list<Broken>}
	 */
	public function sync_structure( Site $site ): array {
		$parts     = array( 'post_types', 'categories', 'tags', 'authors' );
		$structure = array(
			'post_types' => array(),
			'categories' => array(),
			'tags'       => array(),
			'authors'    => array(),
		);
		$page      = 1;
		$pages     = 1;
		$outcome   = null;

		do {
			$outcome = $this->client->call( $site, static fn( MasterClient $c, array $ref ) => $c->structure( $ref, $parts, $page ) );
			if ( 'ok' !== $outcome['kind'] || ! is_array( $outcome['data'] ) ) {
				$this->record_failure( $site, $outcome, null, null );
				return array(
					'outcome' => $outcome,
					'broken'  => array(),
				);
			}
			$data = $outcome['data'];
			foreach ( $parts as $part ) {
				if ( ! is_array( $data[ $part ] ?? null ) ) {
					continue;
				}
				if ( 'post_types' === $part ) {
					$structure['post_types'] = 1 === $page ? (array) RemoteData::clean( $data['post_types'] ) : $structure['post_types'];
				} else {
					$structure[ $part ] = array_merge( $structure[ $part ], RemoteData::records( $data[ $part ] ) );
				}
			}
			$totals = is_array( $data['total_pages'] ?? null ) ? array_map( 'intval', $data['total_pages'] ) : array();
			$pages  = min( 50, max( 1, array() === $totals ? 1 : max( $totals ) ) );
			++$page;
		} while ( $page <= $pages );

		$structure['synced_at'] = (string) Dates::to_iso( gmdate( 'Y-m-d H:i:s' ) );
		$this->sites->save_structure( $site->id, $structure );
		$this->sites->update( $site->id, array( 'last_seen_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->health->clear_site_level( array( 'push_rejected' ), $site->id ); // A refused sync is over (R744).

		$broken = $this->broken_mappings( $site->id );
		if ( array() !== $broken ) {
			$this->health->record(
				'mapping_broken',
				array(
					'site_id' => $site->id,
					'message' => sprintf(
						/* translators: 1: number of matches, 2: site name. */
						_n( '%1$d category or author you matched no longer exists on %2$s. New posts use the site’s defaults.', '%1$d categories or authors you matched no longer exist on %2$s. New posts use the site’s defaults.', count( $broken ), 'editorialorbit' ),
						count( $broken ),
						$site->label()
					),
					'detail'  => array( 'broken_mappings' => $broken ),
				)
			);
		} else {
			$this->health->clear( array( 'mapping_broken' ), $site->id );
		}

		return array(
			'outcome' => $outcome,
			'broken'  => $broken,
		);
	}

	/**
	 * Mappings that point at a term or author the site no longer has.
	 *
	 * @param int $site_id Site.
	 * @return list<Broken>
	 */
	public function broken_mappings( int $site_id ): array {
		$structure = $this->sites->structure( $site_id );
		if ( array() === $structure ) {
			return array();
		}

		$ids   = static function ( string $key ) use ( $structure ): array {
			$list = is_array( $structure[ $key ] ?? null ) ? $structure[ $key ] : array();
			return array_map( static fn( $item ): int => is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : 0, $list );
		};
		$known = array(
			'category' => $ids( 'categories' ),
			'post_tag' => $ids( 'tags' ),
		);
		$users = $ids( 'authors' );

		$broken = array();
		foreach ( $this->mappings->term_maps( $site_id ) as $map ) {
			$list = $known[ $map['remote_taxonomy'] ] ?? array();
			if ( ! in_array( $map['remote_term_id'], $list, true ) ) {
				$broken[] = array(
					'type'            => 'term',
					'id'              => $map['term_taxonomy_id'],
					'remote_taxonomy' => $map['remote_taxonomy'],
					'remote_id'       => $map['remote_term_id'],
				);
			}
		}
		foreach ( $this->mappings->author_maps( $site_id ) as $map ) {
			if ( ! in_array( $map['remote_user_id'], $users, true ) ) {
				$broken[] = array(
					'type'      => 'author',
					'id'        => $map['user_id'],
					'remote_id' => $map['remote_user_id'],
				);
			}
		}

		return $broken;
	}

	/**
	 * Health and structure now (`POST /sites/{id}/refresh`, "Check connection").
	 *
	 * @param Site $site Site.
	 * @return Outcome
	 */
	public function refresh( Site $site ): array {
		$outcome = $this->check_health( $site );
		if ( 'ok' !== $outcome['kind'] ) {
			return $outcome;
		}
		$fresh = $this->sites->find( $site->id ) ?? $site;

		return $this->sync_structure( $fresh )['outcome'];
	}

	/**
	 * Whether a site was paired in the last five minutes.
	 *
	 * @param Site $site Site.
	 */
	public static function just_paired( Site $site ): bool {
		$paired = null === $site->paired_at ? false : strtotime( $site->paired_at . ' UTC' );

		return false !== $paired && $paired > time() - 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * Record a failed request on a site: status and Integration Health.
	 *
	 * @param Site     $site      Site.
	 * @param array    $outcome   Outcome.
	 * @param int|null $task_id   Task.
	 * @param int|null $target_id Target.
	 * @param string   $rejected  Code for a 4xx.
	 * @phpstan-param Outcome $outcome
	 */
	public function record_failure( Site $site, array $outcome, ?int $task_id, ?int $target_id, string $rejected = 'push_rejected' ): void {
		$code = SitesClient::error_code( $outcome['kind'], $rejected );
		if ( null === $code ) {
			return;
		}
		if ( 'site_unpaired' === $code && self::just_paired( $site ) ) {
			return; // It may still be saving the pairing it just made (R583); not a lost connection.
		}

		$status = match ( $outcome['kind'] ) {
			'unreachable' => Site::STATUS_OFFLINE,
			'unpaired', 'url_changed' => Site::STATUS_EXPIRED,
			default => null,
		};
		if ( null !== $status && $site->status !== $status && $site->is_connected() ) {
			$this->sites->update( $site->id, array( 'status' => $status ) );
		}

		$message = match ( $code ) {
			// Per state (R745): a post that used up its retries needs Try again; otherwise posts wait.
			'site_unreachable'  => null !== $target_id
				/* translators: %s: site name. */
				? sprintf( __( 'Can’t reach %s, so the post didn’t go out. Use Try again on the task when the site is back online.', 'editorialorbit' ), $site->label() )
				/* translators: %s: site name. */
				: sprintf( __( 'Can’t reach %s. Posts will wait and be sent again when it answers.', 'editorialorbit' ), $site->label() ),
			/* translators: %s: site name. */
			'site_unpaired'     => sprintf( __( '%s stopped trusting this site. It may need connecting again.', 'editorialorbit' ), $site->label() ),
			/* translators: %s: site name. */
			'site_url_changed'  => sprintf( __( '%s answered from a different address. Connect it again.', 'editorialorbit' ), $site->label() ),
			/* translators: %s: site name. */
			'site_in_safe_mode' => sprintf( __( '%s is paused because its address changed.', 'editorialorbit' ), $site->label() ),
			default             => '' !== $outcome['message'] ? $outcome['message'] : $outcome['code'],
		};

		$this->health->record(
			$code,
			array(
				'site_id'   => $site->id,
				'task_id'   => $task_id,
				'target_id' => $target_id,
				'message'   => $message,
				'detail'    => array(
					'status' => $outcome['status'],
					'code'   => $outcome['code'],
					'error'  => mb_substr( $outcome['message'], 0, 500 ),
				),
			)
		);
	}

	/**
	 * Save a site's mappings and settings (`PATCH /sites/{id}`); logs `site.mapping_changed`.
	 *
	 * @param Site                                 $site        Site.
	 * @param array<string, mixed>|null            $settings    New settings, or null.
	 * @param list<array<string, int|string>>|null $term_map    New term maps, or null.
	 * @param list<array<string, int>>|null        $author_map  New author maps, or null.
	 * @param array<string, mixed>                 $other       `name`, `environment`.
	 */
	public function save_mappings( Site $site, ?array $settings, ?array $term_map, ?array $author_map, array $other ): void {
		$changes = array_intersect_key( $other, array_flip( array( 'name', 'environment' ) ) );
		if ( null !== $settings ) {
			$changes['settings'] = array_merge( $site->settings, $settings );
		}
		$this->sites->update( $site->id, $changes );

		if ( null !== $term_map ) {
			$this->mappings->replace_term_maps(
				$site->id,
				array_values(
					array_map(
						static fn( array $m ): array => array(
							'term_taxonomy_id' => (int) $m['term_taxonomy_id'],
							'remote_taxonomy'  => (string) $m['remote_taxonomy'],
							'remote_term_id'   => (int) $m['remote_term_id'],
						),
						$term_map
					)
				)
			);
		}
		if ( null !== $author_map ) {
			$this->mappings->replace_author_maps(
				$site->id,
				array_values(
					array_map(
						static fn( array $m ): array => array(
							'user_id'        => (int) $m['user_id'],
							'remote_user_id' => (int) $m['remote_user_id'],
						),
						$author_map
					)
				)
			);
		}

		if ( null !== $settings || null !== $term_map || null !== $author_map ) {
			$this->activity?->log(
				'site.mapping_changed',
				'site',
				$site->id,
				array(
					'meta' => array(
						'site_name' => $site->label(),
						'settings'  => null !== $settings,
						'terms'     => null === $term_map ? null : count( $term_map ),
						'authors'   => null === $author_map ? null : count( $author_map ),
					),
				)
			);
		}

		if ( array() === $this->broken_mappings( $site->id ) ) {
			$this->health->clear( array( 'mapping_broken' ), $site->id );
		}
	}
}
