/**
 * Dates in the site's (or workspace's) time zone and format (EO-DS-013).
 *
 * Components never do their own time-zone maths: they ask the adapter. In WordPress
 * `mount()` passes `wpDateAdapter()` (site time zone and date format through
 * `@wordpress/date`); the default below uses the browser's `Intl`.
 */
import { dateTimeFormat } from '../internal/intl';

export type DateStyle = 'date' | 'time' | 'datetime';

export interface DateAdapter {
	/** IANA time zone name, or a UTC offset such as `+01:00`. */
	timeZone: string;
	/** BCP 47 locale for weekday and month names. */
	locale: string;
	/** First day of the week, 0 = Sunday … 6 = Saturday. */
	weekStartsOn: number;
	/** Formats a date for display in the configured style and time zone. */
	format: ( value: Date | string | number, style?: DateStyle ) => string;
	/** Today in the configured time zone as `YYYY-MM-DD`. */
	today: () => string;
	/** The calendar date of an instant in the configured time zone as `YYYY-MM-DD`. */
	toLocalDate: ( value: Date | string | number ) => string;
}

const STYLES: Record< DateStyle, Intl.DateTimeFormatOptions > = {
	date: { year: 'numeric', month: 'short', day: 'numeric' },
	time: { hour: 'numeric', minute: '2-digit' },
	datetime: {
		year: 'numeric',
		month: 'short',
		day: 'numeric',
		hour: 'numeric',
		minute: '2-digit',
	},
};

const toDate = ( value: Date | string | number ): Date =>
	value instanceof Date ? value : new Date( value );

/**
 * The default adapter: browser locale and time zone through `Intl`.
 */
export function createIntlDateAdapter( {
	timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone,
	locale = Intl.DateTimeFormat().resolvedOptions().locale,
	weekStartsOn = 1,
}: Partial<
	Pick< DateAdapter, 'timeZone' | 'locale' | 'weekStartsOn' >
> = {} ): DateAdapter {
	const toLocalDate = ( value: Date | string | number ): string => {
		const parts = dateTimeFormat( 'en-CA', {
			timeZone,
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
		} ).formatToParts( toDate( value ) );
		const get = ( type: string ) =>
			parts.find( ( part ) => part.type === type )?.value ?? '';
		return `${ get( 'year' ) }-${ get( 'month' ) }-${ get( 'day' ) }`;
	};
	return {
		timeZone,
		locale,
		weekStartsOn,
		format: ( value, style = 'date' ) =>
			dateTimeFormat( locale, {
				...STYLES[ style ],
				timeZone,
			} ).format( toDate( value ) ),
		today: () => toLocalDate( new Date() ),
		toLocalDate,
	};
}
