<?php
/**
 * The approval record as PDF (EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

defined( 'ABSPATH' ) || exit;

/**
 * Title, reference and site; the decisions table; publication; then the parts asked for
 * (check results, AI use, changes between approved versions, comments). Every page has the
 * footer "Created by EditorialOrbit from the Activity log on {date}. Entries can't be edited."
 * and page numbers.
 *
 * @phpstan-import-type Record from ApprovalRecordBuilder
 */
final class PdfRenderer {

	/**
	 * Render a record.
	 *
	 * @param array $record Record.
	 * @phpstan-param Record $record
	 */
	public static function render( array $record ): string {
		$task   = $record['task'];
		$footer = sprintf(
			/* translators: %s: export date and time. */
			__( 'Created by EditorialOrbit from the Activity log on %s. Entries can\'t be edited.', 'editorialorbit' ),
			$record['exported_at_site']
		);
		/* translators: 1: page number, 2: number of pages. */
		$pdf = new PdfWriter( $task['ref'] . ' ' . $task['title'], $footer, __( 'Page %1$d of %2$d', 'editorialorbit' ) );

		$pdf->heading( __( 'Approval record', 'editorialorbit' ), 18.0 );
		$pdf->paragraph( $task['ref'] . ' · ' . $task['title'], 12.0, true );
		$pdf->paragraph(
			sprintf(
				/* translators: 1: site name, 2: site address. */
				__( 'Site: %1$s (%2$s)', 'editorialorbit' ),
				$task['site'],
				$task['site_url']
			),
			9.0,
			false,
			0.3
		);
		$pdf->paragraph(
			sprintf(
				/* translators: 1: export time in the site's timezone, 2: the same in UTC, 3: person. */
				__( 'Exported %1$s (%2$s) by %3$s', 'editorialorbit' ),
				$record['exported_at_site'],
				$record['exported_at_utc'],
				'' === $record['exported_by'] ? __( 'System', 'editorialorbit' ) : $record['exported_by']
			),
			9.0,
			false,
			0.3
		);

		$pdf->heading( __( 'Steps and decisions', 'editorialorbit' ) );
		if ( array() === $record['decisions'] ) {
			$pdf->paragraph( __( 'Nothing has been approved on this task yet.', 'editorialorbit' ) );
		} else {
			$rows = array();
			foreach ( $record['decisions'] as $decision ) {
				$step   = '' === $decision['reviewer'] ? $decision['step'] : $decision['step'] . ' · ' . $decision['reviewer'];
				$rows[] = array(
					$step,
					$decision['decision'] . ( '' === $decision['reason'] ? '' : "\n" . $decision['reason'] ),
					$decision['person'] . ( '' === $decision['role'] ? '' : "\n" . $decision['role'] ),
					$decision['at_site'] . "\n" . $decision['at_utc'],
					null === $decision['version'] ? '' : (string) $decision['version'],
					$decision['sha256'],
				);
			}
			$pdf->table(
				array( __( 'Step', 'editorialorbit' ), __( 'Decision', 'editorialorbit' ), __( 'Who', 'editorialorbit' ), __( 'When', 'editorialorbit' ), __( 'Version', 'editorialorbit' ), __( 'Fingerprint (SHA-256)', 'editorialorbit' ) ),
				$rows,
				array( 2.2, 1.8, 2.0, 2.2, 0.9, 3.2 )
			);
		}

		$pdf->heading( __( 'Published', 'editorialorbit' ) );
		if ( '' === $record['published']['at_utc'] && array() === $record['published']['where'] ) {
			$pdf->paragraph( __( 'Not published yet.', 'editorialorbit' ) );
		} else {
			if ( '' !== $record['published']['at_utc'] ) {
				$pdf->paragraph( $record['published']['at_site'] . ' (' . $record['published']['at_utc'] . ')' );
			}
			if ( array() !== $record['published']['where'] ) {
				$pdf->paragraph( implode( ', ', $record['published']['where'] ) );
			}
		}

		if ( in_array( 'checks', $record['include'], true ) ) {
			$pdf->heading( __( 'Check results', 'editorialorbit' ) );
			if ( array() === $record['checks'] ) {
				$pdf->paragraph( __( 'No checks have run on this task.', 'editorialorbit' ) );
			} else {
				$pdf->table(
					array( __( 'Check', 'editorialorbit' ), __( 'Result', 'editorialorbit' ), __( 'Ran on', 'editorialorbit' ), __( 'Version', 'editorialorbit' ), __( 'When', 'editorialorbit' ) ),
					array_map(
						static fn( array $check ): array => array( (string) $check['check'], (string) $check['result'] . ( null === $check['score'] ? '' : ' · ' . $check['score'] ), (string) $check['trigger'], (string) $check['version'], $check['at_site'] . "\n" . $check['at_utc'] ),
						$record['checks']
					),
					array( 2.0, 2.0, 1.2, 0.9, 2.4 )
				);
			}
		}

		if ( in_array( 'ai_use', $record['include'], true ) ) {
			$pdf->heading( __( 'AI use', 'editorialorbit' ) );
			if ( array() === $record['ai_use'] ) {
				$pdf->paragraph( __( 'No AI help on this task.', 'editorialorbit' ) );
			} else {
				$pdf->table(
					array( __( 'Feature', 'editorialorbit' ), __( 'Part', 'editorialorbit' ), __( 'Accepted by', 'editorialorbit' ), __( 'Model', 'editorialorbit' ), __( 'Version', 'editorialorbit' ), __( 'When', 'editorialorbit' ) ),
					array_map(
						static fn( array $row ): array => array( (string) $row['feature'], (string) $row['part'], (string) $row['person'], trim( $row['provider'] . ' ' . $row['model'] ), (string) $row['version'], $row['at_site'] . "\n" . $row['at_utc'] ),
						$record['ai_use']
					),
					array( 1.6, 1.3, 1.8, 2.2, 0.9, 2.2 )
				);
			}
		}

		if ( in_array( 'changes', $record['include'], true ) ) {
			$pdf->heading( __( 'Changes between approved versions', 'editorialorbit' ) );
			if ( array() === $record['changes'] ) {
				$pdf->paragraph( __( 'Only one version was approved.', 'editorialorbit' ) );
			} else {
				$pdf->table(
					array( __( 'From version', 'editorialorbit' ), __( 'To version', 'editorialorbit' ), __( 'Saves in between', 'editorialorbit' ), __( 'Fingerprint of the newer version', 'editorialorbit' ) ),
					array_map(
						static fn( array $row ): array => array( (string) $row['from_version'], (string) $row['to_version'], (string) $row['saves'], (string) $row['sha256'] ),
						$record['changes']
					),
					array( 1.0, 1.0, 1.2, 4.0 )
				);
			}
		}

		if ( in_array( 'comments', $record['include'], true ) ) {
			$pdf->heading( __( 'Comments', 'editorialorbit' ) );
			if ( array() === $record['comments'] ) {
				$pdf->paragraph( __( 'No comments.', 'editorialorbit' ) );
			}
			foreach ( $record['comments'] as $comment ) {
				$pdf->paragraph( $comment['person'] . ' · ' . $comment['at_site'], 8.5, true );
				$pdf->paragraph( $comment['text'], 9.0 );
				$pdf->space( 4.0 );
			}
		}

		return $pdf->output();
	}
}
