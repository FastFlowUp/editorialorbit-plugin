/**
 * Pure helpers for the "What people can do" table (SCR-SET-17, EO-SET-003, EO-SET-017).
 *
 * The server sends `{roles: [{role, name, caps}], capabilities: [{cap, label, module}]}`
 * (`GET /roles`). Rows say in plain words what people can do (ux-guidelines.md §3: no
 * "gate", "detach" or "workflow"); the labels come from the server (R561) and the `eorb_*`
 * codes only show under Advanced (R48).
 */

/** The Administrator role: every cell is ticked and locked (lock-out guard). */
export const ADMIN_ROLE = 'administrator';

/**
 * Smallest widths of the table's columns, in px (R564). Six roles fit a 560px card (the
 * Settings content at a 1000px window) without scrolling sideways: the permission wraps
 * and, in a narrow card, role names wrap too (users.scss). More roles scroll, with the
 * permission column kept in view.
 */
export const ROLES_LABEL_MIN = 136;
export const ROLES_COLUMN_MIN = 56;

/**
 * The narrowest the table can be with this many role columns.
 *
 * @param {number} roleCount Role columns.
 * @return {number} Width in px.
 */
export function rolesTableMinWidth( roleCount ) {
	return ROLES_LABEL_MIN + roleCount * ROLES_COLUMN_MIN;
}

/** Column order from the screen spec; other roles follow by name. */
const ROLE_ORDER = [
	'administrator',
	'editor',
	'eorb_approver',
	'author',
	'contributor',
	'subscriber',
];

/**
 * Roles in the spec's column order.
 *
 * @param {Array<{role: string, name: string}>} roles Roles from `GET /roles`.
 * @return {Array<{role: string, name: string}>} Sorted copy.
 */
export function sortRoles( roles ) {
	const rank = ( role ) => {
		const index = ROLE_ORDER.indexOf( role.role );
		return index === -1 ? ROLE_ORDER.length : index;
	};
	return [ ...( roles || [] ) ].sort(
		( a, b ) => rank( a ) - rank( b ) || a.name.localeCompare( b.name )
	);
}

/**
 * Table rows: one per visible capability, in the server's order.
 *
 * @param {Array<{cap: string, label: string}>} capabilities `capabilities` from `GET /roles`.
 * @return {Array<{cap: string, label: string}>} Rows; the label is the server's plain
 *                                              wording (`Capabilities::labels()`, R561).
 */
export function capabilityRows( capabilities ) {
	return ( capabilities || [] ).map( ( capability ) => ( {
		cap: capability.cap,
		label: capability.label || capability.cap,
	} ) );
}

/**
 * Role => capability => granted, from `GET /roles`.
 *
 * @param {Array<{role: string, caps: Object<string, boolean>}>} roles Roles.
 * @return {Object<string, Object<string, boolean>>} Grants.
 */
export function grantsOf( roles ) {
	return Object.fromEntries(
		( roles || [] ).map( ( role ) => [ role.role, { ...role.caps } ] )
	);
}

/**
 * The grants with one cell changed.
 *
 * @param {Object<string, Object<string, boolean>>} grants Current grants.
 * @param {string}                                  role   Role key.
 * @param {string}                                  cap    Capability.
 * @param {boolean}                                 on     New state.
 * @return {Object<string, Object<string, boolean>>} New grants.
 */
export function setGrant( grants, role, cap, on ) {
	return {
		...grants,
		[ role ]: { ...( grants[ role ] || {} ), [ cap ]: Boolean( on ) },
	};
}

/**
 * Cells that differ from the saved grants, as the `grants` body of `PUT /roles`
 * (pairs left out keep their state on the server).
 *
 * @param {Object<string, Object<string, boolean>>} grants Current grants.
 * @param {Object<string, Object<string, boolean>>} saved  Saved grants.
 * @param {string[]}                                caps   Capabilities shown in the table.
 * @return {Object<string, Object<string, boolean>>} Role => capability => granted.
 */
export function changedGrants( grants, saved, caps ) {
	const changed = {};
	for ( const [ role, roleCaps ] of Object.entries( grants || {} ) ) {
		for ( const cap of caps ) {
			const now = Boolean( roleCaps?.[ cap ] );
			if ( now !== Boolean( saved?.[ role ]?.[ cap ] ) ) {
				changed[ role ] = {
					...( changed[ role ] || {} ),
					[ cap ]: now,
				};
			}
		}
	}
	return changed;
}

/**
 * How many cells changed.
 *
 * @param {Object<string, Object<string, boolean>>} changed From changedGrants().
 * @return {number} Count.
 */
export function countChanges( changed ) {
	return Object.values( changed || {} ).reduce(
		( sum, caps ) => sum + Object.keys( caps ).length,
		0
	);
}
