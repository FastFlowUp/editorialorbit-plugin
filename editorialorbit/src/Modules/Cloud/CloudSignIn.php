<?php
/**
 * The sign-in broker on the site (M8-T22, EO-CLD-031; cloud.md §10.9, R683).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\SignIn\AssertionStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Continue with Google and Continue with Microsoft through EditorialOrbit Cloud's own apps, for a
 * site that registered none. The sign-in module asks through filters
 * (`eorb_auth_cloud_broker_available`, `…_start`, `…_verify`), so it never reads the cloud's
 * settings itself (ADR-024).
 *
 * - **Start:** `POST /v1/sign-in/sessions {provider, return_url, state, nonce}` (signed) answers a
 *   one-time address on the API; the browser goes there.
 * - **Return:** the broker sends the browser to `return_url` with `broker=1`, the site's `state`
 *   and `assertion`, a JWT (EdDSA) that must be signed by a pinned cloud key (R643), name this
 *   API as `iss` and this site's UUID as `aud`, carry the site's `nonce` and `provider`, live at
 *   most 2 minutes and be used once (`jti`, AssertionStore). Its `idp` claims then go through the
 *   same IdentityLinker, allowed domains, roles and two-step rules as the direct flow.
 */
class CloudSignIn {

	/**
	 * Clock skew allowed, seconds.
	 */
	private const SKEW = 30;

	/**
	 * Build it.
	 *
	 * @param CloudClient    $client Client.
	 * @param AssertionStore $used   Used assertion ids.
	 */
	public function __construct( private CloudClient $client, private AssertionStore $used ) {
	}

	/**
	 * Whether sign-in through the cloud can be used now (connected, plan, switched on).
	 */
	public function available(): bool {
		return $this->client->settings()->service_enabled( 'sso' );
	}

	/**
	 * The address that starts the provider flow through the cloud.
	 *
	 * @param string $provider   `google` or `microsoft`.
	 * @param string $state      The site's state (bound to this browser).
	 * @param string $nonce      The site's nonce for this sign-in.
	 * @param string $return_url The sign-in page's return address.
	 * @return string|WP_Error
	 */
	public function start_url( string $provider, string $state, string $nonce, string $return_url ) {
		if ( ! $this->available() ) {
			return new WP_Error( 'eorb_cloud_service_off', __( 'Sign-in through EditorialOrbit Cloud isn’t available on this site.', 'editorialorbit' ) );
		}
		$result = $this->client->request(
			'POST',
			'/v1/sign-in/sessions',
			array(
				'provider'   => $provider,
				'return_url' => $return_url,
				'state'      => $state,
				'nonce'      => $nonce,
			)
		);
		if ( ! $result->ok() ) {
			return $result->to_wp_error() ?? new WP_Error( 'eorb_cloud_unreachable', __( 'Couldn’t reach EditorialOrbit Cloud.', 'editorialorbit' ) );
		}
		$url = $result->body()['url'] ?? '';

		return is_string( $url ) && str_starts_with( $url, $this->client->settings()->api_url() . '/v1/oauth/start?' ) ? $url : new WP_Error( 'eorb_cloud_bad_answer', __( 'EditorialOrbit Cloud gave an address this site doesn’t trust.', 'editorialorbit' ) );
	}

	/**
	 * Check an assertion; its provider claims (`idp`) when it holds.
	 *
	 * @param string $assertion JWT.
	 * @param string $nonce     The nonce this sign-in started with.
	 * @param string $provider  The provider this sign-in started with.
	 * @return array<string, mixed>|WP_Error `provider_error` (signature, claims) or `state_mismatch` (nonce, replay).
	 */
	public function verify( string $assertion, string $nonce, string $provider ) {
		$bad   = static fn( string $why ): WP_Error => new WP_Error( 'provider_error', $why );
		$parts = explode( '.', $assertion );
		if ( 3 !== count( $parts ) || strlen( $assertion ) > 16000 ) {
			return $bad( 'assertion malformed' );
		}
		$header = json_decode( (string) Base64Url::decode( $parts[0] ), true );
		$claims = json_decode( (string) Base64Url::decode( $parts[1] ), true );
		$sig    = Base64Url::decode( $parts[2] );
		if ( ! is_array( $header ) || ! is_array( $claims ) || ! is_string( $sig ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) ) {
			return $bad( 'assertion malformed' );
		}
		if ( 'EdDSA' !== ( $header['alg'] ?? null ) ) {
			return $bad( 'alg not allowed' );
		}
		$keys = $this->client->settings()->cloud_keys();
		$kid  = is_string( $header['kid'] ?? null ) ? $header['kid'] : '';
		$key  = $keys[ $kid ] ?? null;
		if ( null === $key || '' === $key || ! sodium_crypto_sign_verify_detached( $sig, $parts[0] . '.' . $parts[1], $key ) ) {
			return $bad( null === $key ? 'unknown key' : 'signature' );
		}

		$now = time();
		$exp = is_int( $claims['exp'] ?? null ) ? $claims['exp'] : 0;
		$iat = is_int( $claims['iat'] ?? null ) ? $claims['iat'] : 0;
		if ( ( $claims['iss'] ?? null ) !== $this->client->settings()->api_url() ) {
			return $bad( 'iss' );
		}
		if ( ( $claims['aud'] ?? null ) !== $this->client->settings()->site_uuid() ) {
			return $bad( 'aud' );
		}
		if ( $exp + self::SKEW < $now || $iat - self::SKEW > $now || $exp - $iat > 120 || ( is_int( $claims['nbf'] ?? null ) && $claims['nbf'] - self::SKEW > $now ) ) {
			return $bad( 'expired' );
		}
		if ( ( $claims['provider'] ?? null ) !== $provider ) {
			return $bad( 'provider' );
		}
		if ( '' === $nonce || ! is_string( $claims['nonce'] ?? null ) || ! hash_equals( $nonce, $claims['nonce'] ) ) {
			return new WP_Error( 'state_mismatch', 'nonce' );
		}
		$idp = is_array( $claims['idp'] ?? null ) ? $claims['idp'] : null;
		$jti = is_string( $claims['jti'] ?? null ) ? $claims['jti'] : '';
		if ( null === $idp || 1 !== preg_match( '/^[A-Za-z0-9-]{16,64}$/', $jti ) ) {
			return $bad( 'claims' );
		}
		if ( ! $this->used->claim( $jti, $exp ) ) {
			return new WP_Error( 'state_mismatch', 'replay' );
		}

		return $idp;
	}
}
