<?php
/**
 * Builds notification emails: subject, HTML and text (notifications.md §5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Refs;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One notification → one email with its own subject and body; several for the same task →
 * one grouped email listing each event with its time. Plain, accessible HTML with a text
 * alternative, no remote images, no tracking. Call it inside the recipient's locale.
 *
 * @phpstan-import-type Row from NotificationRepository
 * @phpstan-type Email array{to: string, subject: string, html: string, text: string, link: string}
 */
class EmailRenderer {

	public const SUBJECT_MAX = 78;

	/**
	 * The chip and top-edge tone per event (R995): good news is success, something to act on
	 * soon is warning, something that failed or bypassed a rule is danger; the rest stay neutral.
	 * Events added through `eorb_notification_event_types` are neutral.
	 *
	 * @var array<string, string>
	 */
	public const TONES = array(
		'approved'                 => 'success',
		'scheduled'                => 'success',
		'published'                => 'success',
		'bulk_offload_done'        => 'success',
		'import_finished'          => 'success',
		'changes_requested'        => 'warning',
		'sent_back'                => 'warning',
		'approval_reset'           => 'warning',
		'due_soon'                 => 'warning',
		'overdue'                  => 'warning',
		'escalated'                => 'warning',
		'site_post_changed'        => 'warning',
		'brand_check_issues'       => 'warning',
		'agent_disconnected'       => 'warning',
		'asset_expiring'           => 'warning',
		'storage_errors'           => 'warning',
		'ai_cap_80'                => 'warning',
		'google_reconnect'         => 'warning',
		'sync_failing'             => 'warning',
		'publishing_paused'        => 'warning',
		'sso_certificate_expiring' => 'warning',
		'sso_metadata_failed'      => 'warning',
		'sso_sign_in_failures'     => 'warning',
		'sso_work_unassigned'      => 'warning',
		'sso_off_plan_changed'     => 'warning',
		'agent_rate_limited'       => 'warning',
		'license_changed'          => 'warning',
		'instance_changed'         => 'warning',
		'publish_blocked'          => 'danger',
		'gate_overridden'          => 'danger',
		'publish_target_failed'    => 'danger',
		'storage_paused'           => 'danger',
		'sso_emergency_login'      => 'danger',
		'scim_errors'              => 'danger',
	);

	/**
	 * Build the email for a recipient and their notifications (oldest first).
	 *
	 * @param WP_User $user          Recipient.
	 * @param array   $notifications Notifications in one group.
	 * @phpstan-param list<Row> $notifications
	 * @return Email
	 */
	public function render( WP_User $user, array $notifications ): array {
		$first = $notifications[0];
		$vars  = $this->vars( $first );
		$link  = $vars['link'];
		$ref   = $vars['ref'];

		if ( 1 === count( $notifications ) ) {
			$type     = EventTypes::get( $first['event_type'] );
			$template = (string) ( $type['subject'] ?? '' );
			$subject  = $this->subject( $template, $vars );
			$heading  = EventTypes::fill( $template, $vars );
			$line     = EventTypes::fill( (string) ( $type['body'] ?? '' ), $vars );
			$body     = '' !== $line ? array( array( 'p' => $line ) ) : array();
			if ( in_array( $first['event_type'], EventTypes::MENTIONS, true ) && '' !== ( $vars['comment'] ?? '' ) ) {
				// The heading says who wrote; the comment reads as a quote, not a line in quote marks.
				$body = array( array( 'quote' => $vars['comment'] ) );
			}
			$button  = (string) ( $type['button'] ?? '' );
			$preview = $line;
		} else {
			$count = count( $notifications );
			if ( null === $first['task_id'] ) {
				// Only a task's group shares one reference; other groups keep `[{site}]`.
				$vars['ref'] = '';
			}
			/* translators: %d: number of updates (2 or more). Keep {task} as it is. */
			$template = sprintf( _n( '%d update on {task}', '%d updates on {task}', $count, 'editorialorbit' ), $count );
			$subject  = $this->subject( $template, $vars );
			$heading  = EventTypes::fill( $template, $vars );
			$items    = array();
			foreach ( $notifications as $notification ) {
				$type = EventTypes::get( $notification['event_type'] );
				$text = EventTypes::fill( (string) ( $type['in_app'] ?? '' ), $this->vars( $notification ) );
				if ( '' !== $text ) {
					$items[] = array(
						'meta' => $this->time( $notification['created_at'] ),
						'text' => $text,
					);
				}
			}
			$body    = array() !== $items ? array( array( 'list' => $items ) ) : array();
			$button  = '';
			$preview = implode( ' · ', array_map( static fn( array $i ): string => $i['text'], $items ) );
		}

		if ( '' === $button ) {
			$button = null !== $first['task_id'] ? __( 'Open the task', 'editorialorbit' ) : __( 'Open EditorialOrbit', 'editorialorbit' );
		}

		$content = array(
			'subject'   => $subject,
			'preheader' => mb_substr( $preview, 0, 140 ),
			'heading'   => '' !== trim( $heading ) ? $heading : $subject,
			'body'      => $body,
			'action'    => array(
				'label' => $button,
				'url'   => $link,
			),
			'footer'    => $this->footer( $user, $notifications, $vars['site'] ),
		);
		$tone    = 1 === count( $notifications ) ? ( self::TONES[ $first['event_type'] ] ?? 'neutral' ) : 'neutral';
		if ( '' !== $ref ) {
			$content['eyebrow'] = array(
				'text' => $ref,
				'tone' => $tone,
			);
		} elseif ( EventTypes::GROUP_ADMIN === ( EventTypes::get( $first['event_type'] )['group'] ?? '' ) ) {
			$content['eyebrow'] = array(
				'text' => __( 'Admin alert', 'editorialorbit' ),
				'tone' => $tone,
			);
		}

		$email = EmailLayout::render( $content, $vars['site'] );

		return array(
			'to'      => (string) $user->user_email,
			'subject' => $subject,
			'html'    => $email['html'],
			'text'    => $email['text'],
			'link'    => $link,
		);
	}

	/**
	 * `[TSK-41] {What happened}` for a task (`[CPN-3] …` for a campaign, R172), `[{site}] …` for
	 * everything else; at most 78 characters, the task title shortened with "…".
	 *
	 * @param string                $template Subject copy without the bracketed prefix.
	 * @param array<string, string> $vars     Placeholder values (`ref` picks the prefix).
	 */
	public function subject( string $template, array $vars ): string {
		$template = ( '' !== ( $vars['ref'] ?? '' ) ? '[{ref}] ' : '[{site}] ' ) . $template;
		$subject  = EventTypes::fill( $template, $vars );
		$over     = mb_strlen( $subject ) - self::SUBJECT_MAX;

		if ( $over > 0 && '' !== ( $vars['task'] ?? '' ) && false !== strpos( $template, '{task}' ) ) {
			$keep         = max( 1, mb_strlen( $vars['task'] ) - $over - 1 );
			$vars['task'] = rtrim( mb_substr( $vars['task'], 0, $keep ) ) . '…';
			$subject      = EventTypes::fill( $template, $vars );
		}

		if ( mb_strlen( $subject ) > self::SUBJECT_MAX ) {
			$subject = mb_substr( $subject, 0, self::SUBJECT_MAX - 1 ) . '…';
		}

		return $subject;
	}

	/**
	 * Placeholder values for one notification: its data, plus actor, site, task, ref and link.
	 * `ref` is `TSK-{task_id}`, `CPN-{object_id}` for a campaign, or '' (R172).
	 *
	 * @param array $notification Notification.
	 * @phpstan-param Row $notification
	 * @return array<string, string>
	 */
	public function vars( array $notification ): array {
		$vars = array();
		foreach ( $notification['data'] as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$vars[ (string) $key ] = (string) $value;
			}
		}

		$actor = $notification['actor_id'] > 0 ? get_userdata( $notification['actor_id'] ) : false;

		$vars['actor'] = $vars['actor'] ?? ( false !== $actor ? (string) $actor->display_name : __( 'Someone', 'editorialorbit' ) );
		$vars['site']  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$vars['task']  = $vars['task'] ?? '';
		$vars['ref']   = self::ref( $notification );
		$vars['link']  = self::absolute_link( $notification['link'] );

		return $vars;
	}

	/**
	 * The reference a notification is about (R172): its task, else its campaign, else ''.
	 *
	 * @param array $notification Notification.
	 * @phpstan-param Row $notification
	 */
	public static function ref( array $notification ): string {
		if ( null !== $notification['task_id'] && $notification['task_id'] > 0 ) {
			return Refs::task( $notification['task_id'] );
		}
		if ( 'campaign' === $notification['object_type'] && null !== $notification['object_id'] && $notification['object_id'] > 0 ) {
			return Refs::campaign( $notification['object_id'] );
		}

		return '';
	}

	/**
	 * The drawer heading a notification sits under (R172): `TSK-41 · Pricing explainer`,
	 * `CPN-3 · Launch week`, or null when it isn't about a task or campaign.
	 *
	 * @param array<string, string> $vars Placeholder values from vars().
	 */
	public static function heading( array $vars ): ?string {
		$ref = $vars['ref'] ?? '';
		if ( '' === $ref ) {
			return null;
		}

		return Refs::heading( $ref, str_starts_with( $ref, Refs::CAMPAIGN . '-' ) ? ( $vars['campaign'] ?? '' ) : ( $vars['task'] ?? '' ) );
	}

	/**
	 * Absolute admin URL for an admin-relative link; the dashboard when empty.
	 *
	 * @param string $link Admin-relative link or absolute URL.
	 */
	public static function absolute_link( string $link ): string {
		if ( '' === $link ) {
			return admin_url();
		}
		if ( 1 === preg_match( '#^https?://#i', $link ) ) {
			return $link;
		}

		return admin_url( ltrim( $link, '/' ) );
	}

	/**
	 * Why the email came, and where to change it: the email preferences and a one-click
	 * unsubscribe for these events (neither for emails that can't be turned off).
	 *
	 * @param WP_User $user          Recipient.
	 * @param array   $notifications Notifications.
	 * @param string  $site          Site name.
	 * @phpstan-param list<Row> $notifications
	 * @return array{reason: string, links: list<array{label: string, url: string}>}
	 */
	private function footer( WP_User $user, array $notifications, string $site ): array {
		$locked = false;
		$admin  = false;
		$types  = array();
		foreach ( $notifications as $notification ) {
			$type = EventTypes::get( $notification['event_type'] );
			if ( null === $type ) {
				continue;
			}
			$types[] = $notification['event_type'];
			$locked  = $locked || $type['email_locked'];
			$admin   = $admin || EventTypes::GROUP_ADMIN === $type['group'];
		}

		$reason = $admin
			/* translators: %s: site name. */
			? sprintf( __( 'You get this email because you look after EditorialOrbit on %s.', 'editorialorbit' ), $site )
			/* translators: %s: site name. */
			: sprintf( __( 'You get this email because of your notification choices on %s.', 'editorialorbit' ), $site );

		$links = array();
		if ( ! $locked ) {
			$links[]     = array(
				'label' => __( 'Email preferences', 'editorialorbit' ),
				'url'   => admin_url( 'profile.php#eo-notifications' ),
			);
			$unsubscribe = Unsubscribe::url( (int) $user->ID, $types );
			if ( null !== $unsubscribe ) {
				$links[] = array(
					'label' => __( 'Unsubscribe from these emails', 'editorialorbit' ),
					'url'   => $unsubscribe,
				);
			}
		}

		return array(
			'reason' => $reason,
			'links'  => $links,
		);
	}

	/**
	 * A UTC database time as site time, in the site's time format.
	 *
	 * @param string $utc Database value.
	 */
	private function time( string $utc ): string {
		$timestamp = strtotime( $utc . ' UTC' );

		return (string) wp_date( (string) get_option( 'time_format', 'H:i' ), false === $timestamp ? time() : $timestamp );
	}
}
