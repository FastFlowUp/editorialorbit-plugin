<?php
/**
 * A record that can't be imported (EO-IMP-008: listed with its reason).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown inside an importer's write; the record is counted as failed and the run goes on.
 */
final class ImportFailure extends RuntimeException {

	/**
	 * Build the failure.
	 *
	 * @param string $failure_code Machine code (`eorb_post_type_not_gated`, `checksum_mismatch`…).
	 * @param string $message      Plain reason.
	 */
	public function __construct( public readonly string $failure_code, string $message ) {
		parent::__construct( $message );
	}
}
