<?php
/**
 * Base for phases that only add links between records already imported.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;

defined( 'ABSPATH' ) || exit;

/**
 * No map rows and no dry-run plan: every write is an "insert if missing", so a re-run adds
 * nothing twice.
 */
abstract class LinkingImporter extends AbstractImporter {

	/**
	 * {@inheritDoc}
	 */
	public function map_entity(): ?string {
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function plans(): bool {
		return false;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public function plan( array $record, ImportContext $context ): string {
		return self::SKIP;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return true;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		return null;
	}
}
