<?php
/**
 * The effective storage settings for one request (settings-schema.md §8).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Constants already applied (constant → saved → default, EO-STO-002). The secret may be empty
 * when it couldn't be decrypted (`secret_unavailable`).
 */
final class StorageConfig {

	/**
	 * Build it.
	 *
	 * @param string $choice             Service choice (`aws`, `r2`, `other`, …).
	 * @param string $access_key         Access key ID.
	 * @param string $secret             Secret.
	 * @param string $bucket             Bucket.
	 * @param string $endpoint           Endpoint URL.
	 * @param string $region             Region.
	 * @param string $path_prefix        Object key prefix, ends with `/`.
	 * @param bool   $path_style         Path-style addressing.
	 * @param bool   $send_acl           Send `x-amz-acl: public-read`.
	 * @param string $cdn_url            CDN base URL, or empty.
	 * @param string $cache_control      Cache-Control for uploads.
	 * @param bool   $secret_unavailable Saved keys can't be decrypted (salts changed).
	 */
	public function __construct(
		public readonly string $choice,
		public readonly string $access_key,
		public readonly string $secret,
		public readonly string $bucket,
		public readonly string $endpoint,
		public readonly string $region,
		public readonly string $path_prefix = 'wp-content/uploads/',
		public readonly bool $path_style = false,
		public readonly bool $send_acl = false,
		public readonly string $cdn_url = '',
		public readonly string $cache_control = 'public, max-age=31536000, immutable',
		public readonly bool $secret_unavailable = false,
	) {}

	/**
	 * Whether every required value is there.
	 */
	public function is_complete(): bool {
		return ! $this->secret_unavailable
			&& '' !== $this->access_key
			&& '' !== $this->secret
			&& '' !== $this->bucket
			&& str_starts_with( $this->endpoint, 'https://' )
			&& '' !== $this->region;
	}

	/**
	 * Base URL of the bucket (no trailing slash).
	 */
	public function bucket_url(): string {
		$endpoint = rtrim( $this->endpoint, '/' );
		if ( $this->path_style ) {
			return $endpoint . '/' . rawurlencode( $this->bucket );
		}

		return (string) preg_replace( '#^(https?://)#', '$1' . $this->bucket . '.', $endpoint );
	}
}
