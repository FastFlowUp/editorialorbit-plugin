/**
 * Cached `Intl.DateTimeFormat` instances.
 *
 * Building a formatter is slow (it loads locale and time zone data each time), and the calendar
 * asks for one per task: a month of 340 tasks spent about 400 ms building formatters. One
 * instance per locale and options is kept for the page's life. A formatter that can't be built
 * (an unknown time zone) throws as before and isn't kept.
 */
const formatters = new Map< string, Intl.DateTimeFormat >();

export function dateTimeFormat(
	locale: string | string[] | undefined,
	options: Intl.DateTimeFormatOptions
): Intl.DateTimeFormat {
	const key = `${ String( locale ?? '' ) }|${ JSON.stringify( options ) }`;
	let format = formatters.get( key );
	if ( ! format ) {
		format = new Intl.DateTimeFormat( locale, options );
		formatters.set( key, format );
	}
	return format;
}
