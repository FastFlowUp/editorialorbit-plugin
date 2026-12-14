<?php
/**
 * Arguments that don't match an ability's input schema: JSON-RPC `-32602` with `data.field`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Names the first failing field.
 */
final class InvalidArguments extends InvalidArgumentException {

	/**
	 * Build the error.
	 *
	 * @param string $field Failing field (dotted path).
	 * @param string $text  Message.
	 */
	public function __construct( public readonly string $field, string $text ) {
		parent::__construct( $text );
	}
}
