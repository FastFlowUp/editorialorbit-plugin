<?php
/**
 * The site's own Google connection (free): GA4 `runReport` and Search Console queries.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Provider;

use EditorialOrbit\Modules\Analytics\AiReferrers;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\Google\Ga4Client;
use EditorialOrbit\Modules\Analytics\Google\GoogleError;
use EditorialOrbit\Modules\Analytics\Google\SearchConsoleClient;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the request bodies of analytics.md §4, §4.1, §5 and §12 and turns Google's rows into
 * QueryResult rows. Requests pass through `eorb_ga4_report_request`, `eorb_ga4_dimension_queries`
 * and `eorb_gsc_query_request`.
 */
class GoogleProvider implements MetricsProvider {

	/**
	 * Quota tokens below which a run stops early (analytics.md §4).
	 */
	public const QUOTA_FLOOR = 1000;

	/**
	 * Build the provider.
	 *
	 * @param AnalyticsSettings   $settings Settings.
	 * @param Ga4Client           $ga4      GA4.
	 * @param SearchConsoleClient $gsc      Search Console.
	 * @param AiReferrers         $ai       AI assistant sources.
	 */
	public function __construct( private AnalyticsSettings $settings, private Ga4Client $ga4, private SearchConsoleClient $gsc, private AiReferrers $ai ) {}

	/**
	 * `google`.
	 */
	public function key(): string {
		return 'google';
	}

	/**
	 * Connected and the source's property chosen.
	 *
	 * @param string $source Source.
	 */
	public function can_sync( string $source ): bool {
		if ( ! $this->settings->is_connected() ) {
			return false;
		}

		return 'ga4' === $source ? '' !== $this->settings->ga4_property() : '' !== $this->settings->gsc_site();
	}

	/**
	 * GA4 dimension queries after the base query (analytics.md §4.1, §12).
	 *
	 * @return array<string, array<string, mixed>> Query key => request parts.
	 */
	public function ga4_dimension_queries(): array {
		$queries = array(
			'channel'          => array(
				'dimension' => 'sessionDefaultChannelGroup',
				'metrics'   => array( 'screenPageViews', 'totalUsers', 'userEngagementDuration', 'keyEvents', 'sessions', 'engagedSessions' ),
			),
			'new_vs_returning' => array(
				'dimension' => 'newVsReturning',
				'metrics'   => array( 'screenPageViews', 'totalUsers', 'userEngagementDuration', 'engagedSessions', 'sessions' ),
			),
			'scroll'           => array(
				'dimension'    => 'eventName',
				'metrics'      => array( 'eventCount' ),
				'event_filter' => 'scroll',
			),
			'event'            => array(
				'dimension'  => 'eventName',
				'metrics'    => array( 'keyEvents' ),
				'key_events' => true,
			),
			'ai_source'        => array(
				'dimension' => 'sessionSource',
				'metrics'   => array( 'sessions', 'engagedSessions', 'screenPageViews', 'keyEvents' ),
				'ai'        => true,
			),
		);

		/**
		 * Filters the GA4 dimension queries the sync runs after the base query.
		 *
		 * @param array<string, array<string, mixed>> $queries Query key => request parts.
		 */
		$filtered = apply_filters( 'eorb_ga4_dimension_queries', $queries );

		return (array) $filtered;
	}

	/**
	 * Fetch one query.
	 *
	 * @param string             $source    Source.
	 * @param string             $date      Day.
	 * @param string             $query     Query.
	 * @param array<int, string> $hostnames Hostnames.
	 * @throws GoogleError On failure.
	 */
	public function fetch( string $source, string $date, string $query, array $hostnames ): QueryResult {
		return 'ga4' === $source ? $this->fetch_ga4( $date, $query, $hostnames ) : $this->fetch_gsc( $date, $query );
	}

	/**
	 * GA4.
	 *
	 * @param string             $date      Day.
	 * @param string             $query     Query.
	 * @param array<int, string> $hostnames Hostnames.
	 * @throws GoogleError On failure.
	 */
	private function fetch_ga4( string $date, string $query, array $hostnames ): QueryResult {
		$host_filter = array(
			'filter' => array(
				'fieldName'    => 'hostName',
				'inListFilter' => array( 'values' => array_values( $hostnames ) ),
			),
		);
		$request     = array(
			'dateRanges'          => array(
				array(
					'startDate' => $date,
					'endDate'   => $date,
				),
			),
			'dimensions'          => array( array( 'name' => 'hostName' ), array( 'name' => 'pagePath' ) ),
			'dimensionFilter'     => $host_filter,
			'limit'               => 25000,
			'keepEmptyRows'       => false,
			'returnPropertyQuota' => true,
		);

		$spec = null;
		if ( 'base' === $query ) {
			$metrics = array( 'screenPageViews', 'totalUsers', 'userEngagementDuration', 'keyEvents', 'sessions', 'engagedSessions' );
			/**
			 * Filters the GA4 base `runReport` request.
			 *
			 * @param array<string, mixed> $request Body.
			 * @param string               $date    Day.
			 */
			$request['metrics'] = array_map( static fn( string $name ): array => array( 'name' => $name ), $metrics );
			$filtered           = apply_filters( 'eorb_ga4_report_request', $request, $date );
			$request            = is_array( $filtered ) ? $filtered : $request;
		} else {
			$spec = $this->ga4_dimension_queries()[ $query ] ?? null;
			if ( ! is_array( $spec ) ) {
				return new QueryResult( array() );
			}
			$request['dimensions'][] = array( 'name' => (string) $spec['dimension'] );
			$request['metrics']      = array_map( static fn( $name ): array => array( 'name' => (string) $name ), (array) $spec['metrics'] );
			if ( isset( $spec['event_filter'] ) ) {
				$request['dimensionFilter'] = array(
					'andGroup' => array(
						'expressions' => array(
							$host_filter,
							array(
								'filter' => array(
									'fieldName'    => 'eventName',
									'stringFilter' => array( 'value' => (string) $spec['event_filter'] ),
								),
							),
						),
					),
				);
			}
			if ( ! empty( $spec['key_events'] ) ) {
				$request['metricFilter'] = array(
					'filter' => array(
						'fieldName'     => 'keyEvents',
						'numericFilter' => array(
							'operation' => 'GREATER_THAN',
							'value'     => array( 'doubleValue' => 0 ),
						),
					),
				);
			}
			if ( ! empty( $spec['ai'] ) ) {
				$request['dimensionFilter'] = array(
					'andGroup' => array(
						'expressions' => array(
							$host_filter,
							array(
								'orGroup' => array(
									'expressions' => array(
										array(
											'filter' => array(
												'fieldName' => 'sessionSource',
												'inListFilter' => array( 'values' => array_keys( $this->ai->hosts() ) ),
											),
										),
										array(
											'filter' => array(
												'fieldName' => 'sessionSource',
												'stringFilter' => array(
													'matchType' => 'PARTIAL_REGEXP',
													'value'     => '(gpt|ai|llm)',
												),
											),
										),
									),
								),
							),
						),
					),
				);
			}
		}

		$pages     = $this->ga4->run_report( $this->settings->ga4_property(), $request );
		$rows      = array();
		$quota_low = false;
		foreach ( $pages as $page ) {
			$headers = array_map( static fn( $h ): string => is_array( $h ) ? (string) ( $h['name'] ?? '' ) : '', (array) ( $page['metricHeaders'] ?? array() ) );
			foreach ( (array) ( $page['rows'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$dims   = array_map( static fn( $d ): string => is_array( $d ) ? (string) ( $d['value'] ?? '' ) : '', (array) ( $row['dimensionValues'] ?? array() ) );
				$values = array();
				foreach ( (array) ( $row['metricValues'] ?? array() ) as $i => $metric ) {
					$values[ $headers[ $i ] ?? '' ] = is_array( $metric ) ? (float) ( $metric['value'] ?? 0 ) : 0.0;
				}
				$out = array(
					'url'                => 'https://' . strtolower( $dims[0] ?? '' ) . ( $dims[1] ?? '/' ),
					'pageviews'          => (int) ( $values['screenPageViews'] ?? $values['eventCount'] ?? 0 ),
					'users'              => (int) ( $values['totalUsers'] ?? 0 ),
					'engagement_seconds' => (int) round( $values['userEngagementDuration'] ?? 0 ),
					'key_events'         => (float) ( $values['keyEvents'] ?? 0 ),
					'sessions'           => (int) ( $values['sessions'] ?? 0 ),
					'engaged_sessions'   => (int) ( $values['engagedSessions'] ?? 0 ),
				);
				if ( null !== $spec ) {
					$value = (string) ( $dims[2] ?? '' );
					if ( ! empty( $spec['ai'] ) ) {
						$key = $this->ai->classify( $value );
						if ( null === $key ) {
							continue; // (direct), search engines and other sources are never AI (ANA rule 11).
						}
						$value = AiReferrers::OTHER === $key ? AiReferrers::OTHER . '|' . strtolower( $value ) : $key;
					} elseif ( isset( $spec['event_filter'] ) ) {
						$value = '90';
					}
					$out['value'] = $value;
				}
				$rows[] = $out;
			}
			$remaining = $page['propertyQuota']['tokensPerDay']['remaining'] ?? null;
			if ( is_numeric( $remaining ) && (int) $remaining < self::QUOTA_FLOOR ) {
				$quota_low = true;
			}
		}

		return new QueryResult( $rows, $request, $pages, $quota_low );
	}

	/**
	 * Search Console.
	 *
	 * @param string $date  Day.
	 * @param string $query Query.
	 * @throws GoogleError On failure.
	 */
	private function fetch_gsc( string $date, string $query ): QueryResult {
		$request = array(
			'startDate'       => $date,
			'endDate'         => $date,
			'dimensions'      => 'query' === $query ? array( 'page', 'query' ) : array( 'page' ),
			'type'            => 'web',
			'dataState'       => 'all',
			'aggregationType' => 'byPage',
			'rowLimit'        => 25000,
		);
		/**
		 * Filters the Search Console query body.
		 *
		 * @param array<string, mixed> $request Body.
		 * @param string               $date    Day.
		 * @param string               $query   `base` or `query`.
		 */
		$filtered = apply_filters( 'eorb_gsc_query_request', $request, $date, $query );
		$request  = (array) $filtered;

		$pages = $this->gsc->query( $this->settings->gsc_site(), $request );
		$rows  = array();
		foreach ( $pages as $page ) {
			foreach ( (array) ( $page['rows'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$keys = array_map( 'strval', (array) ( $row['keys'] ?? array() ) );
				$out  = array(
					'url'         => $keys[0] ?? '',
					'clicks'      => (int) ( $row['clicks'] ?? 0 ),
					'impressions' => (int) ( $row['impressions'] ?? 0 ),
					'position'    => (float) ( $row['position'] ?? 0 ),
				);
				if ( 'query' === $query ) {
					$out['value'] = $keys[1] ?? '';
				}
				$rows[] = $out;
			}
		}

		return new QueryResult( $rows, $request, $pages );
	}
}
