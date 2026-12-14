/**
 * Pure helpers for Home (SCR-CORE-05): the Show value in the URL, due groups, the plain
 * hint under each row, the greeting and the short relative times. No React, no requests,
 * so they're unit-tested on their own.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Show values in the URL (`&show=`, IA §1) and the `GET /home` tab each one loads.
 */
export const SHOW_TABS = {
	mine: 'my_work',
	team: 'team',
	following: 'watching',
};

export const DEFAULT_SHOW = 'mine';

/**
 * The Show value from a query string; unknown or missing values mean "mine".
 *
 * @param {string} search `location.search`.
 * @return {string} `mine`, `team` or `following`.
 */
export function showFromSearch( search ) {
	const value = new URLSearchParams( search || '' ).get( 'show' );
	return value && SHOW_TABS[ value ] ? value : DEFAULT_SHOW;
}

/**
 * The page URL for a Show value. "mine" is the default, so it drops `&show=`.
 *
 * @param {string} href Current URL.
 * @param {string} show Show value.
 * @return {string} The URL to put in history.
 */
export function urlForShow( href, show ) {
	const url = new URL( href );
	if ( show === DEFAULT_SHOW ) {
		url.searchParams.delete( 'show' );
	} else {
		url.searchParams.set( 'show', show );
	}
	return url.toString();
}

/**
 * The Show options, in order (ux-guidelines §2: Mine / My team / Following).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function showOptions() {
	return [
		{ value: 'mine', label: __( 'Mine', 'editorialorbit' ) },
		{ value: 'team', label: __( 'My team', 'editorialorbit' ) },
		{ value: 'following', label: __( 'Following', 'editorialorbit' ) },
	];
}

/**
 * `YYYY-MM-DD` plus a number of days.
 *
 * @param {string} ymd  Date.
 * @param {number} days Days to add.
 * @return {string} Date.
 */
export function addDays( ymd, days ) {
	const date = new Date( `${ ymd }T00:00:00Z` );
	date.setUTCDate( date.getUTCDate() + days );
	return date.toISOString().slice( 0, 10 );
}

/**
 * The first day of next week (`YYYY-MM-DD`), so "this week" is every date before it.
 *
 * @param {string} today        Today, `YYYY-MM-DD`, in the site's zone.
 * @param {number} weekStartsOn 0 = Sunday … 6 = Saturday.
 * @return {string} Date.
 */
export function nextWeekStart( today, weekStartsOn ) {
	const day = new Date( `${ today }T00:00:00Z` ).getUTCDay();
	const days = ( weekStartsOn - day + 7 ) % 7 || 7;
	return addDays( today, days );
}

/**
 * Group tasks as Due today (overdue included) · This week · Later (SCR-CORE-05). Tasks
 * without a due date sit at the end of Later. The order inside a group is kept (the REST
 * order puts Needs changes first, then the due date).
 *
 * @param {Object[]} tasks              Tasks (Task shape).
 * @param {Object}   dates              Site dates.
 * @param {string}   dates.today        Today, `YYYY-MM-DD`.
 * @param {number}   dates.weekStartsOn First day of the week.
 * @param {Function} dates.toLocalDate  ISO date-time → `YYYY-MM-DD` in the site's zone.
 * @return {Array<{key: string, label: string, tasks: Object[]}>} Non-empty groups.
 */
export function groupByDue( tasks, { today, weekStartsOn, toLocalDate } ) {
	const weekEnd = nextWeekStart( today, weekStartsOn );
	const groups = {
		today: [],
		week: [],
		later: [],
		none: [],
	};

	for ( const task of tasks ) {
		const due = task.due_at ? toLocalDate( task.due_at ) : null;
		if ( task.is_overdue || ( due && due <= today ) ) {
			groups.today.push( task );
		} else if ( due && due < weekEnd ) {
			groups.week.push( task );
		} else if ( due ) {
			groups.later.push( task );
		} else {
			groups.none.push( task );
		}
	}

	return [
		{
			key: 'today',
			label: __( 'Due today', 'editorialorbit' ),
			tasks: groups.today,
		},
		{
			key: 'week',
			label: __( 'This week', 'editorialorbit' ),
			tasks: groups.week,
		},
		{
			key: 'later',
			label: __( 'Later', 'editorialorbit' ),
			tasks: [ ...groups.later, ...groups.none ],
		},
	].filter( ( group ) => group.tasks.length > 0 );
}

/**
 * Whether a task is overdue: the flag from the server, or a due date before today.
 *
 * @param {Object}   task        Task.
 * @param {string}   today       Today, `YYYY-MM-DD`.
 * @param {Function} toLocalDate ISO → local date.
 * @return {boolean} Overdue.
 */
export function isOverdue( task, today, toLocalDate ) {
	if ( task.is_overdue ) {
		return true;
	}
	return Boolean( task.due_at ) && toLocalDate( task.due_at ) < today;
}

/**
 * The step assignees' names, when the run gives them.
 *
 * @param {Object} step Current step.
 * @param {Object} task Task (for author steps).
 * @return {string[]} Names.
 */
function assigneeNames( step, task ) {
	return ( step?.assignees || [] )
		.map( ( assignee ) =>
			assignee?.type === 'author' ? task?.author?.name : assignee?.name
		)
		.filter( ( name ) => typeof name === 'string' && name );
}

/**
 * Whether the current step is the user's: assigned to them by ID, or an author step on
 * their own task.
 *
 * @param {Object} task   Task.
 * @param {number} userId Current user.
 * @return {boolean} Theirs.
 */
function isMyStep( task, userId ) {
	const assignees = task.run?.current_step?.assignees || [];
	return assignees.some(
		( assignee ) =>
			( assignee?.type === 'user' &&
				Number( assignee.id ?? assignee.value ) === userId ) ||
			( assignee?.type === 'author' && task.author?.id === userId )
	);
}

/**
 * The plain hint under a row ("Your step: Draft", "Waiting for Priya", "Needs changes",
 * "Publishes 12 Dec, 09:00"), with why the task is here when it isn't obvious.
 *
 * @param {Object}   task                   Task (Task shape).
 * @param {Object}   context                Context.
 * @param {number}   context.userId         Current user.
 * @param {string}   context.show           Show value.
 * @param {Function} context.formatDateTime ISO → short date and time.
 * @return {string} Hint.
 */
export function rowHint( task, { userId, show, formatDateTime } ) {
	const step = task.run?.current_step;

	// `scheduled_at` is the post's publish date; older responses only have `planned_at`.
	const publishesAt = task.scheduled_at || task.planned_at;
	if ( task.status === 'scheduled' && publishesAt ) {
		return sprintf(
			/* translators: %s: publish date and time, e.g. "12 Dec, 09:00". */
			__( 'Publishes %s', 'editorialorbit' ),
			formatDateTime( publishesAt )
		);
	}

	if ( task.is_sent_back ) {
		return task.changes_requested_by?.name
			? sprintf(
					/* translators: %s: who asked for changes, e.g. "Priya Shah". */
					__( '%s asked for changes', 'editorialorbit' ),
					task.changes_requested_by.name
			  )
			: __( 'Changes were asked for', 'editorialorbit' );
	}

	if ( step?.is_approval ) {
		if ( task.author?.id !== userId && task.can?.approve ) {
			return __( 'You’re the approver', 'editorialorbit' );
		}
		const names = assigneeNames( step, task );
		return names.length
			? sprintf(
					/* translators: %s: who approves next, e.g. "Priya Shah". */
					__( 'Waiting for %s', 'editorialorbit' ),
					names.join( ', ' )
			  )
			: __( 'Waiting for approval', 'editorialorbit' );
	}

	if (
		step &&
		( isMyStep( task, userId ) ||
			( show === 'mine' && ! step.is_approval ) )
	) {
		return sprintf(
			/* translators: %s: step name, e.g. "Write". */
			__( 'Your step: %s', 'editorialorbit' ),
			step.name
		);
	}

	if ( step ) {
		const names = assigneeNames( step, task );
		if ( names.length ) {
			return sprintf(
				/* translators: %s: who works on the task now. */
				__( 'Waiting for %s', 'editorialorbit' ),
				names.join( ', ' )
			);
		}
		return sprintf(
			/* translators: %s: step name. */
			__( 'Step: %s', 'editorialorbit' ),
			step.name
		);
	}

	if ( task.assignee?.id === userId ) {
		return __( 'You’re the assignee', 'editorialorbit' );
	}
	if ( task.author?.id === userId ) {
		return __( 'You’re the author', 'editorialorbit' );
	}
	if ( task.assignee?.name ) {
		return sprintf(
			/* translators: %s: assignee name. */
			__( 'Assigned to %s', 'editorialorbit' ),
			task.assignee.name
		);
	}
	return '';
}

/**
 * The row's status: "Needs changes" when it was sent back, else its own status.
 *
 * @param {Object} task Task.
 * @return {{slug: string, label: string}} Status.
 */
export function rowStatus( task ) {
	if ( task.is_sent_back ) {
		return {
			slug: 'needs-changes',
			label: __( 'Needs changes', 'editorialorbit' ),
		};
	}
	return { slug: task.status, label: task.status_label || task.status };
}

/**
 * "Good morning" · "Good afternoon" · "Good evening" for an hour of the day (site zone).
 *
 * @param {number} hour 0–23.
 * @param {string} name First name or display name.
 * @return {string} Greeting.
 */
export function greeting( hour, name ) {
	let text;
	if ( hour < 12 ) {
		/* translators: %s: the person's name. */
		text = __( 'Good morning, %s', 'editorialorbit' );
	} else if ( hour < 18 ) {
		/* translators: %s: the person's name. */
		text = __( 'Good afternoon, %s', 'editorialorbit' );
	} else {
		/* translators: %s: the person's name. */
		text = __( 'Good evening, %s', 'editorialorbit' );
	}
	return sprintf( text, name );
}

/**
 * Which parts of Home can speak while `GET /home` has failed and nothing came back (R295):
 * the lead line, the setup checklist and Recently viewed would otherwise claim "Nothing is
 * due yet", "0 of 0 done" and "nothing opened yet" about data that never arrived. Only the
 * My tasks block shows the error with Try again.
 *
 * @param {string}      status `loading`, `ready` or `error` (My tasks).
 * @param {Object|null} home   The last `GET /home` answer.
 * @return {{lead: boolean, setup: boolean, recent: boolean}} Parts to show.
 */
export function homeParts( status, home ) {
	const failed = status === 'error' && ! home;
	const waiting = status === 'loading' && ! home;
	return { lead: ! failed && ! waiting, setup: ! failed, recent: ! failed };
}

/**
 * The line under the greeting: it sums up the first block in plain words.
 *
 * @param {Object}  facts           What Home knows.
 * @param {number}  facts.approvals Tasks waiting for my approval.
 * @param {number}  facts.dueToday  My tasks due today (overdue included).
 * @param {number}  facts.myWork    My tasks in all.
 * @param {boolean} facts.setupOpen The setup checklist shows with steps left.
 * @return {string} Lead.
 */
export function leadLine( { approvals, dueToday, myWork, setupOpen } ) {
	if ( approvals > 0 ) {
		return sprintf(
			/* translators: %d: number of tasks. */
			_n(
				'%d task is waiting for your approval.',
				'%d tasks are waiting for your approval.',
				approvals,
				'editorialorbit'
			),
			approvals
		);
	}
	if ( dueToday > 0 ) {
		return sprintf(
			/* translators: %d: number of tasks. */
			_n(
				'You have %d task due today.',
				'You have %d tasks due today.',
				dueToday,
				'editorialorbit'
			),
			dueToday
		);
	}
	if ( setupOpen ) {
		return __(
			'Finish setting up when you have a minute.',
			'editorialorbit'
		);
	}
	if ( myWork > 0 ) {
		return __( 'Nothing is due today.', 'editorialorbit' );
	}
	return __( 'Nothing is due yet.', 'editorialorbit' );
}

/**
 * A short "how long ago": "Just now", "10 min", "2 h", "Yesterday", "Fri", "6 Nov".
 *
 * @param {string}   iso        When.
 * @param {number}   now        Now, in milliseconds.
 * @param {Function} formatDay  ISO → weekday name ("Fri").
 * @param {Function} formatDate ISO → short date ("6 Nov").
 * @return {string} Relative time.
 */
export function shortAgo( iso, now, formatDay, formatDate ) {
	if ( ! iso ) {
		return '';
	}
	const minutes = Math.floor( ( now - new Date( iso ).getTime() ) / 60000 );
	if ( minutes < 1 ) {
		return __( 'Just now', 'editorialorbit' );
	}
	if ( minutes < 60 ) {
		/* translators: %d: minutes ago, shown short ("10 min"). */
		return sprintf( __( '%d min', 'editorialorbit' ), minutes );
	}
	const hours = Math.floor( minutes / 60 );
	if ( hours < 24 ) {
		/* translators: %d: hours ago, shown short ("2 h"). */
		return sprintf( __( '%d h', 'editorialorbit' ), hours );
	}
	if ( hours < 48 ) {
		return __( 'Yesterday', 'editorialorbit' );
	}
	if ( hours < 24 * 7 ) {
		return formatDay( iso );
	}
	return formatDate( iso );
}

/**
 * The first word of a display name, for the greeting.
 *
 * @param {string} name Display name.
 * @return {string} First name.
 */
export function firstName( name ) {
	const trimmed = String( name || '' ).trim();
	return trimmed.split( /\s+/ )[ 0 ] || trimmed;
}

/**
 * The post preview link for a task (`?p=&preview=true`), from the wp-admin URL.
 *
 * @param {string} adminUrl `admin_url()`.
 * @param {Object} task     Task.
 * @return {string|null} URL, or null without a post.
 */
export function previewUrl( adminUrl, task ) {
	if ( ! task.post_id || ! adminUrl ) {
		return null;
	}
	const site = String( adminUrl ).replace( /wp-admin\/?$/, '' );
	return `${ site }?p=${ task.post_id }&preview=true`;
}
