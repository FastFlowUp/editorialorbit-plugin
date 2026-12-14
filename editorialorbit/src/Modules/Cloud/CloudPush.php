<?php
/**
 * Web push sign-up through EditorialOrbit Cloud (M8-T10, EO-CLD-011; R611).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Per user and per browser: on their own profile, under EditorialOrbit notifications, a user
 * turns on browser notifications; the browser's push subscription (made with the cloud's VAPID
 * key) goes to `POST /v1/notifications/push-subscriptions` with a `user_ref`, and every email
 * the cloud delivers for that user also goes to their browsers as a push.
 *
 * `user_ref` is an HMAC of the user ID with this site's own salt, so the cloud never learns a
 * user ID, name or email (`u_` + 24 hex). The endpoints a user signed up are kept in user meta
 * `eorb_cloud_push` (so they can be removed again, and on uninstall). Only offered while the
 * site is connected with a plan and the Notifications switch is on (ADR-024: a cloud feature;
 * nothing local reads it).
 */
class CloudPush {

	public const META          = 'eorb_cloud_push';
	public const KEY_TRANSIENT = 'eorb_cloud_vapid_key';
	public const MAX_ENDPOINTS = 10;

	/**
	 * Build the service.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * Whether this site offers browser notifications now.
	 */
	public function available(): bool {
		return $this->client->settings()->service_enabled( 'notifications' );
	}

	/**
	 * The cloud's opaque reference for a user.
	 *
	 * @param int $user_id User.
	 */
	public static function user_ref( int $user_id ): string {
		return 'u_' . substr( hash_hmac( 'sha256', 'eorb-push|' . $user_id, wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * The VAPID public key for `PushManager.subscribe`, cached for a day.
	 */
	public function public_key(): ?string {
		$cached = get_transient( self::KEY_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$result = $this->client->request( 'GET', '/v1/notifications/vapid-key' );
		$key    = $result->ok() && is_string( $result->body()['public_key'] ?? null ) ? $result->body()['public_key'] : '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{40,200}$/', $key ) ) {
			return null;
		}
		set_transient( self::KEY_TRANSIENT, $key, DAY_IN_SECONDS );

		return $key;
	}

	/**
	 * What the profile screen needs for one user.
	 *
	 * @param int $user_id User.
	 * @return array{available: bool, public_key: string|null, endpoints: list<string>}
	 */
	public function state( int $user_id ): array {
		$available = $this->available();

		return array(
			'available'  => $available,
			'public_key' => $available ? $this->public_key() : null,
			'endpoints'  => self::endpoints( $user_id ),
		);
	}

	/**
	 * Sign this browser up.
	 *
	 * @param int   $user_id      User.
	 * @param mixed $subscription `PushSubscription.toJSON()`: `{endpoint, keys: {p256dh, auth}}`.
	 * @return true|WP_Error
	 */
	public function subscribe( int $user_id, $subscription ) {
		$clean = self::clean_subscription( $subscription );
		if ( null === $clean ) {
			return new WP_Error( 'eorb_push_invalid', __( 'This browser’s sign-up for notifications wasn’t valid. Try again.', 'editorialorbit' ), array( 'status' => 400 ) );
		}
		if ( ! $this->available() ) {
			return new WP_Error( 'eorb_push_unavailable', __( 'Browser notifications need EditorialOrbit Cloud with Notifications on.', 'editorialorbit' ), array( 'status' => 409 ) );
		}

		$result = $this->client->request(
			'POST',
			'/v1/notifications/push-subscriptions',
			array(
				'user_ref'     => self::user_ref( $user_id ),
				'subscription' => $clean,
			)
		);
		if ( ! $result->ok() ) {
			return new WP_Error( 'eorb_push_failed', __( 'Couldn’t turn on browser notifications. Try again later.', 'editorialorbit' ), array( 'status' => 502 ) );
		}

		$endpoints   = array_values( array_diff( self::endpoints( $user_id ), array( $clean['endpoint'] ) ) );
		$endpoints[] = $clean['endpoint'];
		update_user_meta( $user_id, self::META, array_slice( $endpoints, -self::MAX_ENDPOINTS ) );

		return true;
	}

	/**
	 * Remove one browser (or every browser of the user when `$endpoint` is null).
	 *
	 * @param int         $user_id  User.
	 * @param string|null $endpoint Endpoint.
	 */
	public function unsubscribe( int $user_id, ?string $endpoint ): void {
		$mine   = self::endpoints( $user_id );
		$remove = null === $endpoint ? $mine : array_values( array_intersect( $mine, array( $endpoint ) ) );
		if ( $this->client->settings()->is_connected() ) {
			foreach ( $remove as $one ) {
				$this->client->request( 'DELETE', '/v1/notifications/push-subscriptions', array( 'endpoint' => $one ) );
			}
		}
		$left = array_values( array_diff( $mine, $remove ) );
		if ( array() === $left ) {
			delete_user_meta( $user_id, self::META );
		} else {
			update_user_meta( $user_id, self::META, $left );
		}
	}

	/**
	 * The endpoints a user signed up.
	 *
	 * @param int $user_id User.
	 * @return list<string>
	 */
	public static function endpoints( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );

		return is_array( $stored ) ? array_values( array_filter( $stored, static fn( $e ): bool => is_string( $e ) && '' !== $e ) ) : array();
	}

	/**
	 * A push subscription the cloud accepts, or null.
	 *
	 * @param mixed $value Value.
	 * @return array{endpoint: string, keys: array{p256dh: string, auth: string}}|null
	 */
	public static function clean_subscription( $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['endpoint'] ?? null ) || ! is_array( $value['keys'] ?? null ) ) {
			return null;
		}
		$endpoint = $value['endpoint'];
		$p256dh   = $value['keys']['p256dh'] ?? null;
		$auth     = $value['keys']['auth'] ?? null;
		if ( 1 !== preg_match( '#^https://[^\s<>"]{4,2000}$#', $endpoint ) || ! is_string( $p256dh ) || ! is_string( $auth )
			|| 1 !== preg_match( '/^[A-Za-z0-9_=-]{20,255}$/', $p256dh ) || 1 !== preg_match( '/^[A-Za-z0-9_=-]{8,127}$/', $auth ) ) {
			return null;
		}

		return array(
			'endpoint' => $endpoint,
			'keys'     => array(
				'p256dh' => $p256dh,
				'auth'   => $auth,
			),
		);
	}
}
