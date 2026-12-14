<?php
/**
 * Storage provider contract (providers.md §1, ADR-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An object store: the S3-compatible adapter (`s3`) now, EditorialOrbit Cloud (`cloud`) later.
 * Method names follow WPCS (R71, R450).
 */
interface StorageProvider {

	/**
	 * Stable ID: `s3`, `cloud`.
	 */
	public function id(): string;

	/**
	 * True when every required setting (constant or saved) is present and decryptable.
	 */
	public function is_configured(): bool;

	/**
	 * Upload a local file (`$is_path`) or a string body.
	 *
	 * @param string               $key     Object key.
	 * @param string               $body    Path or contents.
	 * @param array<string, mixed> $options `content_type`, `cache_control`, `acl`, `metadata`.
	 * @param bool                 $is_path Whether `$body` is a local path.
	 * @throws ProviderException On failure.
	 */
	public function put( string $key, string $body, array $options = array(), bool $is_path = true ): StorageObject;

	/**
	 * Download to a local path (when given) or return the contents.
	 *
	 * @param string      $key     Object key.
	 * @param string|null $to_path Local path.
	 * @throws ProviderException On failure.
	 */
	public function get( string $key, ?string $to_path = null ): ?string;

	/**
	 * Delete one object. Deleting a missing key is not an error.
	 *
	 * @param string $key Object key.
	 * @throws ProviderException On failure.
	 */
	public function delete( string $key ): void;

	/**
	 * Delete up to 1,000 objects.
	 *
	 * @param array<int, string> $keys Object keys.
	 * @throws ProviderException On failure.
	 */
	public function delete_many( array $keys ): void;

	/**
	 * Whether an object exists (`HEAD`).
	 *
	 * @param string $key Object key.
	 * @throws ProviderException On failure other than "not found".
	 */
	public function exists( string $key ): bool;

	/**
	 * Time-limited URL for a private object.
	 *
	 * @param string $key         Object key.
	 * @param int    $ttl_seconds Lifetime, at most 7 days.
	 */
	public function signed_url( string $key, int $ttl_seconds = 900 ): string;

	/**
	 * Direct public URL (bucket or endpoint), without the CDN.
	 *
	 * @param string $key Object key.
	 */
	public function public_url( string $key ): string;

	/**
	 * Test connection steps (EO-STO-004).
	 *
	 * @param string|null $cdn_base_url CDN URL, when set.
	 * @return list<array{step: string, passed: bool|null, http_status: int|null, code: string|null, message: string, hint: string|null}>
	 */
	public function test( ?string $cdn_base_url = null ): array;
}
