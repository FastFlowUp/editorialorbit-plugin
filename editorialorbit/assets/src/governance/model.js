/**
 * Pure helpers of the governance bundle: what a run response warns about, the approval
 * record dialog's choices and the download URL (EO-SET-018, EO-WF-038).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const RUN_ROUTE =
	/\/tasks\/(\d+)\/run\/(submit|approve|complete)(?:[/?]|$)/;

/**
 * The task ID and step action of a run request, or null.
 *
 * @param {Object} options apiFetch options (`path` or `url`, `method`).
 * @return {{taskId: number, action: string}|null} Run.
 */
export function runRequest( options ) {
	if ( String( options?.method || 'GET' ).toUpperCase() !== 'POST' ) {
		return null;
	}
	const target = decodeURIComponent(
		String( options?.path || options?.url || '' )
	);
	const match = RUN_ROUTE.exec( target );
	return match ? { taskId: Number( match[ 1 ] ), action: match[ 2 ] } : null;
}

/**
 * The missing disclosures of a run answer.
 *
 * @param {any} result Parsed answer.
 * @return {Array} `warnings.disclosures`.
 */
export function missingDisclosures( result ) {
	const list = result?.warnings?.disclosures;
	return Array.isArray( list ) ? list : [];
}

/**
 * The warning dialog's title.
 *
 * @param {Array} missing Missing notes.
 * @return {string} Title.
 */
export function warningTitle( missing ) {
	if ( missing.length === 1 ) {
		return (
			missing[ 0 ].message ||
			__( 'This post needs a note', 'editorialorbit' )
		);
	}
	return sprintf(
		/* translators: %d: number of missing notes. */
		_n(
			'This post needs %d note',
			'This post needs %d notes',
			missing.length,
			'editorialorbit'
		),
		missing.length
	);
}

/**
 * Parts of the approval record people can tick.
 *
 * @return {Array<{value: string, label: string}>} Parts.
 */
export function includeOptions() {
	return [
		{ value: 'comments', label: __( 'Comments', 'editorialorbit' ) },
		{ value: 'checks', label: __( 'Check results', 'editorialorbit' ) },
		{ value: 'ai_use', label: __( 'AI use', 'editorialorbit' ) },
		{
			value: 'changes',
			label: __( 'Changes between approved versions', 'editorialorbit' ),
		},
	];
}

/**
 * The file URL of one task's record.
 *
 * @param {string}   root    REST root (`…/wp-json/` or `…/wp-json/editorialorbit/v1`).
 * @param {string}   nonce   REST nonce.
 * @param {number}   taskId  Task.
 * @param {string}   format  `pdf` or `csv`.
 * @param {string[]} include Parts.
 * @return {string} URL.
 */
export function recordUrl( root, nonce, taskId, format, include ) {
	// The screens' boot `restRoot` already ends in `editorialorbit/v1` (Menu::boot_data);
	// a bare `…/wp-json/` root gets it added.
	const base = String( root || '/wp-json/' )
		.replace( /\/+$/, '' )
		.replace( /\/editorialorbit\/v1$/, '' );
	const path = `editorialorbit/v1/tasks/${ taskId }/approval-record`;
	const query = [
		`format=${ encodeURIComponent( format ) }`,
		...( include || [] ).map(
			( part ) => `include[]=${ encodeURIComponent( part ) }`
		),
		nonce ? `_wpnonce=${ encodeURIComponent( nonce ) }` : '',
	]
		.filter( Boolean )
		.join( '&' );
	const plain = base.includes( '?rest_route=' );
	return plain
		? `${ base }/${ path }&${ query }`
		: `${ base }/${ path }?${ query }`;
}

/**
 * One preview line: "Legal · Maya Chen · Approved · version 14 · 2026-11-06 15:02 GMT".
 *
 * @param {Object} decision Record decision.
 * @return {string} Line.
 */
export function decisionLine( decision ) {
	const parts = [
		decision.reviewer
			? `${ decision.step } · ${ decision.reviewer }`
			: decision.step,
		decision.person,
		decision.decision,
	];
	if ( decision.version ) {
		parts.push(
			sprintf(
				/* translators: %d: content version number. */
				__( 'version %d', 'editorialorbit' ),
				decision.version
			)
		);
	}
	parts.push( decision.at_site );
	return parts.filter( Boolean ).join( ' · ' );
}

/**
 * Dates of the bulk export form are valid.
 *
 * @param {string} from `Y-m-d`.
 * @param {string} to   `Y-m-d`.
 * @return {Object<string, string>} Errors.
 */
export function rangeErrors( from, to ) {
	const errors = {};
	const valid = ( value ) => /^\d{4}-\d{2}-\d{2}$/.test( value || '' );
	if ( ! valid( from ) ) {
		errors.from = __( 'Choose a start date.', 'editorialorbit' );
	}
	if ( ! valid( to ) ) {
		errors.to = __( 'Choose an end date.', 'editorialorbit' );
	}
	if ( ! errors.from && ! errors.to && to < from ) {
		errors.to = __(
			'The end date is before the start date.',
			'editorialorbit'
		);
	}
	return errors;
}
