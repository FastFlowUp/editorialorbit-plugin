/**
 * What's new (SCR-CLD-07, M8-T07): the panel behind the admin bar's What's new button on
 * EditorialOrbit screens, and Dismiss on the important notice and the dashboard widget.
 * The items come with the page (the cached feed); dismissing calls
 * `POST /cloud/announcements/{id}/dismiss`. No request goes to editorialorbit.com.
 */
import apiFetch from '@wordpress/api-fetch';
import { mount } from '@editorialorbit/ui/wp';
import { WhatsNewPanel } from './WhatsNewPanel';
import { parseItems } from './model';
import './news.scss';

/**
 * Dismiss an item for this user.
 *
 * @param {string} id Item id.
 * @return {Promise<any>} The request.
 */
export function dismiss( id ) {
	return apiFetch( {
		// Ids are `[A-Za-z0-9_.:-]`; a `%3A` in the path wouldn't match the route.
		path: `/editorialorbit/v1/cloud/announcements/${ encodeURIComponent(
			id
		).replace( /%3A/gi, ':' ) }/dismiss`,
		method: 'POST',
	} );
}

// Notice and widget: remove the item at once, then tell the site.
document.addEventListener( 'click', ( event ) => {
	const button = event.target?.closest?.( '[data-eo-dismiss]' );
	if ( ! button || button.closest( '#eo-whats-new-panel' ) ) {
		return;
	}
	event.preventDefault();
	const id = button.getAttribute( 'data-eo-dismiss' );
	const holder = button.closest( '[data-eo-announcement]' );
	if ( holder ) {
		holder.remove();
	}
	const list = document.querySelector( '.eo-cloud-widget__list' );
	if ( list && ! list.children.length ) {
		list.outerHTML = `<p class="eo-cloud-widget__empty">${
			window.wp?.i18n?.__?.( 'Nothing new.', 'editorialorbit' ) ||
			'Nothing new.'
		}</p>`;
	}
	dismiss( id ).catch( () => {} );
} );

const node = document.getElementById( 'eo-whats-new-panel' );
if ( node ) {
	mount(
		node,
		<WhatsNewPanel
			initialItems={ parseItems( node.dataset.items ) }
			connected={ node.dataset.connected === '1' }
			canManage={ node.dataset.canManage === '1' }
			onDismiss={ dismiss }
		/>
	);
}
