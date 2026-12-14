<?php
/**
 * Thrown by RecordingResponder where the real Responder would exit.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use RuntimeException;

/**
 * The flow ended with a response.
 */
final class ResponseSent extends RuntimeException {
}
