/**
 * AssigneePicker (M1-T61; EO-SET-016, EO-WF-021, EO-WF-016): choose a person, a team or
 * "Task author" for a step, or several people for a team's members. Built on Orbit UI's
 * Combobox (`people` variant: avatars, team badge, "People" and "Teams" groups).
 *
 * Values are objects, as `eorb_steps.assignees` stores them:
 * `{type: 'user', value: 12}`, `{type: 'team', value: 3}`, `{type: 'author'}`.
 *
 * People come from `GET /users?search=` (2+ characters; `can` and `taskId` narrow the
 * list; the server also matches login names, so its results aren't filtered again), teams
 * from `GET /teams`. Until someone types, the picker hands Combobox a plain list, so the
 * names of chosen values (`known`, for values chosen before the picker loaded) are there
 * from the first render; once they type it searches through Combobox's loader.
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Combobox } from '@editorialorbit/ui';

/** Characters `GET /users` needs before it searches. */
export const MIN_SEARCH = 2;

const AUTHOR = 'author';

/**
 * The Combobox key of an assignee.
 *
 * @param {{type: string, value?: number}} assignee Assignee.
 * @return {string} `user:12`, `team:3` or `author`; '' when it isn't one.
 */
export function assigneeKey( assignee ) {
	if ( ! assignee || typeof assignee !== 'object' ) {
		return '';
	}
	if ( assignee.type === AUTHOR ) {
		return AUTHOR;
	}
	const id = Number( assignee.value );
	if (
		( assignee.type === 'user' || assignee.type === 'team' ) &&
		Number.isInteger( id ) &&
		id > 0
	) {
		return `${ assignee.type }:${ id }`;
	}
	return '';
}

/**
 * The assignee of a Combobox key.
 *
 * @param {string} key From assigneeKey().
 * @return {{type: string, value?: number}|null} Assignee, or null.
 */
export function parseAssigneeKey( key ) {
	if ( key === AUTHOR ) {
		return { type: AUTHOR };
	}
	const match = /^(user|team):(\d+)$/.exec( String( key || '' ) );
	return match ? { type: match[ 1 ], value: Number( match[ 2 ] ) } : null;
}

/**
 * A person from `GET /users` (or a team member) as an option.
 *
 * @param {{id: number, name: string}} person Person.
 * @return {Object} Combobox option.
 */
export function personOption( person ) {
	return {
		value: `user:${ person.id }`,
		label: person.name,
		group: __( 'People', 'editorialorbit' ),
		kind: 'person',
		avatarId: person.id,
	};
}

/**
 * A team from `GET /teams` as an option.
 *
 * @param {{id: number, name: string, member_count?: number}} team Team.
 * @return {Object} Combobox option.
 */
export function teamOption( team ) {
	const count = Number( team.member_count );
	return {
		value: `team:${ team.id }`,
		label: team.name,
		hint: Number.isFinite( count )
			? sprintf(
					/* translators: %d: number of people in the team. */
					_n( '%d person', '%d people', count, 'editorialorbit' ),
					count
			  )
			: undefined,
		group: __( 'Teams', 'editorialorbit' ),
		kind: 'team',
		avatarId: `team-${ team.id }`,
	};
}

/**
 * The "Task author" option.
 *
 * @return {Object} Combobox option.
 */
export function authorOption() {
	return {
		value: AUTHOR,
		label: __( 'Task author', 'editorialorbit' ),
		hint: __( 'Whoever created the task', 'editorialorbit' ),
		kind: 'person',
		avatarId: AUTHOR,
	};
}

/**
 * Options for a `known` entry (`{type, value, label}`), so chosen values show names.
 *
 * @param {{type: string, value?: number, label?: string, name?: string}} entry Entry.
 * @return {Object|null} Option.
 */
export function knownOption( entry ) {
	const key = assigneeKey( entry );
	if ( ! key ) {
		return null;
	}
	if ( key === AUTHOR ) {
		return authorOption();
	}
	const name = entry.label || entry.name || '';
	if ( ! name ) {
		// Without a name it would hide the one Combobox already knows.
		return null;
	}
	return entry.type === 'team'
		? teamOption( { id: entry.value, name } )
		: personOption( { id: entry.value, name } );
}

/**
 * Lower case without accents, as Combobox compares.
 *
 * @param {string} text Text.
 * @return {string} Folded text.
 */
const fold = ( text ) =>
	String( text || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase();

/**
 * Options whose label or hint contains the query.
 *
 * @param {Object[]} options Options.
 * @param {string}   query   Query.
 * @return {Object[]} Matches.
 */
export function filterByQuery( options, query ) {
	const needle = fold( query.trim() );
	return needle
		? options.filter( ( option ) =>
				fold( `${ option.label } ${ option.hint || '' }` ).includes(
					needle
				)
		  )
		: options;
}

/**
 * The list the Combobox filters: Task author, teams, then people, without duplicates or
 * excluded keys.
 *
 * @param {Object}   lists
 * @param {string[]} lists.kinds   Allowed types (`user`, `team`, `author`).
 * @param {Object[]} lists.teams   Team options.
 * @param {Object[]} lists.people  Person options.
 * @param {Object[]} lists.known   Options for chosen values.
 * @param {string[]} lists.exclude Keys never offered.
 * @return {Object[]} Options.
 */
export function mergeOptions( { kinds, teams, people, known, exclude = [] } ) {
	const seen = new Set( exclude );
	const options = [];
	const add = ( option ) => {
		if ( ! option || seen.has( option.value ) ) {
			return;
		}
		const type =
			option.value === AUTHOR ? AUTHOR : option.value.split( ':' )[ 0 ];
		if ( ! kinds.includes( type ) ) {
			return;
		}
		seen.add( option.value );
		options.push( option );
	};
	if ( kinds.includes( AUTHOR ) ) {
		add( authorOption() );
	}
	teams.forEach( add );
	[ ...known, ...people ]
		.filter( ( option ) => option.kind !== 'team' )
		.forEach( add );
	known.filter( ( option ) => option.kind === 'team' ).forEach( add );
	return options;
}

/**
 * The `GET /users` path for a search.
 *
 * @param {string}      search Query.
 * @param {string}      can    `view_task`, `edit_task`, `approve` or `assign`.
 * @param {number|null} taskId Task.
 * @return {string} Path below `editorialorbit/v1`.
 */
export function usersPath( search, can, taskId ) {
	const params = new URLSearchParams( { search, per_page: '20' } );
	if ( can ) {
		params.set( 'can', can );
	}
	if ( taskId ) {
		params.set( 'task_id', String( taskId ) );
	}
	return `/users?${ params.toString() }`;
}

const defaultFetcher = ( path ) =>
	apiFetch( { path: `/editorialorbit/v1${ path }` } );

/**
 * @param {Object}          props
 * @param {Object|Object[]} props.value         Assignee, or a list when `multiple`.
 * @param {Function}        props.onChange      Called with the new assignee(s).
 * @param {boolean}         [props.multiple]    Choose several.
 * @param {string[]}        [props.kinds]       Offer `user`, `team` and/or `author`.
 * @param {string}          [props.can]         `GET /users` `can` filter.
 * @param {number}          [props.taskId]      `GET /users` `task_id`.
 * @param {Object[]}        [props.known]       `{type, value, label}` for chosen values.
 * @param {Object[]}        [props.exclude]     Assignees never offered.
 * @param {Function}        [props.fetcher]     `( path ) => Promise`, path below `editorialorbit/v1`.
 * @param {string}          [props.placeholder]
 */
export function AssigneePicker( {
	value,
	onChange,
	multiple = false,
	kinds = [ 'user', 'team', AUTHOR ],
	can,
	taskId,
	known = [],
	exclude = [],
	fetcher = defaultFetcher,
	placeholder,
	...rest
} ) {
	const [ teams, setTeams ] = useState( [] );
	const [ people, setPeople ] = useState( [] );
	const [ typing, setTyping ] = useState( false );
	const kindsKey = kinds.join( ',' );
	const wantsTeams = kinds.includes( 'team' );
	const wantsPeople = kinds.includes( 'user' );

	useEffect( () => {
		if ( ! wantsTeams ) {
			return;
		}
		let live = true;
		fetcher( '/teams?per_page=100' )
			.then(
				( list ) => live && setTeams( ( list || [] ).map( teamOption ) )
			)
			.catch( () => {} );
		return () => {
			live = false;
		};
		// The fetcher is stable per screen; a new function each render must not refetch.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ wantsTeams ] );

	const knownOptions = useMemo(
		() => known.map( knownOption ).filter( Boolean ),
		[ known ]
	);
	const excludeKeys = useMemo(
		() => exclude.map( assigneeKey ).filter( Boolean ),
		[ exclude ]
	);
	const list = useCallback(
		( found ) =>
			mergeOptions( {
				kinds: kindsKey.split( ',' ),
				teams,
				people: found,
				known: knownOptions,
				exclude: excludeKeys,
			} ),
		[ kindsKey, teams, knownOptions, excludeKeys ]
	);
	const plain = useMemo( () => list( people ), [ list, people ] );

	// Combobox debounces the loader and drops answers to old queries.
	const load = async ( query ) => {
		const search = query.trim();
		if ( ! wantsPeople || search.length < MIN_SEARCH ) {
			return filterByQuery( plain, search );
		}
		const found = ( await fetcher( usersPath( search, can, taskId ) ) ).map(
			personOption
		);
		setPeople( ( current ) => {
			const byKey = new Map(
				current.map( ( option ) => [ option.value, option ] )
			);
			found.forEach( ( option ) => byKey.set( option.value, option ) );
			return [ ...byKey.values() ];
		} );
		// Found people as the server matched them (login names too), plus teams, Task author
		// and already chosen people whose names match.
		const keep = new Set( [
			...found.map( ( option ) => option.value ),
			...filterByQuery( list( [] ), search ).map(
				( option ) => option.value
			),
		] );
		return list( found ).filter( ( option ) => keep.has( option.value ) );
	};

	const keys = multiple
		? ( Array.isArray( value ) ? value : [] )
				.map( assigneeKey )
				.filter( Boolean )
		: assigneeKey( value );

	const change = useCallback(
		( next ) => {
			if ( multiple ) {
				onChange(
					( Array.isArray( next ) ? next : [] )
						.map( parseAssigneeKey )
						.filter( Boolean )
				);
			} else {
				onChange( parseAssigneeKey( next ) );
			}
		},
		[ multiple, onChange ]
	);

	let hint = placeholder;
	if ( hint === undefined ) {
		hint = wantsPeople
			? __( 'Type a name to find people', 'editorialorbit' )
			: __( 'Choose a team', 'editorialorbit' );
	}

	return (
		<Combobox
			variant="people"
			multiple={ multiple }
			value={ keys }
			onChange={ change }
			options={ typing ? load : plain }
			placeholder={ hint }
			onInput={ () => setTyping( true ) }
			{ ...rest }
		/>
	);
}

export default AssigneePicker;
