<?php
/**
 * A bundle that can't be read or is refused (EO-IMP-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a machine code (`unsafe_zip`, `newer_schema`…) with the plain message.
 */
final class BundleException extends RuntimeException {

	/**
	 * Build the error.
	 *
	 * @param string $error_code Machine code.
	 * @param string $message    Plain message.
	 */
	public function __construct( public readonly string $error_code, string $message ) {
		parent::__construct( $message );
	}
}
