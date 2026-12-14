/**
 * The settings store (`editorialorbit/settings`): `GET|PUT /settings/{tab}` values, loaded
 * once per tab and shared by every screen that reads a site setting (Plan reads
 * `general` for the week start and statuses; Settings sections save through it).
 *
 *   const settings = getSettingsStore();
 *   settings.load( 'general' );
 *   const general = useStore( settings, ( state ) => state.tabs.general );
 *   await settings.save( 'general', values );   // rejects with field errors (400)
 */
import { apiFromBoot } from '../api';
import { createStore } from './createStore';

/**
 * @param {Object}   [options]
 * @param {Function} [options.api] Client from createApi().
 * @return {Object} The store with `load(tab)` and `save(tab, values)`.
 */
export function createSettingsStore( { api = apiFromBoot() } = {} ) {
	const store = createStore( { tabs: {}, status: {}, errors: {} } );
	const pending = new Map();

	const setTab = ( tab, change ) =>
		store.setState( ( state ) => ( {
			tabs:
				'values' in change
					? { ...state.tabs, [ tab ]: change.values }
					: state.tabs,
			status: { ...state.status, [ tab ]: change.status },
			errors: { ...state.errors, [ tab ]: change.error || null },
		} ) );

	const load = ( tab, { force = false } = {} ) => {
		if ( pending.has( tab ) && ! force ) {
			return pending.get( tab );
		}
		setTab( tab, { status: 'loading' } );
		const request = api( `/settings/${ tab }` )
			.then( ( values ) => {
				setTab( tab, { values, status: 'ready' } );
				return values;
			} )
			.catch( ( error ) => {
				pending.delete( tab );
				setTab( tab, { status: 'error', error } );
				return null;
			} );
		pending.set( tab, request );
		return request;
	};

	const save = async ( tab, values ) => {
		setTab( tab, { status: 'saving' } );
		try {
			const saved = await api( `/settings/${ tab }`, {
				method: 'PUT',
				data: values,
			} );
			setTab( tab, { values: saved, status: 'ready' } );
			pending.set( tab, Promise.resolve( saved ) );
			return saved;
		} catch ( error ) {
			setTab( tab, { status: 'error', error } );
			throw error;
		}
	};

	return { ...store, load, save };
}

let shared = null;

/** @return {ReturnType<typeof createSettingsStore>} The page's settings store. */
export function getSettingsStore() {
	if ( ! shared ) {
		shared = createSettingsStore();
	}
	return shared;
}
