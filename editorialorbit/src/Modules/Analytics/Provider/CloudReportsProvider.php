<?php
/**
 * EditorialOrbit Cloud's Reports service (paid, ADR-024): the cloud pulls, stores and rolls up
 * the site's Google data; the plugin reads the rolled-up rows (cloud.md §10.8).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Provider;

use EditorialOrbit\Modules\Analytics\Google\GoogleError;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /v1/reports/rows?source&date&query&hosts[]` answers `{rows:[…QueryResult rows…],
 * quota_low}`. Without a cloud connection it can't sync; `402 eorb_cloud_no_plan` and
 * `403 eorb_cloud_service_off` mean the service isn't available (the site falls back to its own
 * Google connection when one is set up). No local feature reads the plan (ADR-024).
 */
class CloudReportsProvider implements MetricsProvider {

	/**
	 * `cloud`.
	 */
	public function key(): string {
		return 'cloud';
	}

	/**
	 * Whether a cloud transport is available.
	 *
	 * @param string $source Source.
	 */
	public function can_sync( string $source ): bool {
		if ( null === $this->transport() ) {
			return false;
		}

		/**
		 * Whether the cloud has a Google source to pull for this site (the Cloud module answers:
		 * Reports on, Google connected through the cloud, the property or site chosen; R681).
		 *
		 * @param bool   $can    Can sync.
		 * @param string $source `ga4` or `gsc`.
		 */
		return (bool) apply_filters( 'eorb_cloud_reports_can_sync', true, $source );
	}

	/**
	 * Fetch rolled-up rows from the cloud.
	 *
	 * @param string             $source    Source.
	 * @param string             $date      Day.
	 * @param string             $query     Query.
	 * @param array<int, string> $hostnames Hostnames.
	 * @throws GoogleError With the cloud's status, so the sync's retry rules apply unchanged.
	 */
	public function fetch( string $source, string $date, string $query, array $hostnames ): QueryResult {
		$transport = $this->transport();
		if ( null === $transport ) {
			throw new GoogleError( __( 'This site isn\'t connected to EditorialOrbit Cloud.', 'editorialorbit' ), 0, 'cloud_not_connected', true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		$params = array(
			'source' => $source,
			'date'   => $date,
			'query'  => $query,
			'hosts'  => $hostnames,
		);
		try {
			$body = $transport->get( '/v1/reports/rows', $params );
		} catch ( RuntimeException $error ) {
			$status = (int) $error->getCode();
			throw new GoogleError( $error->getMessage(), $status, 'cloud', in_array( $status, array( 401, 402, 403 ), true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}

		$rows = array();
		foreach ( (array) ( $body['rows'] ?? array() ) as $row ) {
			if ( is_array( $row ) && is_string( $row['url'] ?? null ) ) {
				$rows[] = $row;
			}
		}

		return new QueryResult( $rows, $params, array(), ! empty( $body['quota_low'] ) );
	}

	/**
	 * The cloud transport, when the site is connected.
	 */
	private function transport(): ?CloudTransport {
		/**
		 * The signed cloud client, once the site is connected to editorialorbit.com.
		 *
		 * @param CloudTransport|null $transport Transport.
		 */
		$transport = apply_filters( 'eorb_cloud_transport', null );

		return $transport instanceof CloudTransport ? $transport : null;
	}
}
