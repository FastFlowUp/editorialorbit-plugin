<?php
/**
 * Google and Microsoft through EditorialOrbit Cloud (ADR-024 "Single sign-on"; R500, R683).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The paid way: the site uses editorialorbit.com's own Google and Microsoft apps, so nobody
 * registers an app (cloud.md §10.9). The sign-in module never talks to the cloud or reads a plan
 * itself: the Cloud module answers three filters while the site is connected, on a plan, with
 * Single sign-on on (ADR-024):
 *
 * - `eorb_auth_cloud_broker_available` (bool): whether the broker can be used now.
 * - `eorb_auth_cloud_broker_start` (string|WP_Error|null): the address that starts the provider
 *   flow, for the site's own `state`, `nonce` and return address.
 * - `eorb_auth_cloud_broker_verify` (array|WP_Error|null): the provider claims of a returned
 *   assertion that is signed by the pinned cloud key, for this site, fresh, unused, with this
 *   sign-in's nonce and provider.
 *
 * A provider with its own client ID and secret always uses them; the broker is only used when the
 * site has none (EO-CLD-031: without the broker, sign-in works with no plan).
 */
final class CloudBrokerProvider {

	/**
	 * Whether sign-in through EditorialOrbit Cloud can be used on this site.
	 */
	public function available(): bool {
		/**
		 * Whether the EditorialOrbit Cloud sign-in broker is available (the Cloud module says so
		 * while the site is connected, on a plan, with Single sign-on on).
		 *
		 * @param bool $available Available.
		 */
		return (bool) apply_filters( 'eorb_auth_cloud_broker_available', false );
	}

	/**
	 * What Settings › Sign-in shows.
	 *
	 * @return array{available: bool, status: string}
	 */
	public function describe(): array {
		return array(
			'available' => $this->available(),
			'status'    => $this->available() ? 'available' : 'not_connected',
		);
	}

	/**
	 * The address that starts a brokered sign-in.
	 *
	 * @param string $provider   `google` or `microsoft`.
	 * @param string $state      The site's state.
	 * @param string $nonce      The site's nonce.
	 * @param string $return_url The return address on this site.
	 * @return string|WP_Error
	 */
	public function start_url( string $provider, string $state, string $nonce, string $return_url ) {
		/**
		 * The address that starts a sign-in through the EditorialOrbit Cloud broker.
		 *
		 * @param string|WP_Error|null $url        Null until the Cloud module answers.
		 * @param string               $provider   `google` or `microsoft`.
		 * @param string               $state      The site's state.
		 * @param string               $nonce      The site's nonce.
		 * @param string               $return_url The return address on this site.
		 */
		$url = apply_filters( 'eorb_auth_cloud_broker_start', null, $provider, $state, $nonce, $return_url );

		return is_string( $url ) || $url instanceof WP_Error ? $url : new WP_Error( 'eorb_auth_broker_unavailable', 'broker unavailable' );
	}

	/**
	 * The provider claims of a returned assertion.
	 *
	 * @param string $assertion The assertion.
	 * @param string $nonce     This sign-in's nonce.
	 * @param string $provider  This sign-in's provider.
	 * @return array<string, mixed>|WP_Error
	 */
	public function verify( string $assertion, string $nonce, string $provider ) {
		/**
		 * The provider claims of an EditorialOrbit Cloud sign-in assertion, after its checks.
		 *
		 * @param array<string, mixed>|WP_Error|null $claims    Null until the Cloud module answers.
		 * @param string                             $assertion The assertion (JWT).
		 * @param string                             $nonce     This sign-in's nonce.
		 * @param string                             $provider  `google` or `microsoft`.
		 */
		$claims = apply_filters( 'eorb_auth_cloud_broker_verify', null, $assertion, $nonce, $provider );

		return is_array( $claims ) || $claims instanceof WP_Error ? $claims : new WP_Error( 'provider_error', 'broker unavailable' );
	}
}
