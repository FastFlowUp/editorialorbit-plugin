/**
 * The workflows store (`editorialorbit/workflows`): the site's step sets from
 * `GET /workflows`, loaded once per page and shared by the Plan filters ("Steps", "Step"),
 * the task page and Settings › Steps.
 *
 *   const workflows = getWorkflowsStore();
 *   workflows.load();                                   // once; later calls reuse it
 *   const list = useStore( workflows, ( state ) => state.items );
 *   workflows.invalidate();                             // after Settings saves one
 */
import { apiFromBoot } from '../api';
import { createStore } from './createStore';

/**
 * @param {Object}   [options]
 * @param {Function} [options.api] Client from createApi().
 * @return {Object} The store with `load()` and `invalidate()`.
 */
export function createWorkflowsStore( { api = apiFromBoot() } = {} ) {
	const store = createStore( { items: [], status: 'idle', error: null } );
	let pending = null;

	const load = ( { force = false } = {} ) => {
		if ( pending && ! force ) {
			return pending;
		}
		store.setState( { status: 'loading', error: null } );
		pending = api( '/workflows' )
			.then( ( items ) => {
				store.setState( {
					items: Array.isArray( items ) ? items : [],
					status: 'ready',
				} );
				return store.getState().items;
			} )
			.catch( ( error ) => {
				pending = null;
				store.setState( { status: 'error', error } );
				return [];
			} );
		return pending;
	};

	return {
		...store,
		load,
		invalidate: () => load( { force: true } ),
		/**
		 * A workflow by ID from what is loaded.
		 *
		 * @param {number} id Workflow ID.
		 * @return {Object|undefined} The workflow.
		 */
		get: ( id ) =>
			store
				.getState()
				.items.find( ( item ) => Number( item.id ) === Number( id ) ),
	};
}

let shared = null;

/** @return {ReturnType<typeof createWorkflowsStore>} The page's workflows store. */
export function getWorkflowsStore() {
	if ( ! shared ) {
		shared = createWorkflowsStore();
	}
	return shared;
}
