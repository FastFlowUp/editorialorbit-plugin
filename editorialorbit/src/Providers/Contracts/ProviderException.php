<?php
/**
 * A storage or AI provider failure (providers.md §1, §2.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the provider's own error code (`AccessDenied`, `NoSuchBucket`, `dns_failure`, `auth`, …).
 */
final class ProviderException extends \RuntimeException {

	/**
	 * Build it.
	 *
	 * @param string   $message       Plain message.
	 * @param string   $provider_code Provider error code.
	 * @param int|null $http_status   HTTP status, when there was a response.
	 * @param bool     $retryable     Whether trying again later may work.
	 */
	public function __construct( string $message, public readonly string $provider_code, public readonly ?int $http_status = null, public readonly bool $retryable = false ) {
		parent::__construct( $message );
	}

	/**
	 * Whether the code means the keys are wrong (EO-STO-008 auth watch).
	 */
	public function is_auth_error(): bool {
		return in_array( $this->provider_code, array( 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'AccessDenied', 'auth', 'secret_unavailable' ), true );
	}
}
