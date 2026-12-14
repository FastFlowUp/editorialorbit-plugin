/**
 * Plain helpers of Settings › General › Related posts and Updated date (settings-schema.md
 * §7a; EO-CORE-023, EO-CORE-024).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Keys that are lists (compared without order). */
const LISTS = [ 'related_post_types', 'updated_post_types' ];

/**
 * Whether two value sets differ.
 *
 * @param {Object} a Values.
 * @param {Object} b Values.
 * @return {boolean} Changed.
 */
export function articlesChanged( a, b ) {
	const keys = new Set( [
		...Object.keys( a || {} ),
		...Object.keys( b || {} ),
	] );
	for ( const key of keys ) {
		if ( LISTS.includes( key ) ) {
			const list = ( v ) =>
				[ ...( v?.[ key ] || [] ) ].sort().join( ',' );
			if ( list( a ) !== list( b ) ) {
				return true;
			}
		} else if ( ( a || {} )[ key ] !== ( b || {} )[ key ] ) {
			return true;
		}
	}
	return false;
}

/**
 * "Show only when updated at least … after publishing" choices (`updated_threshold_hours`).
 * A stored value that isn't one of them is kept as its own choice.
 *
 * @param {number} [current] Stored hours.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function thresholdOptions( current ) {
	const options = [
		{ value: '0', label: __( 'Any later date', 'editorialorbit' ) },
		{ value: '1', label: __( '1 hour', 'editorialorbit' ) },
		{ value: '24', label: __( '1 day', 'editorialorbit' ) },
		{ value: '168', label: __( '1 week', 'editorialorbit' ) },
		{ value: '720', label: __( '30 days', 'editorialorbit' ) },
	];
	const value = String( Number( current ) || 0 );
	if ( ! options.some( ( option ) => option.value === value ) ) {
		options.push( {
			value,
			label: sprintf(
				/* translators: %d: number of hours. */
				_n( '%d hour', '%d hours', Number( value ), 'editorialorbit' ),
				Number( value )
			),
		} );
	}
	return options;
}

/**
 * "How many" choices (`related_count`, 1–12).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function countOptions() {
	return Array.from( { length: 12 }, ( _, i ) => ( {
		value: String( i + 1 ),
		label: String( i + 1 ),
	} ) );
}
