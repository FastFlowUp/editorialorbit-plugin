<?php
/**
 * AI provider contract (providers.md §1, §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * One structured-output completion per call.
 */
interface AiProvider {

	/**
	 * `anthropic`, `openai`, `wp_core`, `cloud`.
	 */
	public function id(): string;

	/**
	 * Configured, and (wp_core) WordPress 7.0+.
	 */
	public function is_available(): bool;

	/**
	 * Models offered.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public function models(): array;

	/**
	 * One request; returns JSON matching the request schema or throws.
	 *
	 * @param AiRequest $request Request.
	 * @throws ProviderException Codes: auth, rate_limited, timeout, invalid_json, refusal, overloaded, bad_request, unsupported_images.
	 */
	public function complete( AiRequest $request ): AiResult;

	/**
	 * Usage of the last complete() call.
	 */
	public function usage(): AiUsage;
}
