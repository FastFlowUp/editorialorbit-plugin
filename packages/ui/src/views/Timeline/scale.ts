/**
 * The Timeline's time scale (components/timeline.md): which days a zoom shows, its
 * columns (periods) and how many pixels a day takes. Dates are site dates
 * (`YYYY-MM-DD`); the maths runs in UTC like the Calendar's.
 */
import {
	addDays,
	addMonths,
	formatYmd,
	fromYmd,
	startOfMonth,
	startOfWeek,
} from '../../components/DatePicker/dates';

export type TimelineZoom = 'week' | 'month' | 'quarter';

/** Pixels per day: `week` shows day columns, `month` weeks, `quarter` months. */
export const DAY_WIDTH: Record< TimelineZoom, number > = {
	week: 40,
	month: 14,
	quarter: 4,
};

/** Days from `from` to `to` (negative when `to` is earlier). */
export const diffDays = ( from: string, to: string ): number =>
	Math.round(
		( fromYmd( to ).getTime() - fromYmd( from ).getTime() ) / 86400000
	);

const endOfMonth = ( ymd: string ) =>
	addDays( addMonths( startOfMonth( ymd ), 1 ), -1 );

/** Widens a window to whole periods of the zoom. */
export function snapRange(
	start: string,
	end: string,
	zoom: TimelineZoom,
	weekStartsOn: number
): { start: string; end: string } {
	const last = end < start ? start : end;
	if ( zoom === 'quarter' ) {
		return { start: startOfMonth( start ), end: endOfMonth( last ) };
	}
	if ( zoom === 'month' ) {
		return {
			start: startOfWeek( start, weekStartsOn ),
			end: addDays( startOfWeek( last, weekStartsOn ), 6 ),
		};
	}
	return { start, end: last };
}

/** The window a zoom opens on: a few weeks, three months or a year around `today`. */
export function defaultRange(
	today: string,
	zoom: TimelineZoom,
	weekStartsOn: number
): { start: string; end: string } {
	if ( zoom === 'quarter' ) {
		return snapRange(
			addMonths( startOfMonth( today ), -3 ),
			addMonths( startOfMonth( today ), 8 ),
			zoom,
			weekStartsOn
		);
	}
	if ( zoom === 'month' ) {
		return snapRange(
			addMonths( startOfMonth( today ), -1 ),
			addDays( addMonths( startOfMonth( today ), 2 ), -1 ),
			zoom,
			weekStartsOn
		);
	}
	const start = addDays( startOfWeek( today, weekStartsOn ), -7 );
	return { start, end: addDays( start, 34 ) };
}

/** `‹` and `›` page by a week, a month or a quarter. */
export function pageRange(
	range: { start: string; end: string },
	zoom: TimelineZoom,
	step: 1 | -1,
	weekStartsOn: number
): { start: string; end: string } {
	if ( zoom === 'week' ) {
		return {
			start: addDays( range.start, 7 * step ),
			end: addDays( range.end, 7 * step ),
		};
	}
	const months = zoom === 'quarter' ? 3 * step : step;
	return snapRange(
		addMonths( range.start, months ),
		addMonths( range.end, months ),
		zoom,
		weekStartsOn
	);
}

/** One period: a day, a week or a month. */
export function periodDays( zoom: TimelineZoom, ymd: string ): number {
	if ( zoom === 'quarter' ) {
		return diffDays( startOfMonth( ymd ), endOfMonth( ymd ) ) + 1;
	}
	return zoom === 'month' ? 7 : 1;
}

export interface Period {
	start: string;
	days: number;
	label: string;
	/** The full name for screen readers ("Monday 2 November", "November 2026"). */
	name: string;
}

/** The scale's columns between `start` and `end` (already snapped). */
export function periods(
	start: string,
	end: string,
	zoom: TimelineZoom,
	locale: string
): Period[] {
	const list: Period[] = [];
	let day = start;
	while ( day <= end ) {
		const days = Math.min(
			periodDays( zoom, day ),
			diffDays( day, end ) + 1
		);
		let label: string;
		let name: string;
		if ( zoom === 'week' ) {
			label = formatYmd( day, locale, {
				weekday: 'narrow',
				day: 'numeric',
			} );
			name = formatYmd( day, locale, {
				weekday: 'long',
				day: 'numeric',
				month: 'long',
			} );
		} else if ( zoom === 'month' ) {
			label = formatYmd( day, locale, {
				day: 'numeric',
				month: 'short',
			} );
			name = formatYmd( day, locale, { day: 'numeric', month: 'long' } );
		} else {
			const withYear = list.length === 0 || day.slice( 5, 7 ) === '01';
			label = formatYmd(
				day,
				locale,
				withYear
					? { month: 'short', year: 'numeric' }
					: { month: 'short' }
			);
			name = formatYmd( day, locale, { month: 'long', year: 'numeric' } );
		}
		list.push( { start: day, days, label, name } );
		day = addDays( day, days );
	}
	return list;
}

/** "2 to 27 November", "30 October to 5 November", years only when they differ. */
export function rangeWords(
	start: string,
	end: string,
	locale: string,
	template: string
): string {
	const long = { day: 'numeric', month: 'long' } as const;
	if ( start === end ) {
		return formatYmd( start, locale, long );
	}
	const sameYear = start.slice( 0, 4 ) === end.slice( 0, 4 );
	const sameMonth = start.slice( 0, 7 ) === end.slice( 0, 7 );
	let from: string;
	if ( ! sameYear ) {
		from = formatYmd( start, locale, { ...long, year: 'numeric' } );
	} else if ( sameMonth ) {
		from = formatYmd( start, locale, { day: 'numeric' } );
	} else {
		from = formatYmd( start, locale, long );
	}
	const to = formatYmd(
		end,
		locale,
		sameYear ? long : { ...long, year: 'numeric' }
	);
	return template.replace( '{start}', from ).replace( '{end}', to );
}

/** "2–27 Nov": the short form for tooltips and the live label while dragging. */
export function rangeShort( start: string, end: string, locale: string ) {
	const format = new Intl.DateTimeFormat( locale, {
		day: 'numeric',
		month: 'short',
		timeZone: 'UTC',
	} );
	return start === end
		? format.format( fromYmd( start ) )
		: format.formatRange( fromYmd( start ), fromYmd( end ) );
}

/** The window's title: "2 Nov – 6 Dec 2026". */
export function rangeTitle( start: string, end: string, locale: string ) {
	return new Intl.DateTimeFormat( locale, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
		timeZone: 'UTC',
	} ).formatRange( fromYmd( start ), fromYmd( end ) );
}
