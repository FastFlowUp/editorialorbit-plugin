/**
 * Settings › Redirects helpers (SCR-SET-19, EO-CORE-022): filters in the URL, the form's
 * request body, plain words for codes and origins, and the import error report.
 */
import { __, sprintf } from '@wordpress/i18n';

export const PER_PAGE = 50;

/** URL parameter => filter key. */
const URL_KEYS = {
	r_status: 'status',
	r_type: 'type',
	r_origin: 'origin',
};

const STATUSES = [ 'enabled', 'disabled', 'attention' ];
const TYPES = [ '301', '302', '307', '410' ];
const ORIGINS = [ 'auto', 'manual' ];

/**
 * Filters and search from the page URL.
 *
 * @param {string} search `window.location.search`.
 * @return {{filters: Object<string, string>, search: string}} State.
 */
export function stateFromSearch( search ) {
	const params = new URLSearchParams( search || '' );
	const filters = {};
	const allowed = { status: STATUSES, type: TYPES, origin: ORIGINS };
	for ( const [ param, key ] of Object.entries( URL_KEYS ) ) {
		const value = params.get( param ) || '';
		if ( allowed[ key ].includes( value ) ) {
			filters[ key ] = value;
		}
	}
	return { filters, search: params.get( 'r_q' ) || '' };
}

/**
 * The page URL with these filters, keeping every other parameter.
 *
 * @param {string}                 href    Current URL.
 * @param {Object<string, string>} filters Filters.
 * @param {string}                 search  Search text.
 * @return {string} URL.
 */
export function urlWithState( href, filters, search ) {
	const url = new URL( href );
	for ( const [ param, key ] of Object.entries( URL_KEYS ) ) {
		if ( filters?.[ key ] ) {
			url.searchParams.set( param, filters[ key ] );
		} else {
			url.searchParams.delete( param );
		}
	}
	if ( search ) {
		url.searchParams.set( 'r_q', search );
	} else {
		url.searchParams.delete( 'r_q' );
	}
	return url.toString();
}

/**
 * The list request's parameters.
 *
 * @param {Object}  filters Filters.
 * @param {string}  search  Search text.
 * @param {number}  page    Page.
 * @param {?Object} sort    Sort `{id, desc}`, or undefined.
 * @return {Object} Query.
 */
export function listQuery( filters, search, page, sort ) {
	const orderby = {
		source: 'source',
		hits: 'hits',
		last_hit_at: 'last_hit_at',
	}[ sort?.id ];
	return {
		search: search.trim() || undefined,
		status: filters.status || undefined,
		type: filters.type || undefined,
		origin: filters.origin || undefined,
		orderby: orderby || 'created_at',
		order: sort && ! sort.desc ? 'asc' : 'desc',
		page,
		per_page: PER_PAGE,
	};
}

/**
 * Whether any filter or search is set.
 *
 * @param {Object<string, string>} filters Filters.
 * @param {string}                 search  Search text.
 * @return {boolean} Filtered.
 */
export const isFiltered = ( filters, search ) =>
	Boolean( search.trim() ) ||
	Object.values( filters || {} ).some( ( value ) => Boolean( value ) );

/**
 * The plain name of a status code.
 *
 * @param {number|string} code Code.
 * @return {string} Label.
 */
export function typeLabel( code ) {
	switch ( Number( code ) ) {
		case 302:
			return __( 'Temporary (302)', 'editorialorbit' );
		case 307:
			return __( 'Temporary, same method (307)', 'editorialorbit' );
		case 410:
			return __( 'Gone (410)', 'editorialorbit' );
		default:
			return __( 'Permanent (301)', 'editorialorbit' );
	}
}

/**
 * Who added a redirect, in plain words.
 *
 * @param {string} origin `auto`, `manual`, `csv`, `cli`, `redirection` or `rank_math`.
 * @return {string} Label.
 */
export function originLabel( origin ) {
	switch ( origin ) {
		case 'auto':
			return __( 'Added when the address changed', 'editorialorbit' );
		case 'csv':
			return __( 'Imported from a CSV file', 'editorialorbit' );
		case 'cli':
			return __( 'Added with WP-CLI', 'editorialorbit' );
		case 'redirection':
			return __( 'Imported from Redirection', 'editorialorbit' );
		case 'rank_math':
			return __( 'Imported from Rank Math', 'editorialorbit' );
		default:
			return __( 'Added by hand', 'editorialorbit' );
	}
}

/**
 * An empty form, or the form for a redirect.
 *
 * @param {Object|null} redirect Redirect from the API.
 * @return {Object} Form values.
 */
export function formFromRedirect( redirect ) {
	if ( ! redirect ) {
		return {
			source: '',
			targetKind: 'post',
			post: null,
			url: '',
			type: '301',
			ignoreQuery: false,
			ignoreSlash: true,
			enabled: true,
			note: '',
		};
	}
	const target = redirect.target || {};
	return {
		source: redirect.source || '',
		targetKind: target.type === 'post' ? 'post' : 'url',
		post:
			target.type === 'post' && target.post_id
				? {
						id: target.post_id,
						title: target.title || '',
						url: target.url || '',
				  }
				: null,
		url: target.type === 'url' ? target.path || target.url || '' : '',
		type: String( redirect.status_code || 301 ),
		ignoreQuery: Boolean( redirect.ignore_query ),
		ignoreSlash: redirect.ignore_slash !== false,
		enabled: redirect.enabled !== false,
		note: redirect.note || '',
	};
}

/**
 * Check the form before it's sent.
 *
 * @param {Object} form Form values.
 * @return {Object<string, string>} Field => message (empty when fine).
 */
export function validateForm( form ) {
	const errors = {};
	if ( ! form.source.trim() ) {
		errors.source = __(
			'Type the address to redirect from, like /old-post/.',
			'editorialorbit'
		);
	}
	if ( form.type !== '410' ) {
		if ( form.targetKind === 'post' && ! form.post?.id ) {
			errors.target_post_id = __(
				'Choose a published post or page.',
				'editorialorbit'
			);
		}
		if ( form.targetKind === 'url' && ! form.url.trim() ) {
			errors.target_url = __(
				'Type the address to send people to.',
				'editorialorbit'
			);
		}
	}
	if ( form.note.length > 255 ) {
		errors.note = __(
			'Keep the note under 255 characters.',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * The form as the request body.
 *
 * @param {Object} form Form values.
 * @return {Object} Body for `POST /redirects` or `PATCH /redirects/{id}`.
 */
export function bodyFromForm( form ) {
	const body = {
		source: form.source.trim(),
		status_code: Number( form.type ),
		ignore_query: Boolean( form.ignoreQuery ),
		ignore_slash: Boolean( form.ignoreSlash ),
		enabled: Boolean( form.enabled ),
		note: form.note.trim(),
	};
	if ( form.type !== '410' ) {
		if ( form.targetKind === 'post' ) {
			body.target_type = 'post';
			body.target_post_id = form.post?.id || 0;
		} else {
			body.target_type = 'url';
			body.target_url = form.url.trim();
		}
	}
	return body;
}

/**
 * Field errors from a refused save, mapped onto the form's fields.
 *
 * @param {any} error What apiFetch rejected with.
 * @return {Object<string, string>|null} Field => message.
 */
export function serverErrors( error ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return null;
	}
	const errors = {};
	for ( const [ key, message ] of Object.entries( params ) ) {
		errors[ key ] = String( message );
	}
	return Object.keys( errors ).length ? errors : null;
}

/**
 * The where-to text of a row.
 *
 * @param {Object} redirect Redirect from the API.
 * @return {string} Text.
 */
export function targetText( redirect ) {
	const target = redirect?.target || {};
	if ( Number( redirect?.status_code ) === 410 ) {
		return __(
			'Gone: shows “not found” with status 410',
			'editorialorbit'
		);
	}
	if ( target.type === 'post' ) {
		return target.title || target.url || '';
	}
	return target.path || target.url || '';
}

/**
 * A CSV cell, quoted when it needs it.
 *
 * @param {any} value Value.
 * @return {string} Cell.
 */
function csvCell( value ) {
	let text = String( value ?? '' );
	if ( /^[=+\-@]/.test( text ) ) {
		text = `'${ text }`;
	}
	return /[",\n\r]/.test( text ) ? `"${ text.replace( /"/g, '""' ) }"` : text;
}

/**
 * The rows an import couldn't take, as CSV for the error report.
 *
 * @param {Array<{row: number, source: string, message: string}>} errors Errors.
 * @return {string} CSV text.
 */
export function errorReportCsv( errors ) {
	const lines = [ [ 'row', 'source', 'problem' ].join( ',' ) ];
	for ( const error of errors || [] ) {
		lines.push(
			[ error.row, error.source, error.message ]
				.map( csvCell )
				.join( ',' )
		);
	}
	return lines.join( '\n' ) + '\n';
}

/**
 * The one-line summary of an import report.
 *
 * @param {Object} report `{dry_run, added, updated, skipped}`.
 * @return {string} Summary.
 */
export function reportSummary( report ) {
	if ( ! report ) {
		return '';
	}
	const added = report.added || 0;
	const updated = report.updated || 0;
	const skipped = report.skipped || 0;
	if ( report.dry_run ) {
		return sprintf(
			/* translators: 1: rows to add, 2: rows to update, 3: rows with problems. */
			__(
				'%1$d to add, %2$d to update, %3$d with problems. Nothing has changed yet.',
				'editorialorbit'
			),
			added,
			updated,
			skipped
		);
	}
	return sprintf(
		/* translators: 1: redirects added, 2: redirects updated, 3: rows skipped. */
		__( '%1$d added, %2$d updated, %3$d skipped.', 'editorialorbit' ),
		added,
		updated,
		skipped
	);
}

/**
 * Offer text as a file download.
 *
 * @param {string} name File name.
 * @param {string} text Contents.
 */
export function download( name, text ) {
	const blob = new window.Blob( [ text ], {
		type: 'text/csv;charset=utf-8',
	} );
	const url = window.URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = name;
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
}

/**
 * Hosts typed one per line (commas and spaces work too) as a list.
 *
 * @param {string} text Text.
 * @return {string[]} Hosts.
 */
export const hostsFromText = ( text ) =>
	String( text || '' )
		.split( /[\s,]+/ )
		.map( ( host ) => host.trim() )
		.filter( Boolean );
