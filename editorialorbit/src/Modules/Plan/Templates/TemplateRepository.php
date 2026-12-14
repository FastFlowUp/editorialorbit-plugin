<?php
/**
 * Templates (`eorb_templates`, EO-PLAN-029).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for templates. Deleting is soft (`deleted_at`): records created from a template
 * keep their `template_id` and never change (EO-PLAN-029 AC3).
 */
class TemplateRepository extends Repository {

	/**
	 * One template.
	 *
	 * @param int  $id           Template ID.
	 * @param bool $with_deleted Also a soft-deleted one.
	 */
	public function get( int $id, bool $with_deleted = false ): ?Template {
		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'templates' ), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		$template = Template::from_row( $row );

		return ! $with_deleted && null !== $template->deleted_at ? null : $template;
	}

	/**
	 * Live templates, by name; of one type when given.
	 *
	 * @param string|null $type `campaign`, `task` or null for both.
	 * @return list<Template>
	 */
	public function live( ?string $type ): array {
		if ( null === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list read, small table.
			$rows = $this->db->get_results(
				$this->db->prepare( 'SELECT * FROM %i WHERE deleted_at IS NULL ORDER BY name ASC, id ASC', $this->table( 'templates' ) ),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- list read, small table.
			$rows = $this->db->get_results(
				$this->db->prepare( 'SELECT * FROM %i WHERE type = %s AND deleted_at IS NULL ORDER BY name ASC, id ASC', $this->table( 'templates' ), $type ),
				ARRAY_A
			);
		}

		$templates = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$templates[] = Template::from_row( $row );
			}
		}

		return $templates;
	}

	/**
	 * Whether a live template of the type already has this name (any case), other than `$except`.
	 *
	 * @param string $type   Type.
	 * @param string $name   Name.
	 * @param int    $except Template ID to leave out.
	 */
	public function name_taken( string $type, string $name, int $except = 0 ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uniqueness check before a write.
		$found = $this->db->get_var(
			$this->db->prepare(
				'SELECT id FROM %i WHERE type = %s AND LOWER(name) = LOWER(%s) AND deleted_at IS NULL AND id <> %d LIMIT 1',
				$this->table( 'templates' ),
				$type,
				$name,
				$except
			)
		);

		return null !== $found;
	}

	/**
	 * Insert a template and return its ID.
	 *
	 * @param array{type: string, name: string, description: string, payload: array<string, mixed>, created_by: int} $fields Fields.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $fields ): int {
		$now = $this->now();

		return $this->insert_row(
			'templates',
			array(
				'type'        => $fields['type'],
				'name'        => $fields['name'],
				'description' => $fields['description'],
				'payload'     => Json::encode( (object) $fields['payload'] ),
				'created_by'  => $fields['created_by'],
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Change the name, description or payload.
	 *
	 * @param int                  $id     Template ID.
	 * @param array<string, mixed> $fields `name?`, `description?`, `payload?`.
	 * @throws DatabaseException When the update fails.
	 */
	public function update( int $id, array $fields ): void {
		$data = array();
		foreach ( array( 'name', 'description' ) as $key ) {
			if ( isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ) {
				$data[ $key ] = $fields[ $key ];
			}
		}
		if ( isset( $fields['payload'] ) && is_array( $fields['payload'] ) ) {
			$data['payload'] = Json::encode( (object) $fields['payload'] );
		}
		if ( array() === $data ) {
			return;
		}
		$data['updated_at'] = $this->now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$result = $this->db->update( $this->table( 'templates' ), $data, array( 'id' => $id ) );
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Template update failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Soft-delete a template.
	 *
	 * @param int $id Template ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function soft_delete( int $id ): void {
		$now = $this->now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$result = $this->db->update(
			$this->table( 'templates' ),
			array(
				'deleted_at' => $now,
				'updated_at' => $now,
			),
			array( 'id' => $id )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Template delete failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * Bring a soft-deleted template back (the Undo after Delete, M1-T110).
	 *
	 * @param int $id Template ID.
	 * @throws DatabaseException When the update fails.
	 */
	public function restore( int $id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write.
		$result = $this->db->update(
			$this->table( 'templates' ),
			array(
				'deleted_at' => null,
				'updated_at' => $this->now(),
			),
			array( 'id' => $id )
		);
		if ( false === $result ) {
			throw new DatabaseException( esc_html( 'Template restore failed: ' . $this->db->last_error ) );
		}
	}

	/**
	 * How many times each template was used: tasks made from a task template, and campaigns
	 * made from a campaign template (its sub-campaigns carry the same `template_id` and are not
	 * counted again).
	 *
	 * @param Template[] $templates Templates.
	 * @return array<int, int> Template ID => uses.
	 */
	public function usage( array $templates ): array {
		$by_type = array(
			Template::TYPE_TASK     => array(),
			Template::TYPE_CAMPAIGN => array(),
		);
		foreach ( $templates as $template ) {
			if ( isset( $by_type[ $template->type ] ) ) {
				$by_type[ $template->type ][] = $template->id;
			}
		}

		$counts = array();
		if ( array() !== $by_type[ Template::TYPE_TASK ] ) {
			$ids          = $by_type[ Template::TYPE_TASK ];
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$rows = $this->db->get_results( $this->db->prepare( "SELECT template_id, COUNT(*) AS uses FROM %i WHERE template_id IN ($placeholders) GROUP BY template_id", array_merge( array( $this->table( 'tasks' ) ), $ids ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$counts[ (int) $row['template_id'] ] = (int) $row['uses'];
			}
		}
		if ( array() !== $by_type[ Template::TYPE_CAMPAIGN ] ) {
			$ids          = $by_type[ Template::TYPE_CAMPAIGN ];
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$sql          = "SELECT c.template_id, COUNT(*) AS uses FROM %i c LEFT JOIN %i p ON p.id = c.parent_id
				WHERE c.template_id IN ($placeholders) AND ( p.id IS NULL OR p.template_id IS NULL OR p.template_id <> c.template_id )
				GROUP BY c.template_id";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
			$rows = $this->db->get_results( $this->db->prepare( $sql, array_merge( array( $this->table( 'campaigns' ), $this->table( 'campaigns' ) ), $ids ) ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$counts[ (int) $row['template_id'] ] = (int) $row['uses'];
			}
		}

		return $counts;
	}
}
