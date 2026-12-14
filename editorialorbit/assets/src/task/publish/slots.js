/**
 * The Publish tab's place for more "Where to publish" cards (M1-T95): the connected-site
 * cards (M2-T39) and feed cards (M4-T33) register here from their own script.
 *
 *   window.editorialOrbit.taskPage.registerPublishCards( {
 *       name: 'sites',            // a-z, 0-9, -
 *       section: 'sites',         // 'sites' (after this site's card) or 'feeds'
 *       component: SiteCards,     // gets { task, boot, api, onChanged }
 *   } );
 *
 * The Feeds section shows only when a `feeds` component is registered (SCR-WF-10: feeds
 * appear only when a feed exists; the component renders nothing without one).
 */
import { createTabRegistry } from '../../settings/registry';

export const publishCardsSlot = createTabRegistry();

/** Sections a registered component can go in. */
export const PUBLISH_SECTIONS = [ 'sites', 'feeds' ];

const sections = new Map();

/**
 * Register cards for the Publish tab.
 *
 * @param {{name: string, section?: string, component: Function}} cards The cards.
 * @return {boolean} Whether they were registered.
 */
export function registerPublishCards( cards ) {
	const section = PUBLISH_SECTIONS.includes( cards?.section )
		? cards.section
		: 'sites';
	const registered = publishCardsSlot.registerTab( {
		name: cards?.name,
		component: cards?.component,
	} );
	if ( registered ) {
		sections.set( cards.name, section );
	}
	return registered;
}

/**
 * The registered components of one section, in registration order.
 *
 * @param {string}   section `sites` or `feeds`.
 * @param {string[]} names   Registered names (from the registry's order).
 * @return {Function[]} Components.
 */
export function sectionCards( section, names = [ ...sections.keys() ] ) {
	return names
		.filter( ( name ) => sections.get( name ) === section )
		.map( ( name ) => publishCardsSlot.getTab( name )?.component )
		.filter( Boolean );
}

// The sites scripts load after the task page's and call this (hooks.md, R-row proposed with M1-T95).
// This file loads with the Publish tab (a lazy chunk), so cards registered before it ran wait in
// `window.editorialOrbit.taskPage.publishQueue` and are taken here (R332).
if ( typeof window !== 'undefined' ) {
	window.editorialOrbit = window.editorialOrbit || {};
	const queued = Array.isArray( window.editorialOrbit.taskPage?.publishQueue )
		? window.editorialOrbit.taskPage.publishQueue
		: [];
	window.editorialOrbit.taskPage = {
		...( window.editorialOrbit.taskPage || {} ),
		registerPublishCards,
	};
	delete window.editorialOrbit.taskPage.publishQueue;
	queued.forEach( ( cards ) => registerPublishCards( cards ) );
}
