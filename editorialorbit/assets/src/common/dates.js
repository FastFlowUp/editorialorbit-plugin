/**
 * Date helpers for task dates, on top of Orbit UI's date adapter (site time zone, locale).
 *
 *   const dates = useDateAdapter();
 *   shortDate( dates, task.due_at );     // "10 Nov" (with the year when it isn't this year)
 *   localDay( dates, task.planned_at );  // "2026-11-10" in the site time zone
 */

/**
 * The calendar day of an instant in the site time zone.
 *
 * @param {Object}      dates Orbit UI date adapter.
 * @param {string|null} value ISO date-time.
 * @return {string} `YYYY-MM-DD`, or '' without a value.
 */
export function localDay( dates, value ) {
	if ( ! value ) {
		return '';
	}
	if ( /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return value;
	}
	return dates?.toLocalDate
		? dates.toLocalDate( value )
		: String( value ).slice( 0, 10 );
}

/**
 * "10 Nov", or "10 Nov 2027" outside the current year.
 *
 * @param {Object}      dates Orbit UI date adapter.
 * @param {string|null} value ISO date-time or `YYYY-MM-DD`.
 * @return {string} Text, or '' without a value.
 */
export function shortDate( dates, value ) {
	const day = localDay( dates, value );
	if ( ! day ) {
		return '';
	}
	const today = dates?.today
		? dates.today()
		: new Date().toISOString().slice( 0, 10 );
	const options = { day: 'numeric', month: 'short', timeZone: 'UTC' };
	if ( day.slice( 0, 4 ) !== today.slice( 0, 4 ) ) {
		options.year = 'numeric';
	}
	try {
		return new Intl.DateTimeFormat(
			dates?.locale || undefined,
			options
		).format( new Date( `${ day }T12:00:00Z` ) );
	} catch {
		return day;
	}
}

/**
 * A `YYYY-MM-DD` day (site time zone) as the ISO instant `POST /tasks` takes: 09:00 in the
 * browser's offset is not right for the site, so the day is sent at 12:00 UTC, which stays
 * on the same calendar day in every time zone from UTC−11 to UTC+11.
 *
 * @param {string} day `YYYY-MM-DD`.
 * @return {string|null} ISO date-time, or null.
 */
export function dayToInstant( day ) {
	return /^\d{4}-\d{2}-\d{2}$/.test( day || '' )
		? `${ day }T12:00:00Z`
		: null;
}
