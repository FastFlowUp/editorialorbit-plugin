<?php
/**
 * Connect and disconnect Google; list and test properties (EO-ANA-002, EO-ANA-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\Google\Ga4Client;
use EditorialOrbit\Modules\Analytics\Google\GoogleError;
use EditorialOrbit\Modules\Analytics\Google\OAuthClient;
use EditorialOrbit\Modules\Analytics\Google\SearchConsoleClient;
use EditorialOrbit\Modules\Analytics\Google\ServiceAccountAuth;
use EditorialOrbit\Modules\Analytics\Google\TokenCache;
use EditorialOrbit\Modules\Analytics\Sync\SyncJobs;
use EditorialOrbit\Modules\Analytics\Sync\SyncState;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;

defined( 'ABSPATH' ) || exit;

/**
 * Credentials are encrypted at rest and only `client_email` / the account email is ever shown
 * (ANA rule 3). Disconnect deletes them, revokes the OAuth token at Google (best effort) and
 * removes the sync jobs; stored metrics stay.
 */
class ConnectionService {

	/**
	 * Transient prefix for a user's PKCE verifier.
	 */
	public const PKCE = 'eorb_google_pkce_';

	/**
	 * Build the service.
	 *
	 * @param AnalyticsSettings   $settings Settings.
	 * @param OAuthClient         $oauth    OAuth.
	 * @param Ga4Client           $ga4      GA4.
	 * @param SearchConsoleClient $gsc      Search Console.
	 * @param TokenCache          $cache    Token cache.
	 * @param SyncState           $state    Sync state.
	 * @param SyncJobs|null       $jobs     Recurring syncs.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct(
		private AnalyticsSettings $settings,
		private OAuthClient $oauth,
		private Ga4Client $ga4,
		private SearchConsoleClient $gsc,
		private TokenCache $cache,
		private SyncState $state,
		private ?SyncJobs $jobs = null,
		private ?ActivityLogger $activity = null
	) {}

	/**
	 * The Google consent URL for a user (`POST /analytics/oauth/start`).
	 *
	 * @param int $user_id User.
	 * @throws RestError `400 eorb_oauth_client_missing` without an OAuth client.
	 */
	public function start_oauth( int $user_id ): string {
		$client_id = $this->settings->oauth_client_id();
		if ( '' === $client_id || '' === $this->settings->oauth_client_secret() ) {
			throw new RestError( 'eorb_oauth_client_missing', __( 'Enter your Google OAuth client ID and secret first.', 'editorialorbit' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$verifier = OAuthClient::verifier();
		set_transient( self::PKCE . $user_id, $verifier, OAuthClient::STATE_TTL );

		return $this->oauth->auth_url( $client_id, $verifier, OAuthClient::state( $user_id ) );
	}

	/**
	 * Finish the OAuth flow from Google's redirect.
	 *
	 * @param int    $user_id Signed-in user.
	 * @param string $code    Authorisation code.
	 * @param string $state   Returned state.
	 * @return string|null Null when connected, otherwise the reason it was refused.
	 */
	public function finish_oauth( int $user_id, string $code, string $state ): ?string {
		$state_user = OAuthClient::verify_state( $state );
		if ( null === $state_user || $state_user !== $user_id || ! user_can( $user_id, 'eorb_manage_integrations' ) ) {
			return __( 'This sign-in link expired or was meant for someone else. Start again from Settings › Analytics connection.', 'editorialorbit' );
		}
		$verifier = get_transient( self::PKCE . $user_id );
		delete_transient( self::PKCE . $user_id );
		if ( ! is_string( $verifier ) || '' === $code ) {
			return __( 'This sign-in link expired. Start again from Settings › Analytics connection.', 'editorialorbit' );
		}
		if ( ! $this->settings->can_encrypt() ) {
			return __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' );
		}

		try {
			$tokens = $this->oauth->exchange( $this->settings->oauth_client_id(), $this->settings->oauth_client_secret(), $code, $verifier );
		} catch ( GoogleError $error ) {
			return $error->getMessage();
		}

		$this->settings->put(
			array(
				'auth_type'             => 'oauth',
				'oauth_refresh_token'   => $this->settings->encrypt( $tokens['refresh_token'] ),
				'oauth_account_email'   => sanitize_email( $tokens['email'] ),
				'service_account_json'  => '',
				'service_account_email' => '',
			)
		);
		$this->cache->put( $tokens['access_token'], $tokens['expires_in'] );
		$this->reconnected();
		$this->activity?->log( 'analytics.connected', 'settings', 0, array( 'meta' => array( 'auth_type' => 'oauth' ) ) );

		return null;
	}

	/**
	 * Connect with a service-account key (`POST /analytics/service-account`).
	 *
	 * @param string $json Key file contents.
	 * @return array{connected: bool, client_email: string}
	 * @throws RestError `400 eorb_invalid_service_account` for a key that isn't a service-account key.
	 */
	public function connect_service_account( string $json ): array {
		$key = ServiceAccountAuth::parse( $json );
		if ( null === $key ) {
			throw new RestError( 'eorb_invalid_service_account', __( 'This isn\'t a service account key. Download the JSON key of a service account from Google Cloud and try again.', 'editorialorbit' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}
		if ( ! $this->settings->can_encrypt() ) {
			throw new RestError( 'eorb_cannot_encrypt', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$this->settings->put(
			array(
				'auth_type'             => 'service_account',
				'service_account_json'  => $this->settings->encrypt( $json ),
				'service_account_email' => $key['client_email'],
				'oauth_refresh_token'   => '',
				'oauth_account_email'   => '',
			)
		);
		$this->cache->clear();
		$this->reconnected();
		$this->activity?->log( 'analytics.connected', 'settings', 0, array( 'meta' => array( 'auth_type' => 'service_account' ) ) );

		return array(
			'connected'    => true,
			'client_email' => $key['client_email'],
		);
	}

	/**
	 * Disconnect: revoke (best effort), delete credentials, unschedule; metrics stay.
	 *
	 * @return array{disconnected: bool, metrics_kept: bool}
	 */
	public function disconnect(): array {
		if ( 'oauth' === $this->settings->auth_type() ) {
			$token = $this->settings->secret( 'oauth_refresh_token' );
			if ( '' !== $token ) {
				$this->oauth->revoke( $token );
			}
		}
		$this->settings->forget_credentials();
		$this->cache->clear();
		$this->jobs?->unschedule();
		$this->state->put(
			array(
				'needs_reconnect'    => false,
				'reconnect_notified' => false,
				'running'            => array(),
			)
		);
		$this->activity?->log( 'analytics.disconnected', 'settings', 0 );

		return array(
			'disconnected' => true,
			'metrics_kept' => true,
		);
	}

	/**
	 * Readable GA4 properties and Search Console sites, with the suggested site
	 * (`GET /analytics/properties`).
	 *
	 * @return array{ga4: list<array{property_id: string, display_name: string, account: string}>, gsc: list<array{site_url: string, permission_level: string}>, suggested_gsc: string|null}
	 * @throws RestError `409 eorb_not_connected` or `502 eorb_external_error`.
	 */
	public function properties(): array {
		if ( ! $this->settings->is_connected() ) {
			throw new RestError( 'eorb_not_connected', __( 'Connect Google first.', 'editorialorbit' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}
		try {
			$ga4 = $this->ga4->properties();
			$gsc = $this->gsc->sites();
		} catch ( GoogleError $error ) {
			throw new RestError( 'eorb_external_error', $error->getMessage(), 502, array( 'google_status' => $error->status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		return array(
			'ga4'           => $ga4,
			'gsc'           => $gsc,
			'suggested_gsc' => self::suggest_gsc( $gsc, home_url() ),
		);
	}

	/**
	 * The Search Console site matching the home URL: `sc-domain:{registrable host}`, else the
	 * URL-prefix property equal to `trailingslashit( home_url() )` (TC-ANA-003b, 003c).
	 *
	 * @param array<int, array{site_url: string, permission_level: string}> $sites Sites.
	 * @param string                                                        $home  Home URL.
	 */
	public static function suggest_gsc( array $sites, string $home ): ?string {
		$urls = array_column( $sites, 'site_url' );
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$bare = (string) preg_replace( '/^www\./', '', $host );
		foreach ( array( 'sc-domain:' . $bare, 'sc-domain:' . $host ) as $domain ) {
			if ( in_array( $domain, $urls, true ) ) {
				return $domain;
			}
		}
		$prefix = trailingslashit( $home );
		foreach ( $urls as $url ) {
			if ( strtolower( $url ) === strtolower( $prefix ) ) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * A one-day test query; Google's error message when the credentials can't read it (EO-ANA-003).
	 *
	 * @param string $kind  `ga4` or `gsc`.
	 * @param string $value Property or site.
	 */
	public function probe( string $kind, string $value ): ?string {
		if ( ! $this->settings->is_connected() ) {
			return null; // Saved now, checked once connected.
		}
		$day = ReportFilters::shift( ReportFilters::today(), -1 );
		try {
			if ( 'ga4' === $kind ) {
				$this->ga4->run_report(
					$value,
					array(
						'dateRanges' => array(
							array(
								'startDate' => $day,
								'endDate'   => $day,
							),
						),
						'metrics'    => array( array( 'name' => 'screenPageViews' ) ),
						'limit'      => 1,
					)
				);
			} else {
				$this->gsc->query(
					$value,
					array(
						'startDate' => ReportFilters::shift( $day, -3 ),
						'endDate'   => $day,
						'rowLimit'  => 1,
					)
				);
			}
		} catch ( GoogleError $error ) {
			return $error->getMessage();
		}

		return null;
	}

	/**
	 * After a (re)connect: clear the reconnect state and schedule the syncs.
	 */
	private function reconnected(): void {
		$this->state->put(
			array(
				'needs_reconnect'      => false,
				'reconnect_notified'   => false,
				'consecutive_failures' => 0,
			)
		);
		$this->jobs?->schedule( true );
	}
}
