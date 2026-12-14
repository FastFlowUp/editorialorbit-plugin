<?php
/**
 * A stand-in for Google's APIs: answers every Google request through `pre_http_request` from
 * recorded fixtures (`tests/fixtures/google/`) and data the test sets, and records the requests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Analytics;

/**
 * Nothing reaches the network: a request to any other host fails the test.
 */
final class MockGoogle {

	/**
	 * GA4 rows: date => query => list of `{host, path, value?, metrics}`.
	 *
	 * @var array<string, array<string, list<array<string, mixed>>>>
	 */
	public array $ga4 = array();

	/**
	 * Search Console rows: date => query => list of `{keys, clicks, impressions, position}`.
	 *
	 * @var array<string, array<string, list<array<string, mixed>>>>
	 */
	public array $gsc = array();

	/**
	 * Planned failures: list of `{match, status, body}`, used once each in order.
	 *
	 * @var list<array{match: string, status: int, body: array<string, mixed>}>
	 */
	public array $failures = array();

	/**
	 * Requests seen: `{method, url, body}`.
	 *
	 * @var list<array{method: string, url: string, body: mixed}>
	 */
	public array $requests = array();

	/**
	 * Remaining property quota tokens GA4 reports.
	 *
	 * @var int
	 */
	public int $quota = 20000;

	/**
	 * The filter callback.
	 *
	 * @var callable|null
	 */
	private $callback = null;

	/**
	 * A cached service-account key.
	 *
	 * @var string|null
	 */
	private static ?string $key_json = null;

	/**
	 * Start answering.
	 */
	public function install(): void {
		$this->callback = array( $this, 'answer' );
		add_filter( 'pre_http_request', $this->callback, 1, 3 );
	}

	/**
	 * Stop answering.
	 */
	public function uninstall(): void {
		if ( null !== $this->callback ) {
			remove_filter( 'pre_http_request', $this->callback, 1 );
		}
	}

	/**
	 * Fail the next request whose URL contains `$match`.
	 *
	 * @param string               $match  URL part.
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Body.
	 */
	public function fail_next( string $match, int $status, array $body = array() ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.matchFound -- descriptive parameter name.
		$this->failures[] = array(
			'match'  => $match,
			'status' => $status,
			'body'   => array() === $body ? array(
				'error' => array(
					'code'    => $status,
					'message' => 'Mock error ' . $status,
					'status'  => 429 === $status ? 'RESOURCE_EXHAUSTED' : ( 403 === $status ? 'PERMISSION_DENIED' : 'INTERNAL' ),
				),
			) : $body,
		);
	}

	/**
	 * Requests whose URL contains a string.
	 *
	 * @param string $match URL part.
	 * @return list<array{method: string, url: string, body: mixed}>
	 */
	public function seen( string $match ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.matchFound -- descriptive parameter name.
		return array_values( array_filter( $this->requests, static fn( array $r ): bool => str_contains( $r['url'], $match ) ) );
	}

	/**
	 * A GA4 row for a day and query.
	 *
	 * @param string               $date    Day.
	 * @param string               $query   Query.
	 * @param string               $path    Page path.
	 * @param array<string, float> $metrics Metric name => value.
	 * @param string|null          $value   Extra dimension value.
	 * @param string               $host    Host.
	 */
	public function ga4_row( string $date, string $query, string $path, array $metrics, ?string $value = null, string $host = 'lumen.example' ): void {
		$this->ga4[ $date ][ $query ][] = array(
			'host'    => $host,
			'path'    => $path,
			'value'   => $value,
			'metrics' => $metrics,
		);
	}

	/**
	 * A Search Console row.
	 *
	 * @param string      $date        Day.
	 * @param string      $url         Page URL.
	 * @param int         $clicks      Clicks.
	 * @param int         $impressions Impressions.
	 * @param float       $position    Position.
	 * @param string|null $query       Query (for the query breakdown).
	 */
	public function gsc_row( string $date, string $url, int $clicks, int $impressions, float $position, ?string $query = null ): void {
		$this->gsc[ $date ][ null === $query ? 'base' : 'query' ][] = array(
			'keys'        => null === $query ? array( $url ) : array( $url, $query ),
			'clicks'      => $clicks,
			'impressions' => $impressions,
			'ctr'         => $impressions > 0 ? $clicks / $impressions : 0,
			'position'    => $position,
		);
	}

	/**
	 * A service-account key file with a real RSA key (so the JWT signs).
	 */
	public static function service_account_json(): string {
		if ( null === self::$key_json ) {
			$key     = openssl_pkey_new(
				array(
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				)
			);
			$private = '';
			openssl_pkey_export( $key, $private );
			self::$key_json = (string) wp_json_encode(
				array(
					'type'         => 'service_account',
					'project_id'   => 'lumen-analytics',
					'client_email' => 'reports@lumen-analytics.iam.gserviceaccount.com',
					'private_key'  => $private,
					'token_uri'    => 'https://oauth2.googleapis.com/token',
				)
			);
		}

		return self::$key_json;
	}

	/**
	 * A recorded fixture.
	 *
	 * @param string $name File name without `.json`.
	 * @return array<string, mixed>
	 */
	public static function fixture( string $name ): array {
		$json = file_get_contents( dirname( __DIR__, 4 ) . '/fixtures/google/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$data = json_decode( (string) $json, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * `pre_http_request`.
	 *
	 * @param mixed  $preempt Preempt.
	 * @param array  $args    Args.
	 * @param string $url     URL.
	 * @return array<string, mixed>|mixed
	 */
	public function answer( $preempt, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! str_ends_with( $host, 'googleapis.com' ) && 'accounts.google.com' !== $host ) {
			return $preempt;
		}
		$body = $args['body'] ?? null;
		if ( is_string( $body ) && str_starts_with( ltrim( $body ), '{' ) ) {
			$body = json_decode( $body, true );
		} elseif ( is_string( $body ) ) {
			parse_str( $body, $parsed );
			$body = $parsed;
		}
		$this->requests[] = array(
			'method' => (string) ( $args['method'] ?? 'GET' ),
			'url'    => $url,
			'body'   => $body,
		);

		foreach ( $this->failures as $i => $failure ) {
			if ( str_contains( $url, $failure['match'] ) ) {
				unset( $this->failures[ $i ] );
				$this->failures = array_values( $this->failures );
				return self::response( $failure['status'], $failure['body'] );
			}
		}

		if ( str_contains( $url, 'oauth2.googleapis.com/tokeninfo' ) ) {
			return self::response( 200, array( 'email' => 'analytics@lumen.example' ) );
		}
		if ( str_contains( $url, 'oauth2.googleapis.com/token' ) ) {
			return self::response(
				200,
				array(
					'access_token'  => 'mock-access-token',
					'expires_in'    => 3599,
					'refresh_token' => 'mock-refresh-token',
					'token_type'    => 'Bearer',
				)
			);
		}
		if ( str_contains( $url, 'oauth2.googleapis.com/revoke' ) ) {
			return self::response( 200, array() );
		}
		if ( str_contains( $url, 'accountSummaries' ) ) {
			return self::response( 200, self::fixture( 'account-summaries' ) );
		}
		if ( str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/webmasters/v3/sites' ) ) {
			return self::response( 200, self::fixture( 'sites-list' ) );
		}
		if ( str_contains( $url, ':runReport' ) && is_array( $body ) ) {
			return self::response( 200, $this->run_report( $body ) );
		}
		if ( str_contains( $url, '/searchAnalytics/query' ) && is_array( $body ) ) {
			return self::response( 200, $this->search_query( $body ) );
		}

		return self::response( 404, array( 'error' => array( 'message' => 'Not mocked: ' . $url ) ) );
	}

	/**
	 * A runReport answer.
	 *
	 * @param array<string, mixed> $body Request.
	 * @return array<string, mixed>
	 */
	private function run_report( array $body ): array {
		$date    = (string) ( $body['dateRanges'][0]['startDate'] ?? '' );
		$dims    = array_column( (array) ( $body['dimensions'] ?? array() ), 'name' );
		$metrics = array_column( (array) ( $body['metrics'] ?? array() ), 'name' );
		$query   = 'base';
		$map     = array(
			'sessionDefaultChannelGroup' => 'channel',
			'newVsReturning'             => 'new_vs_returning',
			'sessionSource'              => 'ai_source',
		);
		if ( isset( $dims[2] ) ) {
			$query = $map[ $dims[2] ] ?? ( in_array( 'eventCount', $metrics, true ) ? 'scroll' : 'event' );
		}
		$rows = array();
		foreach ( $this->ga4[ $date ][ $query ] ?? array() as $row ) {
			$dimension_values = array(
				array( 'value' => $row['host'] ),
				array( 'value' => $row['path'] ),
			);
			if ( 'base' !== $query ) {
				$dimension_values[] = array( 'value' => (string) ( $row['value'] ?? ( 'scroll' === $query ? 'scroll' : '' ) ) );
			}
			$rows[] = array(
				'dimensionValues' => $dimension_values,
				'metricValues'    => array_map( static fn( string $name ): array => array( 'value' => (string) ( $row['metrics'][ $name ] ?? 0 ) ), $metrics ),
			);
		}

		return array(
			'dimensionHeaders' => array_map( static fn( string $name ): array => array( 'name' => $name ), $dims ),
			'metricHeaders'    => array_map(
				static fn( string $name ): array => array(
					'name' => $name,
					'type' => 'TYPE_INTEGER',
				),
				$metrics
			),
			'rows'             => $rows,
			'rowCount'         => count( $rows ),
			'propertyQuota'    => array( 'tokensPerDay' => array( 'remaining' => $this->quota ) ),
		);
	}

	/**
	 * A searchAnalytics.query answer.
	 *
	 * @param array<string, mixed> $body Request.
	 * @return array<string, mixed>
	 */
	private function search_query( array $body ): array {
		$date  = (string) ( $body['startDate'] ?? '' );
		$query = in_array( 'query', (array) ( $body['dimensions'] ?? array() ), true ) ? 'query' : 'base';

		return array(
			'rows'                    => $this->gsc[ $date ][ $query ] ?? array(),
			'responseAggregationType' => 'byPage',
		);
	}

	/**
	 * An HTTP API response array.
	 *
	 * @param int                  $status Status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	private static function response( int $status, array $body ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
