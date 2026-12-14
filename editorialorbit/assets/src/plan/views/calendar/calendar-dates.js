/**
 * Calendar date maths in the site time zone (CORE rule 5, TC-PLAN-002b): the visible range
 * as `GET /tasks?start&end` instants, a task's wall time, and the new `planned_at` when a
 * task moves to another day with its time kept (EO-PLAN-003).
 *
 * Days are `YYYY-MM-DD` strings and their maths runs in UTC, so no browser time zone or
 * daylight saving change moves a day. `timeZone` is the date adapter's: an IANA name
 * (`Europe/London`) or a UTC offset (`+05:30`) for sites set to a manual offset.
 */
import { dayToInstant } from '../../../common/dates';

const DAY_MS = 86400000;
const OFFSET = /^([+-])(\d{2}):(\d{2})$/;
const DAY = /^\d{4}-\d{2}-\d{2}$/;

/**
 * Whether a value is a `YYYY-MM-DD` day.
 *
 * @param {any} value Value.
 * @return {boolean} True for a day.
 */
export const isDay = ( value ) =>
	typeof value === 'string' && DAY.test( value );

/**
 * A day plus whole days.
 *
 * @param {string} day  `YYYY-MM-DD`.
 * @param {number} days Days to add (negative goes back).
 * @return {string} `YYYY-MM-DD`.
 */
export function addDays( day, days ) {
	const time = Date.parse( `${ day }T00:00:00Z` ) + days * DAY_MS;
	return new Date( time ).toISOString().slice( 0, 10 );
}

/**
 * The first day of the week a day is in.
 *
 * @param {string} day          `YYYY-MM-DD`.
 * @param {number} weekStartsOn 0 = Sunday … 6 = Saturday.
 * @return {string} `YYYY-MM-DD`.
 */
export function startOfWeek( day, weekStartsOn = 0 ) {
	const weekday = new Date( `${ day }T00:00:00Z` ).getUTCDay();
	return addDays( day, -( ( weekday - weekStartsOn + 7 ) % 7 ) );
}

/**
 * The days a month or week grid shows: a month is drawn as whole weeks, so the range runs
 * from the week of the 1st to six weeks later (the grid never shows more).
 *
 * @param {string} anchor       Any day in the period.
 * @param {string} range        `month` or `week`.
 * @param {number} weekStartsOn 0 = Sunday … 6 = Saturday.
 * @return {{first: string, last: string}} First and last day shown.
 */
export function visibleDays( anchor, range, weekStartsOn = 0 ) {
	if ( range === 'week' ) {
		const first = startOfWeek( anchor, weekStartsOn );
		return { first, last: addDays( first, 6 ) };
	}
	const first = startOfWeek( `${ anchor.slice( 0, 7 ) }-01`, weekStartsOn );
	return { first, last: addDays( first, 41 ) };
}

/**
 * Minutes east of UTC of a fixed offset, or null for an IANA name.
 *
 * @param {string} timeZone Time zone.
 * @return {number|null} Minutes.
 */
function fixedOffset( timeZone ) {
	const match = OFFSET.exec( timeZone || '' );
	if ( ! match ) {
		return null;
	}
	const minutes = Number( match[ 2 ] ) * 60 + Number( match[ 3 ] );
	return match[ 1 ] === '-' ? -minutes : minutes;
}

const formatters = new Map();

/**
 * The wall-clock parts of an instant in a time zone.
 *
 * @param {number} ms       Milliseconds since the epoch.
 * @param {string} timeZone Time zone.
 * @return {{year: number, month: number, day: number, hour: number, minute: number, second: number}} Parts.
 */
function zoneParts( ms, timeZone ) {
	const offset = fixedOffset( timeZone );
	if ( offset !== null || ! timeZone ) {
		const shifted = new Date( ms + ( offset || 0 ) * 60000 );
		return {
			year: shifted.getUTCFullYear(),
			month: shifted.getUTCMonth() + 1,
			day: shifted.getUTCDate(),
			hour: shifted.getUTCHours(),
			minute: shifted.getUTCMinutes(),
			second: shifted.getUTCSeconds(),
		};
	}
	let format = formatters.get( timeZone );
	if ( ! format ) {
		try {
			format = new Intl.DateTimeFormat( 'en-US', {
				timeZone,
				hourCycle: 'h23',
				year: 'numeric',
				month: '2-digit',
				day: '2-digit',
				hour: '2-digit',
				minute: '2-digit',
				second: '2-digit',
			} );
		} catch {
			return zoneParts( ms, '' );
		}
		formatters.set( timeZone, format );
	}
	const parts = {};
	format.formatToParts( new Date( ms ) ).forEach( ( part ) => {
		if ( part.type !== 'literal' ) {
			parts[ part.type ] = Number( part.value );
		}
	} );
	return {
		year: parts.year,
		month: parts.month,
		day: parts.day,
		hour: parts.hour % 24,
		minute: parts.minute,
		second: parts.second,
	};
}

/**
 * How far a time zone is ahead of UTC at an instant, in milliseconds.
 *
 * @param {number} ms       Instant.
 * @param {string} timeZone Time zone.
 * @return {number} Offset.
 */
function offsetAt( ms, timeZone ) {
	const p = zoneParts( ms, timeZone );
	const asUtc = Date.UTC(
		p.year,
		p.month - 1,
		p.day,
		p.hour,
		p.minute,
		p.second
	);
	return asUtc - Math.floor( ms / 1000 ) * 1000;
}

const pad = ( value ) => String( value ).padStart( 2, '0' );

/**
 * An instant's day and time on the site's clock.
 *
 * @param {string} iso      ISO date-time.
 * @param {string} timeZone Time zone.
 * @return {{day: string, time: string}|null} `YYYY-MM-DD` and `HH:mm:ss`, or null.
 */
export function wallTime( iso, timeZone ) {
	const ms = Date.parse( iso || '' );
	if ( ! Number.isFinite( ms ) ) {
		return null;
	}
	const p = zoneParts( ms, timeZone );
	return {
		day: `${ p.year }-${ pad( p.month ) }-${ pad( p.day ) }`,
		time: `${ pad( p.hour ) }:${ pad( p.minute ) }:${ pad( p.second ) }`,
	};
}

/**
 * A day and time on the site's clock as a UTC instant. Across a daylight saving change the
 * offset after the change is used, so a skipped hour lands just after it.
 *
 * @param {string} day      `YYYY-MM-DD`.
 * @param {string} time     `HH:mm` or `HH:mm:ss`.
 * @param {string} timeZone Time zone.
 * @return {string} ISO date-time in UTC (`…Z`).
 */
export function zonedToIso( day, time, timeZone ) {
	const [ hour = 0, minute = 0, second = 0 ] = String( time || '' )
		.split( ':' )
		.map( Number );
	const [ year, month, date ] = day.split( '-' ).map( Number );
	const wall = Date.UTC( year, month - 1, date, hour, minute, second );
	let ms = wall - offsetAt( wall, timeZone );
	const retry = wall - offsetAt( ms, timeZone );
	if ( retry !== ms ) {
		ms = retry;
	}
	return new Date( ms ).toISOString().replace( /\.\d{3}Z$/, 'Z' );
}

/**
 * `GET /tasks` bounds for the days shown: midnight of the first day to the last second of
 * the last, on the site's clock.
 *
 * @param {{first: string, last: string}} days     Days shown.
 * @param {string}                        timeZone Time zone.
 * @return {{start: string, end: string}} ISO instants.
 */
export function rangeBounds( { first, last }, timeZone ) {
	return {
		start: zonedToIso( first, '00:00:00', timeZone ),
		end: zonedToIso( last, '23:59:59', timeZone ),
	};
}

/**
 * The calendar's range narrowed by the Filters "Date range" (both are `GET /tasks` bounds).
 *
 * @param {{start?: string, end?: string}} filter From the filters (may be empty).
 * @param {{start: string, end: string}}   range  The visible range.
 * @return {{start: string, end: string}} The overlap (start after end when they don't meet).
 */
export function narrowRange( filter, range ) {
	const later = ( a, b ) =>
		a && Date.parse( a ) > Date.parse( b ) ? a : b;
	const earlier = ( a, b ) =>
		a && Date.parse( a ) < Date.parse( b ) ? a : b;
	return {
		start: later( filter?.start, range.start ),
		end: earlier( filter?.end, range.end ),
	};
}

/**
 * The new planned date when a task moves to a day: the same time of day on the site's
 * clock, or a dateless day for all-day tasks and tasks that had no date (the tray).
 *
 * @param {Object} task     Task (`planned_at`, `planned_all_day`).
 * @param {string} day      `YYYY-MM-DD`.
 * @param {string} timeZone Time zone.
 * @return {{planned_at: string, planned_all_day: boolean}} Changes for `PATCH /tasks/{id}`.
 */
export function plannedOnDay( task, day, timeZone ) {
	const current = task?.planned_at
		? wallTime( task.planned_at, timeZone )
		: null;
	if ( ! current || task.planned_all_day ) {
		return { planned_at: dayToInstant( day ), planned_all_day: true };
	}
	return {
		planned_at: zonedToIso( day, current.time, timeZone ),
		planned_all_day: false,
	};
}
