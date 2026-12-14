<?php
/**
 * One-click unsubscribe for notification emails (EO-CLD-011, RFC 8058; R611).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Rest\UserPreferences;

defined( 'ABSPATH' ) || exit;

/**
 * `admin-post.php?action=eorb_unsubscribe&u={user}&e={events}&t={token}`:
 *
 * - **POST** (what a mail app sends for `List-Unsubscribe-Post: List-Unsubscribe=One-Click`,
 *   and the button on the page below) turns email off for those notification types for that
 *   user, the same change as the profile's Email column, and answers a short page.
 * - **GET** (someone opened the link) only shows a page with an Unsubscribe button, so link
 *   scanners never unsubscribe anyone.
 *
 * `t` is an HMAC (site salt) of the user ID and the sorted event list, so the link works without
 * signing in and can't be changed to another user or type. Events whose email is always sent
 * (`email_locked`) are left alone. A local feature: it works the same with or without
 * EditorialOrbit Cloud, which puts the link in `List-Unsubscribe` headers (ADR-024).
 */
final class Unsubscribe {

	public const ACTION = 'eorb_unsubscribe';

	/**
	 * Build the endpoint.
	 *
	 * @param UserPreferences $preferences Preferences.
	 */
	public function __construct( private UserPreferences $preferences ) {
	}

	/**
	 * The event preference rows an email's notifications belong to, minus the locked ones.
	 *
	 * @param string[] $event_types Event types of the notifications in the email.
	 * @phpstan-param list<string> $event_types
	 * @return list<string>
	 */
	public static function events_for( array $event_types ): array {
		$locked = EventTypes::email_locked_events();
		$keys   = array();
		foreach ( $event_types as $type ) {
			$key = EventTypes::preference_key( $type );
			if ( null !== EventTypes::get( $key ) && ! in_array( $key, $locked, true ) ) {
				$keys[] = $key;
			}
		}
		$keys = array_values( array_unique( $keys ) );
		sort( $keys );

		return $keys;
	}

	/**
	 * The one-click address for a user and a list of events, or null when none can be turned off.
	 *
	 * @param int      $user_id     User.
	 * @param string[] $event_types Event types.
	 * @phpstan-param list<string> $event_types
	 */
	public static function url( int $user_id, array $event_types ): ?string {
		$events = self::events_for( $event_types );
		if ( $user_id <= 0 || array() === $events ) {
			return null;
		}

		return add_query_arg(
			array(
				'action' => self::ACTION,
				'u'      => $user_id,
				'e'      => implode( ',', $events ),
				't'      => self::token( $user_id, $events ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The token for a user and a sorted event list.
	 *
	 * @param int      $user_id User.
	 * @param string[] $events  Sorted preference keys.
	 * @phpstan-param list<string> $events
	 */
	public static function token( int $user_id, array $events ): string {
		$raw = hash_hmac( 'sha256', 'eorb-unsubscribe|' . $user_id . '|' . implode( ',', $events ), wp_salt( 'auth' ), true );

		return rtrim( strtr( base64_encode( substr( $raw, 0, 24 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token, not obfuscation.
	}

	/**
	 * Check a link: the user and events when the token matches, else null.
	 *
	 * @param mixed $user  `u`.
	 * @param mixed $types `e`.
	 * @param mixed $token `t`.
	 * @return array{user_id: int, events: list<string>}|null
	 */
	public static function verify( $user, $types, $token ): ?array {
		if ( ! is_numeric( $user ) || ! is_string( $types ) || ! is_string( $token ) || '' === $token ) {
			return null;
		}
		$user_id = (int) $user;
		$events  = array_values( array_filter( explode( ',', $types ), static fn( string $e ): bool => 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $e ) ) );
		sort( $events );
		if ( $user_id <= 0 || array() === $events || ! hash_equals( self::token( $user_id, $events ), $token ) || false === get_userdata( $user_id ) ) {
			return null;
		}

		return array(
			'user_id' => $user_id,
			'events'  => $events,
		);
	}

	/**
	 * Turn email off for the events (locked ones are skipped by UserPreferences).
	 *
	 * @param int      $user_id User.
	 * @param string[] $events  Preference keys.
	 * @phpstan-param list<string> $events
	 */
	public function apply( int $user_id, array $events ): void {
		$changes = array();
		foreach ( $events as $event ) {
			$changes[ $event ] = array( 'email' => false );
		}
		$this->preferences->update( $user_id, $changes, null );

		/**
		 * Fires after a one-click unsubscribe from notification emails.
		 *
		 * @param int          $user_id User.
		 * @param list<string> $events  Notification types whose email was turned off.
		 */
		do_action( 'eorb_notifications_unsubscribed', $user_id, $events );
	}

	/**
	 * `admin_post(_nopriv)_eorb_unsubscribe`.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the HMAC token is the check: the link is used from an email, signed out.
		$user  = isset( $_GET['u'] ) ? sanitize_text_field( wp_unslash( $_GET['u'] ) ) : '';
		$types = isset( $_GET['e'] ) ? sanitize_text_field( wp_unslash( $_GET['e'] ) ) : '';
		$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		$link = self::verify( $user, $types, $token );
		nocache_headers();

		if ( null === $link ) {
			wp_die( esc_html__( 'This unsubscribe link isn’t valid. Change your email preferences in your profile instead.', 'editorialorbit' ), esc_html__( 'Unsubscribe', 'editorialorbit' ), array( 'response' => 400 ) );
		}

		$types  = EventTypes::all();
		$labels = array_map( static fn( string $e ): string => (string) ( $types[ $e ]['label'] ?? $e ), $link['events'] );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'POST' === $method ) {
			$this->apply( $link['user_id'], $link['events'] );
			wp_die(
				'<p>' . esc_html__( 'You won’t get these emails any more:', 'editorialorbit' ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $labels ) ) . '</li></ul><p>' . esc_html__( 'You still see them under the bell in EditorialOrbit. Turn email back on in your profile.', 'editorialorbit' ) . '</p>',
				esc_html__( 'Unsubscribed', 'editorialorbit' ),
				array( 'response' => 200 )
			);
		}

		$action = add_query_arg(
			array(
				'action' => self::ACTION,
				'u'      => $link['user_id'],
				'e'      => implode( ',', $link['events'] ),
				't'      => $token,
			),
			admin_url( 'admin-post.php' )
		);
		wp_die(
			'<p>' . esc_html__( 'Stop these EditorialOrbit emails?', 'editorialorbit' ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $labels ) ) . '</li></ul>'
			. '<form method="post" action="' . esc_url( $action ) . '"><input type="hidden" name="List-Unsubscribe" value="One-Click" /><p><button type="submit" class="button button-primary">' . esc_html__( 'Unsubscribe', 'editorialorbit' ) . '</button></p></form>',
			esc_html__( 'Unsubscribe', 'editorialorbit' ),
			array( 'response' => 200 )
		);
	}
}
