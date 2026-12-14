<?php
/**
 * Reports through EditorialOrbit Cloud on the site (M8-T20, EO-CLD-029; cloud.md §10.8, R681).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The administrator connects Google through the cloud (the cloud's own OAuth client; the token
 * stays sealed at the cloud), chooses the GA4 property and Search Console site, and the
 * Analytics sync reads the cloud's rolled-up rows when its provider is `cloud`
 * (CloudReportsTransport). The last answer is kept in `eorb_cloud_reports` so the sync knows
 * which sources it can ask for without a request.
 *
 * Only this cloud feature asks CloudSettings::service_enabled( 'reports' ) (ADR-024).
 */
class CloudReports {

	/**
	 * The last `GET /v1/reports/google` answer and when (not autoloaded).
	 */
	public const OPTION = 'eorb_cloud_reports';

	/**
	 * Build it.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * Whether the Reports service may be used now.
	 */
	public function enabled(): bool {
		return $this->client->settings()->service_enabled( 'reports' );
	}

	/**
	 * The cached connection: `{connected, status, google_email, ga4_property, gsc_site, last_good_date, …}`.
	 *
	 * @return array<string, mixed>
	 */
	public function cached(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) && is_array( $stored['google'] ?? null ) ? $stored['google'] : array();
	}

	/**
	 * Whether the sync can ask the cloud for a source (`eorb_cloud_reports_can_sync`).
	 *
	 * @param string $source `ga4` or `gsc`.
	 */
	public function can_sync( string $source ): bool {
		if ( ! $this->enabled() ) {
			return false;
		}
		$google = $this->cached();
		if ( empty( $google['connected'] ) ) {
			return false;
		}

		return 'ga4' === $source ? ! empty( $google['ga4_property'] ) : ! empty( $google['gsc_site'] );
	}

	/**
	 * The connection from the cloud (with the properties and sites to choose from).
	 *
	 * @param bool $choices Also list what the Google account can read.
	 * @return array<string, mixed>|WP_Error
	 */
	public function status( bool $choices = false ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		$result = $this->client->request( 'GET', '/v1/reports/google', null, $choices ? array( 'choices' => '1' ) : array() );

		return $this->remember( $result );
	}

	/**
	 * Choose the GA4 property and Search Console site.
	 *
	 * @param array<string, string|null> $choice `ga4_property`, `gsc_site`.
	 * @return array<string, mixed>|WP_Error
	 */
	public function choose( array $choice ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		$body = array_intersect_key( $choice, array_flip( array( 'ga4_property', 'gsc_site' ) ) );

		return $this->remember( $this->client->request( 'PUT', '/v1/reports/google', $body ) );
	}

	/**
	 * A one-time address that sends this browser through Google's consent and back.
	 *
	 * @param string $return_url Where to come back (this site).
	 * @return string|WP_Error
	 */
	public function connect_url( string $return_url ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		$result = $this->client->request( 'POST', '/v1/reports/google/connect', array( 'return_url' => $return_url ) );
		if ( ! $result->ok() ) {
			return $result->to_wp_error() ?? new WP_Error( 'eorb_cloud_unreachable', __( 'Couldn’t reach EditorialOrbit Cloud.', 'editorialorbit' ) );
		}
		$url = $result->body()['url'] ?? '';

		return is_string( $url ) && str_starts_with( $url, $this->client->settings()->api_url() . '/' ) ? $url : new WP_Error( 'eorb_cloud_bad_answer', __( 'EditorialOrbit Cloud gave an address this site doesn’t trust.', 'editorialorbit' ) );
	}

	/**
	 * Disconnect Google from the cloud (the cloud revokes the grant at once).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function disconnect() {
		if ( ! $this->enabled() ) {
			return $this->off();
		}

		return $this->remember( $this->client->request( 'DELETE', '/v1/reports/google' ) );
	}

	/**
	 * Keep a good answer; turn a refusal into an error.
	 *
	 * @param CloudResult $result Result.
	 * @return array<string, mixed>|WP_Error
	 */
	private function remember( CloudResult $result ) {
		if ( ! $result->ok() ) {
			return $result->to_wp_error() ?? new WP_Error( 'eorb_cloud_unreachable', __( 'Couldn’t reach EditorialOrbit Cloud.', 'editorialorbit' ) );
		}
		$body   = $result->body();
		$google = is_array( $body['google'] ?? null ) ? self::clean( $body['google'] ) : array();
		update_option(
			self::OPTION,
			array(
				'google'     => $google,
				'fetched_at' => time(),
			),
			false
		);
		$out = array(
			'google'    => $google,
			'available' => (bool) ( $body['available'] ?? true ),
		);
		if ( is_array( $body['choices'] ?? null ) ) {
			$out['choices'] = array(
				'properties' => array_values( array_filter( array_map( array( self::class, 'choice' ), (array) ( $body['choices']['properties'] ?? array() ) ) ) ),
				'sites'      => array_values( array_filter( array_map( array( self::class, 'choice' ), (array) ( $body['choices']['sites'] ?? array() ) ) ) ),
			);
		}

		return $out;
	}

	/**
	 * The connection fields the screen and the sync use, as plain values.
	 *
	 * @param array<mixed> $google Answer.
	 * @return array<string, mixed>
	 */
	private static function clean( array $google ): array {
		$text = static fn( $value ): ?string => is_string( $value ) && '' !== $value ? sanitize_text_field( $value ) : null;

		return array(
			'connected'      => (bool) ( $google['connected'] ?? false ),
			'status'         => $text( $google['status'] ?? null ) ?? 'not_connected',
			'google_email'   => $text( $google['google_email'] ?? null ),
			'ga4_property'   => $text( $google['ga4_property'] ?? null ),
			'gsc_site'       => $text( $google['gsc_site'] ?? null ),
			'last_good_date' => is_string( $google['last_good_date'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $google['last_good_date'] ) ? $google['last_good_date'] : null,
			'failures'       => (int) ( $google['failures'] ?? 0 ),
			'last_error'     => $text( $google['last_error'] ?? null ),
		);
	}

	/**
	 * One property or site to choose.
	 *
	 * @param mixed $item Item.
	 * @return array<string, string>|null
	 */
	private static function choice( $item ): ?array {
		if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) ) {
			return null;
		}

		return array(
			'id'      => sanitize_text_field( $item['id'] ),
			'name'    => sanitize_text_field( (string) ( $item['name'] ?? $item['id'] ) ),
			'account' => sanitize_text_field( (string) ( $item['account'] ?? '' ) ),
		);
	}

	/**
	 * The service isn't available for this site.
	 */
	private function off(): WP_Error {
		return new WP_Error( 'eorb_cloud_service_off', __( 'Reports through EditorialOrbit Cloud aren’t on for this site. Connect it to EditorialOrbit Cloud with a plan and turn Reports on.', 'editorialorbit' ), array( 'status' => 409 ) );
	}
}
