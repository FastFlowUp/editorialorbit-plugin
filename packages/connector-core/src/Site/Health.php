<?php
/**
 * The site's health report (connector-protocol.md §5, EO-HUB-005).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Site;

use EditorialOrbit\ConnectorCore\Host;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Receive\FieldMapper;
use EditorialOrbit\ConnectorCore\Version;

defined( 'ABSPATH' ) || exit;

/**
 * Signed `GET /connector/health` answers `report()` (schema `health.json`). Before pairing the
 * route answers only `{paired: false, reachable: true, protocol}`, with no versions. `outdated`
 * is true when this copy of connector-core is older than the `min_connector_core` the main site
 * sent (in the pairing answer or the `X-EO-Min-Connector-Core` header); the connector screen
 * then says "Update EditorialOrbit Connector to stay connected".
 */
final class Health {

	/**
	 * Protocol features this connector-core supports (instances.md §5): `env` signs
	 * `X-EO-Environment`; `master-moved` accepts `POST /connector/master-moved`.
	 *
	 * @var list<string>
	 */
	public const FEATURES = array( 'env', 'master-moved' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Host.
	 *
	 * @var Host
	 */
	private Host $host;

	/**
	 * Build the reporter.
	 *
	 * @param Settings $settings Settings.
	 * @param Host     $host     Host.
	 */
	public function __construct( Settings $settings, Host $host ) {
		$this->settings = $settings;
		$this->host     = $host;
	}

	/**
	 * The full report.
	 *
	 * @return array<string, mixed>
	 */
	public function report(): array {
		$pairing = $this->settings->pairing() ?? array();
		$min     = is_string( $pairing['min_connector_core'] ?? null ) ? $pairing['min_connector_core'] : null;

		return array(
			'paired'                 => true,
			'wp_version'             => (string) get_bloginfo( 'version' ),
			'php_version'            => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			'connector_core_version' => Version::VERSION,
			'plugin_version'         => $this->host->plugin_version,
			'protocol'               => self::protocol(),
			'plugin'                 => $this->host->plugin,
			'permalink_structure'    => (string) get_option( 'permalink_structure', '' ),
			'seo_plugin'             => FieldMapper::detect_seo_plugin(),
			'acf'                    => function_exists( 'update_field' ),
			'languages'              => array_values( array_unique( array_merge( array( 'en_US' ), get_available_languages() ) ) ),
			'locale'                 => get_locale(),
			'timezone'               => wp_timezone_string(),
			'reachable'              => true,
			'workflows_on'           => ( $this->host->workflows_on )(),
			'time'                   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'home_url'               => home_url( '/' ),
			'site_uuid'              => (string) ( $pairing['site_uuid'] ?? '' ),
			'outdated'               => $this->is_outdated(),
			'min_connector_core'     => $min,
			'environment'            => Identity::environment(),
			'install_id'             => self::install_id( (string) ( $pairing['site_uuid'] ?? '' ) ),
			'safe_mode'              => self::safe_mode(),
			'features'               => self::FEATURES,
		);
	}

	/**
	 * What an unpaired site says.
	 *
	 * @return array{paired: false, reachable: true, protocol: array{min: int, max: int}}
	 */
	public function minimal(): array {
		return array(
			'paired'    => false,
			'reachable' => true,
			'protocol'  => self::protocol(),
		);
	}

	/**
	 * Whether this connector-core is below the main site's minimum.
	 */
	public function is_outdated(): bool {
		$pairing = $this->settings->pairing();
		$min     = is_array( $pairing ) && is_string( $pairing['min_connector_core'] ?? null ) ? $pairing['min_connector_core'] : '';

		return '' !== $min && version_compare( Version::VERSION, $min, '<' );
	}

	/**
	 * This site's install ID: the full plugin's `eorb_instance.install_id`, else the
	 * Connector's site UUID (data-model.md `eorb_sites.install_id`).
	 *
	 * @param string $site_uuid The pairing's site UUID.
	 */
	private static function install_id( string $site_uuid ): string {
		$instance = get_option( 'eorb_instance' );

		return is_array( $instance ) && is_string( $instance['install_id'] ?? null ) && '' !== $instance['install_id'] ? $instance['install_id'] : $site_uuid;
	}

	/**
	 * Whether the full plugin on this site is in safe mode (EO-CORE-018).
	 */
	private static function safe_mode(): bool {
		$instance = get_option( 'eorb_instance' );

		return is_array( $instance ) && is_array( $instance['safe_mode'] ?? null ) && ! empty( $instance['safe_mode']['on'] );
	}

	/**
	 * Supported protocol range.
	 *
	 * @return array{min: int, max: int}
	 */
	private static function protocol(): array {
		return array(
			'min' => Version::PROTOCOL_MIN,
			'max' => Version::PROTOCOL_MAX,
		);
	}
}
