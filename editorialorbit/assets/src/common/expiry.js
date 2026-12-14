/**
 * Rights expiry badges for Library files (EO-LIB-005, EO-LIB-010, TC-LIB-010d).
 *
 * Mirrors `RightsService::badge()`: from 14 days before the date to the day itself the file
 * "expires soon" (amber), after the date it is "Expired" (red), otherwise only the date shows.
 */
import { dateI18n } from '@wordpress/date';
import { __, _n, sprintf } from '@wordpress/i18n';

export const EXPIRY_WARNING_DAYS = 14;

/**
 * Today in the site timezone as `YYYY-MM-DD`.
 *
 * @param {Date}   now    Now.
 * @param {number} offset Site offset from UTC in hours.
 * @return {string} Date.
 */
export function siteToday( now = new Date(), offset = 0 ) {
	const shifted = new Date( now.getTime() + offset * 3600 * 1000 );
	return shifted.toISOString().slice( 0, 10 );
}

/**
 * Whole days from `today` to `date` (both `YYYY-MM-DD`).
 *
 * @param {string} date  Expiry date.
 * @param {string} today Today.
 * @return {number} Days; negative once past.
 */
export function daysUntil( date, today ) {
	const ms =
		Date.parse( `${ date }T00:00:00Z` ) -
		Date.parse( `${ today }T00:00:00Z` );
	return Math.round( ms / 86400000 );
}

/**
 * The badge for an expiry date.
 *
 * @param {string|null} date  Expiry date, `YYYY-MM-DD`.
 * @param {string}      today Today in the site timezone.
 * @return {{state: ('expired'|'expiring'|null), days: (number|null), tone: string, text: string}|null} Badge, or null without a date.
 */
export function expiryBadge( date, today ) {
	if ( ! date || ! /^\d{4}-\d{2}-\d{2}$/.test( date ) ) {
		return null;
	}
	const days = daysUntil( date, today );
	if ( days < 0 ) {
		return {
			state: 'expired',
			days,
			tone: 'error',
			text: __( 'Expired', 'editorialorbit' ),
		};
	}
	if ( days === 0 ) {
		return {
			state: 'expiring',
			days,
			tone: 'warn',
			text: __( 'Expires today', 'editorialorbit' ),
		};
	}
	if ( days <= EXPIRY_WARNING_DAYS ) {
		return {
			state: 'expiring',
			days,
			tone: 'warn',
			text: sprintf(
				/* translators: %d: number of days. */
				_n(
					'Expires in %d day',
					'Expires in %d days',
					days,
					'editorialorbit'
				),
				days
			),
		};
	}
	return { state: null, days, tone: 'neutral', text: '' };
}

/**
 * A `YYYY-MM-DD` date as "30 Nov 2026", in the site's language.
 *
 * @param {string} date Date.
 * @return {string} Date for people.
 */
export function longDate( date ) {
	if ( ! date || ! /^\d{4}-\d{2}-\d{2}$/.test( date ) ) {
		return '';
	}
	return dateI18n( 'j M Y', `${ date }T00:00:00Z`, 'UTC' );
}

/**
 * The warning shown when an expired file is inserted in an editor (EO-LIB-005 AC3,
 * TC-LIB-005e): "This asset's license expired on 30 Nov 2026".
 *
 * @param {string} date Expiry date, `YYYY-MM-DD`.
 * @return {string} Warning.
 */
export function expiredWarning( date ) {
	return sprintf(
		/* translators: %s: a date, e.g. "30 Nov 2026". */
		__( 'This asset’s license expired on %s', 'editorialorbit' ),
		longDate( date )
	);
}

/**
 * The expiry the Library adds to an attachment (`eorb_expiry` on the media modal's
 * attachment JSON and on `/wp/v2/media`), checked against today so a page left open past
 * the date still knows.
 *
 * @param {Object} attachment Attachment JSON or REST media item.
 * @param {string} [today]    Today in the site timezone; the browser's day when left out.
 * @return {{expiresOn: string, expired: boolean}|null} Expiry, or null without a date (or with the Library off).
 */
export function attachmentExpiry( attachment, today = siteToday() ) {
	const expiry = attachment?.eorb_expiry;
	const date = expiry?.expires_on;
	if ( ! date || ! /^\d{4}-\d{2}-\d{2}$/.test( date ) ) {
		return null;
	}
	return {
		expiresOn: date,
		expired:
			Boolean( expiry.expired ) ||
			expiryBadge( date, today )?.state === 'expired',
	};
}
