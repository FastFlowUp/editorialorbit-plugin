/**
 * The "Invite your team" step's rules (R258, SCR-CORE-01), kept free of React so they are
 * easy to test: the rows, what is sent to `POST /onboarding/invites` and where the server's
 * per-row messages (`invites.{n}.email|role`) belong.
 */

/** The role new rows start with when the site has it: people who write. */
export const DEFAULT_ROLE = 'author';

/** Most people in one request (TeamInvites::MAX). */
export const MAX_INVITES = 20;

let nextId = 0;

/**
 * A new empty row.
 *
 * @param {string} role Role to start with.
 * @return {{id: string, email: string, role: string}} Row.
 */
export function newRow( role ) {
	nextId += 1;
	return { id: `invite-${ nextId }`, email: '', role };
}

/**
 * The role options from `GET /roles`, and the one new rows start with.
 *
 * @param {Object} data `GET /roles` `{roles: [{role, name}]}`.
 * @return {{options: Array<{value: string, label: string}>, initial: string}} Options.
 */
export function roleOptions( data ) {
	const options = ( Array.isArray( data?.roles ) ? data.roles : [] ).map(
		( item ) => ( {
			value: String( item.role ),
			label: String( item.name ),
		} )
	);
	const initial = options.some( ( option ) => option.value === DEFAULT_ROLE )
		? DEFAULT_ROLE
		: options[ 0 ]?.value || '';
	return { options, initial };
}

/**
 * The rows that have an email address, in order: what is sent.
 *
 * @param {Array<{id: string, email: string, role: string}>} rows Rows.
 * @return {Array<{id: string, email: string, role: string}>} Filled rows.
 */
export function filledRows( rows ) {
	return ( rows || [] ).filter( ( row ) => row.email.trim() !== '' );
}

/**
 * The request body for the filled rows.
 *
 * @param {Array<{email: string, role: string}>} filled From filledRows().
 * @return {{invites: Array<{email: string, role: string}>}} Body.
 */
export function inviteBody( filled ) {
	return {
		invites: filled.map( ( row ) => ( {
			email: row.email.trim(),
			role: row.role,
		} ) ),
	};
}

/**
 * Put the server's `data.params` on the rows that were sent.
 *
 * @param {Array<{id: string}>}    filled The rows that were sent, in order.
 * @param {Object<string, string>} params `invites.{n}.email|role` => message.
 * @return {Object<string, {email?: string, role?: string}>} Row id => messages.
 */
export function rowErrors( filled, params ) {
	const out = {};
	Object.entries( params || {} ).forEach( ( [ key, message ] ) => {
		const match = /^invites\.(\d+)\.(email|role)$/.exec( key );
		const row = match ? filled[ Number( match[ 1 ] ) ] : null;
		if ( row ) {
			out[ row.id ] = { ...out[ row.id ], [ match[ 2 ] ]: message };
		}
	} );
	return out;
}
