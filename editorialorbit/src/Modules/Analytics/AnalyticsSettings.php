<?php
/**
 * `eorb_settings_analytics`: the Google connection, sync options and losing-traffic thresholds
 * (settings-schema.md §10, EO-SET-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Core\Security\SecretUnavailable;

defined( 'ABSPATH' ) || exit;

/**
 * The editable keys are saved through `PUT /settings/analytics` (AnalyticsTab); the connection
 * keys (`auth_type`, the refresh token, the service-account key and the emails) are written
 * only by the connect and disconnect routes. Secrets are encrypted with Core's Crypto and never
 * returned by any route (ANA rule 3, TC-ANA-002b).
 */
class AnalyticsSettings {

	public const OPTION = 'eorb_settings_analytics';

	public const FREQUENCIES = array( 1, 2, 4, 8, 24 );

	/**
	 * Where the numbers come from: the site's own Google connection (free) or EditorialOrbit
	 * Cloud's Reports service (R482).
	 */
	public const PROVIDERS = array( 'google', 'cloud' );

	/**
	 * Losing-traffic defaults (analytics.md §11).
	 *
	 * @var array<string, int|bool|null>
	 */
	public const DECAY_DEFAULTS = array(
		'enabled'             => true,
		'drop_pct'            => 30,
		'min_clicks'          => 50,
		'min_click_drop'      => 20,
		'min_views'           => 200,
		'min_view_drop'       => 100,
		'window_days'         => 28,
		'min_age_days'        => 90,
		'seasonal_margin_pts' => 15,
		'template_id'         => null,
		'notify'              => true,
	);

	/**
	 * Build the settings.
	 *
	 * @param Crypto|null $crypto Encryption; Core's when null.
	 */
	public function __construct( private ?Crypto $crypto = null ) {}

	/**
	 * Every stored key with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Defaults of every key.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'provider'              => 'google',
			'auth_type'             => 'none',
			'oauth_client_id'       => '',
			'oauth_client_secret'   => '',
			'oauth_refresh_token'   => '',
			'oauth_account_email'   => '',
			'service_account_json'  => '',
			'service_account_email' => '',
			'ga4_property'          => '',
			'gsc_site'              => '',
			'frequency'             => 4,
			'refetch_days_ga4'      => 3,
			'refetch_days_gsc'      => 5,
			'backfill_days'         => 90,
			'archive_enabled'       => false,
			'hostnames'             => array(),
			'events'                => array(),
			'compare_default'       => 'previous',
			'gsc_queries_per_post'  => 25,
			'decay'                 => self::DECAY_DEFAULTS,
		);
	}

	/**
	 * One key.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Write keys the routes own (connection state), keeping the rest.
	 *
	 * @param array<string, mixed> $values Key => value.
	 */
	public function put( array $values ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		update_option( self::OPTION, array_merge( $stored, $values ), false );
	}

	/**
	 * The provider key: `google` or `cloud`.
	 */
	public function provider(): string {
		$provider = $this->get( 'provider' );

		return is_string( $provider ) && in_array( $provider, self::PROVIDERS, true ) ? $provider : 'google';
	}

	/**
	 * `oauth`, `service_account` or `none`. A key file in wp-config counts as a service account.
	 */
	public function auth_type(): string {
		if ( null !== $this->service_account_file() ) {
			return 'service_account';
		}
		$type = $this->get( 'auth_type' );

		return is_string( $type ) && in_array( $type, array( 'oauth', 'service_account' ), true ) ? $type : 'none';
	}

	/**
	 * Whether Google credentials are stored (or set in wp-config).
	 */
	public function is_connected(): bool {
		if ( 'service_account' === $this->auth_type() ) {
			return '' !== $this->service_account_json();
		}
		if ( 'oauth' === $this->auth_type() ) {
			return '' !== $this->secret( 'oauth_refresh_token' );
		}

		return false;
	}

	/**
	 * Whether a sync can run: connected (or on the Cloud provider) and at least one property chosen.
	 */
	public function is_configured(): bool {
		if ( 'cloud' === $this->provider() ) {
			return true;
		}

		return $this->is_connected() && ( '' !== $this->ga4_property() || '' !== $this->gsc_site() );
	}

	/**
	 * `properties/123` or empty.
	 */
	public function ga4_property(): string {
		return is_string( $this->get( 'ga4_property' ) ) ? (string) $this->get( 'ga4_property' ) : '';
	}

	/**
	 * `sc-domain:…`, `https://…/` or empty.
	 */
	public function gsc_site(): string {
		return is_string( $this->get( 'gsc_site' ) ) ? (string) $this->get( 'gsc_site' ) : '';
	}

	/**
	 * An int key within bounds.
	 *
	 * @param string $key     Key.
	 * @param int    $min     Lowest.
	 * @param int    $max     Highest.
	 */
	public function int( string $key, int $min, int $max ): int {
		$value = $this->get( $key );
		$value = is_numeric( $value ) ? (int) $value : (int) ( self::defaults()[ $key ] ?? $min );

		return max( $min, min( $max, $value ) );
	}

	/**
	 * Syncs a day (1, 2, 4, 8 or 24).
	 */
	public function frequency(): int {
		$value = (int) $this->get( 'frequency' );

		return in_array( $value, self::FREQUENCIES, true ) ? $value : 4;
	}

	/**
	 * Hostnames GA4 rows are matched on: the setting, or this site's host (with and without
	 * `www.`) plus the hosts of connected sites in the same property (filter `eorb_analytics_hostnames`).
	 *
	 * @return list<string>
	 */
	public function hostnames(): array {
		$list = $this->get( 'hostnames' );
		$list = is_array( $list ) ? array_values( array_filter( array_map( static fn( $host ): string => strtolower( trim( (string) $host ) ), $list ) ) ) : array();
		if ( array() === $list ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			if ( '' !== $host ) {
				$list[] = strtolower( $host );
				$list[] = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
			}
		}

		/**
		 * Filters the hostnames whose GA4 and Search Console rows belong to this site.
		 *
		 * @param array<int, string> $hosts Hostnames.
		 */
		$filtered = apply_filters( 'eorb_analytics_hostnames', $list );

		return array_values( array_unique( array_map( 'strval', (array) $filtered ) ) );
	}

	/**
	 * Losing-traffic settings with defaults, through `eorb_decay_thresholds`.
	 *
	 * @return array{enabled: bool, drop_pct: int, min_clicks: int, min_click_drop: int, min_views: int, min_view_drop: int, window_days: int, min_age_days: int, seasonal_margin_pts: int, template_id: int|null, notify: bool}
	 */
	public function decay(): array {
		$stored = $this->get( 'decay' );
		$merged = array_merge( self::DECAY_DEFAULTS, is_array( $stored ) ? $stored : array() );

		/**
		 * Filters the losing-traffic thresholds (analytics.md §11.3).
		 *
		 * @param array<string, mixed> $decay Settings.
		 */
		$filtered = apply_filters( 'eorb_decay_thresholds', $merged );
		$merged   = array_merge( self::DECAY_DEFAULTS, (array) $filtered );

		return array(
			'enabled'             => (bool) $merged['enabled'],
			'drop_pct'            => (int) $merged['drop_pct'],
			'min_clicks'          => (int) $merged['min_clicks'],
			'min_click_drop'      => (int) $merged['min_click_drop'],
			'min_views'           => (int) $merged['min_views'],
			'min_view_drop'       => (int) $merged['min_view_drop'],
			'window_days'         => (int) $merged['window_days'],
			'min_age_days'        => (int) $merged['min_age_days'],
			'seasonal_margin_pts' => (int) $merged['seasonal_margin_pts'],
			'template_id'         => null === $merged['template_id'] ? null : (int) $merged['template_id'],
			'notify'              => (bool) $merged['notify'],
		);
	}

	/**
	 * Event labels and hidden flags (EO-ANA-014): event name => `{label, hidden}`.
	 *
	 * @return array<string, array{label: string, hidden: bool}>
	 */
	public function events(): array {
		$events = $this->get( 'events' );
		$out    = array();
		if ( ! is_array( $events ) ) {
			return $out;
		}
		foreach ( $events as $name => $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$out[ (string) $name ] = array(
				'label'  => is_string( $event['label'] ?? null ) ? $event['label'] : '',
				'hidden' => ! empty( $event['hidden'] ),
			);
		}

		return $out;
	}

	/**
	 * The OAuth client ID: wp-config constant, then the setting.
	 */
	public function oauth_client_id(): string {
		if ( defined( 'EORB_GOOGLE_CLIENT_ID' ) && is_string( constant( 'EORB_GOOGLE_CLIENT_ID' ) ) ) {
			return (string) constant( 'EORB_GOOGLE_CLIENT_ID' );
		}

		return is_string( $this->get( 'oauth_client_id' ) ) ? (string) $this->get( 'oauth_client_id' ) : '';
	}

	/**
	 * The OAuth client secret: wp-config constant, then the decrypted setting.
	 */
	public function oauth_client_secret(): string {
		if ( defined( 'EORB_GOOGLE_CLIENT_SECRET' ) && is_string( constant( 'EORB_GOOGLE_CLIENT_SECRET' ) ) ) {
			return (string) constant( 'EORB_GOOGLE_CLIENT_SECRET' );
		}

		return $this->secret( 'oauth_client_secret' );
	}

	/**
	 * The service-account key JSON: the file named in wp-config, then the decrypted setting.
	 */
	public function service_account_json(): string {
		$file = $this->service_account_file();
		if ( null !== $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local key file named in wp-config.
			$json = file_get_contents( $file );

			return false === $json ? '' : $json;
		}

		return $this->secret( 'service_account_json' );
	}

	/**
	 * The key file path from `EORB_GOOGLE_SERVICE_ACCOUNT_FILE`, when readable.
	 */
	public function service_account_file(): ?string {
		if ( ! defined( 'EORB_GOOGLE_SERVICE_ACCOUNT_FILE' ) ) {
			return null;
		}
		$file = constant( 'EORB_GOOGLE_SERVICE_ACCOUNT_FILE' );

		return is_string( $file ) && '' !== $file && is_readable( $file ) ? $file : null;
	}

	/**
	 * Decrypt a stored secret ('' when missing or unreadable).
	 *
	 * @param string $key Key.
	 */
	public function secret( string $key ): string {
		$stored = $this->get( $key );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		if ( ! Crypto::is_encrypted( $stored ) ) {
			return $stored;
		}
		try {
			return $this->crypto()->decrypt( $stored );
		} catch ( SecretUnavailable $error ) {
			unset( $error );
			return '';
		}
	}

	/**
	 * Encrypt a secret for storing.
	 *
	 * @param string $plain Plain text.
	 * @throws SecretUnavailable When there is no usable key.
	 */
	public function encrypt( string $plain ): string {
		return $this->crypto()->encrypt( $plain );
	}

	/**
	 * Whether secrets can be stored on this site (unique salts or `EORB_ENCRYPTION_KEY`).
	 */
	public function can_encrypt(): bool {
		return $this->crypto()->can_encrypt();
	}

	/**
	 * Forget the credentials (Disconnect). Metrics and other settings stay.
	 */
	public function forget_credentials(): void {
		$this->put(
			array(
				'auth_type'             => 'none',
				'oauth_refresh_token'   => '',
				'oauth_account_email'   => '',
				'service_account_json'  => '',
				'service_account_email' => '',
			)
		);
	}

	/**
	 * Core's encryption.
	 */
	private function crypto(): Crypto {
		if ( null === $this->crypto ) {
			$this->crypto = new Crypto();
		}

		return $this->crypto;
	}
}
