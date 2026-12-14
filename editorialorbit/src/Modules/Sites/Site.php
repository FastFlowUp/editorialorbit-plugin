<?php
/**
 * One row of `eorb_sites`.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * A connected site, or the main site itself (`is_local`). `status`: `pending` (code issued),
 * `paired`, `offline`, `outdated`, `expired`, `revoked`, `removed`.
 *
 * @phpstan-type SiteSettingsShape array{default_status: string, timezone: string, media_mode: string, canonical: string, tags: string, default_category: int, default_author: int, sync_fields: bool, images: array{featured_size: string|null, share_size: string|null}}
 */
final class Site {

	public const STATUS_PENDING  = 'pending';
	public const STATUS_PAIRED   = 'paired';
	public const STATUS_OFFLINE  = 'offline';
	public const STATUS_OUTDATED = 'outdated';
	public const STATUS_EXPIRED  = 'expired';
	public const STATUS_REVOKED  = 'revoked';
	public const STATUS_REMOVED  = 'removed';

	/**
	 * Statuses with a working pairing (a key the main site trusts).
	 */
	public const CONNECTED = array( self::STATUS_PAIRED, self::STATUS_OFFLINE, self::STATUS_OUTDATED );

	public const ENVIRONMENTS = array( 'production', 'staging' );

	/**
	 * How tags are sent (SCR-HUB-03): copy and create, copy existing only, or none.
	 */
	public const TAG_MODES = array( 'create', 'existing', 'none' );

	/**
	 * Build a site.
	 *
	 * @param int                  $id                   ID.
	 * @param string               $url                  Address.
	 * @param string               $name                 Display name.
	 * @param string               $environment          `production` or `staging`.
	 * @param bool                 $is_local             The main site's own row.
	 * @param string|null          $icon_url             Site icon.
	 * @param string|null          $api_url              REST root.
	 * @param string|null          $site_uuid            UUID from pairing.
	 * @param string|null          $key_id               Key ID.
	 * @param string|null          $public_key           Public key, base64url.
	 * @param string               $connector_version    Plugin version.
	 * @param int                  $protocol_version     Protocol.
	 * @param string               $status               Status.
	 * @param string|null          $seo_plugin           `yoast`, `rank_math` or null.
	 * @param array<string, mixed> $capabilities         What pairing and health reported.
	 * @param array<string, mixed> $settings             Mapping defaults.
	 * @param array<string, mixed> $health               Last health answer.
	 * @param string|null          $last_seen_at         Last answer.
	 * @param string|null          $last_sync_at         Last push.
	 * @param string|null          $paired_at            Paired.
	 * @param string|null          $revoked_at           Revoked.
	 * @param string|null          $locale               Site locale.
	 * @param string|null          $environment_reported Site's own environment type.
	 * @param string|null          $install_id           Site's install ID.
	 * @param string               $created_at           Created.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $url,
		public readonly string $name,
		public readonly string $environment,
		public readonly bool $is_local,
		public readonly ?string $icon_url,
		public readonly ?string $api_url,
		public readonly ?string $site_uuid,
		public readonly ?string $key_id,
		public readonly ?string $public_key,
		public readonly string $connector_version,
		public readonly int $protocol_version,
		public readonly string $status,
		public readonly ?string $seo_plugin,
		public readonly array $capabilities,
		public readonly array $settings,
		public readonly array $health,
		public readonly ?string $last_seen_at,
		public readonly ?string $last_sync_at,
		public readonly ?string $paired_at,
		public readonly ?string $revoked_at,
		public readonly ?string $locale,
		public readonly ?string $environment_reported,
		public readonly ?string $install_id,
		public readonly string $created_at
	) {
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
		$json = static function ( string $key ) use ( $row ): array {
			$value = Json::decode_or( isset( $row[ $key ] ) && is_string( $row[ $key ] ) ? $row[ $key ] : null, array() );
			return is_array( $value ) ? $value : array();
		};

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['url'] ?? '' ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $str( 'environment' ) ?? 'production' ),
			1 === (int) ( $row['is_local'] ?? 0 ),
			$str( 'icon_url' ),
			$str( 'api_url' ),
			$str( 'site_uuid' ),
			$str( 'key_id' ),
			$str( 'public_key' ),
			(string) ( $row['connector_version'] ?? '' ),
			(int) ( $row['protocol_version'] ?? 1 ),
			(string) ( $str( 'status' ) ?? self::STATUS_PENDING ),
			$str( 'seo_plugin' ),
			$json( 'capabilities' ),
			$json( 'settings' ),
			$json( 'health' ),
			$str( 'last_seen_at' ),
			$str( 'last_sync_at' ),
			$str( 'paired_at' ),
			$str( 'revoked_at' ),
			$str( 'locale' ),
			$str( 'environment_reported' ),
			$str( 'install_id' ),
			(string) ( $row['created_at'] ?? '' )
		);
	}

	/**
	 * Whether the main site holds a working key for this site.
	 */
	public function is_connected(): bool {
		return ! $this->is_local && null !== $this->key_id && null !== $this->public_key && null !== $this->api_url && in_array( $this->status, self::CONNECTED, true );
	}

	/**
	 * The raw public key, or null.
	 */
	public function public_key_raw(): ?string {
		return null === $this->public_key ? null : Base64Url::decode( $this->public_key );
	}

	/**
	 * What MasterClient needs, or null when not connected.
	 *
	 * @return array{api: string, public_key: string, url: string, site_uuid: string|null, features: list<string>|null}|null
	 */
	public function ref(): ?array {
		$key = $this->public_key_raw();
		if ( null === $key || null === $this->api_url ) {
			return null;
		}

		return array(
			'api'        => $this->api_url,
			'public_key' => $key,
			'url'        => $this->url,
			'site_uuid'  => $this->site_uuid,
			// Null until a health check said what the site supports (no identity headers yet).
			'features'   => isset( $this->health['checked_at'] ) ? array_values( array_filter( is_array( $this->health['features'] ?? null ) ? $this->health['features'] : array(), 'is_string' ) ) : null,
		);
	}

	/**
	 * The host shown in the UI (`blog.lumen.com`).
	 */
	public function host(): string {
		$host = (string) wp_parse_url( $this->url, PHP_URL_HOST );
		$port = wp_parse_url( $this->url, PHP_URL_PORT );

		return '' === $host ? $this->url : $host . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * The name shown in the UI: the display name, else the host.
	 */
	public function label(): string {
		return '' !== trim( $this->name ) ? $this->name : $this->host();
	}

	/**
	 * Mapping defaults merged over the site-wide defaults (EO-HUB-009).
	 *
	 * @param array{default_status: string, media_mode: string, canonical: string} $defaults Site-wide defaults.
	 * @return SiteSettingsShape
	 */
	public function effective_settings( array $defaults ): array {
		$own = $this->settings;

		return array(
			'default_status'   => SitesSettings::pick( $own['default_status'] ?? null, SitesSettings::STATUSES, $defaults['default_status'] ),
			'timezone'         => is_string( $own['timezone'] ?? null ) ? $own['timezone'] : (string) ( $this->health['timezone'] ?? '' ),
			'media_mode'       => SitesSettings::pick( $own['media_mode'] ?? null, SitesSettings::MEDIA_MODES, $defaults['media_mode'] ),
			'canonical'        => SitesSettings::pick( $own['canonical'] ?? null, SitesSettings::CANONICALS, $defaults['canonical'] ),
			'tags'             => SitesSettings::pick( $own['tags'] ?? null, self::TAG_MODES, 'create' ),
			'default_category' => max( 0, (int) ( $own['default_category'] ?? 0 ) ),
			'default_author'   => max( 0, (int) ( $own['default_author'] ?? 0 ) ),
			'sync_fields'      => false !== ( $own['sync_fields'] ?? true ),
			// Image sizes for this site (EO-IMG-016): a main-site size slug, or null for its own.
			'images'           => array(
				'featured_size' => self::size_slug( $own['images']['featured_size'] ?? null ),
				'share_size'    => self::size_slug( $own['images']['share_size'] ?? null ),
			),
		);
	}

	/**
	 * A stored image size slug, or null.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function size_slug( $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9-]{2,40}$/', $value ) ? $value : null;
	}

	/**
	 * Flags shown on the Sites screen: `offline`, `outdated`, `expired` (EO-HUB-008).
	 *
	 * @return list<string>
	 */
	public function flags(): array {
		$flags = array();
		if ( self::STATUS_OFFLINE === $this->status ) {
			$flags[] = 'offline';
		}
		if ( self::STATUS_OUTDATED === $this->status || true === ( $this->health['outdated'] ?? false ) ) {
			$flags[] = 'outdated';
		}
		if ( in_array( $this->status, array( self::STATUS_EXPIRED, self::STATUS_REVOKED ), true ) ) {
			$flags[] = 'expired';
		}

		return $flags;
	}

	/**
	 * The environment that decides the staging rule: the site's own report wins over the Add
	 * site choice (EO-HUB-019, TC-HUB-019j).
	 */
	public function effective_environment(): string {
		$reported = (string) $this->environment_reported;
		if ( in_array( $reported, array( 'production', 'staging', 'development', 'local' ), true ) ) {
			return $reported;
		}

		return $this->environment;
	}

	/**
	 * Host and port of an address, without scheme or a leading `www.` (`blog.lumen.com:8443`).
	 *
	 * @param string $url Address.
	 */
	public static function host_key( string $url ): string {
		return explode( '/', \EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity::normalise( $url ) )[0];
	}

	/**
	 * Whether this is a local test address that doesn't count against the plan (R47c).
	 *
	 * @param string $url Address.
	 */
	public static function is_local_address( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return 'localhost' === $host || '127.0.0.1' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.test' ) || str_ends_with( $host, '.localhost' );
	}
}
