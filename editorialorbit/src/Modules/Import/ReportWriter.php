<?php
/**
 * `report.json` and `report.html` (importer-bundle.md §2.7, EO-IMP-008, M2-T14).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Both files sit in the run's random folder (index.php + deny-all `.htaccess`) and are only
 * streamed through `GET /import/{id}/report` to users with `eorb_manage_settings`.
 */
class ReportWriter {

	/**
	 * The report as an array (the `report.json` shape).
	 *
	 * @param ImportRun    $run    Run.
	 * @param ImportReport $report Report state.
	 * @return array<string, mixed>
	 */
	public static function build( ImportRun $run, ImportReport $report ): array {
		$data    = $report->data();
		$mapping = is_array( $data['user_mapping'] ?? null ) ? $data['user_mapping'] : array();
		unset( $mapping['seen'] );

		return array(
			'import_id'         => $run->id,
			'dry_run'           => $run->dry_run,
			'status'            => $run->status,
			'error'             => $data['error'] ?? $run->error,
			'bundle'            => array(
				'sha256'         => $run->bundle_sha256,
				'source'         => $run->source_platform,
				'tenant'         => $run->source_tenant,
				'schema_version' => $run->schema_version,
			),
			'started_at'        => Dates::to_iso( $run->started_at ?? $run->created_at ),
			'finished_at'       => Dates::to_iso( is_string( $data['finished_at'] ?? null ) ? $data['finished_at'] : $run->finished_at ),
			'totals'            => $report->totals(),
			'failures'          => array_values( (array) ( $data['failures'] ?? array() ) ),
			'user_mapping'      => array(
				'matched'          => (int) ( $mapping['matched'] ?? 0 ),
				'unmatched'        => array_values( (array) ( $mapping['unmatched'] ?? array() ) ),
				'role_suggestions' => array_values( (array) ( $mapping['role_suggestions'] ?? array() ) ),
			),
			'conflicts'         => array_values( (array) ( $data['conflicts'] ?? array() ) ),
			'missing_in_source' => array_values( (array) ( $data['missing_in_source'] ?? array() ) ),
			'assets'            => (array) ( $data['assets'] ?? array() ),
			'notices'           => array_values( (array) ( $data['notices'] ?? array() ) ),
			'kept_as_html'      => array_values( (array) ( $data['kept_as_html'] ?? array() ) ),
			'unmatched_sites'   => array_values( (array) ( $data['unmatched_sites'] ?? array() ) ),
			'validation'        => (array) ( $data['validation'] ?? array() ),
			'source_warnings'   => array_values( (array) ( $data['source_warnings'] ?? array() ) ),
			'phases'            => (array) ( $data['phases'] ?? array() ),
		);
	}

	/**
	 * Write both files; returns the `report.json` path.
	 *
	 * @param ImportRun    $run    Run.
	 * @param ImportReport $report Report state.
	 */
	public function write( ImportRun $run, ImportReport $report ): ?string {
		$dir = $run->dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return null;
		}
		ImportStorage::protect( $dir );

		$data = self::build( $run, $report );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- reports in our own protected folder.
		file_put_contents( $dir . '/report.json', (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		file_put_contents( $dir . '/report.html', self::html( $data ) );
		// phpcs:enable

		return $dir . '/report.json';
	}

	/**
	 * The shareable HTML report: totals, failures, user-mapping gaps, conflicts, missing in
	 * source, file checks, notices and validation errors. Everything is escaped.
	 *
	 * @param array<string, mixed> $data Report data.
	 */
	public static function html( array $data ): string {
		$title = $data['dry_run'] ? __( 'Import test run', 'editorialorbit' ) : __( 'Import report', 'editorialorbit' );
		$out   = '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>';
		$out  .= '<style>body{font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1e1e1e;max-width:960px;margin:32px auto;padding:0 16px}h1{font-size:24px}h2{font-size:17px;margin-top:32px}table{border-collapse:collapse;width:100%;margin:8px 0}th,td{border-bottom:1px solid #e0e0e0;padding:6px 8px;text-align:left;vertical-align:top}th{font-weight:600;background:#f6f7f7}.n{text-align:right;font-variant-numeric:tabular-nums}.muted{color:#646970}.bad{color:#b32d2e;font-weight:600}</style></head><body>';
		$out  .= '<h1>' . esc_html( $title ) . '</h1>';
		$out  .= '<p class="muted">' . esc_html(
			sprintf(
				/* translators: 1: source platform, 2: tenant, 3: start, 4: end. */
				__( 'From %1$s (%2$s) · started %3$s · finished %4$s', 'editorialorbit' ),
				(string) ( $data['bundle']['source'] ?? '' ),
				(string) ( $data['bundle']['tenant'] ?? '' ),
				(string) ( $data['started_at'] ?? '' ),
				(string) ( $data['finished_at'] ?? '' )
			)
		) . '</p>';
		if ( ! empty( $data['error'] ) ) {
			$out .= '<p class="bad">' . esc_html( (string) $data['error'] ) . '</p>';
		}

		$out .= '<h2>' . esc_html__( 'Totals', 'editorialorbit' ) . '</h2><table><thead><tr><th scope="col">' . esc_html__( 'Type', 'editorialorbit' ) . '</th>';
		foreach ( array( 'created', 'updated', 'skipped', 'failed', 'conflicts' ) as $key ) {
			$out .= '<th scope="col" class="n">' . esc_html( self::column( $key, (bool) $data['dry_run'] ) ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		foreach ( (array) $data['totals'] as $entity => $row ) {
			$out .= '<tr><th scope="row">' . esc_html( (string) $entity ) . '</th>';
			foreach ( array( 'created', 'updated', 'skipped', 'failed', 'conflicts' ) as $key ) {
				$out .= '<td class="n">' . esc_html( number_format_i18n( (int) ( $row[ $key ] ?? 0 ) ) ) . '</td>';
			}
			$out .= '</tr>';
		}
		$out .= '</tbody></table>';

		$out .= self::table( __( 'Failures', 'editorialorbit' ), array( 'entity', 'source_id', 'file', 'reason' ), (array) $data['failures'] );
		$out .= self::table( __( 'Validation errors', 'editorialorbit' ), array( 'file', 'source_id', 'reason' ), (array) ( $data['validation']['errors'] ?? array() ) );
		$out .= self::table( __( 'Validation warnings', 'editorialorbit' ), array( 'file', 'source_id', 'reason' ), (array) ( $data['validation']['warnings'] ?? array() ) );

		$mapping = (array) $data['user_mapping'];
		/* translators: %d: number of matched people. */
		$out .= '<h2>' . esc_html__( 'User mapping', 'editorialorbit' ) . '</h2><p>' . esc_html( sprintf( __( '%d people matched a WordPress account by email.', 'editorialorbit' ), (int) ( $mapping['matched'] ?? 0 ) ) ) . '</p>';
		$out .= self::table( __( 'User mapping gaps', 'editorialorbit' ), array( 'name', 'email', 'source_id' ), (array) ( $mapping['unmatched'] ?? array() ) );
		$out .= self::table( __( 'Role suggestions', 'editorialorbit' ), array( 'email', 'cmp_role', 'suggested' ), (array) ( $mapping['role_suggestions'] ?? array() ) );
		$out .= self::table( __( 'Conflicts (kept the local edit)', 'editorialorbit' ), array( 'entity', 'source_id', 'local_id' ), (array) $data['conflicts'] );
		$out .= self::table( __( 'Missing in source', 'editorialorbit' ), array( 'entity', 'source_id', 'local_id' ), (array) $data['missing_in_source'] );

		$assets = (array) $data['assets'];
		$out   .= '<h2>' . esc_html__( 'File checksums', 'editorialorbit' ) . '</h2><p>' . esc_html(
			sprintf(
				/* translators: 1: verified files, 2: failed files, 3: reused files. */
				__( '%1$d verified · %2$d failed the checksum · %3$d reused', 'editorialorbit' ),
				(int) ( $assets['verified'] ?? 0 ),
				(int) ( $assets['checksum_failed'] ?? 0 ),
				(int) ( $assets['reused'] ?? 0 )
			)
		) . '</p>';

		$html_rows = array();
		foreach ( (array) $data['kept_as_html'] as $row ) {
			$html_rows[] = array(
				'ref'       => (string) ( $row['ref'] ?? '' ),
				'source_id' => (string) ( $row['source_id'] ?? '' ),
				'nodes'     => implode( ', ', (array) ( $row['nodes'] ?? array() ) ),
			);
		}
		$out .= self::table( __( 'Kept as HTML', 'editorialorbit' ), array( 'ref', 'source_id', 'nodes' ), $html_rows );

		$site_rows = array();
		foreach ( (array) $data['unmatched_sites'] as $row ) {
			$site_rows[] = array(
				'url'     => (string) ( $row['url'] ?? '' ),
				'message' => (string) ( $row['message'] ?? '' ),
				'tasks'   => (string) count( (array) ( $row['tasks'] ?? array() ) ),
			);
		}
		$out .= self::table( __( 'Sites to pair', 'editorialorbit' ), array( 'url', 'message', 'tasks' ), $site_rows );

		if ( array() !== (array) $data['notices'] ) {
			$out .= '<h2>' . esc_html__( 'Notes', 'editorialorbit' ) . '</h2><ul>';
			foreach ( (array) $data['notices'] as $notice ) {
				$out .= '<li>' . esc_html( (string) $notice ) . '</li>';
			}
			$out .= '</ul>';
		}
		$warnings = array();
		foreach ( (array) $data['source_warnings'] as $warning ) {
			$warnings[] = array(
				'code'    => (string) ( $warning['code'] ?? '' ),
				'message' => (string) ( $warning['message'] ?? '' ),
				'count'   => isset( $warning['count'] ) ? (string) $warning['count'] : '',
			);
		}
		$out .= self::table( __( 'Left out by the importer', 'editorialorbit' ), array( 'code', 'message', 'count' ), $warnings );

		return $out . '</body></html>';
	}

	/**
	 * Column heading.
	 *
	 * @param string $key     Counter.
	 * @param bool   $dry_run Test run.
	 */
	private static function column( string $key, bool $dry_run ): string {
		$labels = $dry_run ? array(
			'created'   => __( 'Would create', 'editorialorbit' ),
			'updated'   => __( 'Would update', 'editorialorbit' ),
			'skipped'   => __( 'Would skip', 'editorialorbit' ),
			'failed'    => __( 'Failed', 'editorialorbit' ),
			'conflicts' => __( 'Conflicts', 'editorialorbit' ),
		) : array(
			'created'   => __( 'Created', 'editorialorbit' ),
			'updated'   => __( 'Updated', 'editorialorbit' ),
			'skipped'   => __( 'Skipped', 'editorialorbit' ),
			'failed'    => __( 'Failed', 'editorialorbit' ),
			'conflicts' => __( 'Conflicts', 'editorialorbit' ),
		);

		return $labels[ $key ] ?? $key;
	}

	/**
	 * A titled table of rows, or nothing when empty.
	 *
	 * @param string                   $title   Heading.
	 * @param string[]                 $columns Keys.
	 * @param array<int|string, mixed> $rows    Rows.
	 */
	private static function table( string $title, array $columns, array $rows ): string {
		$rows = array_values( array_filter( $rows, 'is_array' ) );
		if ( array() === $rows ) {
			return '';
		}
		$out = '<h2>' . esc_html( $title ) . ' (' . esc_html( number_format_i18n( count( $rows ) ) ) . ')</h2><table><thead><tr>';
		foreach ( $columns as $column ) {
			$out .= '<th scope="col">' . esc_html( str_replace( '_', ' ', $column ) ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$out .= '<tr>';
			foreach ( $columns as $column ) {
				$value = $row[ $column ] ?? '';
				$out  .= '<td>' . esc_html( is_scalar( $value ) ? (string) $value : Json::encode( $value ) ) . '</td>';
			}
			$out .= '</tr>';
		}

		return $out . '</tbody></table>';
	}
}
