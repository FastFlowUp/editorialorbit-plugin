<?php
/**
 * CDN rewriter contract (providers.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Maps object keys to the URLs visitors get (EO-STO-007).
 */
interface CdnRewrite {

	/**
	 * `cdn_host`, `bucket`, `cloud`.
	 */
	public function id(): string;

	/**
	 * Whether rewriting runs.
	 */
	public function is_active(): bool;

	/**
	 * URL served to visitors for an object key.
	 *
	 * @param string $object_key Object key.
	 */
	public function url_for( string $object_key ): string;

	/**
	 * Rewrite local upload URLs of offloaded attachments inside HTML.
	 *
	 * @param string $html HTML.
	 */
	public function rewrite_html( string $html ): string;
}
