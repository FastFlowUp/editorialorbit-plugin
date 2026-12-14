<?php
/**
 * Notification emails handed to the cloud when connected (M8-T10, EO-CLD-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Core\Notifications\Unsubscribe;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_pre_notification_email` (from SendEmailJob): when the site is connected, on a plan and
 * the Notifications switch is on, the rendered email goes to `POST /v1/notifications`; the
 * cloud sends it from its verified sender with the site's reply-to and, through `broadcast`,
 * to the Slack and Teams channels mapped to the event. A delivery the cloud marks `failed`, an
 * unreachable cloud or any refusal leaves the email to `wp_mail()` (null), so nothing is lost
 * (cloud.md §10.4).
 *
 * Each message also carries the recipient's `user_ref` (CloudPush), so the cloud pushes it to the
 * browsers that user signed up, and an `unsubscribe_url` (Unsubscribe, one click, signed), which
 * the cloud sends as `List-Unsubscribe` with `List-Unsubscribe-Post` (R611).
 */
class CloudNotifications {

	/**
	 * Build the hand-off.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * `eorb_pre_notification_email`.
	 *
	 * @param mixed $sent  Null to go on, or whether it was sent.
	 * @param mixed $mail  `{to, subject, message, headers}`.
	 * @param mixed $rows  The notifications in the email.
	 * @param mixed $extra `{text, link, group_key}`.
	 * @return mixed
	 */
	public function filter( $sent, $mail, $rows = array(), $extra = array() ) {
		if ( null !== $sent || ! is_array( $mail ) || ! $this->client->settings()->service_enabled( 'notifications' ) ) {
			return $sent;
		}

		$rows  = is_array( $rows ) ? $rows : array();
		$extra = is_array( $extra ) ? $extra : array();
		$to    = is_string( $mail['to'] ?? null ) ? $mail['to'] : '';
		if ( '' === $to || ! is_email( $to ) ) {
			return $sent;
		}

		$first = is_array( $rows[0] ?? null ) ? $rows[0] : array();
		$event = is_string( $first['event_type'] ?? null ) ? $first['event_type'] : 'notification';
		$group = is_string( $extra['group_key'] ?? null ) ? $extra['group_key'] : '';
		$ids   = array_map( static fn( $row ): string => is_array( $row ) ? (string) ( $row['id'] ?? '' ) : '', $rows );
		$link  = is_string( $extra['link'] ?? null ) ? $extra['link'] : admin_url( 'admin.php?page=eorb-home' );
		$text  = is_string( $extra['text'] ?? null ) ? $extra['text'] : wp_strip_all_tags( (string) ( $mail['message'] ?? '' ) );
		$name  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$user  = (int) ( $first['user_id'] ?? 0 );
		$types = array_values( array_filter( array_map( static fn( $row ): string => is_array( $row ) && is_string( $row['event_type'] ?? null ) ? $row['event_type'] : '', $rows ) ) );
		$unsub = Unsubscribe::url( $user, $types );

		$message = array(
			'channel' => 'email',
			'to'      => $to,
			'subject' => (string) ( $mail['subject'] ?? '' ),
			'text'    => $text,
			'html'    => (string) ( $mail['message'] ?? '' ),
		);
		if ( $user > 0 ) {
			$message['user_ref'] = CloudPush::user_ref( $user );
		}
		if ( null !== $unsub ) {
			$message['unsubscribe_url'] = $unsub;
		}

		$body = array(
			'id'        => 'n_' . substr( hash( 'sha256', home_url( '/' ) . '|' . $group . '|' . implode( ',', $ids ) ), 0, 40 ),
			'event'     => $event,
			'site_name' => '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'reply_to'  => self::reply_to( is_array( $mail['headers'] ?? null ) ? $mail['headers'] : array() ),
			'url'       => $link,
			'messages'  => array( $message ),
			'broadcast' => array(
				'title' => (string) ( $mail['subject'] ?? '' ),
				'text'  => mb_substr( $text, 0, 1000 ),
				'url'   => $link,
			),
		);

		$result = $this->client->request( 'POST', '/v1/notifications', $body );
		if ( ! $result->ok() ) {
			return $sent;
		}

		foreach ( (array) ( $result->body()['deliveries'] ?? array() ) as $delivery ) {
			if ( is_array( $delivery ) && 'email' === ( $delivery['channel'] ?? '' ) && in_array( $delivery['status'] ?? '', array( 'sent', 'queued' ), true ) ) {
				return true;
			}
		}

		// The cloud gave up on the email (`failed`): WordPress sends it.
		return $sent;
	}

	/**
	 * Reply-to: the email's `Reply-To:` header, else the site's admin email.
	 *
	 * @param array<mixed> $headers Header lines.
	 */
	private static function reply_to( array $headers ): string {
		foreach ( $headers as $line ) {
			if ( is_string( $line ) && 1 === preg_match( '/^Reply-To:\s*(.+)$/i', $line, $match ) ) {
				$address = trim( $match[1] );
				if ( is_email( $address ) ) {
					return $address;
				}
			}
		}

		return (string) get_option( 'admin_email' );
	}
}
