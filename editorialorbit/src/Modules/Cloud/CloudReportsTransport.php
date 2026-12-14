<?php
/**
 * The signed client as the Analytics module's cloud transport (Reports, M8-T20 plugin side).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Modules\Analytics\Provider\CloudTransport;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Offered through `eorb_cloud_transport` while the site is connected; every answer is verified
 * against the pinned cloud key by CloudClient. A refusal or no answer throws with the HTTP status
 * as the code (0 when nothing answered), as CloudReportsProvider expects (cloud.md §10.7).
 */
final class CloudReportsTransport implements CloudTransport {

	/**
	 * Build the transport.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * A signed GET; the decoded answer.
	 *
	 * @param string               $path  Path.
	 * @param array<string, mixed> $query Query.
	 * @return array<string, mixed>
	 * @throws RuntimeException When the cloud refuses or can't be reached.
	 */
	public function get( string $path, array $query = array() ): array {
		$result = $this->client->request( 'GET', $path, null, $query, 30 );
		if ( ! $result->ok() ) {
			throw new RuntimeException( $result->message, $result->status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		return $result->body();
	}
}
