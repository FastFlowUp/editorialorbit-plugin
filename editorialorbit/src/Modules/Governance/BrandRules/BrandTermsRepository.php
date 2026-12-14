<?php
/**
 * `eorb_brand_terms`: blocked terms (Brand rules, EO-SET-015) and preferred terms (brand
 * voice, EO-AI-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * A row: `{id, kind: blocked|preferred, term, term_normalized, replacement, reason,
 * created_by, created_at, updated_at}`. `(kind, term_normalized)` is unique, so adding a term
 * that is already there (in any case or spacing) updates it.
 *
 * @phpstan-type Term array{id: int, kind: string, term: string, replacement: string, reason: string, created_by: int, created_at: string, updated_at: string}
 */
class BrandTermsRepository extends Repository {

	public const BLOCKED   = 'blocked';
	public const PREFERRED = 'preferred';

	/**
	 * Lower case, single spaces, trimmed.
	 *
	 * @param string $term Term.
	 */
	public static function normalize( string $term ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $term ) ) );
	}

	/**
	 * Every term of a kind, A–Z.
	 *
	 * @param string $kind `blocked` or `preferred`.
	 * @return list<Term>
	 */
	public function all( string $kind ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i WHERE kind = %s ORDER BY term_normalized ASC', $this->table( 'brand_terms' ), $kind ),
			ARRAY_A
		);

		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * A page of terms, with a search.
	 *
	 * @param string $kind     Kind.
	 * @param string $search   Text in the term, reason or replacement.
	 * @param int    $page     Page from 1.
	 * @param int    $per_page Rows a page.
	 * @return array{rows: list<Term>, total: int}
	 */
	public function page( string $kind, string $search, int $page, int $per_page ): array {
		$where = 'kind = %s';
		$args  = array( $this->table( 'brand_terms' ), $kind );
		if ( '' !== $search ) {
			$like   = '%' . $this->db->esc_like( $search ) . '%';
			$where .= ' AND (term LIKE %s OR reason LIKE %s OR replacement LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; $where is built from fixed parts.
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", ...$args ) );
		$rows  = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY term_normalized ASC LIMIT %d OFFSET %d", ...array_merge( $args, array( $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * One term.
	 *
	 * @param int $id ID.
	 * @return Term|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'brand_terms' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The ID of a term of a kind, by its normalised form.
	 *
	 * @param string $kind Kind.
	 * @param string $term Term.
	 */
	public function find_id( string $kind, string $term ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$id = $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE kind = %s AND term_normalized = %s', $this->table( 'brand_terms' ), $kind, self::normalize( $term ) ) );

		return null !== $id ? (int) $id : null;
	}

	/**
	 * Add a term, or update the one with the same normalised form.
	 *
	 * @param string $kind        Kind.
	 * @param string $term        Term (1–191 characters).
	 * @param string $replacement Replacement.
	 * @param string $reason      Reason.
	 * @param int    $user_id     Who.
	 * @return array{id: int, created: bool}
	 */
	public function upsert( string $kind, string $term, string $replacement, string $reason, int $user_id ): array {
		$now      = $this->now();
		$existing = $this->find_id( $kind, $term );
		$data     = array(
			'term'        => mb_substr( trim( $term ), 0, 191 ),
			'replacement' => mb_substr( trim( $replacement ), 0, 191 ),
			'reason'      => mb_substr( trim( $reason ), 0, 255 ),
			'updated_at'  => $now,
		);

		if ( null !== $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
			$this->db->update( $this->table( 'brand_terms' ), $data, array( 'id' => $existing ) );
			return array(
				'id'      => $existing,
				'created' => false,
			);
		}

		$id = $this->insert_row(
			'brand_terms',
			$data + array(
				'kind'            => $kind,
				'term_normalized' => mb_substr( self::normalize( $term ), 0, 191 ),
				'created_by'      => $user_id,
				'created_at'      => $now,
			)
		);

		return array(
			'id'      => $id,
			'created' => true,
		);
	}

	/**
	 * Delete one term.
	 *
	 * @param int $id ID.
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		return (bool) $this->db->delete( $this->table( 'brand_terms' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Delete every term of a kind.
	 *
	 * @param string $kind Kind.
	 */
	public function delete_kind( string $kind ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		return (int) $this->db->delete( $this->table( 'brand_terms' ), array( 'kind' => $kind ), array( '%s' ) );
	}

	/**
	 * A row as a term.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Term
	 */
	private static function shape( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'kind'        => (string) $row['kind'],
			'term'        => (string) $row['term'],
			'replacement' => (string) $row['replacement'],
			'reason'      => (string) $row['reason'],
			'created_by'  => (int) $row['created_by'],
			'created_at'  => (string) $row['created_at'],
			'updated_at'  => (string) $row['updated_at'],
		);
	}
}
