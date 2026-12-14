<?php
/**
 * A message that passed verification.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Signing;

defined( 'ABSPATH' ) || exit;

/**
 * What the receiver needs after a successful check: who signed it and the nonce (a response is
 * bound to it).
 */
final class Verified {

	/**
	 * Sender's key ID.
	 *
	 * @var string
	 */
	public readonly string $key_id;

	/**
	 * The message's nonce.
	 *
	 * @var string
	 */
	public readonly string $nonce;

	/**
	 * Protocol the sender used.
	 *
	 * @var int
	 */
	public readonly int $protocol;

	/**
	 * The signed `X-EO-Environment`, or null when the sender sent none (an older sender).
	 *
	 * @var string|null
	 */
	public readonly ?string $environment;

	/**
	 * Build the result.
	 *
	 * @param string      $key_id      Key ID.
	 * @param string      $nonce       Nonce.
	 * @param int         $protocol    Protocol.
	 * @param string|null $environment Signed environment.
	 */
	public function __construct( string $key_id, string $nonce, int $protocol, ?string $environment = null ) {
		$this->key_id      = $key_id;
		$this->nonce       = $nonce;
		$this->protocol    = $protocol;
		$this->environment = $environment;
	}
}
