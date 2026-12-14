/**
 * Several forms behind one save bar (patterns/settings-page.md "one save bar"):
 * Settings › General keeps `eorb_settings_general` (useSettingsForm) and the statuses
 * (`PUT /statuses`) in different places, but people see one Save changes.
 *
 * `FormGroup` gives the children their own `setForm` slots and hands the shell one
 * combined form: dirty when any is, ready when all are, and Save saves the dirty ones
 * in order (the main form first).
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { SettingsContext, useSettings } from '../context';

const FormGroupContext = createContext( null );

/**
 * One form for the shell out of the group's forms.
 *
 * @param {Object<string, Object>} forms Slot => form (context.js SettingsForm).
 * @return {Object|null} The combined form, or null when there is none.
 */
export function combineForms( forms ) {
	const entries = Object.entries( forms ).sort( ( [ a ], [ b ] ) =>
		// eslint-disable-next-line no-nested-ternary
		a === 'main' ? -1 : b === 'main' ? 1 : a.localeCompare( b )
	);
	if ( ! entries.length ) {
		return null;
	}
	const list = entries.map( ( [ , form ] ) => form );

	return {
		dirty: list.some( ( form ) => form.dirty ),
		saving: list.some( ( form ) => form.saving ),
		ready: list.every( ( form ) => form.ready ),
		save: async () => {
			let ok = true;
			let saved = false;
			for ( const form of list ) {
				if ( ! form.dirty ) {
					continue;
				}
				// Only the first save says "Settings saved".
				const done = await form.save( { quiet: saved } );
				saved = saved || done;
				ok = ok && done;
			}
			return ok;
		},
		discard: () => list.forEach( ( form ) => form.discard() ),
	};
}

/**
 * @param {Object} props
 * @param {*}      props.children The section.
 */
export function FormGroup( { children } ) {
	const outer = useSettings();
	const outerSetForm = outer.setForm;
	const [ forms, setForms ] = useState( {} );

	const slot = useCallback(
		( key ) => ( form ) =>
			setForms( ( current ) => {
				if (
					current[ key ] === form ||
					( ! form && ! current[ key ] )
				) {
					return current;
				}
				const next = { ...current };
				if ( form ) {
					next[ key ] = form;
				} else {
					delete next[ key ];
				}
				return next;
			} ),
		[]
	);

	const mainSetForm = useMemo( () => slot( 'main' ), [ slot ] );
	const inner = useMemo(
		() => ( { ...outer, setForm: mainSetForm } ),
		[ outer, mainSetForm ]
	);
	const group = useMemo( () => ( { slot } ), [ slot ] );

	useEffect( () => {
		outerSetForm( combineForms( forms ) );
	}, [ forms, outerSetForm ] );

	useEffect( () => () => outerSetForm( null ), [ outerSetForm ] );

	return (
		<SettingsContext.Provider value={ inner }>
			<FormGroupContext.Provider value={ group }>
				{ children }
			</FormGroupContext.Provider>
		</SettingsContext.Provider>
	);
}

/**
 * The `setForm` for one part of a section: its own slot inside a FormGroup, else the shell's.
 *
 * @param {string} key Slot name.
 * @return {(form: Object|null) => void} Setter.
 */
export function useFormSlot( key ) {
	const group = useContext( FormGroupContext );
	const { setForm } = useSettings();
	return useMemo(
		() => ( group ? group.slot( key ) : setForm ),
		[ group, key, setForm ]
	);
}
