/**
 * Pure helpers for Settings › Modules (SCR-SET-04).
 */
import { __ } from '@wordpress/i18n';

/**
 * The SCR-SET-04 groups and the order of modules inside them. `GET /modules` has no
 * group, so the screen keeps this list; modules it doesn't know (an add-on's) go last.
 *
 * @return {Array<{key: string, label: string, modules: string[]}>} Groups.
 */
export function moduleGroups() {
	return [
		{
			key: 'plan',
			label: __( 'Plan', 'editorialorbit' ),
			modules: [ 'plan', 'workflows', 'briefs', 'plan_pro' ],
		},
		{
			key: 'content',
			label: __( 'Content', 'editorialorbit' ),
			modules: [ 'library', 'storage', 'images', 'ai', 'agents' ],
		},
		{
			key: 'publish',
			label: __( 'Publish and measure', 'editorialorbit' ),
			modules: [ 'sites', 'feeds', 'analytics' ],
		},
		{
			key: 'admin',
			label: __( 'Admin', 'editorialorbit' ),
			modules: [ 'focused_admin', 'sign_in', 'sso' ],
		},
	];
}

/**
 * Modules sorted into their groups; empty groups are left out.
 *
 * @param {Array<Object>} modules From `GET /modules`.
 * @return {Array<{key: string, label: string, items: Array<Object>}>} Groups with modules.
 */
export function groupModules( modules ) {
	const byKey = new Map(
		modules.map( ( module ) => [ module.key, module ] )
	);
	const placed = new Set();
	const groups = moduleGroups().map( ( group ) => {
		const items = group.modules
			.filter( ( key ) => byKey.has( key ) )
			.map( ( key ) => {
				placed.add( key );
				return byKey.get( key );
			} );
		return { key: group.key, label: group.label, items };
	} );

	const rest = modules.filter( ( module ) => ! placed.has( module.key ) );
	if ( rest.length ) {
		groups.push( {
			key: 'more',
			label: __( 'More', 'editorialorbit' ),
			items: rest,
		} );
	}

	return groups.filter( ( group ) => group.items.length > 0 );
}

/**
 * Modules that turn off with this one: its dependants that are on now.
 *
 * @param {Object}        module  The module being turned off.
 * @param {Array<Object>} modules Every module.
 * @return {string[]} Keys, in load order.
 */
export function dependantsTurningOff( module, modules ) {
	const byKey = new Map( modules.map( ( item ) => [ item.key, item ] ) );
	return ( module.dependants || [] ).filter( ( key ) => {
		const item = byKey.get( key );
		return item && item.enabled;
	} );
}

/**
 * A request that puts things back the way they were before a change.
 *
 * @param {{added: string[], removed: string[]}} change The PUT answer.
 * @return {Object<string, boolean>} Key => on.
 */
export function reverseChange( change ) {
	const modules = {};
	( change.added || [] ).forEach( ( key ) => {
		modules[ key ] = false;
	} );
	( change.removed || [] ).forEach( ( key ) => {
		modules[ key ] = true;
	} );
	return modules;
}

/**
 * Names for keys, joined as a plain list ("Plan, Steps").
 *
 * @param {string[]}      keys    Module keys.
 * @param {Array<Object>} modules Every module.
 * @return {string} Names.
 */
export function namesOf( keys, modules ) {
	const byKey = new Map( modules.map( ( item ) => [ item.key, item ] ) );
	return keys.map( ( key ) => byKey.get( key )?.name || key ).join( ', ' );
}
