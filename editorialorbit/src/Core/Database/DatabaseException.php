<?php
/**
 * A database write or schema step that did not succeed.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by repositories and the migrator; the message carries `$wpdb->last_error` when there is one.
 */
final class DatabaseException extends RuntimeException {
}
