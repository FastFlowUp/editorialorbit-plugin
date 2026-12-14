<?php
/**
 * Assertion IDs already used (sso.md §6 "Replay").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

defined( 'ABSPATH' ) || exit;

/**
 * A transient per assertion keyed by `sha256(ID)`, kept until the assertion's NotOnOrAfter plus
 * the clock skew, so a captured response can't be posted again.
 */
class ReplayCache {

	private const PREFIX = 'eorb_sso_seen_';

	/**
	 * Whether an assertion ID was seen.
	 *
	 * @param string $assertion_id Assertion ID.
	 */
	public function seen( string $assertion_id ): bool {
		return false !== get_transient( self::PREFIX . hash( 'sha256', $assertion_id ) );
	}

	/**
	 * Remember an assertion ID.
	 *
	 * @param string $assertion_id Assertion ID.
	 * @param int    $until        Unix time it can be forgotten.
	 * @param int    $skew         Clock skew in seconds.
	 */
	public function remember( string $assertion_id, int $until, int $skew = 120 ): void {
		set_transient( self::PREFIX . hash( 'sha256', $assertion_id ), 1, max( 60, $until + $skew - time() ) );
	}
}
