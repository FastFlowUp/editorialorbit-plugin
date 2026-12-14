<?php
/**
 * Reading an uploaded CSV for a posts import (EO-PLAN-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads and writes files in our own uploads folder.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * UTF-8 (a byte order mark is skipped; other encodings are read as Windows-1252), comma,
 * semicolon or tab separated (guessed from the header row), the first row is the header.
 * Rows are read from a byte offset, so batches never re-read the file from the top.
 */
final class CsvFile {

	/**
	 * Most data rows in one import.
	 */
	public const MAX_ROWS = 10000;

	/**
	 * Most columns.
	 */
	public const MAX_COLUMNS = 200;

	/**
	 * Separators tried, in order.
	 *
	 * @var list<string>
	 */
	private const SEPARATORS = array( ',', ';', "\t" );

	/**
	 * Read the header, a sample and count the rows.
	 *
	 * @param string $path File.
	 * @return array{separator: string, columns: list<string>, rows: int, sample: list<list<string>>, offset: int}
	 * @throws RestError `400 eorb_csv_invalid` (empty, no header, too many rows or columns).
	 */
	public static function inspect( string $path ): array {
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw self::invalid( __( 'The file couldn’t be read. Try uploading it again.', 'editorialorbit' ) );
		}

		$first = (string) fgets( $handle );
		if ( str_starts_with( $first, "\xEF\xBB\xBF" ) ) {
			$first = substr( $first, 3 );
		}
		$separator = self::separator( $first );
		rewind( $handle );
		self::skip_bom( $handle );

		$header = fgetcsv( $handle, 0, $separator, '"', '' );
		if ( ! is_array( $header ) || array( null ) === $header ) {
			fclose( $handle );
			throw self::invalid( __( 'This file is empty. Add a header row with your column names.', 'editorialorbit' ) );
		}
		$columns = array_map( static fn( $cell ): string => trim( self::utf8( (string) $cell ) ), $header );
		if ( count( $columns ) > self::MAX_COLUMNS ) {
			fclose( $handle );
			/* translators: %d: most columns. */
			throw self::invalid( sprintf( __( 'This file has more than %d columns.', 'editorialorbit' ), self::MAX_COLUMNS ) );
		}

		$offset = (int) ftell( $handle );
		$rows   = 0;
		$sample = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $separator, '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reading row by row.
			if ( self::is_blank( $row ) ) {
				continue;
			}
			++$rows;
			if ( $rows > self::MAX_ROWS ) {
				fclose( $handle );
				/* translators: %s: most rows. */
				throw self::invalid( sprintf( __( 'This file has more than %s rows. Split it into smaller files.', 'editorialorbit' ), number_format_i18n( self::MAX_ROWS ) ) );
			}
			if ( count( $sample ) < 5 ) {
				$sample[] = self::clean_row( $row, count( $columns ) );
			}
		}
		fclose( $handle );

		if ( 0 === $rows ) {
			throw self::invalid( __( 'This file has a header row but no rows to import.', 'editorialorbit' ) );
		}

		return array(
			'separator' => $separator,
			'columns'   => $columns,
			'rows'      => $rows,
			'sample'    => $sample,
			'offset'    => $offset,
		);
	}

	/**
	 * Up to `$limit` data rows from a byte offset.
	 *
	 * @param string $path      File.
	 * @param string $separator Separator.
	 * @param int    $offset    Byte offset of the next row.
	 * @param int    $limit     Most rows.
	 * @param int    $width     Columns in the header.
	 * @return array{rows: list<list<string>>, offset: int, done: bool}
	 */
	public static function read( string $path, string $separator, int $offset, int $limit, int $width ): array {
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return array(
				'rows'   => array(),
				'offset' => $offset,
				'done'   => true,
			);
		}
		fseek( $handle, $offset );

		$rows = array();
		$done = false;
		$read = 0;
		while ( $read < $limit ) {
			$row = fgetcsv( $handle, 0, $separator, '"', '' );
			if ( false === $row ) {
				$done = true;
				break;
			}
			if ( self::is_blank( $row ) ) {
				continue;
			}
			$rows[] = self::clean_row( $row, $width );
			++$read;
		}
		$next = (int) ftell( $handle );
		if ( ! $done && false === fgetcsv( $handle, 0, $separator, '"', '' ) ) {
			$done = true;
		}
		fclose( $handle );

		return array(
			'rows'   => $rows,
			'offset' => $next,
			'done'   => $done,
		);
	}

	/**
	 * The separator of a header line: the one that splits it into the most cells.
	 *
	 * @param string $line Header line.
	 */
	public static function separator( string $line ): string {
		$best  = ',';
		$cells = 0;
		foreach ( self::SEPARATORS as $separator ) {
			$count = count( str_getcsv( $line, $separator, '"', '' ) );
			if ( $count > $cells ) {
				$best  = $separator;
				$cells = $count;
			}
		}

		return $best;
	}

	/**
	 * A row padded or cut to the header's width, as UTF-8 text; a leading `'` that an export
	 * added against spreadsheet formulas is taken off again.
	 *
	 * @param array<int, string|null> $row   Cells.
	 * @param int                     $width Columns.
	 * @return list<string>
	 */
	private static function clean_row( array $row, int $width ): array {
		$out = array();
		for ( $i = 0; $i < $width; $i++ ) {
			$cell = self::utf8( (string) ( $row[ $i ] ?? '' ) );
			if ( 1 === preg_match( "/^'[=+\\-@\t\r]/", $cell ) ) {
				$cell = substr( $cell, 1 );
			}
			$out[] = $cell;
		}

		return $out;
	}

	/**
	 * Whether a row has no text at all (a blank line, or only separators).
	 *
	 * @param array<int, string|null> $row Cells.
	 */
	private static function is_blank( array $row ): bool {
		foreach ( $row as $cell ) {
			if ( null !== $cell && '' !== trim( $cell ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Text as UTF-8 (Windows-1252 when it isn't already).
	 *
	 * @param string $text Text.
	 */
	private static function utf8( string $text ): string {
		if ( '' === $text || 1 === preg_match( '//u', $text ) ) {
			return $text;
		}

		return function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' ) : (string) wp_check_invalid_utf8( $text, true );
	}

	/**
	 * Skip a UTF-8 byte order mark.
	 *
	 * @param resource $handle Open file.
	 */
	private static function skip_bom( $handle ): void {
		if ( "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) {
			rewind( $handle );
		}
	}

	/**
	 * A `400 eorb_csv_invalid`.
	 *
	 * @param string $message Plain reason.
	 */
	private static function invalid( string $message ): RestError {
		return new RestError( 'eorb_csv_invalid', $message, 400 );
	}
}
