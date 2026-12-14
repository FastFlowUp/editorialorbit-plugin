/**
 * "Where to publish" on the task page (SCR-WF-10, M2-T39): the connected-site cards,
 * registered into the free plugin's Publish tab. Loaded after `editorialorbit-task`.
 */
import { SiteCards } from './SiteCards';
import './publishing-tab.scss';

/**
 * Register the cards.
 *
 * @return {boolean} Whether the task page took them.
 */
export function registerSiteCards() {
	const cards = {
		name: 'sites',
		section: 'sites',
		component: SiteCards,
	};
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	const register = root.taskPage?.registerPublishCards;
	if ( typeof register === 'function' ) {
		return register( cards );
	}
	// The Publish tab loads later (a lazy chunk): it takes the queued cards then.
	root.taskPage = root.taskPage || {};
	root.taskPage.publishQueue = [
		...( Array.isArray( root.taskPage.publishQueue )
			? root.taskPage.publishQueue
			: [] ),
		cards,
	];
	return true;
}

registerSiteCards();
