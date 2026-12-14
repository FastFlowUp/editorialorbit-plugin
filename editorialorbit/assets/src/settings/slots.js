/**
 * Places in the settings sections that other bundles fill from their own scripts.
 *
 *   window.editorialOrbit.settings.registerStepsBuilder( Component )
 *
 * The Steps section (SCR-SET-02) opens the registered builder (SCR-WF-01, M1-T41) at
 * `&tab=steps&workflow={id}` instead of its own edit dialog. The builder gets
 * `{ workflowId, boot, api, onBack, onOpen }`.
 *
 *   window.editorialOrbit.settings.registerCustomFields( provider )
 *
 * Settings › Fields & labels (SCR-SET-03) lists the custom fields (EO-SET-007, M1-T21) next
 * to the label fields, in one table. The provider is
 * `{ load( api, boot ) → Promise<Array>, describe( field, { places } ) → row parts, Editor, Remove,
 * Adopt?, Notice? }`: `load` returns the fields, `describe` gives `{ name, helper, type, choices,
 * places, filters, group, active }` text for a row, `Editor` (`{ field|null, preset|null, fields,
 * boot, api, onClose, onSaved }`) adds or changes one and `Remove` (`{ field, api, onClose,
 * onDeleted }`) deletes one. `Adopt` (`{ boot, api, onClose, onPick( preset ) }`) is "Use an
 * existing custom field" (EO-SET-019): its pick opens `Editor` with the preset. `Notice` is an
 * optional banner above the list.
 *
 *   window.editorialOrbit.settings.registerTemplates( Component )
 *
 * Settings › Templates (SCR-PLAN-14, M1-T110) shows the campaign and task templates above
 * the Brief templates. The component gets `{ boot, api }`; while it is there, "New brief
 * template" turns secondary so the page keeps one primary button.
 */
import { createTabRegistry } from './registry';

export const stepsBuilderSlot = createTabRegistry();

/** The slot's single key. */
export const STEPS_BUILDER = 'steps-builder';

/**
 * Register the steps builder.
 *
 * @param {Function} component React component.
 * @return {boolean} Whether it was registered.
 */
export function registerStepsBuilder( component ) {
	return stepsBuilderSlot.registerTab( { name: STEPS_BUILDER, component } );
}

/** The custom fields provider (one at a time). */
let customFields = null;
const customFieldsListeners = new Set();
let customFieldsVersion = 0;

export const customFieldsSlot = {
	/** @return {Object|null} The provider. */
	get: () => customFields,
	/**
	 * @param {Function} listener Called after a registration.
	 * @return {Function} Unsubscribe.
	 */
	subscribe( listener ) {
		customFieldsListeners.add( listener );
		return () => customFieldsListeners.delete( listener );
	},
	/** @return {number} Changes on every registration. */
	getVersion: () => customFieldsVersion,
};

/**
 * Register the custom fields provider.
 *
 * @param {Object} provider `{ load, describe, Editor, Remove }`.
 * @return {boolean} Whether it was registered.
 */
export function registerCustomFields( provider ) {
	if (
		! provider ||
		typeof provider.load !== 'function' ||
		typeof provider.describe !== 'function' ||
		! provider.Editor ||
		! provider.Remove
	) {
		// eslint-disable-next-line no-console
		console.warn(
			'EditorialOrbit: registerCustomFields() needs load, describe, Editor and Remove.'
		);
		return false;
	}
	customFields = provider;
	customFieldsVersion += 1;
	customFieldsListeners.forEach( ( listener ) => listener() );
	return true;
}

export const templatesSlot = createTabRegistry();

/** The templates slot's single key. */
export const TEMPLATES = 'templates';

/**
 * Register the campaign and task templates card (SCR-PLAN-14).
 *
 * @param {Function} component React component.
 * @return {boolean} Whether it was registered.
 */
export function registerTemplates( component ) {
	return templatesSlot.registerTab( { name: TEMPLATES, component } );
}
