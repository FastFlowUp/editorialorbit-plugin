/**
 * Pure helpers for the bell drawer: grouping by day, the task line, the time label, the bell count text
 * and which inline action an item gets. No DOM, no requests, so Jest covers them directly.
 */

/** Events that carry one inline action (notifications.md §1 rule 10, SCR-CORE-02). */
export const ACTION_APPROVE = 'approve';
export const ACTION_OPEN_TASK = 'open-task';

/** Day groups, newest first (R883): Today, Yesterday, Earlier in the site's timezone. */
export const DAY_GROUPS = [ 'today', 'yesterday', 'earlier' ];

/**
 * Groups notifications by day (R883, supersedes the per-task headings of R172): Today,
 * Yesterday and Earlier, in the site's timezone. Each row names its own task and reference,
 * so a task's items no longer need a heading. Empty groups are left out; order is kept.
 *
 * @param {Array<Object>}                        items Notifications, newest first.
 * @param {(fmt: string, iso: string) => string} date  Formats in the site's timezone.
 * @param {Date}                                 [now] Now.
 * @return {Array<{key: 'today'|'yesterday'|'earlier', items: Array<Object>}>} Groups.
 */
export function groupByDay( items, date, now = new Date() ) {
	const today = date( 'Y-m-d', now.toISOString() );
	const yesterday = date(
		'Y-m-d',
		new Date( now.getTime() - 86400000 ).toISOString()
	);
	const byKey = { today: [], yesterday: [], earlier: [] };
	for ( const item of items ) {
		const day = item.created_at ? date( 'Y-m-d', item.created_at ) : '';
		let key = 'earlier';
		if ( day === today ) {
			key = 'today';
		} else if ( day === yesterday ) {
			key = 'yesterday';
		}
		byKey[ key ].push( item );
	}
	return DAY_GROUPS.filter( ( key ) => byKey[ key ].length ).map(
		( key ) => ( { key, items: byKey[ key ] } )
	);
}

/**
 * The row's task line (R883): `TSK-41 · Pricing explainer` from the item's `heading`, the
 * bare task title as a fallback, or '' for items about neither a task nor a campaign.
 *
 * @param {Object} item Notification.
 * @return {string} Task line.
 */
export function taskLine( item ) {
	return String( item.heading || item.task_title || item.ref || '' );
}

/**
 * Splits the sentence so the actor's name can be bold: `[name, rest]` when the sentence
 * starts with the actor's display name, otherwise `['', sentence]`.
 *
 * @param {Object} item Notification.
 * @return {[string, string]} Name and the rest of the sentence.
 */
export function splitActor( item ) {
	const title = String( item.title || '' );
	const name = item.actor?.name ? String( item.actor.name ) : '';
	if ( name && title.startsWith( name ) ) {
		return [ name, title.slice( name.length ) ];
	}
	return [ '', title ];
}

/**
 * Which inline action an item gets, if any. Approve only on "ready for your approval" (if the
 * step is no longer open the click opens the task instead); publishing problems get "Open task" (there is no retry route in
 * Stage 1, so the task page is where Try again lives).
 *
 * @param {Object} item Notification.
 * @return {string|null} `approve`, `open-task` or null.
 */
export function inlineAction( item ) {
	if ( ! item.task_id ) {
		return null;
	}
	if ( item.event_type === 'submitted_for_review' ) {
		return ACTION_APPROVE;
	}
	if ( item.event_type === 'publish_target_failed' ) {
		return ACTION_OPEN_TASK;
	}
	return null;
}

/**
 * The count bubble text: "99+" above 99, empty at 0.
 *
 * @param {number} count Unread notifications.
 * @return {string} Bubble text.
 */
export function bubbleText( count ) {
	if ( ! count || count < 1 ) {
		return '';
	}
	return count > 99 ? '99+' : String( count );
}

/** The drawer's tabs, in order (R139): Unread · Mentions · All. */
export const TABS = [ 'unread', 'mentions', 'all' ];

/**
 * Which tab opens first: the remembered one, else Unread.
 *
 * @param {string|null} remembered Stored value.
 * @return {'unread'|'mentions'|'all'} Tab id.
 */
export function initialTab( remembered ) {
	return TABS.includes( remembered ) ? remembered : 'unread';
}

/**
 * The list query for a tab (rest-api.md `GET /notifications`): Unread is every unread item,
 * Mentions is `mentioned` and `comment_reply`, read or not, All is everything.
 *
 * @param {string} tab Tab id.
 * @return {{status: 'unread'|'all', type: 'mentions'|'all'}} Store `load()` arguments.
 */
export function tabQuery( tab ) {
	return {
		status: tab === 'unread' ? 'unread' : 'all',
		type: tab === 'mentions' ? 'mentions' : 'all',
	};
}

/**
 * Whether the page URL asks for the drawer (`notifications=open`, the no-JS bell link).
 *
 * @param {string} search `location.search`.
 * @return {boolean} Open on load.
 */
export function urlAsksOpen( search ) {
	return new URLSearchParams( search ).get( 'notifications' ) === 'open';
}

/**
 * The URL without `notifications=open`, so a reload doesn't reopen the drawer.
 *
 * @param {string} href Current URL.
 * @return {string|null} The cleaned URL, or null when there is nothing to remove.
 */
export function urlWithoutOpen( href ) {
	const url = new URL( href );
	if ( ! url.searchParams.has( 'notifications' ) ) {
		return null;
	}
	url.searchParams.delete( 'notifications' );
	return url.toString();
}

/**
 * The item's time label: the time today, the weekday this week, otherwise the date.
 *
 * @param {string}                               iso         `created_at`.
 * @param {Object}                               format      Formatters, so callers pass the site's date functions.
 * @param {(fmt: string, iso: string) => string} format.date Formats in the site's timezone.
 * @param {string}                               format.time Site time format.
 * @param {Date}                                 [now]       Now.
 * @return {string} Label.
 */
export function timeLabel( iso, { date, time }, now = new Date() ) {
	if ( ! iso ) {
		return '';
	}
	const nowIso = now.toISOString();
	const day = date( 'Y-m-d', iso );
	if ( day === date( 'Y-m-d', nowIso ) ) {
		return date( time, iso );
	}
	const ageDays = ( now.getTime() - new Date( iso ).getTime() ) / 86400000;
	return ageDays < 6 ? date( 'D', iso ) : date( 'j M', iso );
}
