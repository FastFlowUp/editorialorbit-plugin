/**
 * The board's own choices (SCR-PLAN-02):
 *
 * - `lanes`: swimlanes, in the URL as `&lanes=` so a shared link opens the same board.
 * - `folded`: folded columns (Published starts folded), remembered per user.
 * - `fields`: which card fields show ("Card fields"), remembered per user.
 *
 * Folded columns and card fields are `board_folded` and `board_fields` in `eorb_plan_prefs`
 * (data-model.md §7), read from the Plan store (boot data `plan.prefs`) and saved with its
 * `savePrefs()` (`PATCH /me/preferences {plan}`). Choices an earlier build kept in this
 * browser (`localStorage['eorb-plan-board:<user id>']`) are sent to the server once, then
 * dropped.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { DEFAULT_CARD_FIELDS } from '../../../common/components/TaskCard';
import { getPlanStore, useStore } from '../../../common/stores';
import { DEFAULT_FOLDED, LANES } from './columns';

const LEGACY_PREFIX = 'eorb-plan-board:';

/**
 * Choices an earlier build kept in this browser, as a `plan` preferences change; the stored
 * copy is removed. Values the server would refuse are left out.
 *
 * @param {number|string} userId User ID.
 * @return {Object|null} `{board_folded?, board_fields?}`, or null when nothing was kept.
 */
export function takeLegacyPrefs( userId ) {
	let value = null;
	try {
		const raw = window.localStorage?.getItem( LEGACY_PREFIX + userId );
		if ( raw === null || raw === undefined ) {
			return null;
		}
		window.localStorage.removeItem( LEGACY_PREFIX + userId );
		value = JSON.parse( raw );
	} catch ( error ) {
		return null;
	}
	if ( ! value || typeof value !== 'object' ) {
		return null;
	}

	const change = {};
	if (
		Array.isArray( value.folded ) &&
		value.folded.every(
			( slug ) =>
				typeof slug === 'string' && /^[a-z0-9_-]{1,64}$/.test( slug )
		)
	) {
		change.board_folded = [ ...new Set( value.folded ) ].slice( 0, 50 );
	}
	if ( value.fields && typeof value.fields === 'object' ) {
		const fields = {};
		Object.keys( DEFAULT_CARD_FIELDS ).forEach( ( key ) => {
			if ( typeof value.fields[ key ] === 'boolean' ) {
				fields[ key ] = value.fields[ key ];
			}
		} );
		if ( Object.keys( fields ).length ) {
			change.board_fields = fields;
		}
	}
	return Object.keys( change ).length ? change : null;
}

/**
 * The swimlane choice from a query string.
 *
 * @param {string} search `window.location.search`.
 * @return {string} `none`, `assignee`, `campaign` or `site`.
 */
export function readLanes( search ) {
	const value = new URLSearchParams( search ).get( 'lanes' ) || 'none';
	if ( ! LANES.includes( value ) ) {
		return 'none';
	}
	return value;
}

/**
 * @param {Object}        options
 * @param {number|string} options.userId  User ID.
 * @param {Object}        [options.store] Plan store (the page's by default).
 * @return {{lanes: string, setLanes: Function, folded: string[], setFolded: Function, fields: Object, setField: Function}} Choices.
 */
export function useBoardPrefs( { userId, store = getPlanStore() } ) {
	const prefs = useStore( store, ( state ) => state.prefs );
	const [ lanes, setLanesState ] = useState( () =>
		readLanes( window.location.search )
	);

	useEffect( () => {
		const legacy = takeLegacyPrefs( userId );
		if ( legacy ) {
			store.savePrefs( legacy );
		}
	}, [ store, userId ] );

	useEffect( () => {
		const sync = () => setLanesState( readLanes( window.location.search ) );
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [] );

	const setLanes = useCallback( ( next ) => {
		setLanesState( next );
		const url = new URL( window.location.href );
		if ( next && next !== 'none' ) {
			url.searchParams.set( 'lanes', next );
		} else {
			url.searchParams.delete( 'lanes' );
		}
		window.history.replaceState( window.history.state, '', url.toString() );
	}, [] );

	const folded = Array.isArray( prefs?.board_folded )
		? prefs.board_folded
		: DEFAULT_FOLDED;
	const storedFields = prefs?.board_fields;
	const fields = useMemo(
		() => ( { ...DEFAULT_CARD_FIELDS, ...( storedFields || {} ) } ),
		[ storedFields ]
	);

	const setFolded = useCallback(
		( slug, fold ) => {
			const without = folded.filter( ( item ) => item !== slug );
			store.savePrefs( {
				board_folded: fold ? [ ...without, slug ] : without,
			} );
		},
		[ folded, store ]
	);

	const setField = useCallback(
		( key, on ) =>
			store.savePrefs( { board_fields: { ...fields, [ key ]: on } } ),
		[ fields, store ]
	);

	return { lanes, setLanes, folded, setFolded, fields, setField };
}
