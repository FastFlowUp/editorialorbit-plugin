<?php
/**
 * Shared idempotency rules for importers (EO-IMP-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Modules\Import\ImportContext;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The planner (M2-T10): for each record, `source_hash = sha256(canonical JSON)` and the map
 * row decide the action.
 *
 * | Map row | Local record | Source | Action |
 * |---|---|---|---|
 * | none, or its record is gone | | | `create` |
 * | yes | edited since import (`local_hash` differs) | any | `conflict_local_edit`; `update` with overwrite |
 * | yes | unchanged | same hash | `skip_unchanged` |
 * | yes | unchanged | changed | `update` |
 *
 * Subclasses say how to check that a local record exists and what its fingerprint is (the
 * fields the import writes); `run()` wraps the write so any error becomes a failure in the report.
 */
abstract class AbstractImporter implements Importer {

	public const CREATE   = 'create';
	public const UPDATE   = 'update';
	public const SKIP     = 'skip_unchanged';
	public const CONFLICT = 'conflict_local_edit';

	/**
	 * Report counter for each action.
	 */
	public const COUNTERS = array(
		self::CREATE   => 'created',
		self::UPDATE   => 'updated',
		self::SKIP     => 'skipped',
		self::CONFLICT => 'conflicts',
	);

	/**
	 * {@inheritDoc}
	 */
	public function report_key(): string {
		return $this->entity();
	}

	/**
	 * {@inheritDoc}
	 */
	public function map_entity(): ?string {
		return $this->entity();
	}

	/**
	 * {@inheritDoc}
	 */
	public function plans(): bool {
		return true;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param ImportContext $context Run.
	 */
	public function items( ImportContext $context ): array {
		return $context->bundle->items( $this->entity() );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public function plan( array $record, ImportContext $context ): string {
		return $this->decide( $record, $context )['action'];
	}

	/**
	 * Whether the local record still exists.
	 *
	 * @param int $local_id Local ID.
	 */
	abstract protected function exists( int $local_id ): bool;

	/**
	 * The local record's imported fields, or null when it's gone.
	 *
	 * @param int $local_id Local ID.
	 * @return array<string, mixed>|null
	 */
	abstract protected function fingerprint( int $local_id ): ?array;

	/**
	 * Decide what to do with a record.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @param string|null          $entity  Map entity (default: map_entity()).
	 * @return array{action: string, local_id: int|null, source_hash: string}
	 */
	protected function decide( array $record, ImportContext $context, ?string $entity = null ): array {
		$entity = $entity ?? (string) $this->map_entity();
		$hash   = IdMap::hash( $record );
		$row    = $context->map->find( $context->platform(), $entity, (string) $record['source_id'] );

		if ( null === $row || ! $this->exists( $row['local_id'] ) ) {
			return array(
				'action'      => self::CREATE,
				'local_id'    => null,
				'source_hash' => $hash,
			);
		}

		$edited = null !== $row['local_hash'] && $this->local_hash( $row['local_id'] ) !== $row['local_hash'];
		if ( $edited ) {
			$action = $context->overwrite() ? self::UPDATE : self::CONFLICT;
		} elseif ( hash_equals( $row['source_hash'], $hash ) ) {
			$action = self::SKIP;
		} else {
			$action = self::UPDATE;
		}

		return array(
			'action'      => $action,
			'local_id'    => $row['local_id'],
			'source_hash' => $hash,
		);
	}

	/**
	 * Hash of the local record's fingerprint.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function local_hash( int $local_id ): ?string {
		$fingerprint = $this->fingerprint( $local_id );

		return null === $fingerprint ? null : IdMap::hash( $fingerprint );
	}

	/**
	 * Write the map row after an import.
	 *
	 * @param ImportContext        $context    Run.
	 * @param array<string, mixed> $record     Record.
	 * @param string               $local_type Local type.
	 * @param int                  $local_id   Local ID.
	 * @param string               $hash       Source hash.
	 * @param string|null          $entity     Map entity (default: map_entity()).
	 */
	protected function remember( ImportContext $context, array $record, string $local_type, int $local_id, string $hash, ?string $entity = null ): void {
		$context->map->put( $context->platform(), $entity ?? (string) $this->map_entity(), (string) $record['source_id'], $local_type, $local_id, $hash, $this->local_hash( $local_id ), $context->run->id );
	}

	/**
	 * Count an action.
	 *
	 * @param ImportContext $context Run.
	 * @param string        $action  Action.
	 */
	protected function counted( ImportContext $context, string $action ): void {
		$context->report->count( $this->report_key(), self::COUNTERS[ $action ] ?? 'skipped' );
	}

	/**
	 * Note a conflict (the local edit wins).
	 *
	 * @param ImportContext        $context  Run.
	 * @param array<string, mixed> $record   Record.
	 * @param int                  $local_id Local ID.
	 */
	protected function conflicted( ImportContext $context, array $record, int $local_id ): void {
		$context->report->conflict( $this->report_key(), (string) $record['source_id'], $local_id );
	}

	/**
	 * Run a write; an error becomes a failure in the report.
	 *
	 * @param ImportContext        $context Run.
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param callable(): void     $work    The write.
	 */
	protected function guard( ImportContext $context, array $record, string $file, callable $work ): void {
		try {
			$work();
		} catch ( ImportFailure $failure ) {
			$context->report->fail( $this->report_key(), (string) ( $record['source_id'] ?? '' ), $failure->failure_code, $failure->getMessage(), $file );
		} catch ( RestError $error ) {
			$context->report->fail( $this->report_key(), (string) ( $record['source_id'] ?? '' ), $error->error_code(), self::rest_message( $error ), $file );
		} catch ( Throwable $error ) {
			$context->report->fail( $this->report_key(), (string) ( $record['source_id'] ?? '' ), 'eorb_import_failed', $error->getMessage(), $file );
		}
	}

	/**
	 * A RestError's message with its field messages.
	 *
	 * @param RestError $error Error.
	 */
	private static function rest_message( RestError $error ): string {
		$data   = $error->to_wp_error()->get_error_data();
		$params = is_array( $data ) ? ( $data['params'] ?? null ) : null;
		if ( is_array( $params ) && array() !== $params ) {
			return $error->getMessage() . ' ' . implode( ' ', array_map( static fn( $key, $value ): string => $key . ': ' . ( is_scalar( $value ) ? (string) $value : '' ), array_keys( $params ), $params ) );
		}

		return $error->getMessage();
	}

	/**
	 * Truncate a string, telling the report when it did.
	 *
	 * @param ImportContext $context Run.
	 * @param string        $value   Value.
	 * @param int           $max     Most characters.
	 * @param string        $what    What it is (for the notice).
	 */
	protected function fit( ImportContext $context, string $value, int $max, string $what ): string {
		if ( mb_strlen( $value ) <= $max ) {
			return $value;
		}
		/* translators: 1: what was shortened (Titles of tasks…), 2: maximum characters. */
		$context->report->notice( sprintf( __( '%1$s longer than %2$d characters were shortened.', 'editorialorbit' ), $what, $max ) );

		return mb_substr( $value, 0, $max );
	}

	/**
	 * A bundle date (ISO 8601) as a UTC database date, or null.
	 *
	 * @param mixed $value Date.
	 */
	protected static function utc( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		try {
			$date = new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $error ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A string value or null.
	 *
	 * @param mixed $value Value.
	 */
	protected static function str( $value ): ?string {
		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : null;
	}
}
