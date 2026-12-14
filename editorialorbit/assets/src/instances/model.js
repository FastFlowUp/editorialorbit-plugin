/**
 * Rules and words of the Instances menu (EO-CORE-020, SCR-CORE-08). The server checks the
 * same rules (`Core/Instance/InstanceList`); these give the inline errors before a request.
 */
import { __, sprintf } from '@wordpress/i18n';

export const MAX_INSTANCES = 20;
export const NAME_MIN = 2;
export const NAME_MAX = 60;

export const ENVIRONMENTS = [ 'production', 'staging', 'development', 'local' ];

/** Hosts where plain http is allowed (InstanceIdentity::LOCAL_PATTERNS). */
const LOCAL_HOSTS = [ 'localhost', '127.0.0.1' ];
const LOCAL_SUFFIXES = [
	'.local',
	'.test',
	'.localhost',
	'.ddev.site',
	'.lndo.site',
];

/**
 * The environment as people read it.
 *
 * @param {string} environment Slug.
 * @return {string} Production, Staging, Development or Local.
 */
export function environmentLabel( environment ) {
	switch ( environment ) {
		case 'staging':
			return __( 'Staging', 'editorialorbit' );
		case 'development':
			return __( 'Development', 'editorialorbit' );
		case 'local':
			return __( 'Local', 'editorialorbit' );
		default:
			return __( 'Production', 'editorialorbit' );
	}
}

/**
 * Options for the environment Select.
 *
 * @return {{value: string, label: string}[]} Options.
 */
export function environmentOptions() {
	return ENVIRONMENTS.map( ( value ) => ( {
		value,
		label: environmentLabel( value ),
	} ) );
}

/**
 * Whether a host is a local one, where http is allowed.
 *
 * @param {string} host Lower-case host.
 * @return {boolean} Local.
 */
export function isLocalHost( host ) {
	return (
		LOCAL_HOSTS.includes( host ) ||
		LOCAL_SUFFIXES.some( ( suffix ) => host.endsWith( suffix ) )
	);
}

/**
 * Parse an address people typed, or null when it isn't one we accept: https, or http on a
 * local host; no user name or password.
 *
 * @param {string} text Address.
 * @return {URL|null} The address.
 */
export function parseAddress( text ) {
	let url;
	try {
		url = new URL( String( text || '' ).trim() );
	} catch {
		return null;
	}
	if ( ! url.hostname || url.username || url.password ) {
		return null;
	}
	if ( url.protocol === 'https:' ) {
		return url;
	}
	if ( url.protocol === 'http:' && isLocalHost( url.hostname ) ) {
		return url;
	}
	return null;
}

/**
 * The address without scheme, query or trailing slash ("northwind.co", "lumen.com/news").
 *
 * @param {string} text Address.
 * @return {string} Host and path.
 */
export function shortAddress( text ) {
	const url = parseAddress( text );
	if ( ! url ) {
		return String( text || '' );
	}
	return ( url.host + url.pathname ).replace( /\/+$/, '' );
}

/**
 * Inline errors of one row.
 *
 * @param {{name: string, url: string}} row Row.
 * @return {{name?: string, url?: string}} Errors by field.
 */
export function rowErrors( row ) {
	const errors = {};
	const name = String( row?.name || '' ).trim();
	if ( name.length < NAME_MIN || name.length > NAME_MAX ) {
		errors.name = sprintf(
			/* translators: 1: fewest characters (2), 2: most characters (60). */
			__( 'Enter a name of %1$d to %2$d characters.', 'editorialorbit' ),
			NAME_MIN,
			NAME_MAX
		);
	}
	if ( ! parseAddress( row?.url ) ) {
		errors.url = __(
			'Enter a full address starting with https://',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * Move one row up (-1) or down (+1).
 *
 * @param {Array}  rows  Rows.
 * @param {number} index Row.
 * @param {number} step  -1 or 1.
 * @return {Array} New rows.
 */
export function move( rows, index, step ) {
	const target = index + step;
	if ( target < 0 || target >= rows.length ) {
		return rows;
	}
	const next = [ ...rows ];
	const [ row ] = next.splice( index, 1 );
	next.splice( target, 0, row );
	return next;
}

/**
 * The body of `PUT /me/instances`.
 *
 * @param {Array} rows Saved rows in order.
 * @return {{saved: Array}} Body.
 */
export function toBody( rows ) {
	return {
		saved: rows.map( ( row, position ) => ( {
			name: String( row.name || '' ).trim(),
			url: String( row.url || '' ).trim(),
			environment: ENVIRONMENTS.includes( row.environment )
				? row.environment
				: 'production',
			position,
		} ) ),
	};
}
