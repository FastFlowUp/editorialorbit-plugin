<?php
/**
 * Label types storage (`eorb_label_types`, data-model.md §3.13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for label types. Rules live in LabelTypeRegistry.
 */
class LabelTypeRepository extends Repository {

	/**
	 * Columns a caller may write.
	 *
	 * @var list<string>
	 */
	private const WRITABLE = array(
		'slug',
		'name',
		'taxonomy',
		'is_mapped',
		'single_value',
		'required',
		'required_at_upload',
		'helper_text',
		'object_types',
		'is_public',
		'include_in_feeds',
		'is_protected',
		'show_by_default',
		'position',
		'source_id',
	);

	/**
	 * Request cache of live types, by ID. Null until loaded.
	 *
	 * @var array<int, LabelType>|null
	 */
	private ?array $live = null;

	/**
	 * Live label types, by position then name.
	 *
	 * @return list<LabelType>
	 */
	public function all(): array {
		if ( null === $this->live ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, cached for the request.
			$rows = $this->db->get_results(
				$this->db->prepare(
					'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY position ASC, name ASC, id ASC',
					$this->table( 'label_types' )
				),
				ARRAY_A
			);

			$this->live = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$type                    = LabelType::from_row( $row );
				$this->live[ $type->id ] = $type;
			}
		}

		return array_values( $this->live );
	}

	/**
	 * One label type.
	 *
	 * @param int  $id           ID.
	 * @param bool $with_deleted Also return a soft-deleted type.
	 */
	public function find( int $id, bool $with_deleted = false ): ?LabelType {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'label_types' ), $id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$type = LabelType::from_row( $row );

		return ( $type->is_deleted() && ! $with_deleted ) ? null : $type;
	}

	/**
	 * Whether any row, deleted ones included (the unique key covers them), holds this slug.
	 *
	 * @param string $slug Slug.
	 */
	public function slug_taken( string $slug ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uniqueness check before a write.
		$id = $this->db->get_var(
			$this->db->prepare( 'SELECT id FROM %i WHERE slug = %s LIMIT 1', $this->table( 'label_types' ), $slug )
		);

		return null !== $id;
	}

	/**
	 * The live type that uses a taxonomy, if any.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function find_by_taxonomy( string $taxonomy ): ?LabelType {
		foreach ( $this->all() as $type ) {
			if ( $type->taxonomy === $taxonomy ) {
				return $type;
			}
		}

		return null;
	}

	/**
	 * Highest position in use, or -1 when there are no live types.
	 */
	public function max_position(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one value before a write.
		$max = $this->db->get_var(
			$this->db->prepare( 'SELECT MAX(position) FROM %i WHERE deleted_at IS NULL', $this->table( 'label_types' ) )
		);

		return null === $max ? -1 : (int) $max;
	}

	/**
	 * Add a label type.
	 *
	 * @param array<string, mixed> $fields Column => value; `object_types` as a list.
	 * @return int The new ID.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $fields ): int {
		$now                = $this->now();
		$data               = $this->columns( $fields );
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		$id         = $this->insert_row( 'label_types', $data );
		$this->live = null;

		return $id;
	}

	/**
	 * Change a label type.
	 *
	 * @param int                  $id     ID.
	 * @param array<string, mixed> $fields Column => value; `object_types` as a list.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $fields ): void {
		$data               = $this->columns( $fields );
		$data['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$result = $this->db->update( $this->table( 'label_types' ), $data, array( 'id' => $id ), null, array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Label type update failed: ' . $this->db->last_error ) );
		}

		$this->live = null;
	}

	/**
	 * Soft-delete a label type (data-model.md §3.13: the taxonomy stops being registered,
	 * terms remain).
	 *
	 * @param int $id ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function soft_delete( int $id ): void {
		$now = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$result = $this->db->update(
			$this->table( 'label_types' ),
			array(
				'deleted_at' => $now,
				'updated_at' => $now,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Label type delete failed: ' . $this->db->last_error ) );
		}

		$this->live = null;
	}

	/**
	 * Forget the request cache (tests, or after another process wrote).
	 */
	public function flush(): void {
		$this->live = null;
	}

	/**
	 * Keep writable columns; booleans as 0/1, `object_types` as JSON.
	 *
	 * @param array<string, mixed> $fields Column => value.
	 * @return array<string, string|int|null>
	 */
	private function columns( array $fields ): array {
		$data = array();

		foreach ( self::WRITABLE as $column ) {
			if ( ! array_key_exists( $column, $fields ) ) {
				continue;
			}

			$value = $fields[ $column ];

			if ( 'object_types' === $column ) {
				$data[ $column ] = Json::encode( array_values( (array) $value ) );
			} elseif ( is_bool( $value ) ) {
				$data[ $column ] = $value ? 1 : 0;
			} elseif ( is_int( $value ) || null === $value ) {
				$data[ $column ] = $value;
			} else {
				$data[ $column ] = is_scalar( $value ) ? (string) $value : '';
			}
		}

		return $data;
	}
}
