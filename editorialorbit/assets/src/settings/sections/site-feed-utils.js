/**
 * Plain helpers of Settings › General › Site feed (settings-schema.md §7, M4-T11).
 */

/**
 * The site feed's address from the REST root (pretty or plain permalinks).
 *
 * @param {string} restRoot Boot `restRoot`.
 * @return {string} Address, or '' when unknown.
 */
export function siteFeedUrl( restRoot ) {
	const root = String( restRoot || '' );
	const pretty = root.indexOf( '/wp-json/' );
	if ( pretty > -1 ) {
		return root.slice( 0, pretty ) + '/feed/json';
	}
	const plain = root.indexOf( '?rest_route=' );
	if ( plain > -1 ) {
		return root.slice( 0, plain ).replace( /\/?$/, '/' ) + '?feed=json';
	}
	return '';
}

/**
 * Whether two value sets differ.
 *
 * @param {Object} a Values.
 * @param {Object} b Values.
 * @return {boolean} Changed.
 */
export function feedSettingsChanged( a, b ) {
	const types = ( v ) => [ ...( v?.post_types || [] ) ].sort().join( ',' );
	return (
		types( a ) !== types( b ) ||
		Boolean( a?.discovery_link ) !== Boolean( b?.discovery_link ) ||
		Boolean( a?.expose_campaigns ) !== Boolean( b?.expose_campaigns )
	);
}
