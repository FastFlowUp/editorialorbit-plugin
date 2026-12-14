<?php
/**
 * Normalised rows of one provider query.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Each row: `url` (full URL) and its metrics, plus `value` for dimension queries. Metric keys:
 * `pageviews`, `users`, `engagement_seconds`, `key_events`, `sessions`, `engaged_sessions`,
 * `clicks`, `impressions`, `position` (GSC average position of the row).
 *
 * @phpstan-type Row array{url: string, value?: string, pageviews?: int, users?: int, engagement_seconds?: int, key_events?: float, sessions?: int, engaged_sessions?: int, clicks?: int, impressions?: int, position?: float}
 */
final class QueryResult {

	/**
	 * Build the result.
	 *
	 * @param array<int, Row>                  $rows      Rows.
	 * @param array<string, mixed>             $request   The request sent (archive).
	 * @param array<int, array<string, mixed>> $responses Raw responses (archive; never stored in MySQL, ANA rule 4).
	 * @param bool                             $quota_low Whether the property's daily quota is nearly used up.
	 */
	public function __construct(
		public readonly array $rows,
		public readonly array $request = array(),
		public readonly array $responses = array(),
		public readonly bool $quota_low = false
	) {}
}
