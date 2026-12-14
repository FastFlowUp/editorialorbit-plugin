/**
 * The Plan store (`editorialorbit/plan`, codebase.md §1): tasks shared by every Plan view,
 * Home and quick create, so a change in one view shows in every other (PRD Plan goal).
 *
 *   const plan = getPlanStore();                       // the page's store
 *   const { tasks, status, total } = useTasks( plan, { status: [ 'draft' ], per_page: 200 } );
 *   const task = await plan.createTask( { title: 'Q4 pricing explainer' } );
 *   await plan.updateTask( 42, { planned_at: '2026-12-10T09:00:00Z' } ); // optimistic
 *   const meta = useStore( plan, ( state ) => state.meta );               // GET /tasks/filters
 *
 * Tasks are kept once by ID (`state.tasks`) and each `GET /tasks` query keeps its ID list
 * (`state.queries[key]`). Creating or changing a task updates it everywhere at once, then
 * re-fetches the queries on screen so filters and order stay right. Other bundles on the
 * page (the "+ New" button) announce new tasks with the `editorialorbit:task-created`
 * window event; the store picks them up.
 */
import { useEffect } from '@wordpress/element';
import { apiFromBoot, toQueryString } from '../api';
import { readBoot } from '../boot';
import { createStore, useStore } from './createStore';

/** Window event with `detail.task` after a task is created anywhere on the page. */
export const TASK_CREATED_EVENT = 'editorialorbit:task-created';

/** Window event with `detail.task` after a task changes anywhere on the page. */
export const TASK_UPDATED_EVENT = 'editorialorbit:task-updated';

/** Default `per_page` of the Plan views' queries (max 500, rest-api.md §3). */
export const PLAN_PER_PAGE = 200;

/**
 * Tell every store on the page about a task (other bundles have their own store).
 *
 * @param {string} type `TASK_CREATED_EVENT` or `TASK_UPDATED_EVENT`.
 * @param {Object} task Task.
 */
export function broadcastTask( type, task ) {
	if ( typeof window === 'undefined' || ! task ) {
		return;
	}
	window.dispatchEvent(
		new window.CustomEvent( type, { detail: { task } } )
	);
}

/**
 * The cache key of a query: its parameters in a stable order.
 *
 * @param {Object} params `GET /tasks` parameters.
 * @return {string} Key.
 */
export function queryKey( params = {} ) {
	const sorted = {};
	Object.keys( params )
		.sort()
		.forEach( ( key ) => {
			sorted[ key ] = params[ key ];
		} );
	return toQueryString( sorted );
}

const EMPTY_QUERY = Object.freeze( {
	ids: [],
	total: 0,
	truncated: false,
	status: 'idle',
	error: null,
} );

/**
 * @typedef {Object} PlanState
 * @property {Object<number, Object>}           tasks      Tasks by ID.
 * @property {Object<string, Object>}           queries    `{ids, total, truncated, status, error}` by key.
 * @property {Object|null}                      meta       `GET /tasks/filters`, once loaded.
 * @property {'idle'|'loading'|'ready'|'error'} metaStatus Whether the filter options loaded.
 * @property {Object}                           prefs      `plan` part of `GET /me/preferences`.
 */

/**
 * Build a Plan store.
 *
 * @param {Object}   [options]
 * @param {Function} [options.api]    Client from createApi().
 * @param {Object}   [options.prefs]  Plan preferences from the boot data.
 * @param {boolean}  [options.listen] Listen for the page-wide task events (default true).
 * @return {Object} The store with its actions.
 */
export function createPlanStore( {
	api = apiFromBoot(),
	prefs = {},
	listen = true,
} = {} ) {
	const store = createStore( {
		tasks: {},
		queries: {},
		meta: null,
		metaStatus: 'idle',
		metaError: null,
		prefs: { ...prefs },
	} );
	const params = new Map(); // key → params
	const active = new Map(); // key → number of components showing it
	const inflight = new Map(); // key → promise
	let metaPromise = null;

	const setQuery = ( key, change ) =>
		store.setState( ( state ) => ( {
			queries: {
				...state.queries,
				[ key ]: {
					...( state.queries[ key ] || EMPTY_QUERY ),
					...change,
				},
			},
		} ) );

	const mergeTasks = ( list ) =>
		store.setState( ( state ) => {
			const tasks = { ...state.tasks };
			list.forEach( ( task ) => {
				if ( task && task.id ) {
					tasks[ task.id ] = task;
				}
			} );
			return { tasks };
		} );

	/**
	 * Run a `GET /tasks` query and keep its result.
	 *
	 * @param {Object}  query           Parameters.
	 * @param {Object}  [options]
	 * @param {boolean} [options.quiet] Keep showing the old result while it loads.
	 * @return {Promise<Object>} The query state.
	 */
	const fetchTasks = ( query = {}, { quiet = false } = {} ) => {
		const key = queryKey( query );
		params.set( key, query );
		if ( inflight.has( key ) ) {
			return inflight.get( key );
		}
		const current = store.getState().queries[ key ];
		if ( ! quiet || ! current || current.status !== 'ready' ) {
			setQuery( key, { status: 'loading', error: null } );
		}
		const request = api
			.list( '/tasks', { query } )
			.then( ( { data, total, truncated } ) => {
				mergeTasks( data );
				setQuery( key, {
					ids: data.map( ( task ) => task.id ),
					total,
					truncated,
					status: 'ready',
					error: null,
				} );
				return store.getState().queries[ key ];
			} )
			.catch( ( error ) => {
				setQuery( key, { status: 'error', error } );
				return store.getState().queries[ key ];
			} )
			.finally( () => inflight.delete( key ) );
		inflight.set( key, request );
		return request;
	};

	/**
	 * Re-fetch every query a component is showing, keeping the old result on screen.
	 *
	 * @return {Promise<void>} Settles when all are back.
	 */
	const refresh = () =>
		Promise.all(
			[ ...active.keys() ].map( ( key ) =>
				fetchTasks( params.get( key ) || {}, { quiet: true } )
			)
		).then( () => undefined );

	/**
	 * Put a task in the store; with `prepend` its ID is added to every query on screen so it
	 * shows at once (the refresh that follows corrects filters and order).
	 *
	 * @param {Object}  task              Task.
	 * @param {Object}  [options]
	 * @param {boolean} [options.prepend] Add to the queries on screen.
	 */
	const upsertTask = ( task, { prepend = false } = {} ) => {
		if ( ! task?.id ) {
			return;
		}
		mergeTasks( [ task ] );
		if ( prepend ) {
			store.setState( ( state ) => {
				const queries = { ...state.queries };
				active.forEach( ( count, key ) => {
					const query = queries[ key ];
					if ( query && ! query.ids.includes( task.id ) ) {
						queries[ key ] = {
							...query,
							ids: [ task.id, ...query.ids ],
							total: query.total + 1,
						};
					}
				} );
				return { queries };
			} );
		}
	};

	/**
	 * Drop a task from the store and every query.
	 *
	 * @param {number} id Task ID.
	 */
	const removeTask = ( id ) =>
		store.setState( ( state ) => {
			const tasks = { ...state.tasks };
			delete tasks[ id ];
			const queries = {};
			Object.entries( state.queries ).forEach( ( [ key, query ] ) => {
				queries[ key ] = query.ids.includes( id )
					? {
							...query,
							ids: query.ids.filter( ( other ) => other !== id ),
							total: Math.max( 0, query.total - 1 ),
					  }
					: query;
			} );
			return { tasks, queries };
		} );

	/**
	 * `POST /tasks`; the task shows in every view at once.
	 *
	 * @param {Object} input `{title, post_type?, status?, planned_at?, due_at?, assignee_id?, campaign_id?, create_post?}`.
	 * @return {Promise<Object>} The new task.
	 */
	const createTask = async ( input ) => {
		const task = await api( '/tasks', { method: 'POST', data: input } );
		upsertTask( task, { prepend: true } );
		broadcastTask( TASK_CREATED_EVENT, task );
		refresh();
		return task;
	};

	/**
	 * `PATCH /tasks/{id}`. The change shows at once and is rolled back when the server
	 * refuses it (the error is re-thrown for the caller's message: `403 eorb_publish_gate`,
	 * `409 eorb_transition_invalid`, …).
	 *
	 * @param {number} id                   Task ID.
	 * @param {Object} changes              Fields to change.
	 * @param {Object} [options]
	 * @param {Object} [options.optimistic] Fields to show while saving (defaults to `changes`).
	 * @return {Promise<Object>} The saved task.
	 */
	const updateTask = async ( id, changes, { optimistic = changes } = {} ) => {
		const before = store.getState().tasks[ id ];
		if ( before && optimistic ) {
			mergeTasks( [ { ...before, ...optimistic } ] );
		}
		try {
			const task = await api( `/tasks/${ id }`, {
				method: 'PATCH',
				data: changes,
			} );
			mergeTasks( [ task ] );
			broadcastTask( TASK_UPDATED_EVENT, task );
			refresh();
			return task;
		} catch ( error ) {
			if ( before ) {
				mergeTasks( [ before ] );
			}
			throw error;
		}
	};

	/**
	 * `GET /tasks/filters` once per page.
	 *
	 * @return {Promise<Object|null>} The filter options.
	 */
	const loadMeta = () => {
		if ( metaPromise ) {
			return metaPromise;
		}
		store.setState( { metaStatus: 'loading', metaError: null } );
		metaPromise = api( '/tasks/filters' )
			.then( ( meta ) => {
				store.setState( { meta, metaStatus: 'ready' } );
				return meta;
			} )
			.catch( ( error ) => {
				metaPromise = null;
				store.setState( { metaStatus: 'error', metaError: error } );
				return null;
			} );
		return metaPromise;
	};

	/**
	 * Save Plan preferences (`PATCH /me/preferences {plan}`); shown at once, kept on failure
	 * for this page only.
	 *
	 * @param {Object} change `{last_view?, list_columns?, calendar_view?, …}`.
	 * @return {Promise<Object>} The saved preferences.
	 */
	const savePrefs = ( change ) => {
		store.setState( ( state ) => ( {
			prefs: { ...state.prefs, ...change },
		} ) );
		return api( '/me/preferences', {
			method: 'PATCH',
			data: { plan: change },
		} )
			.then( ( saved ) => {
				if ( saved?.plan ) {
					store.setState( { prefs: saved.plan } );
				}
				return store.getState().prefs;
			} )
			.catch( () => store.getState().prefs );
	};

	const track = ( query ) => {
		const key = queryKey( query );
		params.set( key, query );
		active.set( key, ( active.get( key ) || 0 ) + 1 );
		return () => {
			const count = ( active.get( key ) || 1 ) - 1;
			if ( count > 0 ) {
				active.set( key, count );
			} else {
				active.delete( key );
			}
		};
	};

	if ( listen && typeof window !== 'undefined' ) {
		window.addEventListener( TASK_CREATED_EVENT, ( event ) => {
			const task = event.detail?.task;
			if ( task && ! store.getState().tasks[ task.id ] ) {
				upsertTask( task, { prepend: true } );
				refresh();
			}
		} );
		window.addEventListener( TASK_UPDATED_EVENT, ( event ) => {
			const task = event.detail?.task;
			const known = task && store.getState().tasks[ task.id ];
			if ( known && known.updated_at !== task.updated_at ) {
				mergeTasks( [ task ] );
			}
		} );
	}

	return {
		...store,
		fetchTasks,
		refresh,
		upsertTask,
		removeTask,
		createTask,
		updateTask,
		loadMeta,
		savePrefs,
		track,
	};
}

let shared = null;

/**
 * The page's Plan store, created on first use from the boot data.
 *
 * @return {ReturnType<typeof createPlanStore>} The store.
 */
export function getPlanStore() {
	if ( ! shared ) {
		shared = createPlanStore( { prefs: readBoot()?.plan?.prefs || {} } );
	}
	return shared;
}

/**
 * The tasks of one query, fetched on mount and when the parameters change.
 *
 * @param {Object}  store             A Plan store.
 * @param {Object}  query             `GET /tasks` parameters; pass a memoised object.
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] False to wait (default true).
 * @return {{tasks: Object[], total: number, truncated: boolean, status: string, error: any, reload: () => Promise<Object>}} The result.
 */
export function useTasks( store, query, { enabled = true } = {} ) {
	const key = queryKey( query );
	const entry =
		useStore( store, ( state ) => state.queries[ key ] ) || EMPTY_QUERY;
	const byId = useStore( store, ( state ) => state.tasks );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		const untrack = store.track( query );
		const current = store.getState().queries[ key ];
		store.fetchTasks( query, { quiet: current?.status === 'ready' } );
		return untrack;
		// `key` stands for `query`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ store, key, enabled ] );

	return {
		tasks: entry.ids.map( ( id ) => byId[ id ] ).filter( Boolean ),
		total: entry.total,
		truncated: entry.truncated,
		status: enabled ? entry.status : 'idle',
		error: entry.error,
		reload: () => store.fetchTasks( query ),
	};
}
