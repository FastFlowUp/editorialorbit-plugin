<?php
/**
 * Why a signed message was refused.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

defined( 'ABSPATH' ) || exit;

/**
 * A refusal with its REST code and status. Plain PHP, so the shared vectors run without WordPress.
 */
final class SignatureError {

	public const UNPAIRED    = 'eorb_connector_unpaired';
	public const STALE       = 'eorb_connector_stale';
	public const REPLAY      = 'eorb_connector_replay';
	public const SIGNATURE   = 'eorb_connector_signature';
	public const PROTOCOL    = 'eorb_protocol_unsupported';
	public const URL_CHANGED = 'eorb_site_url_changed';

	/**
	 * REST error code.
	 *
	 * @var string
	 */
	public readonly string $code;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public readonly int $status;

	/**
	 * Plain message for logs and the REST body.
	 *
	 * @var string
	 */
	public readonly string $message;

	/**
	 * Build a refusal.
	 *
	 * @param string $code    Code.
	 * @param int    $status  Status.
	 * @param string $message Message.
	 */
	public function __construct( string $code, int $status, string $message ) {
		$this->code    = $code;
		$this->status  = $status;
		$this->message = $message;
	}

	/**
	 * Unknown or revoked key.
	 */
	public static function unpaired(): self {
		return new self( self::UNPAIRED, 401, 'This site is not paired with the sender.' );
	}

	/**
	 * Timestamp outside ±300 s.
	 */
	public static function stale(): self {
		return new self( self::STALE, 401, 'The request is too old or its clock is wrong.' );
	}

	/**
	 * Nonce seen in the last 600 s.
	 */
	public static function replay(): self {
		return new self( self::REPLAY, 401, 'The request was already received.' );
	}

	/**
	 * Missing header, wrong body hash or a signature that doesn't verify.
	 *
	 * @param string $why Detail for logs.
	 */
	public static function signature( string $why = 'The request signature is not valid.' ): self {
		return new self( self::SIGNATURE, 401, $why );
	}

	/**
	 * Protocol outside the supported range.
	 */
	public static function protocol(): self {
		return new self( self::PROTOCOL, 400, 'This protocol version is not supported.' );
	}
}
