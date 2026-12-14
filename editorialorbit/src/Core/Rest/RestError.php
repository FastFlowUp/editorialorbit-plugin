<?php
/**
 * An error a service can throw for the REST layer to turn into a WP_Error.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Rest;

use RuntimeException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the shared error format: `{ code, message, data: { status, …extra } }` (rest-api.md §1.3).
 */
final class RestError extends RuntimeException {

	/**
	 * Machine-readable code, e.g. `eorb_not_found`.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Extra data merged into `data`.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Build the error.
	 *
	 * @param string               $code    Machine-readable code.
	 * @param string               $message Plain message for people.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra data.
	 */
	public function __construct( string $code, string $message, int $status = 400, array $data = array() ) {
		parent::__construct( $message );
		$this->error_code = $code;
		$this->status     = $status;
		$this->data       = $data;
	}

	/**
	 * The error code.
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * The HTTP status.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * As a WP_Error.
	 */
	public function to_wp_error(): WP_Error {
		return new WP_Error( $this->error_code, $this->getMessage(), array( 'status' => $this->status ) + $this->data );
	}
}
