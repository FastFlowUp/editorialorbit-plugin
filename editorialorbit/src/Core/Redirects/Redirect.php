<?php
/**
 * Fixed values of a redirect (data-model.md "Redirects table", EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Status codes, target types and origins.
 */
final class Redirect {

	/**
	 * 301 moved for good, 302 moved for now, 307 moved for now keeping the method, 410 gone.
	 *
	 * @var list<int>
	 */
	public const STATUS_CODES = array( 301, 302, 307, 410 );

	public const GONE = 410;

	/**
	 * `post` (a post or page, followed when its address changes), `url` (a path on this site
	 * or an address on an allowed host) or `none` (410).
	 *
	 * @var list<string>
	 */
	public const TARGET_TYPES = array( 'post', 'url', 'none' );

	/**
	 * Where a redirect came from: added by hand, made when a published address changed, a CSV
	 * file, WP-CLI, or another redirect plugin.
	 *
	 * @var list<string>
	 */
	public const ORIGINS = array( 'manual', 'auto', 'csv', 'cli', 'redirection', 'rank_math' );

	/**
	 * How many redirects a chain is followed through before it counts as a loop.
	 */
	public const MAX_CHAIN = 10;
}
