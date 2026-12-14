<?php
/**
 * Redirects as CSV, both ways (EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Exports\ExportService;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as REST JSON and CLI text.

/**
 * Columns: `source,target,type,enabled,ignore_query,ignore_slash,note,target_post_id`; the
 * export adds `hits,last_hit_at,origin`, which an import ignores. A header row is required and
 * only `source` must be there (`from`, `to`, `status` and `post_id` are accepted names too).
 * UTF-8 (a BOM is fine), at most 5,000 rows and 2 MB. A file that can't be read stores nothing;
 * a row with a problem is skipped and listed with its row number.
 */
final class RedirectsCsv {

	public const MAX_ROWS  = 5000;
	public const MAX_BYTES = 2097152;

	public const COLUMNS = array( 'source', 'target', 'type', 'enabled', 'ignore_query', 'ignore_slash', 'note', 'target_post_id' );

	/**
	 * Other names a column may have.
	 *
	 * @var array<string, string>
	 */
	private const ALIASES = array(
		'from'           => 'source',
		'source_path'    => 'source',
		'to'             => 'target',
		'target_url'     => 'target',
		'status'         => 'type',
		'status_code'    => 'type',
		'code'           => 'type',
		'post_id'        => 'target_post_id',
		'trailing_slash' => 'ignore_slash',
	);

	/**
	 * CSV text as import rows.
	 *
	 * @param string $csv CSV text.
	 * @return list<array{row: int, input: array<string, mixed>, error?: string}>
	 * @throws RestError `413 eorb_csv_too_large`, `400 eorb_csv_invalid`.
	 */
	public static function parse( string $csv ): array {
		if ( strlen( $csv ) > self::MAX_BYTES ) {
			throw new RestError( 'eorb_csv_too_large', __( 'This file is larger than 2 MB. Split it and import each part.', 'editorialorbit' ), 413 );
		}
		if ( str_starts_with( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $csv, 'UTF-8' ) ) {
			throw new RestError( 'eorb_csv_invalid', __( 'Save the file as UTF-8 CSV and try again.', 'editorialorbit' ), 400 );
		}

		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a memory stream.
		if ( false === $stream ) {
			throw new RestError( 'eorb_csv_invalid', __( 'This file couldn’t be read.', 'editorialorbit' ), 400 );
		}
		fwrite( $stream, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a memory stream.
		rewind( $stream );

		$header = fgetcsv( $stream, 0, ',', '"', '' );
		if ( ! is_array( $header ) ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.
			throw new RestError( 'eorb_csv_invalid', __( 'This file is empty.', 'editorialorbit' ), 400 );
		}
		$columns = array();
		foreach ( $header as $index => $name ) {
			$name              = strtolower( trim( (string) $name ) );
			$name              = self::ALIASES[ $name ] ?? $name;
			$columns[ $index ] = $name;
		}
		if ( ! in_array( 'source', $columns, true ) ) {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.
			throw new RestError( 'eorb_csv_invalid', __( 'This file has no source column. The first row must name the columns: source,target,type.', 'editorialorbit' ), 400 );
		}

		$rows   = array();
		$number = 1;
		while ( true ) {
			$cells = fgetcsv( $stream, 0, ',', '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$number;
			if ( array( null ) === $cells || '' === trim( implode( '', array_map( 'strval', $cells ) ) ) ) {
				continue;
			}
			if ( count( $rows ) >= self::MAX_ROWS ) {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.
				throw new RestError( 'eorb_csv_invalid', __( 'This file has more than 5,000 rows. Split it and import each part.', 'editorialorbit' ), 400 );
			}
			$values = array();
			foreach ( $columns as $index => $name ) {
				$values[ $name ] = trim( (string) ( $cells[ $index ] ?? '' ) );
			}
			$rows[] = self::row( $number, $values );
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.

		return $rows;
	}

	/**
	 * One row's cells as input.
	 *
	 * @param int                   $number Row number in the file (the header is 1).
	 * @param array<string, string> $values Column => cell.
	 * @return array{row: int, input: array<string, mixed>, error?: string}
	 */
	private static function row( int $number, array $values ): array {
		$type    = $values['type'] ?? '';
		$post_id = (int) ( $values['target_post_id'] ?? 0 );
		$target  = $values['target'] ?? '';

		$input = array(
			'source'       => $values['source'] ?? '',
			'status_code'  => '' === $type ? 301 : $type,
			'enabled'      => RedirectService::flag( $values['enabled'] ?? '', true ),
			'ignore_query' => RedirectService::flag( $values['ignore_query'] ?? '', false ),
			'ignore_slash' => RedirectService::flag( $values['ignore_slash'] ?? '', true ),
			'note'         => $values['note'] ?? '',
		);
		if ( $post_id > 0 ) {
			$input['target_type']    = 'post';
			$input['target_post_id'] = $post_id;
		} else {
			$input['target_type'] = 'url';
			$input['target_url']  = $target;
		}

		$row = array(
			'row'   => $number,
			'input' => $input,
		);
		if ( '' !== $type && ! in_array( (int) $type, Redirect::STATUS_CODES, true ) ) {
			/* translators: %s: the value in the file. */
			$row['error'] = sprintf( __( 'Type “%s” isn’t one of 301, 302, 307 or 410.', 'editorialorbit' ), $type );
		}

		return $row;
	}

	/**
	 * Every redirect as CSV text.
	 *
	 * @param RedirectService $service Redirects.
	 */
	public static function export( RedirectService $service ): string {
		$out = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a memory stream.
		if ( false === $out ) {
			return '';
		}
		fputcsv( $out, array_merge( self::COLUMNS, array( 'hits', 'last_hit_at', 'origin' ) ), ',', '"', '' );

		$after = 0;
		do {
			$batch = $service->repository()->batch( $after, 500 );
			foreach ( $batch as $row ) {
				$after  = $row['id'];
				$target = 'post' === $row['target_type'] ? (string) $service->target_url( $row ) : $row['target_url'];
				fputcsv(
					$out,
					array(
						self::cell( $row['source_path'] ),
						self::cell( $target ),
						(string) $row['status_code'],
						$row['enabled'] ? 'yes' : 'no',
						$row['ignore_query'] ? 'yes' : 'no',
						$row['ignore_slash'] ? 'yes' : 'no',
						self::cell( $row['note'] ),
						null === $row['target_post_id'] ? '' : (string) $row['target_post_id'],
						(string) $row['hits'],
						(string) $row['last_hit_at'],
						$row['origin'],
					),
					',',
					'"',
					''
				);
			}
			$more = 500 === count( $batch );
		} while ( $more );

		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a memory stream.

		return $csv;
	}

	/**
	 * `redirects-YYYY-MM-DD.csv`.
	 */
	public static function file_name(): string {
		return 'redirects-' . gmdate( 'Y-m-d' ) . '.csv';
	}

	/**
	 * A cell a spreadsheet won't run as a formula.
	 *
	 * @param string $value Value.
	 */
	private static function cell( string $value ): string {
		return ExportService::cell( $value );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
