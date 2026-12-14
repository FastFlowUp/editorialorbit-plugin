<?php
/**
 * A peer's answer to a signed request.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Status, decoded JSON body, raw body, headers, and whether its signature verified.
 */
final class Reply {

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public readonly int $status;

	/**
	 * Decoded JSON (null when the body isn't JSON).
	 *
	 * @var mixed
	 */
	public readonly mixed $data;

	/**
	 * Raw body.
	 *
	 * @var string
	 */
	public readonly string $body;

	/**
	 * Headers, lower-case names.
	 *
	 * @var array<string, string>
	 */
	public readonly array $headers;

	/**
	 * Whether the answer's signature verified with the expected key.
	 *
	 * @var bool
	 */
	public readonly bool $verified;

	/**
	 * Build a reply.
	 *
	 * @param int                   $status   Status.
	 * @param mixed                 $data     Decoded JSON.
	 * @param string                $body     Raw body.
	 * @param array<string, string> $headers  Headers.
	 * @param bool                  $verified Signature verified.
	 */
	public function __construct( int $status, mixed $data, string $body, array $headers, bool $verified ) {
		$this->status   = $status;
		$this->data     = $data;
		$this->body     = $body;
		$this->headers  = $headers;
		$this->verified = $verified;
	}

	/**
	 * Whether the status is 2xx.
	 */
	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300;
	}

	/**
	 * The error code of a WordPress REST error body, if any.
	 */
	public function error_code(): ?string {
		return is_array( $this->data ) && is_string( $this->data['code'] ?? null ) ? $this->data['code'] : null;
	}
}
