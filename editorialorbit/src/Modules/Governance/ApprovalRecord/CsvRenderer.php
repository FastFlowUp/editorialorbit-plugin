<?php
/**
 * The approval record as CSV: one row per decision (EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use EditorialOrbit\Core\Exports\ExportService;

defined( 'ABSPATH' ) || exit;

/**
 * UTF-8 with a BOM, cells made safe for spreadsheets (ExportService::cell()). A task with no
 * decisions yet still gets one row (task, site and export columns filled), so the file says
 * so. The bulk export writes the header once and the rows of every task under it.
 *
 * @phpstan-import-type Record from ApprovalRecordBuilder
 */
final class CsvRenderer {

	/**
	 * Column headers.
	 *
	 * @return list<string>
	 */
	public static function columns(): array {
		return array(
			__( 'Task', 'editorialorbit' ),
			__( 'Reference', 'editorialorbit' ),
			__( 'Site', 'editorialorbit' ),
			__( 'Step', 'editorialorbit' ),
			__( 'Reviewer', 'editorialorbit' ),
			__( 'Decision', 'editorialorbit' ),
			__( 'Name', 'editorialorbit' ),
			__( 'Role', 'editorialorbit' ),
			__( 'Time (site)', 'editorialorbit' ),
			__( 'Time (UTC)', 'editorialorbit' ),
			__( 'Content version', 'editorialorbit' ),
			__( 'Fingerprint (SHA-256)', 'editorialorbit' ),
			__( 'Reason', 'editorialorbit' ),
			__( 'Published (site)', 'editorialorbit' ),
			__( 'Published (UTC)', 'editorialorbit' ),
			__( 'Published on', 'editorialorbit' ),
			__( 'Exported (UTC)', 'editorialorbit' ),
			__( 'Exported by', 'editorialorbit' ),
		);
	}

	/**
	 * The rows of one record.
	 *
	 * @param array $record Record.
	 * @phpstan-param Record $record
	 * @return list<list<string|int|null>>
	 */
	public static function rows( array $record ): array {
		$task  = $record['task'];
		$after = array(
			$record['published']['at_site'],
			$record['published']['at_utc'],
			implode( '; ', $record['published']['where'] ),
			$record['exported_at_utc'],
			$record['exported_by'],
		);
		$rows  = array();
		foreach ( $record['decisions'] as $decision ) {
			$rows[] = array_merge(
				array( $task['title'], $task['ref'], $task['site'], $decision['step'], $decision['reviewer'], $decision['decision'], $decision['person'], $decision['role'], $decision['at_site'], $decision['at_utc'], $decision['version'], $decision['sha256'], $decision['reason'] ),
				$after
			);
		}
		if ( array() === $rows ) {
			$rows[] = array_merge( array( $task['title'], $task['ref'], $task['site'], '', '', __( 'Nothing approved yet', 'editorialorbit' ), '', '', '', '', null, '', '' ), $after );
		}

		return $rows;
	}

	/**
	 * One CSV line.
	 *
	 * @param array $cells Cells.
	 * @phpstan-param list<string|int|float|null> $cells
	 */
	public static function line( array $cells ): string {
		$out = array();
		foreach ( $cells as $cell ) {
			$value = ExportService::cell( $cell );
			$out[] = '"' . str_replace( '"', '""', $value ) . '"';
		}

		return implode( ',', $out ) . "\r\n";
	}

	/**
	 * The header line with the BOM.
	 */
	public static function header(): string {
		return "\xEF\xBB\xBF" . self::line( self::columns() );
	}

	/**
	 * A whole file for one record.
	 *
	 * @param array $record Record.
	 * @phpstan-param Record $record
	 */
	public static function render( array $record ): string {
		$out = self::header();
		foreach ( self::rows( $record ) as $row ) {
			$out .= self::line( $row );
		}

		return $out;
	}
}
