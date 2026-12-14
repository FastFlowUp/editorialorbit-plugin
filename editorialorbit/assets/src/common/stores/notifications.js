/**
 * The notifications store (`editorialorbit/notifications`): the bell's unread count and the
 * drawer's list (EO-CORE-009, R40c; rest-api.md `GET /notifications` with `X-EO-Unread`).
 *
 *   const notifications = getNotificationsStore( { unread: 3 } ); // count printed by PHP
 *   notifications.load( { status: 'unread' } );
 *   const unread = useStore( notifications, ( state ) => state.unread );
 *   notifications.markRead( 12 );   // optimistic; rolled back on failure
 *   notifications.markAllRead();
 */
import { apiFromBoot, intHeader } from '../api';
import { createStore } from './createStore';

/** Drawer page size (SCR-CORE-02: latest 30). */
export const NOTIFICATIONS_PER_PAGE = 30;

/**
 * @param {Object}   [options]
 * @param {Function} [options.api]    Client from createApi().
 * @param {number}   [options.unread] Starting unread count.
 * @return {Object} The store with its actions.
 */
export function createNotificationsStore( {
	api = apiFromBoot(),
	unread = 0,
} = {} ) {
	const store = createStore( {
		items: [],
		unread: Number( unread ) || 0,
		page: 0,
		totalPages: 1,
		status: 'idle',
		error: null,
	} );

	/**
	 * Load a page (page 1 replaces the list, later pages append).
	 *
	 * @param {Object}           [args]
	 * @param {'all'|'unread'}   [args.status]
	 * @param {'all'|'mentions'} [args.type]   `mentions`: only `mentioned` and `comment_reply` (R139).
	 * @param {number}           [args.page]
	 * @return {Promise<void>} Settles when loaded.
	 */
	const load = async ( { status = 'all', type = 'all', page = 1 } = {} ) => {
		store.setState( { status: 'loading', error: null } );
		try {
			const result = await api.list( '/notifications', {
				query: {
					status,
					...( type === 'all' ? {} : { type } ),
					page,
					per_page: NOTIFICATIONS_PER_PAGE,
				},
			} );
			store.setState( ( state ) => ( {
				items:
					page === 1
						? result.data
						: [ ...state.items, ...result.data ],
				unread: intHeader(
					result.headers,
					'X-EO-Unread',
					state.unread
				),
				page,
				totalPages: result.totalPages,
				status: 'ready',
			} ) );
		} catch ( error ) {
			store.setState( { status: 'error', error } );
		}
	};

	const setRead = ( ids, read ) =>
		store.setState( ( state ) => ( {
			items: state.items.map( ( item ) =>
				ids === null || ids.includes( item.id )
					? {
							...item,
							read_at: read
								? item.read_at || new Date().toISOString()
								: null,
					  }
					: item
			),
		} ) );

	/**
	 * `POST /notifications/{id}/read`.
	 *
	 * @param {number} id Notification ID.
	 * @return {Promise<void>} Rejects when the server refuses (the change is undone).
	 */
	const markRead = async ( id ) => {
		const before = store.getState();
		const item = before.items.find( ( entry ) => entry.id === id );
		if ( item && ! item.read_at ) {
			setRead( [ id ], true );
			store.setState( { unread: Math.max( 0, before.unread - 1 ) } );
		}
		try {
			await api( `/notifications/${ id }/read`, { method: 'POST' } );
		} catch ( error ) {
			store.setState( { items: before.items, unread: before.unread } );
			throw error;
		}
	};

	/**
	 * `POST /notifications/read-all`.
	 *
	 * @return {Promise<void>} Rejects when the server refuses (the change is undone).
	 */
	const markAllRead = async () => {
		const before = store.getState();
		setRead( null, true );
		store.setState( { unread: 0 } );
		try {
			await api( '/notifications/read-all', { method: 'POST' } );
		} catch ( error ) {
			store.setState( { items: before.items, unread: before.unread } );
			throw error;
		}
	};

	return { ...store, load, markRead, markAllRead };
}

let shared = null;

/**
 * The page's notifications store.
 *
 * @param {Object} [initial] Options for the first call (`{unread}`).
 * @return {ReturnType<typeof createNotificationsStore>} The store.
 */
export function getNotificationsStore( initial = {} ) {
	if ( ! shared ) {
		shared = createNotificationsStore( initial );
	}
	return shared;
}
