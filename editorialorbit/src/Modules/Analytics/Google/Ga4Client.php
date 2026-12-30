<?php
/**
 * GA4 Admin and Data APIs: `accountSummaries` and `runReport` (analytics.md §3, §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Thin: builds URLs, pages through results and returns Google's JSON.
 */
class Ga4Client {

	public const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta/';
	public const DATA  = 'https://analyticsdata.googleapis.com/v1beta/';

	/**
	 * Build the client.
	 *
	 * @param GoogleHttp $http HTTP.
	 * @param GoogleAuth $auth Tokens.
	 */
	public function __construct( private GoogleHttp $http, private GoogleAuth $auth ) {}

	/**
	 * Every readable GA4 property: `[{property_id, display_name, account}]`.
	 *
	 * @return list<array{property_id: string, display_name: string, account: string}>
	 * @throws GoogleError On failure.
	 */
	public function properties(): array {
		$out   = array();
		$token = '';
		do {
			$url  = add_query_arg(
				array_filter(
					array(
						'pageSize'  => 200,
						'pageToken' => $token,
					)
				),
				self::ADMIN . 'accountSummaries'
			);
			$body = $this->http->request( 'GET', $url, null, $this->auth->token() );
			foreach ( (array) ( $body['accountSummaries'] ?? array() ) as $account ) {
				if ( ! is_array( $account ) ) {
					continue;
				}
				foreach ( (array) ( $account['propertySummaries'] ?? array() ) as $property ) {
					if ( is_array( $property ) && is_string( $property['property'] ?? null ) ) {
						$out[] = array(
							'property_id'  => sanitize_text_field( $property['property'] ),
							'display_name' => sanitize_text_field( (string) ( $property['displayName'] ?? $property['property'] ) ),
							'account'      => sanitize_text_field( (string) ( $account['displayName'] ?? '' ) ),
						);
					}
				}
			}
			$token = is_string( $body['nextPageToken'] ?? null ) ? $body['nextPageToken'] : '';
		} while ( '' !== $token );

		return $out;
	}

	/**
	 * Run a report and return every page's raw response, paging with `offset += limit`.
	 *
	 * @param string               $property `properties/123`.
	 * @param array<string, mixed> $request  The `runReport` body.
	 * @return list<array<string, mixed>>
	 * @throws GoogleError On failure.
	 */
	public function run_report( string $property, array $request ): array {
		$pages  = array();
		$limit  = (int) ( $request['limit'] ?? 25000 );
		$offset = 0;
		do {
			$request['limit']  = $limit;
			$request['offset'] = $offset;
			$page              = $this->http->request( 'POST', self::DATA . $property . ':runReport', $request, $this->auth->token() );
			$pages[]           = $page;
			$total             = (int) ( $page['rowCount'] ?? 0 );
			$offset           += $limit;
		} while ( $offset < $total && $offset < 40 * $limit );

		return $pages;
	}
}
