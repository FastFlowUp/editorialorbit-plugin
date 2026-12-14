/**
 * Global search (SCR-CORE-04, ux-guidelines §11, R560): `Ctrl`/`⌘` + `K` on an
 * EditorialOrbit screen opens the Orbit UI CommandPalette instead of WordPress's own command
 * palette. It searches task titles, campaigns and people with the routes that already exist
 * (`GET /tasks`, `GET /campaigns`, `GET /users`, each with `search`), shows the status word,
 * never the ref ID, and offers "New task" as the action. Inside the editor `Ctrl`/`⌘` + `K`
 * stays the link shortcut. Not a single-key shortcut, so it works with shortcuts off
 * (WCAG 2.1.4 only covers single keys). Mounted with "+ New" on every EditorialOrbit screen.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { CommandPalette } from '@editorialorbit/ui/palette';
import {
	IconCampaign,
	IconChartBar,
	IconCloud,
	IconDocument,
	IconHome,
	IconLibrary,
	IconPlan,
	IconPlus,
	IconSettings,
	IconUsers,
} from '@editorialorbit/ui';
import { createApi } from '../api';

/** Results per group. */
const PER_GROUP = 5;

/** The search routes need this many characters. */
const MIN_LENGTH = 2;

/**
 * Whether a key press is the search shortcut we take over: `Ctrl`/`⌘` + `K` without Alt,
 * outside editable text (the editor's own `Ctrl`/`⌘` + `K` adds a link).
 *
 * @param {KeyboardEvent} event Key event.
 * @return {boolean} True to open the palette.
 */
export function isSearchKey( event ) {
	if ( ! ( event.ctrlKey || event.metaKey ) || event.altKey ) {
		return false;
	}
	if ( String( event.key || '' ).toLowerCase() !== 'k' ) {
		return false;
	}
	const target = event.target;
	return ! ( target && target.isContentEditable );
}

/**
 * Search tasks, campaigns and people. A group whose route fails (module off, no access)
 * is left out; when every route fails the palette shows its error.
 *
 * @param {Function}    api    REST client (`createApi()`).
 * @param {string}      query  Search text.
 * @param {AbortSignal} signal Cancels the requests when the query changes.
 * @return {Promise<Array>} CommandPalette groups.
 */
export async function searchEverything( api, query, signal ) {
	if ( query.length < MIN_LENGTH ) {
		return [];
	}
	const search = { search: query, per_page: PER_GROUP };
	const requests = [
		{
			id: 'tasks',
			label: __( 'Tasks', 'editorialorbit' ),
			path: '/tasks',
			map: ( task ) => ( {
				id: `task-${ task.id }`,
				title: task.display_title || task.title,
				status: task.status_label,
				href: task.page_url,
				icon: IconDocument,
				tint: 'sky',
			} ),
		},
		{
			id: 'campaigns',
			label: __( 'Campaigns', 'editorialorbit' ),
			path: '/campaigns',
			query: { status: 'all' },
			map: ( campaign ) => ( {
				id: `campaign-${ campaign.id }`,
				title: campaign.title,
				href: campaign.page_url,
				icon: IconCampaign,
				tint: 'pink',
			} ),
		},
		{
			id: 'people',
			label: __( 'People', 'editorialorbit' ),
			path: '/users',
			map: ( person ) => ( {
				id: `person-${ person.id }`,
				title: person.name,
				href: personUrl( person.id ),
				icon: IconUsers,
				tint: 'lilac',
			} ),
		},
	];
	const settled = await Promise.allSettled(
		requests.map( ( request ) =>
			api( request.path, {
				query: { ...search, ...( request.query || {} ) },
				signal,
			} )
		)
	);
	if ( settled.every( ( result ) => result.status === 'rejected' ) ) {
		throw settled[ 0 ].reason;
	}
	return settled
		.map( ( result, index ) => ( {
			id: requests[ index ].id,
			label: requests[ index ].label,
			results:
				result.status === 'fulfilled' && Array.isArray( result.value )
					? result.value
							.slice( 0, PER_GROUP )
							.map( requests[ index ].map )
					: [],
		} ) )
		.filter( ( group ) => group.results.length > 0 );
}

/**
 * Plan › List with that person's tasks (`f[assignee]`, plan-filters.js).
 *
 * @param {number} id User ID.
 * @return {string} URL.
 */
function personUrl( id ) {
	const url = new URL( 'admin.php', adminBase() );
	url.searchParams.set( 'page', 'eorb-plan' );
	url.searchParams.set( 'view', 'list' );
	url.searchParams.set( 'f[assignee]', String( id ) );
	return url.toString();
}

/**
 * The wp-admin URL, from the page we're on.
 *
 * @return {string} `https://…/wp-admin/`.
 */
function adminBase() {
	const { href } = window.location;
	const at = href.indexOf( '/wp-admin/' );
	return at >= 0 ? href.slice( 0, at + 10 ) : new URL( './', href ).href;
}

/**
 * A pastel tile per page for the palette's "Go to" actions (R869); the palette draws it
 * before the action's words once CommandAction takes `icon` and `tint`.
 */
const PAGE_TILES = {
	'eorb-home': { icon: IconHome, tint: 'lilac' },
	'eorb-plan': { icon: IconPlan, tint: 'sky' },
	'eorb-campaigns': { icon: IconCampaign, tint: 'pink' },
	'eorb-library': { icon: IconLibrary, tint: 'peach' },
	'eorb-reports': { icon: IconChartBar, tint: 'lime' },
	'eorb-settings': { icon: IconSettings, tint: 'lilac' },
	'eorb-cloud': { icon: IconCloud, tint: 'teal' },
};

/**
 * The EditorialOrbit pages this person can open, from the screen's boot data: "Go to Plan",
 * "Go to Settings"… as palette actions (R858). Empty outside our screens.
 *
 * @return {Array<{slug: string, label: string, url: string}>} Pages.
 */
function screenPages() {
	try {
		const node = document.getElementById( 'eo-app' );
		const boot = JSON.parse( node?.dataset.eoBoot || '{}' );
		return Array.isArray( boot.menu )
			? boot.menu.filter( ( item ) => item && item.url && item.label )
			: [];
	} catch ( error ) {
		return [];
	}
}

/**
 * @param {Object}  props
 * @param {boolean} [props.enabled] Listen for `Ctrl`/`⌘` + `K` (on our screens).
 * @param {string}  [props.newTask] URL of quick create; adds the "New task" action.
 */
export function SearchPalette( { enabled = true, newTask = '' } ) {
	const [ open, setOpen ] = useState( false );
	const api = useMemo( () => createApi(), [] );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		// Capture on window: runs before WordPress's command palette listener on document.
		const onKey = ( event ) => {
			if ( isSearchKey( event ) ) {
				event.preventDefault();
				event.stopImmediatePropagation();
				setOpen( true );
			}
		};
		window.addEventListener( 'keydown', onKey, true );
		return () => window.removeEventListener( 'keydown', onKey, true );
	}, [ enabled ] );

	if ( ! enabled ) {
		return null;
	}

	const actions = [
		...( newTask
			? [
					{
						id: 'new-task',
						label: __( 'New task', 'editorialorbit' ),
						shortcut: [ 'N' ],
						icon: IconPlus,
						tint: 'lilac',
						run: () => window.location.assign( newTask ),
					},
			  ]
			: [] ),
		...screenPages().map( ( item ) => ( {
			id: `go-${ item.slug }`,
			/* translators: %s: a page name, e.g. "Plan". */
			label: sprintf( __( 'Go to %s', 'editorialorbit' ), item.label ),
			...( PAGE_TILES[ item.slug ] || { icon: IconHome, tint: 'lilac' } ),
			run: () => window.location.assign( item.url ),
		} ) ),
	];

	return (
		<CommandPalette
			open={ open }
			onOpenChange={ setOpen }
			placeholder={ __(
				'Search tasks, campaigns, people',
				'editorialorbit'
			) }
			search={ ( query, signal ) =>
				searchEverything( api, query, signal )
			}
			actions={ actions }
			onSelect={ ( result, newTab ) => {
				if ( ! result.href ) {
					return;
				}
				if ( newTab ) {
					window.open( result.href, '_blank', 'noopener' );
				} else {
					window.location.assign( result.href );
				}
			} }
		/>
	);
}
