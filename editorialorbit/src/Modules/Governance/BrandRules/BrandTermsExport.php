<?php
/**
 * The Brand rules CSV export (`type = brand_terms`, EO-SET-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Core\Exports\ExportType;

defined( 'ABSPATH' ) || exit;

/**
 * Same columns as the import: `term,reason,replacement`.
 */
final class BrandTermsExport implements ExportType {

	public const TYPE = 'brand_terms';

	/**
	 * Build it.
	 *
	 * @param BrandTermsRepository $terms Terms.
	 */
	public function __construct( private BrandTermsRepository $terms ) {
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * Columns.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array( 'term', 'reason', 'replacement' );
	}

	/**
	 * `brand-rules-YYYY-MM-DD.csv`.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	public function file_name( array $params ): string {
		return 'brand-rules-' . gmdate( 'Y-m-d' ) . '.csv';
	}

	/**
	 * Rows by ID cursor.
	 *
	 * @param array<string, mixed> $params  Parameters.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Rows.
	 * @param int                  $user_id User.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$all    = $this->terms->all( BrandTermsRepository::BLOCKED );
		$offset = null === $cursor ? 0 : (int) $cursor;
		$slice  = array_slice( $all, $offset, $limit );
		$rows   = array();
		foreach ( $slice as $term ) {
			$rows[] = array( $term['term'], $term['reason'], $term['replacement'] );
		}
		$next = $offset + count( $slice );

		return array(
			'rows'   => $rows,
			'cursor' => $next < count( $all ) ? (string) $next : null,
		);
	}
}
