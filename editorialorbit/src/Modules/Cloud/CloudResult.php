<?php
/**
 * One answer from EditorialOrbit Cloud, sorted into a few outcomes.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Kinds (cloud.md §10, §13):
 *
 * - `ok`: a 2xx whose signature verified against the pinned cloud key.
 * - `unreachable`: no answer, a 5xx (`503 eorb_cloud_unavailable`), a 429, an unsigned or
 *   badly signed answer: the caller uses local behaviour and tries again later.
 * - `unpaired`: `401 eorb_connector_unpaired` (the account disconnected this site).
 * - `url_changed`: `401 eorb_site_url_changed` (the clone rule).
 * - `no_plan`: `402 eorb_cloud_no_plan`; `service_off`: `403 eorb_cloud_service_off`.
 * - `not_connected`: nothing was sent (no keys, or outgoing requests are turned off).
 * - `rejected`: any other 4xx; `code` and `message` are the cloud's.
 */
final class CloudResult {

	/**
	 * Build a result.
	 *
	 * @param string $kind    Kind.
	 * @param int    $status  HTTP status (0 for none).
	 * @param string $code    Error code ('' for ok).
	 * @param string $message Plain message ('' for ok).
	 * @param mixed  $data    Decoded body.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly int $status,
		public readonly string $code,
		public readonly string $message,
		public readonly mixed $data
	) {
	}

	/**
	 * Whether the call worked.
	 */
	public function ok(): bool {
		return 'ok' === $this->kind;
	}

	/**
	 * The body as an array (empty when it isn't one).
	 *
	 * @return array<string, mixed>
	 */
	public function body(): array {
		return is_array( $this->data ) ? $this->data : array();
	}

	/**
	 * Nothing sent.
	 *
	 * @param string $message Why.
	 */
	public static function not_connected( string $message = '' ): self {
		return new self( 'not_connected', 0, 'eorb_cloud_not_connected', '' !== $message ? $message : __( 'This site isn’t connected to EditorialOrbit Cloud.', 'editorialorbit' ), null );
	}

	/**
	 * As a WP_Error for REST answers (a 2xx gives null).
	 */
	public function to_wp_error(): ?WP_Error {
		if ( $this->ok() ) {
			return null;
		}
		$status = $this->status >= 400 ? $this->status : 502;
		if ( 'unreachable' === $this->kind ) {
			$status = 502;
		}

		return new WP_Error( '' !== $this->code ? $this->code : 'eorb_cloud_unreachable', $this->message, array( 'status' => $status ) );
	}
}
