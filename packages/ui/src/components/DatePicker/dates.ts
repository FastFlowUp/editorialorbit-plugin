/**
 * Calendar-date maths on `YYYY-MM-DD` strings (site dates, never browser-local `Date`s).
 * Arithmetic runs in UTC, so no time zone or daylight saving change can shift a day.
 */
import type { DateAdapter } from '../../provider/dateAdapter';
import { dateTimeFormat } from '../../internal/intl';

const pad = ( value: number, length = 2 ) =>
	String( value ).padStart( length, '0' );

export const toYmd = ( date: Date ): string =>
	`${ pad( date.getUTCFullYear(), 4 ) }-${ pad(
		date.getUTCMonth() + 1
	) }-${ pad( date.getUTCDate() ) }`;

export function fromYmd( ymd: string ): Date {
	const [ year, month, day ] = ymd.slice( 0, 10 ).split( '-' ).map( Number );
	return new Date( Date.UTC( year, month - 1, day ) );
}

export const isYmd = ( value: unknown ): value is string =>
	typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test( value );

export function addDays( ymd: string, days: number ): string {
	const date = fromYmd( ymd );
	date.setUTCDate( date.getUTCDate() + days );
	return toYmd( date );
}

/** Same day in another month, clamped to its last day (31 Jan + 1 → 28 Feb). */
export function addMonths( ymd: string, months: number ): string {
	const date = fromYmd( ymd );
	const day = date.getUTCDate();
	date.setUTCDate( 1 );
	date.setUTCMonth( date.getUTCMonth() + months );
	const last = new Date(
		Date.UTC( date.getUTCFullYear(), date.getUTCMonth() + 1, 0 )
	).getUTCDate();
	date.setUTCDate( Math.min( day, last ) );
	return toYmd( date );
}

export const startOfMonth = ( ymd: string ): string =>
	`${ ymd.slice( 0, 7 ) }-01`;

export function startOfWeek( ymd: string, weekStartsOn: number ): string {
	const offset = ( fromYmd( ymd ).getUTCDay() - weekStartsOn + 7 ) % 7;
	return addDays( ymd, -offset );
}

export const sameMonth = ( a: string, b: string ) =>
	a.slice( 0, 7 ) === b.slice( 0, 7 );

/** Six weeks of days covering the month of `ymd`. */
export function monthGrid( ymd: string, weekStartsOn: number ): string[][] {
	let day = startOfWeek( startOfMonth( ymd ), weekStartsOn );
	const weeks: string[][] = [];
	for ( let week = 0; week < 6; week++ ) {
		const row: string[] = [];
		for ( let index = 0; index < 7; index++ ) {
			row.push( day );
			day = addDays( day, 1 );
		}
		weeks.push( row );
	}
	return weeks;
}

/** Formats a calendar date in `locale` (UTC, so the day never moves). */
export const formatYmd = (
	ymd: string,
	locale: string,
	options: Intl.DateTimeFormatOptions
): string =>
	dateTimeFormat( locale, { ...options, timeZone: 'UTC' } ).format(
		fromYmd( ymd )
	);

/** Minutes the zone is ahead of UTC at `instant`. */
function zoneOffset( instant: number, timeZone: string ): number {
	const parts = dateTimeFormat( 'en-US', {
		timeZone,
		hourCycle: 'h23',
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
	} ).formatToParts( new Date( instant ) );
	const get = ( type: string ) =>
		Number( parts.find( ( part ) => part.type === type )?.value ?? 0 );
	const asUtc = Date.UTC(
		get( 'year' ),
		get( 'month' ) - 1,
		get( 'day' ),
		get( 'hour' ),
		get( 'minute' )
	);
	return Math.round( ( asUtc - instant ) / 60000 );
}

/** The instant of a wall-clock `YYYY-MM-DDTHH:mm` in `timeZone`. */
export function wallToInstant( wall: string, timeZone: string ): Date {
	const [ date, time = '00:00' ] = wall.split( 'T' );
	const [ hour, minute ] = time.split( ':' ).map( Number );
	const base = fromYmd( date ).getTime() + ( hour * 60 + minute ) * 60000;
	let instant = base - zoneOffset( base, timeZone ) * 60000;
	// Once more, in case the first guess crossed a daylight saving change.
	instant = base - zoneOffset( instant, timeZone ) * 60000;
	return new Date( instant );
}

/** Display text through the adapter: the site's format and time zone. */
export function formatValue(
	value: string,
	adapter: DateAdapter,
	withTime: boolean
): string {
	if ( withTime && value.includes( 'T' ) ) {
		return adapter.format(
			wallToInstant( value, adapter.timeZone ),
			'datetime'
		);
	}
	// Noon on the day: inside the same calendar day in every zone from UTC-12 to +11.
	return adapter.format(
		wallToInstant( `${ value.slice( 0, 10 ) }T12:00`, adapter.timeZone ),
		'date'
	);
}

/** "9:5", "09:05", "9am", "9.30 pm" → "09:05"; undefined if it isn't a time. */
export function parseTime( text: string ): string | undefined {
	const match = /^\s*(\d{1,2})(?:[:.h](\d{1,2}))?\s*(am|pm|a|p)?\s*$/i.exec(
		text
	);
	if ( ! match ) {
		return undefined;
	}
	let hour = Number( match[ 1 ] );
	const meridiem = match[ 3 ]?.toLowerCase();
	if ( meridiem ) {
		if ( hour < 1 || hour > 12 ) {
			return undefined;
		}
		hour = ( hour % 12 ) + ( meridiem.startsWith( 'p' ) ? 12 : 0 );
	}
	const minute = Number( match[ 2 ] ?? 0 );
	if ( hour > 23 || minute > 59 ) {
		return undefined;
	}
	return `${ pad( hour ) }:${ pad( minute ) }`;
}
