/**
 * A tiny external store and its React hook, shared by `stores/{plan,workflows,
 * notifications,settings}.js`.
 *
 *   const store = createStore( { count: 0 } );
 *   store.setState( ( state ) => ( { count: state.count + 1 } ) );
 *   const count = useStore( store, ( state ) => state.count );
 *
 * `setState` merges a partial object (or the object a function returns) into the state and
 * notifies subscribers once. Selectors should return stable values (a field, not a new
 * object), as with `useSyncExternalStore`.
 */
import { useSyncExternalStore } from '@wordpress/element';

/**
 * @template S
 * @typedef {Object} Store
 * @property {() => S}                                                  getState  Current state.
 * @property {(partial: Partial<S>|((state: S) => Partial<S>)) => void} setState  Merge and notify.
 * @property {(listener: () => void) => () => void}                     subscribe Returns the unsubscribe.
 */

/**
 * @template S
 * @param {S} initial Initial state.
 * @return {Store<S>} The store.
 */
export function createStore( initial ) {
	let state = initial;
	const listeners = new Set();

	return {
		getState: () => state,
		setState( partial ) {
			const change =
				typeof partial === 'function' ? partial( state ) : partial;
			if ( ! change || typeof change !== 'object' ) {
				return;
			}
			state = { ...state, ...change };
			listeners.forEach( ( listener ) => listener() );
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
	};
}

const identity = ( state ) => state;

/**
 * Read a store in a component; re-renders when the selected value changes.
 *
 * @template S, T
 * @param {Store<S>}        store      The store.
 * @param {(state: S) => T} [selector] Picks the value.
 * @return {T} The selected value.
 */
export function useStore( store, selector = identity ) {
	const read = () => selector( store.getState() );
	return useSyncExternalStore( store.subscribe, read, read );
}
