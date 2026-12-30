<?php
/**
 * Search Console: `sites.list` and `searchAnalytics.query` (analytics.md §3, §5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Thin: builds URLs, pages with `startRow += rowLimit` while a full page returns.
 */
class SearchConsoleClient {

	public const BASE = 'https://www.googleapis.com/webmasters/v3/';

	/**
	 * Build the client.
	 *
	 * @param GoogleHttp $http HTTP.
	 * @param GoogleAuth $auth Tokens.
	 */
	public function __construct( private GoogleHttp $http, private GoogleAuth $auth ) {}

	/**
	 * Verified sites: `[{site_url, permission_level}]` (`siteUnverifiedUser` skipped).
	 *
	 * @return list<array{site_url: string, permission_level: string}>
	 * @throws GoogleError On failure.
	 */
	public function sites(): array {
		$body = $this->http->request( 'GET', self::BASE . 'sites', null, $this->auth->token() );
		$out  = array();
		foreach ( (array) ( $body['siteEntry'] ?? array() ) as $site ) {
			if ( ! is_array( $site ) || ! is_string( $site['siteUrl'] ?? null ) || 'siteUnverifiedUser' === ( $site['permissionLevel'] ?? '' ) ) {
				continue;
			}
			$out[] = array(
				'site_url'         => sanitize_text_field( $site['siteUrl'] ), // A URL, or `sc-domain:…`.
				'permission_level' => sanitize_text_field( (string) ( $site['permissionLevel'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * Run a query and return every page's raw response.
	 *
	 * @param string               $site    Site URL or `sc-domain:…`.
	 * @param array<string, mixed> $request Query body.
	 * @return list<array<string, mixed>>
	 * @throws GoogleError On failure.
	 */
	public function query( string $site, array $request ): array {
		$pages = array();
		$limit = (int) ( $request['rowLimit'] ?? 25000 );
		$start = 0;
		do {
			$request['rowLimit'] = $limit;
			$request['startRow'] = $start;
			$page                = $this->http->request( 'POST', self::BASE . 'sites/' . rawurlencode( $site ) . '/searchAnalytics/query', $request, $this->auth->token() );
			$pages[]             = $page;
			$rows                = count( (array) ( $page['rows'] ?? array() ) );
			$start              += $limit;
		} while ( $rows >= $limit && $start < 40 * $limit );

		return $pages;
	}
}
