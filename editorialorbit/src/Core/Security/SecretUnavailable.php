<?php
/**
 * Thrown when a saved secret can't be decrypted (salts or EORB_ENCRYPTION_KEY changed).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Callers fail safe: offload pauses, the tab shows "Re-enter your keys" (security.md §2, EO-STO-003).
 */
final class SecretUnavailable extends RuntimeException {}
