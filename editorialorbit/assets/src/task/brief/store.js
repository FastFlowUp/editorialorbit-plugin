/**
 * The task's brief, shared by the Brief button on the Write strip ("Brief attached",
 * "Updated since you started") and the Brief panel, so both read one `GET …/brief`.
 *
 *   const { state, load, setBrief, setEmpty } = useBrief( taskId, calls );
 *
 * `state.status` is `idle`, `loading`, `ready` (a brief), `empty` (no brief yet:
 * `state.empty = {template, canEdit}`) or `error` (`state.error`).
 */
import {
	useCallback,
	useEffect,
	useSyncExternalStore,
} from '@wordpress/element';
import { noBrief } from './model';

const IDLE = Object.freeze( { status: 'idle' } );

const entries = new Map();

function entry( taskId ) {
	if ( ! entries.has( taskId ) ) {
		entries.set( taskId, {
			state: IDLE,
			listeners: new Set(),
			loading: null,
		} );
	}
	return entries.get( taskId );
}

function publish( taskId, state ) {
	const item = entry( taskId );
	item.state = state;
	item.listeners.forEach( ( listener ) => listener() );
}

/**
 * Load the brief once (or again with `force`).
 *
 * @param {number}  taskId Task.
 * @param {Object}  calls  briefCalls().
 * @param {boolean} force  Load even when loaded.
 * @return {Promise<void>} Settles when loaded.
 */
export function loadBrief( taskId, calls, force = false ) {
	const item = entry( taskId );
	if ( item.loading ) {
		return item.loading;
	}
	if ( ! force && item.state.status !== 'idle' ) {
		return Promise.resolve();
	}
	publish( taskId, { ...item.state, status: 'loading' } );
	item.loading = calls
		.get( taskId )
		.then(
			( brief ) => publish( taskId, { status: 'ready', brief } ),
			( error ) => {
				const empty = noBrief( error );
				publish(
					taskId,
					empty
						? { status: 'empty', empty }
						: { status: 'error', error }
				);
			}
		)
		.finally( () => {
			item.loading = null;
		} );
	return item.loading;
}

/** Forget every loaded brief (tests). */
export function resetBriefs() {
	entries.clear();
}

/**
 * @param {number}  taskId         Task.
 * @param {Object}  calls          briefCalls().
 * @param {Object}  [options]
 * @param {boolean} [options.load] Load on mount (default true).
 * @return {Object} `{state, load, setBrief, setEmpty}`.
 */
export function useBrief( taskId, calls, { load = true } = {} ) {
	const subscribe = useCallback(
		( listener ) => {
			const item = entry( taskId );
			item.listeners.add( listener );
			return () => item.listeners.delete( listener );
		},
		[ taskId ]
	);
	const read = useCallback( () => entry( taskId ).state, [ taskId ] );
	const state = useSyncExternalStore( subscribe, read, read );

	useEffect( () => {
		if ( load && calls ) {
			loadBrief( taskId, calls );
		}
	}, [ taskId, calls, load ] );

	return {
		state,
		load: useCallback(
			() => loadBrief( taskId, calls, true ),
			[ taskId, calls ]
		),
		setBrief: useCallback(
			( brief ) => publish( taskId, { status: 'ready', brief } ),
			[ taskId ]
		),
		setEmpty: useCallback(
			( empty ) => publish( taskId, { status: 'empty', empty } ),
			[ taskId ]
		),
	};
}
