<?php
/**
 * Storage for files attached to tasks and campaigns (`eorb_attachments`, EO-PLAN-035).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Attachments;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * One row per object and Media Library item. `kind` is `upload` (uploaded here) or `library`
 * (an existing Media Library item). Removing a row never deletes the attachment. The expiry
 * date comes from `eorb_assets_meta.expires_on` (EO-LIB-010).
 *
 * @phpstan-type AttachmentRow array{id: int, object_type: string, object_id: int, attachment_id: int, kind: string, added_by: int, created_at: string, expires_on: string|null}
 */
class AttachmentRepository extends Repository {

	public const KIND_UPLOAD  = 'upload';
	public const KIND_LIBRARY = 'library';

	/**
	 * The rows of an object, oldest first, with the asset's expiry date.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @return list<AttachmentRow>
	 */
	public function for_object( string $object_type, int $object_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT a.*, m.expires_on FROM %i a LEFT JOIN %i m ON m.attachment_id = a.attachment_id WHERE a.object_type = %s AND a.object_id = %d ORDER BY a.id', $this->table( 'attachments' ), $this->table( 'assets_meta' ), $object_type, $object_id ), ARRAY_A );

		return array_values( array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * One row of an object.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int    $object_id   Object ID.
	 * @param int    $id          Row ID.
	 * @return AttachmentRow|null
	 */
	public function find( string $object_type, int $object_id, int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT a.*, m.expires_on FROM %i a LEFT JOIN %i m ON m.attachment_id = a.attachment_id WHERE a.id = %d AND a.object_type = %s AND a.object_id = %d', $this->table( 'attachments' ), $this->table( 'assets_meta' ), $id, $object_type, $object_id ), ARRAY_A );

		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * Attach a Media Library item; an item already attached keeps its row.
	 *
	 * @param string $object_type   `task` or `campaign`.
	 * @param int    $object_id     Object ID.
	 * @param int    $attachment_id Media Library attachment.
	 * @param string $kind          `upload` or `library`.
	 * @param int    $added_by      User.
	 * @return array{id: int, created: bool} Row ID and whether it is new.
	 */
	public function add( string $object_type, int $object_id, int $attachment_id, string $kind, int $added_by ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository write.
		$added = $this->db->query( (string) $this->db->prepare( 'INSERT IGNORE INTO %i (object_type, object_id, attachment_id, kind, added_by, created_at) VALUES (%s, %d, %d, %s, %d, %s)', $this->table( 'attachments' ), $object_type, $object_id, $attachment_id, $kind, $added_by, $this->now() ) );
		if ( is_int( $added ) && $added > 0 ) {
			return array(
				'id'      => (int) $this->db->insert_id,
				'created' => true,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository read.
		$id = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE object_type = %s AND object_id = %d AND attachment_id = %d', $this->table( 'attachments' ), $object_type, $object_id, $attachment_id ) );

		return array(
			'id'      => (int) $id,
			'created' => false,
		);
	}

	/**
	 * Remove a row (the Media Library item stays).
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository write.
		return (bool) $this->db->delete( $this->table( 'attachments' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return AttachmentRow
	 */
	private static function row( array $row ): array {
		return array(
			'id'            => (int) $row['id'],
			'object_type'   => (string) $row['object_type'],
			'object_id'     => (int) $row['object_id'],
			'attachment_id' => (int) $row['attachment_id'],
			'kind'          => (string) $row['kind'],
			'added_by'      => (int) $row['added_by'],
			'created_at'    => (string) $row['created_at'],
			'expires_on'    => isset( $row['expires_on'] ) && is_string( $row['expires_on'] ) && '' !== $row['expires_on'] ? $row['expires_on'] : null,
		);
	}
}
