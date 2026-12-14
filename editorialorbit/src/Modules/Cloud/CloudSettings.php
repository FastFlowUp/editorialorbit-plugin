<?php
/**
 * What this site keeps about its EditorialOrbit Cloud connection (M8-T06, EO-CLD-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\SecretBox;

defined( 'ABSPATH' ) || exit;

/**
 * One option, `eorb_cloud` (not autoloaded), holds the connection (cloud.md §13):
 *
 * - `site_uuid`: this site's id at the cloud, made on the first connect and kept for re-connects.
 * - `secret_key`: the site's Ed25519 secret key, encrypted with SecretBox; `key_id` its id.
 * - `cloud_key_id`, `cloud_public_key` (base64url): the cloud key pinned at connect time;
 *   `cloud_next_key_id`, `cloud_next_public_key`: the key the cloud rotates to next, learnt from a
 *   signed answer (R643, CloudKeys).
 * - `pending` (only while connecting, at most 2 minutes): the new key (SecretBox) and the cloud key,
 *   so the cloud's call to `/cloud/challenge` can be answered during the connect (R640).
 * - `api_url`: the address the site connected to; `connected_at`, `environment`.
 * - `summary`: the last `GET /v1/site` answer; `synced_at`; `reachable`; `notice` (why the
 *   connection ended: `unpaired`, `url_changed`).
 * - `switches`: the administrator's on/off per service (`relay`, `notifications`,
 *   `monitoring`, `managed_ai`, `reports`, `backups`, `sso`), on by default.
 * - `backup_key`: the key backups are encrypted with (SecretBox; the cloud never sees it, R682).
 *
 * Nothing here is read by a local feature (ADR-024): only the cloud services ask
 * service_enabled() before they call the cloud.
 *
 * @phpstan-type Summary array<string, mixed>
 */
class CloudSettings {

	public const OPTION = 'eorb_cloud';

	/**
	 * A developer's API address, honoured only on `local` and `development` sites (cloud.md §13).
	 */
	public const DEV_API_OPTION = 'eorb_cloud_dev_api_url';

	public const DEFAULT_API_URL = 'https://api.editorialorbit.com';

	/**
	 * How long a connect in progress answers the cloud's URL challenge (R640).
	 */
	public const PENDING_SECONDS = 120;

	/**
	 * The services this site can switch.
	 *
	 * @var list<string>
	 */
	public const SERVICES = array( 'relay', 'notifications', 'monitoring', 'managed_ai', 'reports', 'backups', 'sso', 'intake' );

	/**
	 * Services that stay off until an administrator turns them on here (wordpress.org
	 * guideline 7, opt-in): the intake API lets other systems create tasks (EO-CLD-033, R902).
	 *
	 * @var list<string>
	 */
	public const OPT_IN = array( 'intake' );

	/**
	 * Cached option for this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * The whole option.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			$this->cache = is_array( $stored ) ? $stored : array();
		}

		return $this->cache;
	}

	/**
	 * One key.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function get( string $key, $fallback = null ) {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Merge keys into the option.
	 *
	 * @param array<string, mixed> $values Keys to set (null removes a key).
	 */
	public function update( array $values ): void {
		$all = $this->all();
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				unset( $all[ $key ] );
			} else {
				$all[ $key ] = $value;
			}
		}
		$this->cache = $all;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Forget the cached option (tests, other processes).
	 */
	public function flush(): void {
		$this->cache = null;
	}

	/**
	 * Whether the site holds a connection (keys and the pinned cloud key).
	 */
	public function is_connected(): bool {
		return null !== $this->keys() && null !== $this->cloud_public_key();
	}

	/**
	 * This site's id at the cloud, made once.
	 */
	public function site_uuid(): string {
		$uuid = $this->get( 'site_uuid' );
		if ( is_string( $uuid ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid ) ) {
			return $uuid;
		}
		$uuid = wp_generate_uuid4();
		$this->update( array( 'site_uuid' => $uuid ) );

		return $uuid;
	}

	/**
	 * The site's key pair, or null when not connected or the key can't be read (salts changed).
	 */
	public function keys(): ?KeyPair {
		$stored = $this->get( 'secret_key' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			return null;
		}
		$secret = $box->decrypt( $stored );
		if ( null === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			return null;
		}

		try {
			return KeyPair::from_secret_key( $secret );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Whether keys can be stored (unique salts or `EORB_ENCRYPTION_KEY`).
	 */
	public function can_store_keys(): bool {
		return null !== SecretBox::from_wordpress();
	}

	/**
	 * Store a new connection.
	 *
	 * @param KeyPair              $keys      The site's keys.
	 * @param string               $cloud_key The cloud's public key (32 bytes).
	 * @param string               $api_url   The address connected to.
	 * @param string               $environment This site's environment.
	 * @param array<string, mixed> $summary   What the connect answer said.
	 */
	public function save_connection( KeyPair $keys, string $cloud_key, string $api_url, string $environment, array $summary ): void {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			return;
		}
		$this->update(
			array(
				'secret_key'            => $box->encrypt( $keys->secret_key ),
				'key_id'                => $keys->id(),
				'cloud_key_id'          => KeyPair::key_id( $cloud_key ),
				'cloud_public_key'      => Base64Url::encode( $cloud_key ),
				// A new connection starts from the key it just pinned; the answer's cloud_keys may add the next one.
				'cloud_next_key_id'     => null,
				'cloud_next_public_key' => null,
				'pending'               => null,
				'api_url'               => $api_url,
				'environment'           => $environment,
				'connected_at'          => gmdate( 'c' ),
				'summary'               => $summary,
				'synced_at'             => time(),
				'reachable'             => true,
				'notice'                => null,
			)
		);
	}

	/**
	 * Delete the keys and what the cloud said; keep `site_uuid`, the switches, the backup key and,
	 * with a reason, a notice for the screen.
	 *
	 * @param string|null $notice `unpaired`, `url_changed` or null.
	 */
	public function forget( ?string $notice = null ): void {
		$keep        = array(
			'site_uuid'  => 'url_changed' === $notice ? null : $this->get( 'site_uuid' ),
			'switches'   => $this->get( 'switches' ),
			'notice'     => $notice,
			// Backups made before stay readable after a new connection (R682).
			'backup_key' => $this->get( 'backup_key' ),
		);
		$this->cache = array_filter( $keep, static fn( $value ): bool => null !== $value );
		update_option( self::OPTION, $this->cache, false );
	}

	/**
	 * The pinned cloud key (32 bytes), or null.
	 */
	public function cloud_public_key(): ?string {
		$key = $this->get( 'cloud_public_key' );
		if ( ! is_string( $key ) || '' === $key ) {
			return null;
		}
		$raw = Base64Url::decode( $key );

		return is_string( $raw ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $raw ) ? $raw : null;
	}

	/**
	 * The pinned cloud key id, or null.
	 */
	public function cloud_key_id(): ?string {
		$id = $this->get( 'cloud_key_id' );

		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * The pinned cloud keys (R643): key id => raw public key, primary first, then the next key.
	 *
	 * @return array<string, string>
	 */
	public function cloud_keys(): array {
		$out = array();
		foreach ( array( $this->pins()['primary'], $this->pins()['next'] ) as $pin ) {
			if ( null === $pin ) {
				continue;
			}
			$raw = Base64Url::decode( $pin['public_key'] );
			if ( is_string( $raw ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $raw ) ) {
				$out[ $pin['key_id'] ] = $raw;
			}
		}

		return $out;
	}

	/**
	 * The pins as CloudKeys reads them.
	 *
	 * @return array{primary: array{key_id: string, public_key: string}|null, next: array{key_id: string, public_key: string}|null}
	 */
	public function pins(): array {
		return array(
			'primary' => CloudKeys::valid(
				array(
					'key_id'     => $this->get( 'cloud_key_id' ),
					'public_key' => $this->get( 'cloud_public_key' ),
				)
			),
			'next'    => CloudKeys::valid(
				array(
					'key_id'     => $this->get( 'cloud_next_key_id' ),
					'public_key' => $this->get( 'cloud_next_public_key' ),
				)
			),
		);
	}

	/**
	 * Move the pins after a verified answer (CloudKeys::after_answer()). Only a connected site.
	 *
	 * @param string $answer_key_id The key that signed the answer.
	 * @param mixed  $cloud_keys    The answer's `cloud_keys`.
	 */
	public function learn_cloud_keys( string $answer_key_id, $cloud_keys ): void {
		if ( null === $this->pins()['primary'] || ! is_array( $cloud_keys ) ) {
			return;
		}
		$after  = CloudKeys::after_answer( $this->pins(), $answer_key_id, $cloud_keys )['pins'];
		$next   = is_array( $after['next'] ?? null ) ? $after['next'] : null;
		$values = array(
			'cloud_key_id'          => (string) ( $after['primary']['key_id'] ?? '' ),
			'cloud_public_key'      => (string) ( $after['primary']['public_key'] ?? '' ),
			'cloud_next_key_id'     => null === $next ? null : $next['key_id'],
			'cloud_next_public_key' => null === $next ? null : $next['public_key'],
		);
		$now    = array(
			'cloud_key_id'          => $this->get( 'cloud_key_id' ),
			'cloud_public_key'      => $this->get( 'cloud_public_key' ),
			'cloud_next_key_id'     => $this->get( 'cloud_next_key_id' ),
			'cloud_next_public_key' => $this->get( 'cloud_next_public_key' ),
		);
		if ( '' !== $values['cloud_key_id'] && $values !== $now ) {
			$this->update( $values );
		}
	}

	/**
	 * Remember a connect in progress (R640): the new key, sealed, and the cloud key it trusts.
	 *
	 * @param KeyPair $keys      The new key.
	 * @param string  $cloud_key The cloud key from `/v1/health` (32 bytes).
	 */
	public function begin_pending( KeyPair $keys, string $cloud_key ): void {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			return;
		}
		$this->update(
			array(
				'pending' => array(
					'key_id'     => $keys->id(),
					'secret_key' => $box->encrypt( $keys->secret_key ),
					'cloud_key'  => Base64Url::encode( $cloud_key ),
					'expires'    => time() + self::PENDING_SECONDS,
				),
			)
		);
	}

	/**
	 * The connect in progress, or null (none, expired or unreadable).
	 *
	 * @return array{keys: KeyPair, cloud_key: string}|null
	 */
	public function pending(): ?array {
		$pending = $this->get( 'pending' );
		if ( ! is_array( $pending ) || (int) ( $pending['expires'] ?? 0 ) < time() ) {
			return null;
		}
		$box       = SecretBox::from_wordpress();
		$secret    = null === $box ? null : $box->decrypt( (string) ( $pending['secret_key'] ?? '' ) );
		$cloud_key = Base64Url::decode( (string) ( $pending['cloud_key'] ?? '' ) );
		if ( null === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) || ! is_string( $cloud_key ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $cloud_key ) ) {
			return null;
		}
		try {
			return array(
				'keys'      => KeyPair::from_secret_key( $secret ),
				'cloud_key' => $cloud_key,
			);
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Forget the connect in progress.
	 */
	public function end_pending(): void {
		if ( null !== $this->get( 'pending' ) ) {
			$this->update( array( 'pending' => null ) );
		}
	}

	/**
	 * The API address: `EORB_CLOUD_API_URL`, else (local and development sites only) the
	 * `eorb_cloud_dev_api_url` option, else `https://api.editorialorbit.com`, through
	 * `eorb_cloud_api_url`. A connected site keeps the address it connected to.
	 *
	 * @param bool $for_connect Ignore the stored address (a new connection).
	 */
	public function api_url( bool $for_connect = false ): string {
		$stored = $this->get( 'api_url' );
		if ( ! $for_connect && is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		$url = self::DEFAULT_API_URL;
		if ( defined( 'EORB_CLOUD_API_URL' ) && is_string( constant( 'EORB_CLOUD_API_URL' ) ) && '' !== constant( 'EORB_CLOUD_API_URL' ) ) {
			$url = (string) constant( 'EORB_CLOUD_API_URL' );
		} elseif ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			$dev = get_option( self::DEV_API_OPTION, '' );
			if ( is_string( $dev ) && '' !== $dev ) {
				$url = $dev;
			}
		}

		/**
		 * Filters the EditorialOrbit Cloud API address used for a new connection.
		 *
		 * @param string $url Address without a trailing slash.
		 */
		$filtered = apply_filters( 'eorb_cloud_api_url', $url );
		$url      = is_string( $filtered ) && '' !== $filtered ? $filtered : $url;

		return untrailingslashit( esc_url_raw( $url, array( 'http', 'https' ) ) );
	}

	/**
	 * The administrator's switches: every service on by default, opt-in ones (OPT_IN) off.
	 *
	 * @return array<string, bool>
	 */
	public function switches(): array {
		$stored = $this->get( 'switches' );
		$out    = array();
		foreach ( self::SERVICES as $service ) {
			$set             = is_array( $stored ) && array_key_exists( $service, $stored );
			$out[ $service ] = $set ? (bool) $stored[ $service ] : ! in_array( $service, self::OPT_IN, true );
		}

		return $out;
	}

	/**
	 * The last `GET /v1/site` (or connect) answer.
	 *
	 * @return Summary
	 */
	public function summary(): array {
		$summary = $this->get( 'summary' );

		return is_array( $summary ) ? $summary : array();
	}

	/**
	 * Whether the cloud serves this site: a plan that is active for it (a cloud check only).
	 */
	public function serving(): bool {
		$plan = $this->summary()['plan'] ?? null;

		return is_array( $plan ) && false !== ( $plan['active'] ?? true );
	}

	/**
	 * Whether a cloud service may be used now: connected, switched on here, and (from the last
	 * answer) in the plan and on at the cloud. Only cloud services call this (ADR-024).
	 *
	 * @param string $service One of SERVICES.
	 */
	public function service_enabled( string $service ): bool {
		if ( ! in_array( $service, self::SERVICES, true ) || ! $this->is_connected() || ! $this->switches()[ $service ] || ! $this->serving() ) {
			return false;
		}
		$services = $this->summary()['services'] ?? null;

		return ! is_array( $services ) || ! array_key_exists( $service, $services ) || (bool) $services[ $service ];
	}
}
