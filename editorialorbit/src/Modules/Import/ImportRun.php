<?php
/**
 * One import run (`eorb_import_runs`, EO-IMP-004, EO-IMP-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * A read-only row. `progress`, `checkpoint` and `totals` are decoded JSON.
 */
final class ImportRun {

	public const UPLOADING  = 'uploading';
	public const VALIDATING = 'validating';
	public const VALIDATED  = 'validated';
	public const IMPORTING  = 'importing';
	public const DONE       = 'done';
	public const FAILED     = 'failed';
	public const CANCELLED  = 'cancelled';

	/**
	 * Statuses that are over.
	 */
	public const FINISHED = array( self::DONE, self::FAILED, self::CANCELLED );

	/**
	 * Build a run.
	 *
	 * @param int                  $id              ID.
	 * @param string               $status          Status.
	 * @param bool                 $dry_run         Test run (validate and plan only).
	 * @param bool                 $overwrite       Source wins over local edits.
	 * @param bool                 $keep_bundle     Keep the bundle after the run.
	 * @param int                  $run_as_user_id  The user the import runs as.
	 * @param int                  $created_by      Who started it.
	 * @param string               $origin          `rest` or `cli`.
	 * @param string|null          $bundle_path     The bundle zip in the run folder.
	 * @param int                  $bundle_size     Declared size.
	 * @param string|null          $bundle_sha256   Declared sha256.
	 * @param int                  $chunks_expected Chunks to upload.
	 * @param int                  $chunks_received Chunks uploaded.
	 * @param string|null          $schema_version  Bundle schema version.
	 * @param string|null          $source_platform Source platform.
	 * @param string|null          $source_tenant   Source tenant name.
	 * @param array<string, mixed> $progress        Entity => counts.
	 * @param array<string, mixed> $checkpoint      `{dir, phase, cursor, only, batch}`.
	 * @param array<string, mixed> $totals          Entity => counts (the report's totals).
	 * @param string|null          $report_path     `report.json` path.
	 * @param string|null          $error           Error message when failed.
	 * @param string|null          $started_at      Start (UTC).
	 * @param string|null          $finished_at     End (UTC).
	 * @param string               $created_at      Created (UTC).
	 * @param string               $updated_at      Updated (UTC).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $status,
		public readonly bool $dry_run,
		public readonly bool $overwrite,
		public readonly bool $keep_bundle,
		public readonly int $run_as_user_id,
		public readonly int $created_by,
		public readonly string $origin,
		public readonly ?string $bundle_path,
		public readonly int $bundle_size,
		public readonly ?string $bundle_sha256,
		public readonly int $chunks_expected,
		public readonly int $chunks_received,
		public readonly ?string $schema_version,
		public readonly ?string $source_platform,
		public readonly ?string $source_tenant,
		public readonly array $progress,
		public readonly array $checkpoint,
		public readonly array $totals,
		public readonly ?string $report_path,
		public readonly ?string $error,
		public readonly ?string $started_at,
		public readonly ?string $finished_at,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && null !== $row[ $key ] ? (string) $row[ $key ] : null;
		$json = static function ( string $key ) use ( $row ): array {
			$value = Json::decode_or( isset( $row[ $key ] ) ? (string) $row[ $key ] : null, array() );
			return is_array( $value ) ? $value : array();
		};

		return new self(
			(int) $row['id'],
			(string) $row['status'],
			(bool) (int) $row['dry_run'],
			(bool) (int) $row['overwrite'],
			(bool) (int) $row['keep_bundle'],
			(int) $row['run_as_user_id'],
			(int) $row['created_by'],
			(string) $row['origin'],
			$str( 'bundle_path' ),
			(int) $row['bundle_size'],
			$str( 'bundle_sha256' ),
			(int) $row['chunks_expected'],
			(int) $row['chunks_received'],
			$str( 'schema_version' ),
			$str( 'source_platform' ),
			$str( 'source_tenant' ),
			$json( 'progress' ),
			$json( 'checkpoint' ),
			$json( 'totals' ),
			$str( 'report_path' ),
			$str( 'error' ),
			$str( 'started_at' ),
			$str( 'finished_at' ),
			(string) $row['created_at'],
			(string) $row['updated_at']
		);
	}

	/**
	 * The run folder (`uploads/editorialorbit/imports/{random}`).
	 */
	public function dir(): string {
		$dir = $this->checkpoint['dir'] ?? null;
		if ( is_string( $dir ) && '' !== $dir ) {
			return $dir;
		}
		if ( null !== $this->report_path ) {
			return dirname( $this->report_path );
		}

		return null === $this->bundle_path ? '' : dirname( $this->bundle_path );
	}

	/**
	 * Whether the run is over.
	 */
	public function is_finished(): bool {
		return in_array( $this->status, self::FINISHED, true );
	}
}
