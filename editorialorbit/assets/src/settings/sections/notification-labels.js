/**
 * Setting labels of the user notification events (02-design/notifications.md §3, the
 * "Setting label" column; the same strings as Core/Notifications/EventTypes.php, so they
 * share translations). `GET /settings/general` sends event keys only.
 */
import { __ } from '@wordpress/i18n';

/**
 * Events that share one row: the "send back to a step" is the same thing to people as
 * asking for changes, and both have the same label, so one row switches both.
 */
export const LINKED_EVENTS = { sent_back: 'changes_requested' };

/**
 * Events whose email can't be turned off (notifications.md §3).
 */
export const EMAIL_LOCKED_EVENTS = [ 'gate_overridden' ];

/**
 * @return {Object<string, string>} Event key => setting label.
 */
export function notificationLabels() {
	return {
		assigned: __( 'A task is assigned to me', 'editorialorbit' ),
		reassigned_away: __(
			'A task is moved to someone else',
			'editorialorbit'
		),
		mentioned: __( 'Someone mentions me', 'editorialorbit' ),
		comment_reply: __( 'Someone replies to my comment', 'editorialorbit' ),
		submitted_for_review: __(
			'A task is ready for my approval',
			'editorialorbit'
		),
		withdrawn: __( 'A task is taken out of review', 'editorialorbit' ),
		approved: __( 'My task is approved', 'editorialorbit' ),
		changes_requested: __(
			'Someone asks for changes on my task',
			'editorialorbit'
		),
		sent_back: __(
			'Someone asks for changes on my task',
			'editorialorbit'
		),
		skipped: __( 'A step is skipped', 'editorialorbit' ),
		approval_reset: __( 'A task needs approval again', 'editorialorbit' ),
		due_soon: __( 'My task is due soon', 'editorialorbit' ),
		overdue: __( 'My task is overdue', 'editorialorbit' ),
		escalated: __( 'A task I look after is overdue', 'editorialorbit' ),
		scheduled: __( 'My task is scheduled', 'editorialorbit' ),
		published: __( 'My task is published', 'editorialorbit' ),
		publish_blocked: __(
			'A scheduled task couldn’t publish',
			'editorialorbit'
		),
		gate_overridden: __(
			'A task is published without approval',
			'editorialorbit'
		),
		brief_started: __(
			'Someone starts writing from my brief',
			'editorialorbit'
		),
		watched_task_changed: __( 'A task I follow changes', 'editorialorbit' ),
		campaign_health_changed: __(
			'A campaign I own or follow changes health',
			'editorialorbit'
		),
		publish_target_failed: __(
			'A task couldn’t publish to a site',
			'editorialorbit'
		),
		site_post_changed: __(
			'Someone changes my post on a site',
			'editorialorbit'
		),
		brand_check_issues: __(
			'The automatic brand-voice check finds issues',
			'editorialorbit'
		),
		agent_disconnected: __(
			'An agent I connected is disconnected',
			'editorialorbit'
		),
		posts_losing_traffic: __(
			'Posts are losing traffic',
			'editorialorbit'
		),
	};
}

/**
 * Rows for the notifications grid, in the server's order, with linked events folded in.
 *
 * @param {Object<string, {in_app: boolean, email: boolean}>} notifications Current value.
 * @return {Array<{key: string, label: string, keys: string[], emailLocked: boolean}>} Rows.
 */
export function notificationRows( notifications ) {
	const labels = notificationLabels();
	const keys = Object.keys( notifications || {} );
	return keys
		.filter(
			( key ) =>
				! (
					LINKED_EVENTS[ key ] &&
					keys.includes( LINKED_EVENTS[ key ] )
				)
		)
		.map( ( key ) => {
			const linked = Object.keys( LINKED_EVENTS ).filter(
				( other ) =>
					LINKED_EVENTS[ other ] === key && keys.includes( other )
			);
			return {
				key,
				label:
					labels[ key ] ||
					key.charAt( 0 ).toUpperCase() +
						key.slice( 1 ).replace( /_/g, ' ' ),
				keys: [ key, ...linked ],
				emailLocked: EMAIL_LOCKED_EVENTS.includes( key ),
			};
		} );
}

/**
 * The notifications value with one channel of a row switched.
 *
 * @param {Object}   notifications Current value.
 * @param {string[]} keys          The row's event keys.
 * @param {string}   channel       `in_app` or `email`.
 * @param {boolean}  on            New state.
 * @return {Object} New value.
 */
export function switchNotification( notifications, keys, channel, on ) {
	const next = { ...notifications };
	keys.forEach( ( key ) => {
		next[ key ] = { ...next[ key ], [ channel ]: on };
	} );
	return next;
}
