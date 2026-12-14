/**
 * Helpers for What's new (SCR-CLD-07): labels and the button's accessible name.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * @param {string} level `info`, `update` or `important`.
 * @return {string} The label people see.
 */
export function levelLabel( level ) {
	switch ( level ) {
		case 'update':
			return __( 'Update', 'editorialorbit' );
		case 'important':
			return __( 'Important', 'editorialorbit' );
		default:
			return __( 'News', 'editorialorbit' );
	}
}

/**
 * @param {number} count Undismissed items.
 * @return {string} "What's new, 2 unread".
 */
export function buttonLabel( count ) {
	if ( ! count ) {
		return __( 'What’s new', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: number of unread announcements. */
		_n(
			'What’s new, %s unread',
			'What’s new, %s unread',
			count,
			'editorialorbit'
		),
		count
	);
}

/**
 * @param {string} iso ISO date.
 * @return {string} "4 Dec", or ''.
 */
export function shortDate( iso ) {
	if ( ! iso ) {
		return '';
	}
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	return new Intl.DateTimeFormat( undefined, {
		day: 'numeric',
		month: 'short',
	} ).format( date );
}

/**
 * @param {string} raw `data-items` JSON.
 * @return {Array<Object>} Items, [] when unreadable.
 */
export function parseItems( raw ) {
	try {
		const items = JSON.parse( raw || '[]' );
		return Array.isArray( items )
			? items.filter( ( item ) => item && typeof item.id === 'string' )
			: [];
	} catch {
		return [];
	}
}

/**
 * @param {Array<Object>} items Items.
 * @param {string}        id    Dismissed id.
 * @return {Array<Object>} Items without it.
 */
export function without( items, id ) {
	return items.filter( ( item ) => item.id !== id );
}
