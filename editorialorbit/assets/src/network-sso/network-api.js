/**
 * The site screen's REST paths, pointed at the network's connections (EO-SSO-017, R55b).
 *
 * The list, setup wizard, connection page and test sign-in are the site screen's components
 * (`settings-sso/`); on Network Admin their calls go to:
 * - `/sso/connections[/{id}]` → `/network/sso/connections[/{id}]`;
 * - `/sso/connections/{id}/{test|metadata|certificates…|sp-certificate}` → the same path with
 *   `scope=network`;
 * - `/sso/scim-*`, `/sso/people` → nothing (automatic account updates stay per site).
 * Everything else (`/sso/presets`, `/sso/tests/{id}`) is unchanged.
 */

/**
 * Add `scope=network` to a path.
 *
 * @param {string} path Path.
 * @return {string} Path.
 */
function withScope( path ) {
	if ( /[?&]scope=/.test( path ) ) {
		return path;
	}
	return `${ path }${ path.includes( '?' ) ? '&' : '?' }scope=network`;
}

/**
 * Where a site path goes on Network Admin.
 *
 * @param {string} path Site path.
 * @return {string|null} Network path, or null when the call has no network meaning.
 */
export function networkPath( path ) {
	const [ bare ] = String( path ).split( '?' );
	if ( /^\/sso\/(scim-|people)/.test( bare ) ) {
		return null;
	}
	if ( /^\/sso\/connections\/\d+\/.+/.test( bare ) ) {
		return withScope( path );
	}
	if ( /^\/sso\/connections(\/\d+)?$/.test( bare ) ) {
		return path.replace( /^\/sso\//, '/network/sso/' );
	}
	return path;
}

/**
 * Wrap a fetcher.
 *
 * @param {Function} api Site fetcher.
 * @return {Function} Network fetcher.
 */
export function createNetworkApi( api ) {
	return ( path, options ) => {
		const target = networkPath( path );
		return target === null ? Promise.resolve( [] ) : api( target, options );
	};
}
