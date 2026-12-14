<?php
/**
 * Source IDs → local records (`eorb_import_map`, EO-IMP-006, IMP rule 2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Uniqueness is (platform, entity type, source ID). `source_hash` is the sha256 of the
 * record's canonical JSON; `local_hash` the hash of the local record's imported fields right
 * after import, so a different hash on a re-run means "edited locally" (data-model.md §3.27).
 *
 * @phpstan-type MapRow array{id: int, local_type: string, local_id: int, source_hash: string, local_hash: string|null}
 */
class IdMap extends Repository {

	/**
	 * Rows read in this request: "platform|entity|source_id" => row (false = none).
	 *
	 * @var array<string, MapRow|false>
	 */
	private array $cache = array();

	/**
	 * The sha256 of a value's canonical JSON (keys sorted at every level).
	 *
	 * @param mixed $value Record or fingerprint.
	 */
	public static function hash( $value ): string {
		return hash( 'sha256', (string) wp_json_encode( self::canonical( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * A value with object keys sorted, recursively.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function canonical( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonical( $item );
		}

		return $value;
	}

	/**
	 * The map row of a source record.
	 *
	 * @param string $platform  Source platform.
	 * @param string $entity    Entity type (`tasks`, `label_terms`, `steps`…).
	 * @param string $source_id Source ID.
	 * @return MapRow|null
	 */
	public function find( string $platform, string $entity, string $source_id ): ?array {
		$key = $platform . '|' . $entity . '|' . $source_id;
		if ( ! array_key_exists( $key, $this->cache ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached per request above.
			$row                 = $this->db->get_row( $this->db->prepare( 'SELECT id, local_type, local_id, source_hash, local_hash FROM %i WHERE source_platform = %s AND entity_type = %s AND source_id = %s', $this->table( 'import_map' ), $platform, $entity, $source_id ), ARRAY_A );
			$this->cache[ $key ] = is_array( $row ) ? self::row( $row ) : false;
		}

		$row = $this->cache[ $key ];

		return false === $row ? null : $row;
	}

	/**
	 * The local ID of a source record, or null.
	 *
	 * @param string $platform  Source platform.
	 * @param string $entity    Entity type.
	 * @param string $source_id Source ID.
	 */
	public function local_id( string $platform, string $entity, string $source_id ): ?int {
		$row = $this->find( $platform, $entity, $source_id );

		return null === $row ? null : $row['local_id'];
	}

	/**
	 * Write (insert or update) a map row.
	 *
	 * @param string      $platform    Source platform.
	 * @param string      $entity      Entity type.
	 * @param string      $source_id   Source ID.
	 * @param string      $local_type  Local type (`task`, `post`, `campaign`, `term`…).
	 * @param int         $local_id    Local ID.
	 * @param string      $source_hash Hash of the source record.
	 * @param string|null $local_hash  Hash of the local record after import.
	 * @param int         $run_id      Import run.
	 */
	public function put( string $platform, string $entity, string $source_id, string $local_type, int $local_id, string $source_hash, ?string $local_hash, int $run_id ): void {
		$now = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- upsert on the unique key.
		$this->db->query(
			(string) $this->db->prepare(
				'INSERT INTO %i (source_platform, entity_type, source_id, local_type, local_id, source_hash, local_hash, import_run_id, created_at, updated_at) VALUES (%s, %s, %s, %s, %d, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE local_type = VALUES(local_type), local_id = VALUES(local_id), source_hash = VALUES(source_hash), local_hash = VALUES(local_hash), import_run_id = VALUES(import_run_id), updated_at = VALUES(updated_at)',
				$this->table( 'import_map' ),
				$platform,
				$entity,
				$source_id,
				$local_type,
				$local_id,
				$source_hash,
				(string) $local_hash,
				$run_id,
				$now,
				$now
			)
		);
		unset( $this->cache[ $platform . '|' . $entity . '|' . $source_id ] );
	}

	/**
	 * Forget a map row (its local record is gone).
	 *
	 * @param string $platform  Source platform.
	 * @param string $entity    Entity type.
	 * @param string $source_id Source ID.
	 */
	public function remove( string $platform, string $entity, string $source_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- single-row write.
		$this->db->delete(
			$this->table( 'import_map' ),
			array(
				'source_platform' => $platform,
				'entity_type'     => $entity,
				'source_id'       => $source_id,
			),
			array( '%s', '%s', '%s' )
		);
		unset( $this->cache[ $platform . '|' . $entity . '|' . $source_id ] );
	}

	/**
	 * Every source ID mapped for an entity.
	 *
	 * @param string $platform Source platform.
	 * @param string $entity   Entity type.
	 * @return array<string, int> Source ID => local ID.
	 */
	public function all_for( string $platform, string $entity ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per entity at the end of a phase.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT source_id, local_id FROM %i WHERE source_platform = %s AND entity_type = %s', $this->table( 'import_map' ), $platform, $entity ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['source_id'] ] = (int) $row['local_id'];
		}

		return $out;
	}

	/**
	 * Forget what was read in this request.
	 */
	public function forget(): void {
		$this->cache = array();
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return MapRow
	 */
	private static function row( array $row ): array {
		$local_hash = isset( $row['local_hash'] ) ? (string) $row['local_hash'] : '';

		return array(
			'id'          => (int) $row['id'],
			'local_type'  => (string) $row['local_type'],
			'local_id'    => (int) $row['local_id'],
			'source_hash' => (string) $row['source_hash'],
			'local_hash'  => '' === $local_hash ? null : $local_hash,
		);
	}
}
