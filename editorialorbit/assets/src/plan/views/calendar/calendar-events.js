/**
 * Tasks as Orbit UI Calendar events (SCR-PLAN-01; EO-PLAN-001, 003, 009, 040).
 *
 * - Planning shows a task on its planned date; Scheduled on its publish date (published,
 *   else the scheduled post date, else the planned date: the date `scheduled_mode=1`
 *   filters on) and only for Scheduled and Published tasks.
 * - A day lists all-day tasks first, then the rest by time on the site's clock.
 * - Who can move what (EO-PLAN-003): people who can edit the task; never a Published task.
 *   A Scheduled task moved without the publish capability leaves Scheduled (TC-PLAN-003d).
 */
import { __, sprintf } from '@wordpress/i18n';
import { taskStatusSlug } from '../../../common/components/TaskCard';
import { wallTime } from './calendar-dates';

/** Statuses Orbit UI draws itself; others take their colour from Settings › Statuses. */
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/** Statuses the Scheduled mode shows (the server's `scheduled_mode` filter). */
export const SCHEDULED_STATUSES = [ 'scheduled', 'published' ];

/**
 * The date a task shows on in a mode, or null (Planning: the "No date" tray).
 *
 * @param {Object} task Task.
 * @param {string} mode `planning` or `scheduled`.
 * @return {string|null} ISO date-time.
 */
export function taskDate( task, mode ) {
	if ( mode === 'scheduled' ) {
		if ( ! SCHEDULED_STATUSES.includes( task?.status ) ) {
			return null;
		}
		return (
			task.published_at || task.scheduled_at || task.planned_at || null
		);
	}
	return task?.planned_at || null;
}

/**
 * Whether this person may drag the task to another day (EO-PLAN-003, TC-PLAN-003f/j).
 * A Scheduled task moves for anyone who can edit it: without the publish right the
 * server moves the date and takes it out of Scheduled (TC-PLAN-003d).
 *
 * @param {Object} task Task.
 * @return {boolean} True when it can move.
 */
export function canMove( task ) {
	return !! task?.can?.edit && task.status !== 'published';
}

/**
 * One task as a Calendar event; the task and its time ride along for the chip.
 *
 * @param {Object}   task             Task.
 * @param {string}   iso              The date it shows on.
 * @param {Object}   options
 * @param {string}   options.mode     Mode.
 * @param {string}   options.timeZone Site time zone.
 * @param {Object[]} options.statuses `meta.statuses` (`{slug, label, color}`).
 * @return {Object|null} Event (`{id, date, title, status, …, task, time}`), or null.
 */
export function toEvent( task, iso, { mode, timeZone, statuses = [] } ) {
	const wall = iso ? wallTime( iso, timeZone ) : null;
	const allDay = mode === 'planning' && !! task.planned_all_day;
	const status = taskStatusSlug( task );
	const custom = BUILT_IN.includes( status )
		? null
		: statuses.find( ( entry ) => entry.slug === status );
	return {
		id: String( task.id ),
		date: wall ? wall.day : '',
		title:
			task.display_title ||
			task.title ||
			__( 'Untitled', 'editorialorbit' ),
		status,
		statusLabel: custom?.label || undefined,
		statusColor: custom?.color || undefined,
		flag: task.is_overdue ? 'overdue' : undefined,
		campaignColor: task.campaign?.color || undefined,
		href: task.page_url || undefined,
		movable: canMove( task ),
		time: wall && ! allDay ? wall.time.slice( 0, 5 ) : '',
		task,
	};
}

/**
 * The events of the visible tasks, in the order a day lists them: by day, all-day first,
 * then by time, then by title.
 *
 * @param {Object[]} tasks   Tasks.
 * @param {Object}   options See toEvent().
 * @return {Object[]} Events.
 */
export function toEvents( tasks, options ) {
	return tasks
		.map( ( task ) => {
			const iso = taskDate( task, options.mode );
			return iso ? toEvent( task, iso, options ) : null;
		} )
		.filter( Boolean )
		.sort(
			( a, b ) =>
				a.date.localeCompare( b.date ) ||
				( a.time ? 1 : 0 ) - ( b.time ? 1 : 0 ) ||
				a.time.localeCompare( b.time ) ||
				a.title.localeCompare( b.title )
		);
}

/**
 * The "No date" tray: tasks without a planned date, newest first (EO-PLAN-009).
 *
 * @param {Object[]} tasks   Tasks from `unscheduled=1`.
 * @param {Object}   options See toEvent().
 * @return {Object[]} Events.
 */
export function trayEvents( tasks, options ) {
	return tasks
		.filter( ( task ) => ! task.planned_at && task.status !== 'published' )
		.sort(
			( a, b ) =>
				String( b.created_at || '' ).localeCompare(
					String( a.created_at || '' )
				) || b.id - a.id
		)
		.map( ( task ) => toEvent( task, null, options ) );
}

/**
 * The sentence for a refused or failed move (SCR-PLAN-01 "Error").
 *
 * @param {any} error What `updateTask` rejected with (`{code, message, data}`).
 * @return {string} Message.
 */
export function moveErrorMessage( error ) {
	const code = error?.code || '';
	if ( code === 'eorb_publish_gate' ) {
		return __( 'Needs approval before publishing', 'editorialorbit' );
	}
	if ( code === 'rest_invalid_param' ) {
		const params = error?.data?.params || {};
		const first = params.planned_at || Object.values( params )[ 0 ];
		if ( typeof first === 'string' && first ) {
			return first;
		}
	}
	const known = [
		'eorb_no_publish_cap',
		'eorb_published_locked',
		'eorb_transition_invalid',
		'eorb_conflict',
		'rest_forbidden',
	];
	if ( known.includes( code ) && error?.message ) {
		return error.message;
	}
	return __( 'Couldn’t move the task. Try again.', 'editorialorbit' );
}

/**
 * The toast after a move: "Moved to 12 Nov", "Rescheduled for 12 Nov, 09:00" or
 * "Date cleared".
 *
 * @param {Object}      task    The task as it was.
 * @param {string|null} dayText "12 Nov", or null when the date was cleared.
 * @param {string}      time    `HH:mm` ('' for all-day).
 * @return {string} Message.
 */
export function movedMessage( task, dayText, time ) {
	if ( ! dayText ) {
		return __( 'Date cleared', 'editorialorbit' );
	}
	if ( task?.status === 'scheduled' ) {
		return sprintf(
			/* translators: %s: date and time, e.g. "12 Nov, 09:00". */
			__( 'Rescheduled for %s', 'editorialorbit' ),
			time ? `${ dayText }, ${ time }` : dayText
		);
	}
	return sprintf(
		/* translators: %s: date, e.g. "12 Nov". */
		__( 'Moved to %s', 'editorialorbit' ),
		dayText
	);
}
