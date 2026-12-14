<?php
/**
 * The access token for the stored connection, whichever way it was made.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Google;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Cached token → refresh (OAuth) or a new JWT (service account). A refusal that means the
 * credentials stopped working is a GoogleError with `reconnect = true` (EO-ANA-010).
 */
class GoogleAuth {

	/**
	 * Build the auth.
	 *
	 * @param AnalyticsSettings  $settings Settings.
	 * @param OAuthClient        $oauth    OAuth.
	 * @param ServiceAccountAuth $service  Service account.
	 * @param TokenCache         $cache    Token cache.
	 */
	public function __construct( private AnalyticsSettings $settings, private OAuthClient $oauth, private ServiceAccountAuth $service, private TokenCache $cache ) {}

	/**
	 * A usable access token.
	 *
	 * @throws GoogleError When not connected, when Google refuses the credentials or returns no token.
	 */
	public function token(): string {
		$cached = $this->cache->get();
		if ( null !== $cached ) {
			return $cached;
		}

		$type    = $this->settings->auth_type();
		$token   = array(
			'access_token' => '',
			'expires_in'   => 0,
		);
		$failure = null;
		try {
			if ( 'service_account' === $type ) {
				$token = $this->service->token( $this->settings->service_account_json() );
			} elseif ( 'oauth' === $type ) {
				$token = $this->oauth->refresh( $this->settings->oauth_client_id(), $this->settings->oauth_client_secret(), $this->settings->secret( 'oauth_refresh_token' ) );
			} else {
				$failure = new GoogleError( __( 'Google isn\'t connected.', 'editorialorbit' ), 0, 'not_connected', true );
			}
		} catch ( GoogleError $error ) {
			$failure = self::as_reconnect( $error );
		}

		if ( null === $failure && '' === $token['access_token'] ) {
			$failure = new GoogleError( __( 'Google didn\'t return an access token.', 'editorialorbit' ), 502, 'no_token' );
		}
		if ( null !== $failure ) {
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not HTML output.
		}
		$this->cache->put( $token['access_token'], $token['expires_in'] );

		return $token['access_token'];
	}

	/**
	 * A token-endpoint refusal (400/401/403 that isn't a rate limit) means reconnect.
	 *
	 * @param GoogleError $error Error.
	 */
	private static function as_reconnect( GoogleError $error ): GoogleError {
		if ( $error->reconnect || $error->is_retryable() ) {
			return $error;
		}

		return new GoogleError( $error->getMessage(), $error->status, $error->reason, true );
	}
}
