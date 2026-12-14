/**
 * More › Related tasks (M1-T74, EO-PLAN-037, SCR-WF-11): the words and rules the view uses,
 * kept free of React so they can be tested alone.
 *
 * Links come from `GET /tasks/{id}/links` as `{depends_on, blocks, related}`, each a list of
 * `{link_id, type, id, ref, title, status, status_label, page_url, done, archived}`.
 * Dependencies are informational: they show "Waiting on" and never block a status change
 * (Plan rule 14).
 */
import { __, sprintf } from '@wordpress/i18n';

/** The three link types, in the order the groups show. */
export const LINK_TYPES = Object.freeze( [
	'depends_on',
	'blocks',
	'related',
] );

/** An empty links answer. */
export const NO_LINKS = Object.freeze( {
	depends_on: [],
	blocks: [],
	related: [],
} );

/**
 * The label of a link type, for the "Link task" menu.
 *
 * @param {string} type `depends_on`, `blocks` or `related`.
 * @return {string} Label.
 */
export function typeLabel( type ) {
	switch ( type ) {
		case 'depends_on':
			return __( 'Depends on', 'editorialorbit' );
		case 'blocks':
			return __( 'Blocks', 'editorialorbit' );
		default:
			return __( 'Related', 'editorialorbit' );
	}
}

/**
 * What choosing a type means, under its menu label.
 *
 * @param {string} type Link type.
 * @return {string} One short sentence.
 */
export function typeDescription( type ) {
	switch ( type ) {
		case 'depends_on':
			return __( 'This task waits for the other one', 'editorialorbit' );
		case 'blocks':
			return __( 'The other task waits for this one', 'editorialorbit' );
		default:
			return __( 'Linked for reference only', 'editorialorbit' );
	}
}

/**
 * A group's heading: the type and, for dependencies, which way the wait goes.
 *
 * @param {string} type Link type.
 * @return {string} Heading.
 */
export function groupLabel( type ) {
	switch ( type ) {
		case 'depends_on':
			return __(
				'Depends on · this task waits for these',
				'editorialorbit'
			);
		case 'blocks':
			return __( 'Blocks · these wait for this task', 'editorialorbit' );
		default:
			return __( 'Related', 'editorialorbit' );
	}
}

/**
 * A links answer with every group present as an array.
 *
 * @param {any} data `GET /tasks/{id}/links` body.
 * @return {{depends_on: Object[], blocks: Object[], related: Object[]}} Links.
 */
export function normaliseLinks( data ) {
	const out = {};
	for ( const type of LINK_TYPES ) {
		out[ type ] = Array.isArray( data?.[ type ] ) ? data[ type ] : [];
	}
	return out;
}

/**
 * How many links there are.
 *
 * @param {Object} links normaliseLinks() result.
 * @return {number} Count.
 */
export function linkCount( links ) {
	return LINK_TYPES.reduce(
		( sum, type ) => sum + ( links?.[ type ]?.length || 0 ),
		0
	);
}

/**
 * The tasks this one still waits for: Depends on links whose task isn't Published, completed
 * or archived (the same rule as the task's `waiting_on`).
 *
 * @param {Object} links normaliseLinks() result.
 * @return {Object[]} Link items.
 */
export function openDependencies( links ) {
	return ( links?.depends_on || [] ).filter(
		( item ) => ! item.done && ! item.archived
	);
}

/**
 * The reminder above the groups while a dependency is open. Nothing is blocked (Plan rule 14).
 *
 * @param {Object[]} open openDependencies() result.
 * @return {string} Sentence, or '' when nothing is open.
 */
export function waitingNotice( open ) {
	if ( ! open?.length ) {
		return '';
	}
	if ( open.length === 1 ) {
		return sprintf(
			/* translators: 1: reference ID, e.g. TSK-119; 2: its status, e.g. Draft. */
			__(
				'Waiting on %1$s (%2$s). This is a reminder: nothing is blocked.',
				'editorialorbit'
			),
			open[ 0 ].ref,
			open[ 0 ].status_label || open[ 0 ].status
		);
	}
	return sprintf(
		/* translators: %s: reference IDs, e.g. "TSK-119, TSK-120". */
		__(
			'Waiting on %s, which aren’t done yet. This is a reminder: nothing is blocked.',
			'editorialorbit'
		),
		open.map( ( item ) => item.ref ).join( ', ' )
	);
}

/**
 * IDs the task is already linked to, plus the task itself: the picker leaves them out.
 *
 * @param {number} taskId This task.
 * @param {Object} links  normaliseLinks() result.
 * @return {Set<number>} Task IDs.
 */
export function linkedIds( taskId, links ) {
	const ids = new Set( [ Number( taskId ) ] );
	for ( const type of LINK_TYPES ) {
		for ( const item of links?.[ type ] || [] ) {
			ids.add( Number( item.id ) );
		}
	}
	return ids;
}

/**
 * Combobox options for tasks from `GET /tasks`, leaving out the ones in `exclude`.
 *
 * @param {Object[]}    tasks   Tasks.
 * @param {Set<number>} exclude IDs to leave out.
 * @return {{value: string, label: string, hint: string}[]} Options.
 */
export function taskOptions( tasks, exclude = new Set() ) {
	return ( Array.isArray( tasks ) ? tasks : [] )
		.filter( ( task ) => task && ! exclude.has( Number( task.id ) ) )
		.map( ( task ) => ( {
			value: String( task.id ),
			label: `${ task.ref } · ${
				task.display_title ||
				task.title ||
				__( 'Untitled', 'editorialorbit' )
			}`,
			hint: task.status_label || '',
		} ) );
}

/**
 * The `GET /tasks` query for the picker: a title or `TSK-n` search from two characters,
 * else the most recently changed tasks.
 *
 * @param {string} search What the user typed.
 * @return {Object} Query.
 */
export function pickerQuery( search ) {
	const text = String( search || '' ).trim();
	const query = { per_page: 20, orderby: 'updated_at', order: 'desc' };
	if ( text.length >= 2 ) {
		query.search = text;
	}
	return query;
}

/**
 * The toast after a link is added: "Linked TSK-118" (SCR-WF-11).
 *
 * @param {Object} link The new link.
 * @return {string} Message.
 */
export function linkedMessage( link ) {
	return sprintf(
		/* translators: %s: reference ID, e.g. TSK-118. */
		__( 'Linked %s', 'editorialorbit' ),
		link?.ref || ''
	);
}

/**
 * Whether a failed add should show beside the picker (the cycle, a duplicate, a bad choice)
 * rather than as a toast.
 *
 * @param {any} error The rejection.
 * @return {boolean} Inline.
 */
export function isInlineLinkError( error ) {
	return [
		'eorb_link_cycle',
		'eorb_link_exists',
		'rest_invalid_param',
	].includes( error?.code );
}
