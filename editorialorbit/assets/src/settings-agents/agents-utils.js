/**
 * Pure helpers for Settings › Agents (SCR-AGT-01): switch rows, statuses and words.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Whether a row of "What agents can do" is on: every ability it covers is on.
 *
 * @param {Object}   abilities Ability name → on.
 * @param {string[]} names     Abilities of the row.
 * @return {boolean} On.
 */
export function rowOn( abilities, names ) {
	return names.every( ( name ) => !! ( abilities || {} )[ name ] );
}

/**
 * The abilities object with a row switched.
 *
 * @param {Object}   abilities Ability name → on.
 * @param {string[]} names     Abilities of the row.
 * @param {boolean}  on        New state.
 * @return {Object} New abilities.
 */
export function setRow( abilities, names, on ) {
	const next = { ...( abilities || {} ) };
	names.forEach( ( name ) => {
		next[ name ] = on;
	} );
	return next;
}

/**
 * Abilities that need confirmation and are being switched on now.
 *
 * @param {Object}   saved   Saved abilities.
 * @param {Object}   next    Abilities about to be saved.
 * @param {string[]} confirm Abilities that need confirmation.
 * @return {string[]} Newly on.
 */
export function newlyConfirmed( saved, next, confirm ) {
	return confirm.filter(
		( name ) => !! ( next || {} )[ name ] && ! ( saved || {} )[ name ]
	);
}

/**
 * How an agent signs in, in words.
 *
 * @param {string} authType `oauth` or `app_password`.
 * @return {string} Words.
 */
export function signInLabel( authType ) {
	return authType === 'oauth'
		? __( 'OAuth', 'editorialorbit' )
		: __( 'App password', 'editorialorbit' );
}

/**
 * A connection's state line, or '' when active.
 *
 * @param {string} status Status.
 * @return {string} Words.
 */
export function statusLine( status ) {
	if ( status === 'paused' ) {
		return __( "Paused: this person can't use agents", 'editorialorbit' );
	}
	if ( status === 'expired' ) {
		return __( 'Expired: reconnect to use', 'editorialorbit' );
	}
	if ( status === 'revoked' ) {
		return __( 'Disconnected', 'editorialorbit' );
	}
	return '';
}

/**
 * A call's result in words.
 *
 * @param {string} result `ok`, `refused`, `error`, `rate_limited`.
 * @return {string} Words.
 */
export function resultLabel( result ) {
	return (
		{
			ok: __( 'Done', 'editorialorbit' ),
			refused: __( 'Refused', 'editorialorbit' ),
			error: __( 'Failed', 'editorialorbit' ),
			rate_limited: __( 'Too many calls', 'editorialorbit' ),
		}[ result ] || result
	);
}

/**
 * The toast after Disconnect.
 *
 * @param {Object} agent Connection.
 * @return {string} Message.
 */
export function disconnectedMessage( agent ) {
	return sprintf(
		/* translators: 1: agent name, 2: person. */
		__(
			"Disconnected. %1$s can't work for %2$s any more.",
			'editorialorbit'
		),
		agent.name,
		agent.user?.name || ''
	);
}

/**
 * When something happened, for people.
 *
 * @param {string|null} iso ISO date.
 * @return {string} Text.
 */
export function when( iso ) {
	return iso
		? new Intl.DateTimeFormat( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
		  } ).format( new Date( iso ) )
		: __( 'Never', 'editorialorbit' );
}

/**
 * Only active, paused or expired connections are listed.
 *
 * @param {Object[]} agents Connections.
 * @return {Object[]} Listed.
 */
export function listed( agents ) {
	return ( agents || [] ).filter( ( agent ) => agent.status !== 'revoked' );
}
