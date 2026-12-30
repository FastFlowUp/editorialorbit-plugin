/**
 * Pure helpers for the profile's Two-step verification and Ways to sign in (SCR-AUTH-05),
 * kept apart so they can be tested without React.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The context the server prints (`window.eorbProfileSignIn`), with safe defaults.
 *
 * @param {Object|undefined} raw Printed object.
 * @return {{twoStep: Object, siteName: string, loginUrl: string, message: {code: string, provider: string}|null}} Context.
 */
export function readProfileContext( raw ) {
	const value = raw && typeof raw === 'object' ? raw : {};
	return {
		twoStep: normaliseStatus( value.twoStep ),
		siteName: typeof value.siteName === 'string' ? value.siteName : '',
		loginUrl: typeof value.loginUrl === 'string' ? value.loginUrl : '',
		message:
			value.message && typeof value.message.code === 'string'
				? {
						code: value.message.code,
						provider: String( value.message.provider || '' ),
				  }
				: null,
	};
}

/**
 * `GET /me/two-step` with defaults.
 *
 * @param {Object|undefined} raw Response.
 * @return {Object} Status.
 */
export function normaliseStatus( raw ) {
	const value = raw && typeof raw === 'object' ? raw : {};
	return {
		handledBy:
			typeof value.handled_by === 'string' ? value.handled_by : null,
		enabled: value.enabled === true,
		enabledAt: typeof value.enabled_at === 'string' ? value.enabled_at : '',
		backupLeft: Number( value.backup_left || 0 ),
		backupTotal: Number( value.backup_total || 10 ),
		devices: Array.isArray( value.devices ) ? value.devices : [],
		required: value.required === true,
		canTurnOff: value.can_turn_off === true,
		graceDaysLeft:
			typeof value.grace_days_left === 'number'
				? value.grace_days_left
				: null,
	};
}

/**
 * "Backup codes: 8 of 10 left".
 *
 * @param {number} left  Unused codes.
 * @param {number} total Codes per set.
 * @return {string} Text.
 */
export function backupLeftText( left, total ) {
	return sprintf(
		/* translators: 1: codes left, 2: codes per set. */
		_n( '%1$d of %2$d left', '%1$d of %2$d left', left, 'editorialorbit' ),
		left,
		total
	);
}

/**
 * A date as the person's browser shows it.
 *
 * @param {string} iso ISO 8601.
 * @return {string} Text, or ''.
 */
export function formatDate( iso ) {
	const date = new Date( iso );
	if ( ! iso || Number.isNaN( date.getTime() ) ) {
		return '';
	}
	return date.toLocaleDateString( undefined, {
		year: 'numeric',
		month: 'short',
		day: 'numeric',
	} );
}

/**
 * The text file of backup codes.
 *
 * @param {string}   site  Site name.
 * @param {string[]} codes Codes.
 * @return {string} File text.
 */
export function backupCodesFile( site, codes ) {
	return [
		sprintf(
			/* translators: %s: site name. */
			__( '%s backup codes', 'editorialorbit' ),
			site
		),
		__( 'Each code works once.', 'editorialorbit' ),
		'',
		...codes,
		'',
	].join( '\n' );
}

/**
 * A file name for the codes: `{site}-backup-codes.txt`.
 *
 * @param {string} site Site name.
 * @return {string} File name.
 */
export function backupCodesFileName( site ) {
	const slug = String( site || 'site' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );
	return `${ slug || 'site' }-backup-codes.txt`;
}

/**
 * Only the digits of a typed code.
 *
 * @param {string} value Typed.
 * @return {string} Digits.
 */
export function digits( value ) {
	return String( value || '' ).replace( /\D+/g, '' );
}

/**
 * The message after coming back from Google or Microsoft (fixed codes only).
 *
 * @param {{code: string, provider: string}|null} message From the context.
 * @return {{kind: string, text: string}|null} Banner.
 */
export function returnMessage( message ) {
	if ( ! message ) {
		return null;
	}
	const names = { google: 'Google', microsoft: 'Microsoft' };
	const name = names[ message.provider ] || '';
	switch ( message.code ) {
		case 'linked':
			return name
				? {
						kind: 'success',
						text: sprintf(
							/* translators: %s: Google or Microsoft. */
							__(
								'%s is now a way to sign in.',
								'editorialorbit'
							),
							name
						),
				  }
				: null;
		case 'cancelled':
			return {
				kind: 'info',
				text: __( 'Nothing was added.', 'editorialorbit' ),
			};
		case 'domain_not_allowed':
			return {
				kind: 'error',
				text: __(
					'This site doesn’t accept that account’s email domain. Use your work account.',
					'editorialorbit'
				),
			};
		case 'linked_elsewhere':
			return {
				kind: 'error',
				text: __(
					'That account is already linked to someone else on this site.',
					'editorialorbit'
				),
			};
		case 'admin_needs_own_app':
			return {
				kind: 'error',
				text: __(
					'Administrators can’t add this until the site has its own Google or Microsoft app.',
					'editorialorbit'
				),
			};
		case 'email_not_verified':
			return {
				kind: 'error',
				text: __(
					'That account’s email address isn’t verified.',
					'editorialorbit'
				),
			};
		default:
			return {
				kind: 'error',
				text: __(
					'We couldn’t add it. Try again, and if it keeps happening, ask your administrator.',
					'editorialorbit'
				),
			};
	}
}
