<?php
/**
 * Signed calls to EditorialOrbit Cloud (provided by the cloud connection, M8).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * The cloud client implements this and offers itself through the `eorb_cloud_transport` filter
 * once the site is connected to editorialorbit.com. Answers are verified against the pinned
 * cloud key by the transport (cloud.md §10).
 */
interface CloudTransport {

	/**
	 * A signed GET; the decoded answer.
	 *
	 * @param string               $path  Path, e.g. `/v1/reports/rows`.
	 * @param array<string, mixed> $query Query parameters.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the cloud refuses or can't be reached (code = HTTP status).
	 */
	public function get( string $path, array $query = array() ): array;
}
