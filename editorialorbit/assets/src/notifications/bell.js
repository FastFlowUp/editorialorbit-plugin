/**
 * The server-rendered bell in the admin bar (`Core/Notifications/AdminBarItem.php`, node
 * `eo-notifications`): keeps its count bubble, accessible name and pressed state in step
 * with the drawer (SCR-CORE-04 "Bell").
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { bubbleText } from './utils';

export const NODE_SELECTOR = '#wp-admin-bar-eo-notifications';

/**
 * The bell's link, or null when the admin bar has no bell.
 *
 * @param {Document} doc Document.
 * @return {HTMLAnchorElement|null} The link.
 */
export function bellLink( doc = document ) {
	return doc.querySelector( `${ NODE_SELECTOR } > a.ab-item` );
}

/**
 * The bell's accessible name.
 *
 * @param {number} count Unread notifications.
 * @return {string} "Notifications" or "Notifications, 5 unread".
 */
export function bellLabel( count ) {
	if ( ! count ) {
		return __( 'Notifications', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: number of unread notifications. */
		_n(
			'Notifications, %s unread',
			'Notifications, %s unread',
			count,
			'editorialorbit'
		),
		count.toLocaleString()
	);
}

/**
 * Writes the unread count into the bell: bubble, screen-reader text, title.
 *
 * @param {number}   count Unread notifications.
 * @param {Document} doc   Document.
 */
export function setBellCount( count, doc = document ) {
	const node = doc.querySelector( NODE_SELECTOR );
	const link = bellLink( doc );
	if ( ! node || ! link ) {
		return;
	}
	const label = bellLabel( count );
	node.classList.toggle( 'eo-has-unread', count > 0 );
	link.setAttribute( 'title', label );

	const reader = link.querySelector( '.screen-reader-text' );
	if ( reader ) {
		reader.textContent = label;
	}

	let bubble = link.querySelector( '.eo-notifications-count' );
	const text = bubbleText( count );
	if ( ! text ) {
		bubble?.remove();
		return;
	}
	if ( ! bubble ) {
		bubble = doc.createElement( 'span' );
		bubble.className = 'eo-notifications-count';
		bubble.setAttribute( 'aria-hidden', 'true' );
		link.appendChild( bubble );
	}
	bubble.textContent = text;
	bubble.setAttribute( 'data-unread', String( count ) );
}

/**
 * Marks the bell as the drawer's opener (pressed while open).
 *
 * @param {boolean}  open Drawer open.
 * @param {Document} doc  Document.
 */
export function setBellExpanded( open, doc = document ) {
	const link = bellLink( doc );
	if ( ! link ) {
		return;
	}
	link.setAttribute( 'role', 'button' );
	link.setAttribute( 'aria-haspopup', 'dialog' );
	link.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	doc.querySelector( NODE_SELECTOR )?.classList.toggle( 'eo-is-open', open );
}
