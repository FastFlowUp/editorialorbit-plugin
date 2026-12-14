<?php
/**
 * Custom field definitions (`eorb_fields`).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for field definitions. The table is small (tens of rows), so every read loads
 * them all once per request and the rest is done in PHP.
 */
class FieldRepository extends Repository {

	/**
	 * Autoloaded copy of what registering the fields as post meta needs (PostMetaFields),
	 * dropped on every write here.
	 */
	public const META_MAP_OPTION = 'eorb_field_meta_map';

	/**
	 * Every field, by position, read once per request.
	 *
	 * @var list<Field>|null
	 */
	private ?array $all = null;

	/**
	 * Every field, active or not, by position then ID.
	 *
	 * @return list<Field>
	 */
	public function all(): array {
		if ( null === $this->all ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- small table, cached for the request.
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i ORDER BY position ASC, id ASC', $this->table( 'fields' ) ), ARRAY_A );

			$this->all = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( is_array( $row ) ) {
					$this->all[] = Field::from_row( $row );
				}
			}
		}

		return $this->all;
	}

	/**
	 * One field by ID.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Field {
		foreach ( $this->all() as $field ) {
			if ( $field->id === $id ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * One field by key.
	 *
	 * @param string $key Key.
	 */
	public function find_by_key( string $key ): ?Field {
		foreach ( $this->all() as $field ) {
			if ( $field->key === $key ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * The highest position in use.
	 */
	public function max_position(): int {
		$max = 0;
		foreach ( $this->all() as $field ) {
			$max = max( $max, $field->position );
		}

		return $max;
	}

	/**
	 * Insert a field and return its ID.
	 *
	 * @param array<string, mixed> $fields Column values (see columns()).
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $fields ): int {
		$now = $this->now();
		$id  = $this->insert_row(
			'fields',
			self::columns( $fields ) + array(
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$this->forget();
		delete_option( self::META_MAP_OPTION );

		return $id;
	}

	/**
	 * Change a field.
	 *
	 * @param int                  $id     ID.
	 * @param array<string, mixed> $fields Column values to change.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $fields ): void {
		$data = self::columns( $fields );
		if ( array() === $data ) {
			return;
		}
		$data['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$result = $this->db->update( $this->table( 'fields' ), $data, array( 'id' => $id ) );
		$this->forget();
		delete_option( self::META_MAP_OPTION );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Field update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Delete a field definition (its values are deleted by FieldValueRepository).
	 *
	 * @param int $id ID.
	 */
	public function delete( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$this->db->delete( $this->table( 'fields' ), array( 'id' => $id ), array( '%d' ) );
		$this->forget();
		delete_option( self::META_MAP_OPTION );
	}

	/**
	 * Drop the request cache.
	 */
	public function forget(): void {
		$this->all = null;
	}

	/**
	 * Row columns from field values. `targets` and `choices` are JSON.
	 *
	 * @param array<string, mixed> $fields `key`, `label`, `type`, `helper_text`, `char_limit`,
	 *                                     `choices`, `targets`, `group_label`, `acf_field_key`,
	 *                                     `include_in_feeds`, `is_active`, `position`.
	 * @return array<string, string|int|null>
	 */
	private static function columns( array $fields ): array {
		$data = array();
		$map  = array(
			'key'         => 'field_key',
			'label'       => 'label',
			'type'        => 'type',
			'helper_text' => 'helper_text',
			'group_label' => 'group_label',
		);
		foreach ( $map as $from => $column ) {
			if ( array_key_exists( $from, $fields ) ) {
				$data[ $column ] = (string) $fields[ $from ];
			}
		}
		if ( array_key_exists( 'char_limit', $fields ) ) {
			$data['char_limit'] = null === $fields['char_limit'] ? null : (int) $fields['char_limit'];
		}
		if ( array_key_exists( 'acf_field_key', $fields ) ) {
			$data['acf_field_key'] = null === $fields['acf_field_key'] || '' === $fields['acf_field_key'] ? null : (string) $fields['acf_field_key'];
		}
		if ( array_key_exists( 'choices', $fields ) ) {
			$data['choices'] = Json::encode( array_values( (array) $fields['choices'] ) );
		}
		if ( array_key_exists( 'targets', $fields ) ) {
			$data['targets'] = Json::encode( (array) $fields['targets'] );
		}
		foreach ( array( 'include_in_feeds', 'is_active' ) as $flag ) {
			if ( array_key_exists( $flag, $fields ) ) {
				$data[ $flag ] = $fields[ $flag ] ? 1 : 0;
			}
		}
		if ( array_key_exists( 'position', $fields ) ) {
			$data['position'] = max( 0, (int) $fields['position'] );
		}

		return $data;
	}
}
