<?php
/**
 * What one Migrator::maybe_run() call did.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable outcome: status, versions before and after, and the error when it failed.
 */
final class MigrationResult {

	public const CURRENT  = 'current';
	public const NEWER    = 'newer';
	public const LOCKED   = 'locked';
	public const MIGRATED = 'migrated';
	public const FAILED   = 'failed';

	/**
	 * One of the constants above.
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Stored version before the call.
	 *
	 * @var int
	 */
	public int $from;

	/**
	 * Stored version after the call.
	 *
	 * @var int
	 */
	public int $to;

	/**
	 * Error message when the status is `failed`.
	 *
	 * @var string
	 */
	public string $error;

	/**
	 * Build the result.
	 *
	 * @param string $status One of the constants.
	 * @param int    $from   Version before.
	 * @param int    $to     Version after.
	 * @param string $error  Error message, if any.
	 */
	public function __construct( string $status, int $from, int $to, string $error = '' ) {
		$this->status = $status;
		$this->from   = $from;
		$this->to     = $to;
		$this->error  = $error;
	}

	/**
	 * Whether the site's schema is at least the code's version after the call.
	 */
	public function is_up_to_date(): bool {
		return in_array( $this->status, array( self::CURRENT, self::NEWER, self::MIGRATED ), true );
	}
}
