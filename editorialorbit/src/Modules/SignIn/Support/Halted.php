<?php
/**
 * Thrown instead of `exit` in tests.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Support;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The redirect target is the message ('' after a printed page).
 */
final class Halted extends RuntimeException {

	/**
	 * Where the step redirected, or ''.
	 */
	public function location(): string {
		return $this->getMessage();
	}
}
