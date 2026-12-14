/**
 * A stored settings tab as a form: loads `GET /settings/{tab}`, tracks changes, saves the
 * changed keys with `PUT /settings/{tab}` and plugs into the shell's sticky save bar and
 * unsaved-changes prompt (EO-SET-001, patterns/settings-page.md).
 *
 * Other tabs get it as `window.editorialOrbit.settings.useSettingsForm`.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useToast } from '@editorialorbit/ui';
import { useSettings } from './context';
import { errorMessage, fieldErrors } from './api';
import { changedKeys, pick } from './form-utils';

const LOADING = {
	status: 'loading',
	values: {},
	saved: {},
	locked: {},
	errors: {},
	loadError: '',
	saving: false,
};

/**
 * @param {string}   tab                    Tab key, e.g. `general`.
 * @param {Object}   [options]              Options.
 * @param {string}   [options.savedMessage] Toast after a save (default "Settings saved").
 * @param {Function} [options.beforeSave]   `async ( values ) => extra|false`: extra body fields for
 *                                          the PUT (e.g. `{ confirm: true }`), or false to cancel.
 * @return {Object} `{status, values, saved, locked, errors, loadError, saving, changed, reload, setValue}`.
 */
export function useSettingsForm( tab, { savedMessage, beforeSave } = {} ) {
	const { api, setForm } = useSettings();
	const toast = useToast();
	const [ state, setState ] = useState( LOADING );

	const load = useCallback( async () => {
		setState( LOADING );
		try {
			const response = await api( `/settings/${ tab }` );
			setState( {
				...LOADING,
				status: 'ready',
				values: response.values || {},
				saved: response.values || {},
				locked: response.locked || {},
			} );
		} catch ( error ) {
			setState( {
				...LOADING,
				status: 'error',
				loadError: errorMessage( error ),
			} );
		}
	}, [ api, tab ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const changed = useMemo(
		() =>
			state.status === 'ready'
				? changedKeys( state.values, state.saved, state.locked )
				: [],
		[ state.status, state.values, state.saved, state.locked ]
	);

	const setValue = useCallback( ( key, value ) => {
		setState( ( current ) => {
			const errors = { ...current.errors };
			delete errors[ key ];
			return {
				...current,
				values: { ...current.values, [ key ]: value },
				errors,
			};
		} );
	}, [] );

	const discard = useCallback( () => {
		setState( ( current ) => ( {
			...current,
			values: current.saved,
			errors: {},
		} ) );
	}, [] );

	const save = async () => {
		if ( ! changed.length || state.saving ) {
			return ! changed.length;
		}
		const values = pick( state.values, changed );
		const extra = beforeSave ? await beforeSave( values ) : {};
		if ( extra === false ) {
			return false;
		}
		setState( ( current ) => ( { ...current, saving: true } ) );
		try {
			const response = await api( `/settings/${ tab }`, {
				method: 'PUT',
				data: { ...( extra || {} ), values },
			} );
			setState( ( current ) => ( {
				...current,
				values: response.values || {},
				saved: response.values || {},
				locked: response.locked || {},
				errors: {},
				saving: false,
			} ) );
			toast.show( {
				variant: 'success',
				message:
					savedMessage || __( 'Settings saved', 'editorialorbit' ),
			} );
			return true;
		} catch ( error ) {
			const errors = fieldErrors( error );
			setState( ( current ) => ( {
				...current,
				errors: errors || {},
				saving: false,
			} ) );
			if ( ! errors ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( error ),
				} );
			}
			return false;
		}
	};

	// The shell's save bar and leave prompt call the latest save and discard.
	const latest = useRef( { save, discard } );
	latest.current = { save, discard };
	const dirty = changed.length > 0;
	const ready = state.status === 'ready';

	useEffect( () => {
		setForm( {
			dirty,
			saving: state.saving,
			ready,
			save: () => latest.current.save(),
			discard: () => latest.current.discard(),
		} );
	}, [ setForm, dirty, state.saving, ready ] );

	useEffect( () => () => setForm( null ), [ setForm ] );

	return {
		status: state.status,
		values: state.values,
		saved: state.saved,
		locked: state.locked,
		errors: state.errors,
		loadError: state.loadError,
		saving: state.saving,
		changed,
		reload: load,
		setValue,
	};
}
