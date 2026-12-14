<?php
/**
 * Custom field values kept as post meta: the queries WordPress has no API for (EO-SET-019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes of single values go through `get_post_meta()` / `update_post_meta()`
 * (FieldValues). This class holds the SQL over `postmeta` that has no WordPress function:
 * the custom fields already in use on a post type (to adopt one), how many posts have a
 * value, the distinct values offered as filter options, and which tasks match a filter.
 */
class FieldMetaRepository extends Repository {

	/**
	 * Most meta keys listed as "Use an existing custom field".
	 */
	public const KEYS_LIMIT = 200;

	/**
	 * Post statuses whose meta counts (not revisions, auto-drafts or the bin).
	 *
	 * @var list<string>
	 */
	private const SKIP_STATUSES = array( 'auto-draft', 'inherit', 'trash' );

	/**
	 * Meta keys in use on posts of the post types, most used first:
	 * `[{key, posts, samples[]}]`. `samples` holds up to five distinct values (to guess the
	 * type and the choices). Keys that are ACF references (`_{name}` = `field_…`) are left
	 * out here; the caller removes WordPress's and EditorialOrbit's own keys.
	 *
	 * @param string[] $post_types Post types.
	 * @return list<array{key: string, posts: int, samples: list<string>}>
	 */
	public function keys_in_use( array $post_types ): array {
		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		if ( array() === $post_types ) {
			return array();
		}

		$types    = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$statuses = implode( ',', array_fill( 0, count( self::SKIP_STATUSES ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- settings screen only.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT pm.meta_key, COUNT(DISTINCT pm.post_id) AS posts, SUM(pm.meta_value LIKE 'field\\_%%') AS acf_refs,
					SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT LEFT(pm.meta_value, 200) SEPARATOR '\x1f'), '\x1f', 5) AS samples
				FROM %i pm
				INNER JOIN %i p ON p.ID = pm.post_id
				WHERE p.post_type IN ($types) AND p.post_status NOT IN ($statuses)
				GROUP BY pm.meta_key
				ORDER BY posts DESC, pm.meta_key ASC
				LIMIT %d",
				...array_merge( array( $this->db->postmeta, $this->db->posts ), $post_types, self::SKIP_STATUSES, array( self::KEYS_LIMIT * 2 ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key   = (string) $row['meta_key'];
			$posts = (int) $row['posts'];
			// An ACF reference row holds `field_…` on every post that has it.
			if ( str_starts_with( $key, '_' ) && (int) $row['acf_refs'] >= $posts ) {
				continue;
			}
			$samples = '' === (string) ( $row['samples'] ?? '' ) ? array() : explode( "\x1f", (string) $row['samples'] );
			$out[]   = array(
				'key'     => $key,
				'posts'   => $posts,
				'samples' => array_values( array_filter( $samples, static fn( string $value ): bool => '' !== $value ) ),
			);
		}

		return $out;
	}

	/**
	 * Up to `$limit` distinct non-empty values of one meta key on posts of the post types,
	 * most used first.
	 *
	 * @param string   $meta_key   Meta key.
	 * @param string[] $post_types Post types (all when empty).
	 * @param int      $limit      Most values.
	 * @param bool     $tasks_only Only posts linked to a task (filter options).
	 * @return list<string>
	 */
	public function distinct_values( string $meta_key, array $post_types, int $limit, bool $tasks_only = false ): array {
		$args = array( $this->db->postmeta, $this->db->posts );
		$join = '';
		if ( $tasks_only ) {
			$join   = ' INNER JOIN %i t ON t.post_id = pm.post_id';
			$args[] = $this->table( 'tasks' );
		}
		$args[] = $meta_key;
		$where  = '';
		if ( array() !== $post_types ) {
			$where .= ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')';
			$args   = array_merge( $args, array_values( array_map( 'strval', $post_types ) ) );
		}
		$args = array_merge( $args, self::SKIP_STATUSES, array( max( 1, $limit ) ) );

		$statuses = implode( ',', array_fill( 0, count( self::SKIP_STATUSES ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above; the tasks table name comes from table().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- settings screen and filter options.
		$values = $this->db->get_col(
			$this->db->prepare(
				"SELECT pm.meta_value FROM %i pm
				INNER JOIN %i p ON p.ID = pm.post_id{$join}
				WHERE pm.meta_key = %s AND pm.meta_value <> ''{$where} AND p.post_status NOT IN ($statuses)
				GROUP BY pm.meta_value
				ORDER BY COUNT(*) DESC, pm.meta_value ASC
				LIMIT %d",
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_values( array_map( 'strval', $values ) );
	}

	/**
	 * How many posts of the post types have a non-empty value under each meta key.
	 *
	 * @param string[] $meta_keys  Meta keys.
	 * @param string[] $post_types Post types.
	 * @return array<string, int> Meta key => posts.
	 */
	public function counts( array $meta_keys, array $post_types ): array {
		$meta_keys  = array_values( array_unique( array_filter( array_map( 'strval', $meta_keys ) ) ) );
		$post_types = array_values( array_unique( array_filter( array_map( 'strval', $post_types ) ) ) );
		if ( array() === $meta_keys || array() === $post_types ) {
			return array();
		}

		$keys     = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
		$types    = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$statuses = implode( ',', array_fill( 0, count( self::SKIP_STATUSES ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- settings screen only.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT pm.meta_key, COUNT(DISTINCT pm.post_id) AS n FROM %i pm
				INNER JOIN %i p ON p.ID = pm.post_id
				WHERE pm.meta_key IN ($keys) AND pm.meta_value <> '' AND p.post_type IN ($types) AND p.post_status NOT IN ($statuses)
				GROUP BY pm.meta_key",
				...array_merge( array( $this->db->postmeta, $this->db->posts ), $meta_keys, $post_types, self::SKIP_STATUSES )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $row['meta_key'] ] = (int) $row['n'];
			}
		}

		return $out;
	}

	/**
	 * Tasks whose linked post's value under the meta key matches any of the conditions
	 * (FieldValueRepository::matching_ids() shapes, plus `['empty_or' => '0']` for a "no"
	 * checkbox, which WordPress may keep as '' or '0').
	 *
	 * @param string                           $meta_key   Meta key.
	 * @param list<array<string, string|bool>> $conditions Conditions, joined with OR.
	 * @return list<int> Task IDs.
	 */
	public function matching_task_ids( string $meta_key, array $conditions ): array {
		$where = array();
		$args  = array();
		foreach ( $conditions as $condition ) {
			if ( isset( $condition['empty_or'] ) ) {
				$where[] = "(pm.meta_value = %s OR pm.meta_value = '')";
				$args[]  = (string) $condition['empty_or'];
			} elseif ( isset( $condition['equals'] ) ) {
				$where[] = 'pm.meta_value = %s';
				$args[]  = (string) $condition['equals'];
			} elseif ( isset( $condition['contains'] ) ) {
				$where[] = 'pm.meta_value LIKE %s';
				$args[]  = '%' . $this->db->esc_like( (string) $condition['contains'] ) . '%';
			} elseif ( isset( $condition['from'] ) || isset( $condition['to'] ) ) {
				$numeric = ! empty( $condition['numeric'] );
				$column  = $numeric ? 'CAST(pm.meta_value AS DECIMAL(20,6))' : 'pm.meta_value';
				$parts   = array( "pm.meta_value <> ''" );
				if ( isset( $condition['from'] ) ) {
					$parts[] = $column . ( $numeric ? ' >= %f' : ' >= %s' );
					$args[]  = $numeric ? (float) $condition['from'] : (string) $condition['from'];
				}
				if ( isset( $condition['to'] ) ) {
					$parts[] = $column . ( $numeric ? ' <= %f' : ' <= %s' );
					$args[]  = $numeric ? (float) $condition['to'] : (string) $condition['to'];
				}
				$where[] = '(' . implode( ' AND ', $parts ) . ')';
			}
		}
		if ( array() === $where ) {
			return array();
		}

		$sql = 'SELECT DISTINCT t.id FROM %i pm INNER JOIN %i t ON t.post_id = pm.post_id WHERE pm.meta_key = %s AND (' . implode( ' OR ', $where ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditions are fixed fragments with placeholders.
		$ids = $this->db->get_col( $this->db->prepare( $sql, $this->db->postmeta, $this->table( 'tasks' ), $meta_key, ...$args ) );

		return array_values( array_map( 'intval', $ids ) );
	}
}
