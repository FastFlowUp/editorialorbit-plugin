<?php
/**
 * Where report numbers come from (R482): the site's own Google connection or EditorialOrbit
 * Cloud's Reports service.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Provider;

use EditorialOrbit\Modules\Analytics\Google\GoogleError;

defined( 'ABSPATH' ) || exit;

/**
 * One call per source, day and query; the answer is normalised page rows the sync matches to
 * posts and stores. The reports read only the stored tables, so they don't care which provider
 * filled them.
 *
 * Queries: GA4 `base`, `channel`, `new_vs_returning`, `scroll`, `event`, `ai_source`; Search
 * Console `base`, `query` (analytics.md §4.1, §5, §12).
 */
interface MetricsProvider {

	/**
	 * `google` or `cloud`.
	 */
	public function key(): string;

	/**
	 * Whether this provider can sync this source now (connected, property chosen).
	 *
	 * @param string $source `ga4` or `gsc`.
	 */
	public function can_sync( string $source ): bool;

	/**
	 * Fetch one query for one reporting day.
	 *
	 * @param string             $source    `ga4` or `gsc`.
	 * @param string             $date      `Y-m-d` reporting date.
	 * @param string             $query     Query key.
	 * @param array<int, string> $hostnames Hostnames of this site's pages.
	 * @throws GoogleError When the source refuses or fails (retryable or reconnect).
	 */
	public function fetch( string $source, string $date, string $query, array $hostnames ): QueryResult;
}
