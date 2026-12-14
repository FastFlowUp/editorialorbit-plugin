/**
 * Pure helpers for Settings › Steps (SCR-SET-02, M1-T40): the step chain, the post type
 * rows of "Which steps a new task gets", and the people who approve.
 */

/** Value of the "No review steps" choice in a post type row. */
export const NO_STEPS = 'none';

/** Post types that never go through steps. */
const SKIPPED_TYPES = new Set( [ 'attachment', 'nav_menu_item' ] );

/**
 * An object from a settings value that PHP may send as `[]` when empty.
 *
 * @param {any} value Stored value.
 * @return {Object} A plain object.
 */
export function asObject( value ) {
	return value && typeof value === 'object' && ! Array.isArray( value )
		? value
		: {};
}

/**
 * Post types people can put through steps, from `GET /wp/v2/types?context=edit`, plus any
 * gated type the list doesn't include (so a stored choice never disappears).
 *
 * @param {Object}   types WordPress types response, keyed by slug.
 * @param {string[]} gated Gated post types.
 * @return {Array<{slug: string, label: string}>} Rows, Posts and Pages first.
 */
export function eligibleTypes( types, gated = [] ) {
	const rows = [];
	const seen = new Set();
	for ( const [ slug, type ] of Object.entries( asObject( types ) ) ) {
		if ( SKIPPED_TYPES.has( slug ) || slug.startsWith( 'wp_' ) ) {
			continue;
		}
		rows.push( { slug, label: String( type?.name || slug ) } );
		seen.add( slug );
	}
	for ( const slug of gated ) {
		if ( ! seen.has( slug ) ) {
			rows.push( { slug, label: slug } );
		}
	}
	const order = ( slug ) => [ 'post', 'page' ].indexOf( slug );
	return rows.sort( ( a, b ) => {
		const rank =
			( ( order( a.slug ) + 3 ) % 3 ) - ( ( order( b.slug ) + 3 ) % 3 );
		return rank || a.label.localeCompare( b.label );
	} );
}

/**
 * The chosen set for a post type: a workflow ID as a string, or NO_STEPS.
 *
 * @param {string} slug      Post type.
 * @param {Object} values    Settings values.
 * @param {number} defaultId The default set.
 * @return {string} Select value.
 */
export function choiceFor( slug, values, defaultId ) {
	const gated = Array.isArray( values?.gated_post_types )
		? values.gated_post_types
		: [];
	if ( ! gated.includes( slug ) ) {
		return NO_STEPS;
	}
	const map = asObject( values?.post_type_workflows );
	const id = map[ slug ] ? map[ slug ] : defaultId;
	return String( id || '' );
}

/**
 * The settings to save when a post type row changes.
 *
 * @param {string} slug      Post type.
 * @param {string} choice    Select value.
 * @param {Object} values    Current settings values.
 * @param {number} defaultId The default set.
 * @return {Object} `values` for `PUT /settings/workflows`.
 */
export function choiceChange( slug, choice, values, defaultId ) {
	const gated = Array.isArray( values?.gated_post_types )
		? values.gated_post_types.filter( ( type ) => type !== slug )
		: [];
	const change = {
		gated_post_types: choice === NO_STEPS ? gated : [ ...gated, slug ],
	};
	const map = { ...asObject( values?.post_type_workflows ) };
	delete map[ slug ];
	if ( choice !== NO_STEPS && Number( choice ) !== Number( defaultId ) ) {
		map[ slug ] = Number( choice );
	}
	change.post_type_workflows = map;
	return change;
}

/**
 * "Draft → Approval".
 *
 * @param {Array<{name: string}>} steps Steps in order.
 * @return {string} The chain.
 */
export function stepChain( steps = [] ) {
	return steps.map( ( step ) => step.name ).join( ' → ' );
}

/**
 * A text alternative for the chain: "2 steps: Draft (the task’s author), Approval (Approver)".
 *
 * @param {Array}    steps   Steps with named assignees.
 * @param {Function} countOf `( n ) => "2 steps"`.
 * @return {string} The sentence.
 */
export function chainLabel( steps = [], countOf = ( n ) => `${ n } steps` ) {
	const parts = steps.map( ( step ) => {
		const people = ( step.assignees || [] )
			.map( ( assignee ) => assignee.name )
			.filter( Boolean )
			.join( ', ' );
		return people ? `${ step.name } (${ people })` : step.name;
	} );
	return `${ countOf( steps.length ) }: ${ parts.join( ', ' ) }`;
}

/**
 * A stable key for an assignee: `user:12`, `team:3`, `role:eorb_approver`, `author`.
 *
 * @param {{type: string, value?: number|string}} assignee Assignee.
 * @return {string} Key.
 */
export function assigneeKey( assignee ) {
	return assignee.value === undefined || assignee.value === null
		? assignee.type
		: `${ assignee.type }:${ assignee.value }`;
}

/**
 * The assignee a picker key stands for.
 *
 * @param {string} key   `user:12`, `team:3` or `role:eorb_approver`.
 * @param {string} label Display name.
 * @return {{type: string, value: number|string, name: string}|null} Assignee.
 */
export function assigneeFromKey( key, label = '' ) {
	const match = /^(user|team|role):(.+)$/.exec( String( key ) );
	if ( ! match ) {
		return null;
	}
	const [ , type, raw ] = match;
	return {
		type,
		value: type === 'role' ? raw : Number( raw ),
		name: label,
	};
}

/**
 * Add an assignee once.
 *
 * @param {Array}  list     Current assignees.
 * @param {Object} assignee New one.
 * @return {Array} The list.
 */
export function addAssignee( list, assignee ) {
	const key = assigneeKey( assignee );
	return list.some( ( item ) => assigneeKey( item ) === key )
		? list
		: [ ...list, assignee ];
}

/**
 * Initials for a team chip, e.g. "Lumen Legal" → "LL".
 *
 * @param {string} name Name.
 * @return {string} Up to two letters.
 */
export function initials( name ) {
	return String( name || '' )
		.split( /\s+/ )
		.filter( Boolean )
		.slice( 0, 2 )
		.map( ( word ) => word[ 0 ].toUpperCase() )
		.join( '' );
}

/**
 * Steps to send with `PUT /workflows/{id}`: the loaded steps with new approval people.
 *
 * @param {Array}  steps     Steps from `GET /workflows/{id}`.
 * @param {Object} approvers Step key => assignees.
 * @return {Array} Step bodies.
 */
export function stepsForSave( steps, approvers ) {
	return steps.map( ( step ) => {
		const assignees =
			step.is_approval && approvers[ step.step_key ]
				? approvers[ step.step_key ]
				: step.assignees;
		return {
			...step,
			assignees: assignees.map( ( { type, value } ) =>
				value === undefined ? { type } : { type, value }
			),
		};
	} );
}

/**
 * "New set of steps" makes the set at once so the builder can open it. Leaving the builder
 * before the first save deletes it again, so an abandoned set doesn't stay in the list
 * (R309): only while it is still version 1 and no task uses it.
 *
 * @param {Function} api REST fetcher (`editorialorbit/v1`).
 * @param {number}   id  The set made by "New set of steps".
 * @return {Promise<boolean>} Whether it was deleted.
 */
export async function discardUnsavedSet( api, id ) {
	try {
		const set = await api( `/workflows/${ id }` );
		if ( Number( set?.version ) !== 1 || Number( set?.in_flight ) > 0 ) {
			return false;
		}
		await api( `/workflows/${ id }`, { method: 'DELETE' } );
		return true;
	} catch {
		return false;
	}
}
