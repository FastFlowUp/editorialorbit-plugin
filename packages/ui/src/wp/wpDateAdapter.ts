/**
 * Dates in the site's time zone, date format and start of week, from `@wordpress/date`
 * (which WordPress fills from Settings › General).
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { createIntlDateAdapter } from '@editorialorbit/ui';
import type { DateAdapter, DateStyle } from '@editorialorbit/ui';

/**
 * `+5.5` → `+05:30`.
 */
function offsetToString( offset: number ): string {
	const sign = offset < 0 ? '-' : '+';
	const minutes = Math.round( Math.abs( offset ) * 60 );
	const hh = String( Math.floor( minutes / 60 ) ).padStart( 2, '0' );
	const mm = String( minutes % 60 ).padStart( 2, '0' );
	return `${ sign }${ hh }:${ mm }`;
}

export function wpDateAdapter(): DateAdapter {
	const settings = getSettings();
	const zone = settings.timezone;
	const timeZone =
		zone.string || offsetToString( Number( zone.offset ) || 0 );
	const formats: Record< DateStyle, string > = {
		date: settings.formats.date,
		time: settings.formats.time,
		datetime: settings.formats.datetime,
	};
	const locale = ( settings.l10n.locale || 'en_US' ).replace( '_', '-' );
	const weekStartsOn = Number( settings.l10n.startOfWeek ) || 0;
	// Calendar maths in the site's zone; an offset-only site falls back to Intl's
	// "Etc/GMT" form, which only supports whole hours.
	const intl = createIntlDateAdapter( {
		timeZone: zone.string || etcZone( Number( zone.offset ) || 0 ),
		locale,
		weekStartsOn,
	} );
	return {
		timeZone,
		locale,
		weekStartsOn,
		// No time zone argument: @wordpress/date then uses the site's own zone.
		format: ( value, style = 'date' ) =>
			dateI18n( formats[ style ], value ),
		today: () => intl.today(),
		toLocalDate: ( value ) => intl.toLocalDate( value ),
	};
}

function etcZone( offset: number ): string {
	if ( offset === 0 || ! Number.isInteger( offset ) ) {
		return 'UTC';
	}
	// Etc/GMT signs are inverted: UTC+2 is Etc/GMT-2.
	return `Etc/GMT${ offset > 0 ? '-' : '+' }${ Math.abs( offset ) }`;
}
