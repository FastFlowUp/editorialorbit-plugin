/**
 * The Calendar's own part of the Plan URL (SCR-PLAN-01 "Location"):
 * `&mode=planning|scheduled&range=month|week&date=2026-11` (a month) or `date=2026-11-10`
 * (a week), so every period can be bookmarked (EO-PLAN-002, EO-PLAN-040). The Plan shell
 * keeps parameters it doesn't know, so these survive filter and search changes.
 */
import { isDay } from './calendar-dates';

export const CALENDAR_MODES = [ 'planning', 'scheduled' ];
export const CALENDAR_RANGES = [ 'month', 'week' ];

/**
 * The calendar state in a query string; anything missing or unknown is ''.
 *
 * @param {string} search `window.location.search`.
 * @return {{mode: string, range: string, date: string}} `date` as `YYYY-MM-DD`.
 */
export function readCalendarUrl( search ) {
	const params = new URLSearchParams( search );
	const mode = params.get( 'mode' ) || '';
	const range = params.get( 'range' ) || '';
	let date = ( params.get( 'date' ) || '' ).trim();
	if ( /^\d{4}-\d{2}$/.test( date ) ) {
		date = `${ date }-01`;
	}
	if (
		! isDay( date ) ||
		Number.isNaN( Date.parse( `${ date }T00:00:00Z` ) )
	) {
		date = '';
	}
	return {
		mode: CALENDAR_MODES.includes( mode ) ? mode : '',
		range: CALENDAR_RANGES.includes( range ) ? range : '',
		date,
	};
}

/**
 * A URL with the calendar state written in: the month as `YYYY-MM`, a week by its day.
 *
 * @param {string} href        Current URL.
 * @param {Object} state
 * @param {string} state.mode  `planning` or `scheduled`.
 * @param {string} state.range `month` or `week`.
 * @param {string} state.date  Any day in the period.
 * @return {string} The new URL.
 */
export function writeCalendarUrl( href, { mode, range, date } ) {
	const url = new URL( href );
	url.searchParams.set( 'mode', mode );
	url.searchParams.set( 'range', range );
	url.searchParams.set(
		'date',
		range === 'week' ? date : date.slice( 0, 7 )
	);
	return url.toString();
}

/**
 * The starting state: the URL's, else the remembered one, else Planning, Month, today.
 *
 * @param {Object} fromUrl    readCalendarUrl().
 * @param {Object} remembered `{mode?, range?}`.
 * @param {string} today      Today on the site's clock.
 * @return {{mode: string, range: string, date: string}} State.
 */
export function startState( fromUrl, remembered, today ) {
	const pick = ( value, allowed, fallback ) =>
		allowed.includes( value ) ? value : fallback;
	return {
		mode:
			fromUrl.mode ||
			pick( remembered?.mode, CALENDAR_MODES, 'planning' ),
		range:
			fromUrl.range ||
			pick( remembered?.range, CALENDAR_RANGES, 'month' ),
		date: fromUrl.date || today,
	};
}
