<?php
/**
 * Importing many redirects: CSV, WP-CLI and other plugins (EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * A dry run checks every row with the same rules as a real import and changes nothing; its
 * report lists what would be added or updated and each row with a problem. A real import adds
 * new sources, updates the redirect of a source that already has one, and skips rows with a
 * problem; it writes one Activity log entry (`redirects.imported`) for the whole file. A large
 * file is imported in the background by RedirectImportJob with the same per-row work (apply()).
 *
 * @phpstan-type Report array{dry_run: bool, total: int, added: int, updated: int, skipped: int, errors: list<array{row: int, source: string, message: string}>, preview: list<array{row: int, source: string, target: string, status_code: int, action: string}>}
 */
final class RedirectImporter {

	/**
	 * Rows previewed in a report; errors are always listed in full.
	 */
	public const PREVIEW_ROWS = 100;

	/**
	 * Build it.
	 *
	 * @param RedirectService $service Redirects.
	 */
	public function __construct( private RedirectService $service ) {
	}

	/**
	 * Check or import rows.
	 *
	 * @param list<array{row: int, input: array<string, mixed>, error?: string}> $rows    Rows.
	 * @param bool                                                               $dry_run Check only.
	 * @param int                                                                $user_id Who.
	 * @param string                                                             $origin  `csv`, `cli`, `redirection` or `rank_math`.
	 * @return Report
	 */
	public function run( array $rows, bool $dry_run, int $user_id, string $origin ): array {
		$report = $this->apply( $rows, $dry_run, $user_id, $origin, self::empty_report( $dry_run, count( $rows ) ) );
		if ( ! $dry_run ) {
			$this->log_import( $report, $origin );
		}

		return $report;
	}

	/**
	 * A report before any row is checked.
	 *
	 * @param bool $dry_run Check only.
	 * @param int  $total   Rows in the file.
	 * @return Report
	 */
	public static function empty_report( bool $dry_run, int $total ): array {
		return array(
			'dry_run' => $dry_run,
			'total'   => $total,
			'added'   => 0,
			'updated' => 0,
			'skipped' => 0,
			'errors'  => array(),
			'preview' => array(),
		);
	}

	/**
	 * Check or import some rows into a report: the per-row work of run() and of each batch of
	 * a background import (RedirectImportJob). The front-end state is refreshed once, at the end.
	 *
	 * @param list<array{row: int, input: array<string, mixed>, error?: string}> $rows    Rows.
	 * @param bool                                                               $dry_run Check only.
	 * @param int                                                                $user_id Who.
	 * @param string                                                             $origin  Origin of new redirects.
	 * @param array                                                              $report  The report so far.
	 * @phpstan-param Report $report
	 * @return Report The report with these rows counted.
	 */
	public function apply( array $rows, bool $dry_run, int $user_id, string $origin, array $report ): array {
		$seen = array();

		$work = function () use ( $rows, $dry_run, $user_id, $origin, &$report, &$seen ): void {
			foreach ( $rows as $row ) {
				$input  = $row['input'];
				$source = is_scalar( $input['source'] ?? null ) ? (string) $input['source'] : '';
				if ( isset( $row['error'] ) ) {
					$this->skip( $report, $row['row'], $source, $row['error'] );
					continue;
				}

				$hash = SourcePath::hash(
					SourcePath::key(
						$source,
						RedirectService::flag( $input['ignore_query'] ?? false, false ),
						RedirectService::flag( $input['ignore_slash'] ?? true, true )
					)
				);

				try {
					$existing = $this->service->repository()->find_by_hash( $hash );
					if ( $dry_run ) {
						$this->service->prepare( $input, $existing );
						$action = null !== $existing || isset( $seen[ $hash ] ) ? 'update' : 'add';
					} elseif ( null !== $existing ) {
						$this->service->update( $existing['id'], $input, $user_id );
						$action = 'update';
					} else {
						$this->service->create( $input, $user_id, $origin );
						$action = 'add';
					}
				} catch ( RestError $error ) {
					$this->skip( $report, $row['row'], $source, $error->getMessage() );
					continue;
				}

				$seen[ $hash ] = true;
				++$report[ 'add' === $action ? 'added' : 'updated' ];
				if ( count( $report['preview'] ) < self::PREVIEW_ROWS ) {
					$report['preview'][] = array(
						'row'         => $row['row'],
						'source'      => SourcePath::clean( $source ),
						'target'      => self::target_text( $input ),
						'status_code' => (int) ( $input['status_code'] ?? 301 ),
						'action'      => $action,
					);
				}
			}
		};

		$this->service->quietly( fn() => $this->service->repository()->deferring_state( $work ) );

		return $report;
	}

	/**
	 * The one Activity log entry of a real import (`redirects.imported`), as the current user;
	 * none when nothing was added or updated.
	 *
	 * @param array  $report The final report.
	 * @param string $origin `csv`, `cli`, `redirection` or `rank_math`.
	 * @phpstan-param Report $report
	 */
	public function log_import( array $report, string $origin ): void {
		if ( ( $report['added'] + $report['updated'] ) <= 0 ) {
			return;
		}
		$this->service->log_summary(
			'redirects.imported',
			array(
				'origin'  => $origin,
				'added'   => $report['added'],
				'updated' => $report['updated'],
				'skipped' => $report['skipped'],
			)
		);
	}

	/**
	 * Count a skipped row.
	 *
	 * @param array  $report  The report, changed.
	 * @param int    $number  Row number.
	 * @param string $source  Source as given.
	 * @param string $message Why.
	 * @phpstan-param Report $report
	 */
	private function skip( array &$report, int $number, string $source, string $message ): void {
		++$report['skipped'];
		$report['errors'][] = array(
			'row'     => $number,
			'source'  => $source,
			'message' => $message,
		);
	}

	/**
	 * The target as text for the preview.
	 *
	 * @param array<string, mixed> $input Input.
	 */
	private static function target_text( array $input ): string {
		if ( 410 === (int) ( $input['status_code'] ?? 0 ) ) {
			return '';
		}
		if ( ( $input['target_type'] ?? '' ) === 'post' ) {
			$post_id = (int) ( $input['target_post_id'] ?? 0 );
			$link    = get_permalink( $post_id );

			return is_string( $link ) ? $link : 'post:' . $post_id;
		}

		return is_scalar( $input['target_url'] ?? null ) ? (string) $input['target_url'] : '';
	}
}
