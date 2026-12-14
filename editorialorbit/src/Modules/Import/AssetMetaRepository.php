<?php
/**
 * The import's reads and writes of `eorb_assets_meta` (EO-IMP-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Checksums and rights of imported files. The Library module (M3) owns the rest of the row;
 * the import only fills `sha256`, `hashed_at` and the rights columns.
 */
class AssetMetaRepository extends Repository {

	/**
	 * An attachment that already has a file with this sha256.
	 *
	 * @param string $sha256 Checksum.
	 */
	public function attachment_by_sha256( string $sha256 ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dedupe lookup, must be current.
		$id = $this->db->get_var( $this->db->prepare( 'SELECT m.attachment_id FROM %i m INNER JOIN %i p ON p.ID = m.attachment_id WHERE m.sha256 = %s AND p.post_type = %s ORDER BY m.attachment_id LIMIT 1', $this->table( 'assets_meta' ), $this->db->posts, strtolower( $sha256 ), 'attachment' ) );

		return null === $id ? null : (int) $id;
	}

	/**
	 * Write the checksum and rights of an attachment.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param string               $sha256        Checksum.
	 * @param array<string, mixed> $rights        `{type, credit, source_url, notes, expires_on}`.
	 */
	public function put( int $attachment_id, string $sha256, array $rights ): void {
		$now  = $this->now();
		$data = array(
			'attachment_id' => $attachment_id,
			'sha256'        => strtolower( $sha256 ),
			'hashed_at'     => $now,
			'rights_type'   => self::text( $rights['type'] ?? null, 20 ),
			'credit'        => self::text( $rights['credit'] ?? null, 191 ),
			'source_url'    => isset( $rights['source_url'] ) && is_string( $rights['source_url'] ) && '' !== $rights['source_url'] ? esc_url_raw( $rights['source_url'] ) : null,
			'license_notes' => isset( $rights['notes'] ) && is_string( $rights['notes'] ) && '' !== $rights['notes'] ? sanitize_textarea_field( $rights['notes'] ) : null,
			'expires_on'    => isset( $rights['expires_on'] ) && is_string( $rights['expires_on'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $rights['expires_on'] ) ? $rights['expires_on'] : null,
			'updated_at'    => $now,
		);

		$columns      = array();
		$placeholders = array();
		$updates      = array();
		$values       = array( $this->table( 'assets_meta' ) );
		foreach ( $data as $column => $value ) {
			$columns[] = '`' . $column . '`';
			if ( null === $value ) {
				$placeholders[] = 'NULL';
			} else {
				$placeholders[] = is_int( $value ) ? '%d' : '%s';
				$values[]       = $value;
			}
			if ( 'attachment_id' !== $column ) {
				$updates[] = '`' . $column . '` = VALUES(`' . $column . '`)';
			}
		}

		$sql = 'INSERT INTO %i (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $placeholders ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed column names; values are placeholders.
		$this->db->query( (string) $this->db->prepare( $sql, ...$values ) );
	}

	/**
	 * Trimmed text or null.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Most characters.
	 */
	private static function text( $value, int $max ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		return mb_substr( sanitize_text_field( $value ), 0, $max );
	}
}
