<?php
/**
 * Blocked-terms CSV import and export (`term,reason,replacement`, EO-SET-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- errors go out as JSON.

/**
 * UTF-8 only (a BOM is allowed), a header row with a `term` column (`reason` and
 * `replacement` optional, any order), at most 5,000 rows. The file is checked whole before
 * anything is stored: a bad encoding or too many rows stores nothing (TC-SET-015c). Rows with
 * an empty or too long term are skipped with their row number; a term already in the list (or
 * repeated in the file) updates it. `replace` deletes the old list first.
 */
final class CsvImport {

	public const MAX_ROWS  = 5000;
	public const MAX_BYTES = 2097152;

	/**
	 * Build it.
	 *
	 * @param BrandTermsRepository $terms Terms.
	 */
	public function __construct( private BrandTermsRepository $terms ) {
	}

	/**
	 * Parse CSV text into rows.
	 *
	 * @param string $csv CSV text.
	 * @return array{rows: list<array{row: int, term: string, reason: string, replacement: string}>, skipped: list<array{row: int, reason: string}>}
	 * @throws RestError `400 eorb_csv_invalid`, `413 eorb_csv_too_large`.
	 */
	public static function parse( string $csv ): array {
		if ( strlen( $csv ) > self::MAX_BYTES ) {
			throw new RestError( 'eorb_csv_too_large', __( 'This file is too large. Import at most 5,000 rows.', 'editorialorbit' ), 413 );
		}
		if ( str_starts_with( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		if ( ! mb_check_encoding( $csv, 'UTF-8' ) ) {
			throw new RestError( 'eorb_csv_invalid', __( 'Save the file as UTF-8 CSV and try again.', 'editorialorbit' ), 400 );
		}

		$lines  = preg_split( '/\r\n|\n|\r/', trim( $csv ) );
		$lines  = is_array( $lines ) ? $lines : array();
		$header = array_map( static fn( $cell ): string => strtolower( trim( (string) $cell ) ), str_getcsv( (string) array_shift( $lines ), ',', '"', '' ) );
		$column = array_flip( $header );
		if ( ! isset( $column['term'] ) ) {
			throw new RestError( 'eorb_csv_invalid', __( 'This file has no term column.', 'editorialorbit' ), 400 );
		}
		if ( count( $lines ) > self::MAX_ROWS ) {
			throw new RestError( 'eorb_csv_invalid', __( 'This file has more than 5,000 rows. Split it and import each part.', 'editorialorbit' ), 400 );
		}

		$rows    = array();
		$skipped = array();
		foreach ( $lines as $index => $line ) {
			$number = $index + 2;
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cells = str_getcsv( $line, ',', '"', '' );
			$term  = trim( (string) ( $cells[ $column['term'] ] ?? '' ) );
			if ( '' === $term ) {
				$skipped[] = array(
					'row'    => $number,
					'reason' => __( 'No term', 'editorialorbit' ),
				);
				continue;
			}
			if ( mb_strlen( $term ) > 191 ) {
				$skipped[] = array(
					'row'    => $number,
					'reason' => __( 'Term longer than 191 characters', 'editorialorbit' ),
				);
				continue;
			}
			$rows[] = array(
				'row'         => $number,
				'term'        => sanitize_text_field( $term ),
				'reason'      => sanitize_text_field( (string) ( isset( $column['reason'] ) ? ( $cells[ $column['reason'] ] ?? '' ) : '' ) ),
				'replacement' => sanitize_text_field( (string) ( isset( $column['replacement'] ) ? ( $cells[ $column['replacement'] ] ?? '' ) : '' ) ),
			);
		}

		return array(
			'rows'    => $rows,
			'skipped' => $skipped,
		);
	}

	/**
	 * Import CSV text.
	 *
	 * @param string $csv     CSV text.
	 * @param string $mode    `merge` or `replace`.
	 * @param int    $user_id Who.
	 * @return array{added: int, updated: int, skipped: list<array{row: int, reason: string}>}
	 * @throws RestError See parse().
	 */
	public function import( string $csv, string $mode, int $user_id ): array {
		$parsed = self::parse( $csv );

		if ( 'replace' === $mode ) {
			$this->terms->delete_kind( BrandTermsRepository::BLOCKED );
		}
		$added   = 0;
		$updated = 0;
		$seen    = array();
		foreach ( $parsed['rows'] as $row ) {
			$key    = BrandTermsRepository::normalize( $row['term'] );
			$result = $this->terms->upsert( BrandTermsRepository::BLOCKED, $row['term'], $row['replacement'], $row['reason'], $user_id );
			if ( $result['created'] && ! isset( $seen[ $key ] ) ) {
				++$added;
			} else {
				++$updated;
			}
			$seen[ $key ] = true;
		}

		return array(
			'added'   => $added,
			'updated' => $updated,
			'skipped' => $parsed['skipped'],
		);
	}

	/**
	 * The list as CSV text (same columns).
	 */
	public function export(): string {
		$out = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a memory stream.
		if ( false === $out ) {
			return '';
		}
		fputcsv( $out, array( 'term', 'reason', 'replacement' ), ',', '"', '' );
		foreach ( $this->terms->all( BrandTermsRepository::BLOCKED ) as $term ) {
			fputcsv( $out, array( self::cell( $term['term'] ), self::cell( $term['reason'] ), self::cell( $term['replacement'] ) ), ',', '"', '' );
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.

		return $csv;
	}

	/**
	 * A cell that a spreadsheet won't run as a formula.
	 *
	 * @param string $value Value.
	 */
	private static function cell( string $value ): string {
		return '' !== $value && str_contains( '=+-@', $value[0] ) ? "'" . $value : $value;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
