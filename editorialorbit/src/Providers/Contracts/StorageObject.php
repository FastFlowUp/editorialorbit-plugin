<?php
/**
 * One stored object (providers.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * What a put() wrote.
 */
final class StorageObject {

	/**
	 * Build it.
	 *
	 * @param string      $key    Object key.
	 * @param int         $size   Bytes.
	 * @param string|null $etag   ETag from the provider.
	 * @param string|null $sha256 Hex sha256 of the body, when known.
	 */
	public function __construct(
		public readonly string $key,
		public readonly int $size,
		public readonly ?string $etag = null,
		public readonly ?string $sha256 = null,
	) {}
}
