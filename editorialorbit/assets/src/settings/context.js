/**
 * What the Settings shell shares with its sections.
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * @typedef {Object} SettingsForm
 * @property {boolean}                dirty   Something changed since the last save.
 * @property {boolean}                saving  A save is running.
 * @property {boolean}                ready   The values have loaded.
 * @property {() => Promise<boolean>} save    Saves; resolves whether it worked.
 * @property {() => void}             discard Puts the saved values back.
 */

export const SettingsContext = createContext( {
	/** @type {Object} Boot data. */
	boot: {},
	/** @type {(path: string, options?: Object) => Promise<any>} */
	api: () => Promise.reject( new Error( 'No API' ) ),
	/** @type {(form: SettingsForm|null) => void} The section's form, for the save bar. */
	setForm: () => {},
} );

/**
 * @return {{boot: Object, api: Function, setForm: Function}} The shell's context.
 */
export const useSettings = () => useContext( SettingsContext );
