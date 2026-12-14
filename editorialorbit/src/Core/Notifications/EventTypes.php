<?php
/**
 * Every notification event: key, setting label, defaults and copy (02-design/notifications.md §3, §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * The single source of event types (R25, R73, R600). User events (25) can be switched per channel in
 * Settings › General and in Profile; admin alerts are always sent in-app and by email.
 *
 * Copy uses `{placeholders}` filled from the notification's data at render time, in the
 * reader's locale. `{actor}`, `{site}` and `{task}` are always available.
 *
 * @phpstan-type EventType array{label: string, default_in_app: bool, default_email: bool, group: string, email_locked: bool, preference_key: string, in_app: string, subject: string, body: string, button: string}
 */
final class EventTypes {

	public const GROUP_USER  = 'user';
	public const GROUP_ADMIN = 'admin';

	/**
	 * User events and their email default ("Email default" column of notifications.md §3).
	 * In-app is on for every one. 25 events (R73, R600); the parked intake keys are left out (R41).
	 *
	 * @var array<string, bool>
	 */
	public const USER_EMAIL_DEFAULTS = array(
		'assigned'                => true,
		'reassigned_away'         => false,
		'mentioned'               => true,
		'comment_reply'           => false,
		'submitted_for_review'    => true,
		'withdrawn'               => false,
		'approved'                => true,
		'changes_requested'       => true,
		'sent_back'               => true,
		'skipped'                 => false,
		'approval_reset'          => true,
		'due_soon'                => true,
		'overdue'                 => true,
		'escalated'               => true,
		'scheduled'               => false,
		'published'               => false,
		'publish_blocked'         => true,
		'gate_overridden'         => true,
		'brief_started'           => false,
		'watched_task_changed'    => false,
		'campaign_health_changed' => true,
		'publish_target_failed'   => true,
		'site_post_changed'       => true,
		'brand_check_issues'      => false,
		'agent_disconnected'      => true,
	);

	/**
	 * Admin alerts (notifications.md §4): always in-app and email, no per-user switch.
	 *
	 * @var list<string>
	 */
	public const ADMIN_ALERTS = array(
		'asset_expiring',
		'storage_errors',
		'storage_paused',
		'bulk_offload_done',
		'ai_cap_80',
		'google_reconnect',
		'sync_failing',
		'publishing_paused',
		'sso_certificate_expiring',
		'sso_metadata_failed',
		'sso_emergency_login',
		'sso_sign_in_failures',
		'sso_work_unassigned',
		'scim_errors',
		'sso_off_plan_changed',
		'agent_connected',
		'agent_rate_limited',
		'agent_access_changed',
		'license_changed',
		'import_finished',
		'instance_changed',
	);

	/**
	 * User events whose email can't be turned off (R19: `gate_overridden`).
	 *
	 * @var list<string>
	 */
	public const EMAIL_LOCKED = array( 'gate_overridden' );

	/**
	 * Events that follow another event's preference (R94): the Pro "send back to a step" is the
	 * same thing to people as "Ask for changes", so `sent_back` has no row of its own and reads
	 * and writes the `changes_requested` switches in Settings, Profile and `/me/preferences`.
	 *
	 * @var array<string, string>
	 */
	public const PREFERENCE_ALIASES = array( 'sent_back' => 'changes_requested' );

	/**
	 * Events about a comment: their queued email is dropped once the comment is read in-app
	 * (notifications.md §2, "Quiet when reading").
	 *
	 * @var list<string>
	 */
	public const QUIET_WHEN_READ = array( 'mentioned', 'comment_reply' );

	/**
	 * Events the drawer's Mentions tab shows (R139): someone wrote to you in a comment, by
	 *
	 * @mention or by replying to your comment.
	 *
	 * @var list<string>
	 */
	public const MENTIONS = array( 'mentioned', 'comment_reply' );

	/**
	 * Every event type, filtered through `eorb_notification_event_types`.
	 *
	 * @return array<string, EventType>
	 */
	public static function all(): array {
		$types = array();
		foreach ( self::definitions() as $key => $copy ) {
			$admin         = in_array( $key, self::ADMIN_ALERTS, true );
			$types[ $key ] = array(
				'label'          => $copy[0],
				'default_in_app' => true,
				'default_email'  => $admin ? true : ( self::USER_EMAIL_DEFAULTS[ $key ] ?? false ),
				'group'          => $admin ? self::GROUP_ADMIN : self::GROUP_USER,
				'email_locked'   => $admin || in_array( $key, self::EMAIL_LOCKED, true ),
				'preference_key' => self::PREFERENCE_ALIASES[ $key ] ?? $key,
				'in_app'         => $copy[1],
				'subject'        => $copy[2],
				'body'           => $copy[3],
				'button'         => $copy[4] ?? '',
			);
		}

		/**
		 * Filters the notification event types. Pro and add-ons add their own here.
		 *
		 * @param array<string, array> $types key => {label, default_in_app, default_email, group: user|admin, email_locked, preference_key, in_app, subject, body, button}.
		 */
		$filtered = (array) apply_filters( 'eorb_notification_event_types', $types );

		return self::normalise( $filtered );
	}

	/**
	 * One event type, or null when unknown.
	 *
	 * @param string $key Event key.
	 * @return EventType|null
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Whether the key is a known event.
	 *
	 * @param string $key Event key.
	 */
	public static function exists( string $key ): bool {
		return null !== self::get( $key );
	}

	/**
	 * User events (the ones people can switch), key => email default.
	 *
	 * @return array<string, bool>
	 */
	public static function email_defaults(): array {
		$defaults = array();
		foreach ( self::all() as $key => $type ) {
			if ( self::GROUP_USER === $type['group'] && $key === $type['preference_key'] ) {
				$defaults[ $key ] = $type['default_email'];
			}
		}

		return $defaults;
	}

	/**
	 * User events whose email can't be turned off.
	 *
	 * @return list<string>
	 */
	public static function email_locked_events(): array {
		$keys = array();
		foreach ( self::all() as $key => $type ) {
			if ( self::GROUP_USER === $type['group'] && $key === $type['preference_key'] && $type['email_locked'] ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * The preference row an event follows (itself unless it is an alias, R94).
	 *
	 * @param string $key Event key.
	 */
	public static function preference_key( string $key ): string {
		$type = self::get( $key );

		return null === $type ? $key : $type['preference_key'];
	}

	/**
	 * Fill `{placeholders}` from data. Unknown placeholders become empty.
	 *
	 * @param string               $template Copy with placeholders.
	 * @param array<string, mixed> $vars     Placeholder values.
	 */
	public static function fill( string $template, array $vars ): string {
		$text = (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( array $found ) use ( $vars ): string {
				$value = $vars[ $found[1] ] ?? '';
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';

				// A task saved without a title still reads as a sentence, never `"" is due`.
				if ( 'task' === $found[1] && '' === $value ) {
					return __( 'Untitled task', 'editorialorbit' );
				}

				return $value;
			},
			$template
		);

		return trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $text ) );
	}

	/**
	 * Keep filtered entries with the right shape; fill missing keys.
	 *
	 * @param array<mixed> $types Filtered types.
	 * @return array<string, EventType>
	 */
	private static function normalise( array $types ): array {
		$clean = array();
		$types = array_filter( $types, static fn( $type, $key ): bool => is_string( $key ) && is_array( $type ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $key ), ARRAY_FILTER_USE_BOTH );
		foreach ( $types as $key => $type ) {
			$group         = self::GROUP_ADMIN === ( $type['group'] ?? '' ) ? self::GROUP_ADMIN : self::GROUP_USER;
			$clean[ $key ] = array(
				'label'          => (string) ( $type['label'] ?? $key ),
				'default_in_app' => (bool) ( $type['default_in_app'] ?? true ),
				'default_email'  => (bool) ( $type['default_email'] ?? false ),
				'group'          => $group,
				'email_locked'   => self::GROUP_ADMIN === $group || (bool) ( $type['email_locked'] ?? false ),
				'preference_key' => self::alias_target( $key, $type['preference_key'] ?? $key, $types ),
				'in_app'         => (string) ( $type['in_app'] ?? '' ),
				'subject'        => (string) ( $type['subject'] ?? '' ),
				'body'           => (string) ( $type['body'] ?? '' ),
				'button'         => (string) ( $type['button'] ?? '' ),
			);
		}

		return $clean;
	}

	/**
	 * A valid preference row for an event: another user event that isn't an alias itself, else the event.
	 *
	 * @param string       $key    Event key.
	 * @param mixed        $target Requested preference key.
	 * @param array<mixed> $types  All filtered types.
	 */
	private static function alias_target( string $key, $target, array $types ): string {
		if ( ! is_string( $target ) || $target === $key || ! isset( $types[ $target ] ) || ! is_array( $types[ $target ] ) ) {
			return $key;
		}
		$own = $types[ $target ]['preference_key'] ?? $target;

		return $own === $target ? $target : $key;
	}

	/**
	 * Copy per event: [setting label, in-app copy, email subject (after "[TSK-41] ", "[CPN-3] " or "[{site}] ", R172), email body, button].
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4?: string}>
	 */
	private static function definitions(): array {
		return array(
			// User events (§3).
			'assigned'                 => array(
				__( 'A task is assigned to me', 'editorialorbit' ),
				__( '{actor} gave you "{task}" ({step})', 'editorialorbit' ),
				__( 'New task for you: {task}', 'editorialorbit' ),
				__( '{actor} gave you the {step} step on "{task}". It\'s due {due}.', 'editorialorbit' ),
			),
			'reassigned_away'          => array(
				__( 'A task is moved to someone else', 'editorialorbit' ),
				__( '{actor} moved "{task}" to {new_assignee}', 'editorialorbit' ),
				__( '{task} moved to {new_assignee}', 'editorialorbit' ),
				__( '{actor} moved the {step} step to {new_assignee}. You don\'t need to do anything.', 'editorialorbit' ),
			),
			'mentioned'                => array(
				__( 'Someone mentions me', 'editorialorbit' ),
				__( '{actor} mentioned you on "{task}"', 'editorialorbit' ),
				__( '{actor} mentioned you on {task}', 'editorialorbit' ),
				__( '"{comment}"', 'editorialorbit' ),
				__( 'Reply', 'editorialorbit' ),
			),
			'comment_reply'            => array(
				__( 'Someone replies to my comment', 'editorialorbit' ),
				__( '{actor} replied to your comment on "{task}"', 'editorialorbit' ),
				__( 'New reply on {task}', 'editorialorbit' ),
				__( '"{comment}"', 'editorialorbit' ),
				__( 'Reply', 'editorialorbit' ),
			),
			'submitted_for_review'     => array(
				__( 'A task is ready for my approval', 'editorialorbit' ),
				__( '"{task}" is ready for your approval', 'editorialorbit' ),
				__( 'Ready for your approval: {task}', 'editorialorbit' ),
				__( '{actor} submitted "{task}" for your approval. It\'s planned for {planned_date}.', 'editorialorbit' ),
				__( 'Review the task', 'editorialorbit' ),
			),
			'withdrawn'                => array(
				__( 'A task is taken out of review', 'editorialorbit' ),
				__( '{actor} took "{task}" out of review', 'editorialorbit' ),
				__( '{task} no longer needs your approval', 'editorialorbit' ),
				__( 'You don\'t need to review it now.', 'editorialorbit' ),
			),
			'approved'                 => array(
				__( 'My task is approved', 'editorialorbit' ),
				__( '{actor} approved "{task}"', 'editorialorbit' ),
				__( 'Approved: {task}', 'editorialorbit' ),
				__( '{actor} approved "{task}". It\'s ready to schedule.', 'editorialorbit' ),
			),
			'changes_requested'        => array(
				__( 'Someone asks for changes on my task', 'editorialorbit' ),
				__( '{actor} asked for changes on "{task}"', 'editorialorbit' ),
				__( 'Changes needed: {task}', 'editorialorbit' ),
				__( '{actor} asked for changes on "{task}": "{comment}".', 'editorialorbit' ),
			),
			'sent_back'                => array(
				__( 'Someone asks for changes on my task', 'editorialorbit' ),
				__( '{actor} asked for changes on "{task}" and sent it back to {step}', 'editorialorbit' ),
				__( 'Changes needed: {task}', 'editorialorbit' ),
				__( '{actor} sent "{task}" back to {step}: "{comment}".', 'editorialorbit' ),
			),
			'skipped'                  => array(
				__( 'A step is skipped', 'editorialorbit' ),
				__( '{actor} skipped {step} on "{task}"', 'editorialorbit' ),
				__( 'Step skipped: {task}', 'editorialorbit' ),
				__( 'Reason: "{comment}".', 'editorialorbit' ),
			),
			'approval_reset'           => array(
				__( 'A task needs approval again', 'editorialorbit' ),
				__( '"{task}" changed after it was approved, so it needs approval again', 'editorialorbit' ),
				__( 'Needs approval again: {task}', 'editorialorbit' ),
				__( '"{task}" was edited after it was approved, so it\'s back in review.', 'editorialorbit' ),
			),
			'due_soon'                 => array(
				__( 'My task is due soon', 'editorialorbit' ),
				__( '"{task}" is due {relative}', 'editorialorbit' ),
				__( 'Due soon: {task}', 'editorialorbit' ),
				__( 'The {step} step is due {due}.', 'editorialorbit' ),
			),
			'overdue'                  => array(
				__( 'My task is overdue', 'editorialorbit' ),
				__( '"{task}" is overdue', 'editorialorbit' ),
				__( 'Overdue: {task}', 'editorialorbit' ),
				__( 'The {step} step was due {due}.', 'editorialorbit' ),
			),
			'escalated'                => array(
				__( 'A task I look after is overdue', 'editorialorbit' ),
				__( '"{task}" is {n} days overdue ({assignee})', 'editorialorbit' ),
				__( 'Overdue for {n} days: {task}', 'editorialorbit' ),
				__( '{assignee}\'s {step} step was due {due}.', 'editorialorbit' ),
			),
			'scheduled'                => array(
				__( 'My task is scheduled', 'editorialorbit' ),
				__( '"{task}" will publish on {date}', 'editorialorbit' ),
				__( 'Scheduled: {task}', 'editorialorbit' ),
				__( '{actor} scheduled "{task}" for {date}.', 'editorialorbit' ),
			),
			'published'                => array(
				__( 'My task is published', 'editorialorbit' ),
				__( '"{task}" is published', 'editorialorbit' ),
				__( 'Published: {task}', 'editorialorbit' ),
				__( '"{task}" is live: {permalink}', 'editorialorbit' ),
			),
			'publish_blocked'          => array(
				__( 'A scheduled task couldn\'t publish', 'editorialorbit' ),
				__( '"{task}" didn\'t publish because it needs approval again', 'editorialorbit' ),
				__( 'Not published: {task}', 'editorialorbit' ),
				__( 'The publish time passed, but "{task}" needs approval again, so it\'s back in review.', 'editorialorbit' ),
			),
			'gate_overridden'          => array(
				__( 'A task is published without approval', 'editorialorbit' ),
				__( '{actor} published "{task}" without approval', 'editorialorbit' ),
				__( 'Published without approval: {task}', 'editorialorbit' ),
				__( '{actor} published "{task}" without approval. Reason: "{reason}". This is in the activity log.', 'editorialorbit' ),
			),
			'brief_started'            => array(
				__( 'Someone starts writing from my brief', 'editorialorbit' ),
				__( '{actor} started writing "{task}"', 'editorialorbit' ),
				__( 'Writing started: {task}', 'editorialorbit' ),
				__( '{actor} started writing "{task}".', 'editorialorbit' ),
			),
			'watched_task_changed'     => array(
				__( 'A task I follow changes', 'editorialorbit' ),
				__( '"{task}", which you follow: {change}', 'editorialorbit' ),
				__( 'Update on {task}', 'editorialorbit' ),
				__( '{change_sentence}.', 'editorialorbit' ),
			),
			'campaign_health_changed'  => array(
				__( 'A campaign I own or follow changes health', 'editorialorbit' ),
				__( '{campaign} is now {health}', 'editorialorbit' ),
				__( '{campaign} is {health}', 'editorialorbit' ),
				__( '{campaign} changed from {old_health} to {health}: {reason}.', 'editorialorbit' ),
				__( 'Open the campaign', 'editorialorbit' ),
			),
			'publish_target_failed'    => array(
				__( 'A task couldn\'t publish to a site', 'editorialorbit' ),
				__( '"{task}" couldn\'t publish to {target_site}', 'editorialorbit' ),
				__( 'Couldn\'t publish to {target_site}: {task}', 'editorialorbit' ),
				__( '{target_site} didn\'t accept "{task}". We tried {n} times. Open the task to try again or check the connection.', 'editorialorbit' ),
			),
			'site_post_changed'        => array(
				__( 'Someone changes my post on a site', 'editorialorbit' ),
				__( 'Someone changed "{task}" on {target_site}', 'editorialorbit' ),
				__( 'Changed on {target_site}: {task}', 'editorialorbit' ),
				__( '{editor_name} changed "{task}" on {target_site} at {time}. Open the task to keep their change or update the site from EditorialOrbit.', 'editorialorbit' ),
			),
			'brand_check_issues'       => array(
				__( 'The automatic brand-voice check finds issues', 'editorialorbit' ),
				__( 'Brand voice: {n} things to look at in "{task}"', 'editorialorbit' ),
				__( 'Brand voice notes on {task}', 'editorialorbit' ),
				__( 'The check found {n} things to look at. They\'re in the Steps panel.', 'editorialorbit' ),
			),
			'agent_disconnected'       => array(
				__( 'An agent I connected is disconnected', 'editorialorbit' ),
				__( '{actor} disconnected {agent}', 'editorialorbit' ),
				__( '{agent} is disconnected', 'editorialorbit' ),
				__( '{agent} can\'t work for you on {site} any more. Connect it again from your AI app if you still need it.', 'editorialorbit' ),
			),
			// Admin alerts (§4).
			'asset_expiring'           => array(
				__( 'Files expire soon', 'editorialorbit' ),
				__( '{n} files expire in the next 14 days', 'editorialorbit' ),
				__( '{n} files expire soon', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'See where they\'re used', 'editorialorbit' ),
			),
			'storage_errors'           => array(
				__( 'Files couldn\'t be moved to storage', 'editorialorbit' ),
				__( '{n} files couldn\'t be moved to storage', 'editorialorbit' ),
				__( '{n} files couldn\'t be moved to storage', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Storage & CDN', 'editorialorbit' ),
			),
			'storage_paused'           => array(
				__( 'Moving files to storage has stopped', 'editorialorbit' ),
				__( 'Moving files to storage has stopped. Check your storage keys.', 'editorialorbit' ),
				__( 'Moving files to storage has stopped', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Storage & CDN', 'editorialorbit' ),
			),
			'bulk_offload_done'        => array(
				__( 'Finished moving files', 'editorialorbit' ),
				__( 'Finished moving files: {done} moved, {failed} couldn\'t be moved', 'editorialorbit' ),
				__( 'Finished moving files to storage', 'editorialorbit' ),
				__( '{done} moved, {failed} couldn\'t be moved.', 'editorialorbit' ),
			),
			'ai_cap_80'                => array(
				__( 'AI use is at 80% of the monthly limit', 'editorialorbit' ),
				__( 'AI use is at 80% of this month\'s limit', 'editorialorbit' ),
				__( 'AI use at 80% of this month\'s limit', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open AI settings', 'editorialorbit' ),
			),
			'google_reconnect'         => array(
				__( 'Reconnect Google', 'editorialorbit' ),
				__( 'Reconnect Google to keep reports up to date', 'editorialorbit' ),
				__( 'Reconnect Google to keep reports up to date', 'editorialorbit' ),
				__( 'Reports stopped updating at {time}.', 'editorialorbit' ),
				__( 'Reconnect Google', 'editorialorbit' ),
			),
			'sync_failing'             => array(
				__( 'Reports aren\'t updating', 'editorialorbit' ),
				__( 'Reports couldn\'t update from Google 3 times in a row', 'editorialorbit' ),
				__( 'Reports aren\'t updating', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Analytics connection', 'editorialorbit' ),
			),
			'publishing_paused'        => array(
				__( 'Publishing is paused or resumed', 'editorialorbit' ),
				__( '{actor} {change}', 'editorialorbit' ),
				__( '{title}', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Settings', 'editorialorbit' ),
			),
			'sso_certificate_expiring' => array(
				__( 'A sign-in certificate expires soon', 'editorialorbit' ),
				__( '{connection}\'s security certificate expires on {date}', 'editorialorbit' ),
				__( 'Single sign-on certificate expires {date}', 'editorialorbit' ),
				__( 'Add the new certificate from {provider} before {date}, or people won\'t be able to sign in.', 'editorialorbit' ),
			),
			'sso_metadata_failed'      => array(
				__( 'Single sign-on settings couldn\'t update', 'editorialorbit' ),
				__( 'Couldn\'t update {connection} from {provider}', 'editorialorbit' ),
				__( 'Couldn\'t update single sign-on settings', 'editorialorbit' ),
				__( 'Sign-in still works with the last settings we read. Check the metadata address.', 'editorialorbit' ),
			),
			'sso_emergency_login'      => array(
				__( 'Emergency sign-in used', 'editorialorbit' ),
				__( '{user} used the emergency sign-in', 'editorialorbit' ),
				__( 'Emergency sign-in used', 'editorialorbit' ),
				__( '{details} If this wasn\'t planned, change that account\'s password now.', 'editorialorbit' ),
			),
			'sso_sign_in_failures'     => array(
				__( 'Sign-in problems', 'editorialorbit' ),
				__( '{person} couldn\'t sign in 10 times in 15 minutes', 'editorialorbit' ),
				__( 'Sign-in problems for {person}', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
			),
			'sso_work_unassigned'      => array(
				__( 'Tasks need a new owner', 'editorialorbit' ),
				__( '{n} tasks from {person} need a new owner', 'editorialorbit' ),
				__( '{n} tasks need a new owner', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
			),
			'scim_errors'              => array(
				__( 'Automatic account updates are failing', 'editorialorbit' ),
				__( 'Automatic account updates from {provider} are failing', 'editorialorbit' ),
				__( 'Automatic account updates are failing', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
			),
			'sso_off_plan_changed'     => array(
				__( 'Single sign-on is off', 'editorialorbit' ),
				__( 'Single sign-on is off because your plan changed', 'editorialorbit' ),
				__( 'Single sign-on is off', 'editorialorbit' ),
				__( 'Everyone can sign in with a password again. Your settings are kept.', 'editorialorbit' ),
			),
			'agent_connected'          => array(
				__( 'An agent is connected', 'editorialorbit' ),
				__( '{person} connected {agent}', 'editorialorbit' ),
				__( '{agent} can now work for {person}', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Agents', 'editorialorbit' ),
			),
			'agent_rate_limited'       => array(
				__( 'An agent is calling too often', 'editorialorbit' ),
				__( '{agent} (for {person}) is calling too often', 'editorialorbit' ),
				__( 'An agent is calling too often', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Open Agents', 'editorialorbit' ),
			),
			'agent_access_changed'     => array(
				__( 'Agent access changed', 'editorialorbit' ),
				__( '{actor} {change}', 'editorialorbit' ),
				__( 'Agent access changed', 'editorialorbit' ),
				__( '{actor} {change}.', 'editorialorbit' ),
				__( 'Open Agents', 'editorialorbit' ),
			),
			'license_changed'          => array(
				__( 'Your license changed', 'editorialorbit' ),
				__( 'Your license changed: {modules} turned off', 'editorialorbit' ),
				__( 'Your EditorialOrbit Pro license changed', 'editorialorbit' ),
				__( '{modules} turned off. Your data is kept.', 'editorialorbit' ),
				__( 'Open License', 'editorialorbit' ),
			),
			'import_finished'          => array(
				__( 'Import finished', 'editorialorbit' ),
				__( 'Import finished: {created} imported, {failed} couldn\'t be imported', 'editorialorbit' ),
				__( 'Import finished', 'editorialorbit' ),
				__( '{created} imported, {failed} couldn\'t be imported.', 'editorialorbit' ),
				__( 'See the results', 'editorialorbit' ),
			),
			'instance_changed'         => array(
				__( 'This site\'s address changed', 'editorialorbit' ),
				__( '{title}', 'editorialorbit' ),
				__( '{title}', 'editorialorbit' ),
				__( '{details}', 'editorialorbit' ),
				__( 'Choose what this site is', 'editorialorbit' ),
			),
		);
	}
}
