/**
 * The folder pane's filter and how it reaches WordPress (EO-LIB-002, EO-LIB-003, EO-LIB-005,
 * EO-LIB-009): as props on a `wp.media` library collection (sent in `query-attachments` as
 * `query[eorb_folder]` …) or as URL parameters on upload.php's list view. The keys are the
 * ones MediaModalFilters reads.
 */
import { withDescendants } from './tree';

/** Every key we add to a media query. */
export const QUERY_KEYS = [
	'eorb_folder',
	'eorb_subfolders',
	'eorb_status',
	'eorb_rights',
	'eorb_label',
];

/** Status shortcuts (SCR-LIB-01), in display order. */
export const STATUSES = [ 'expiring', 'expired', 'archived' ];

/** Rights types (EO-LIB-005, `AssetMetaRepository::RIGHTS`), in display order. */
export const RIGHTS = [ 'owned', 'licensed', 'cc', 'editorial', 'unknown' ];

/**
 * @typedef {Object} Filter
 * @property {string}  view       `all`, `unfiled`, `folder:<id>` or `status:<status>`.
 * @property {boolean} subfolders Include subfolders when a folder is open.
 * @property {string}  rights     A rights type, or ''.
 * @property {string}  label      `{taxonomy}:{term_id}`, or ''.
 */

/** @type {Filter} */
export const DEFAULT_FILTER = Object.freeze( {
	view: 'all',
	subfolders: false,
	rights: '',
	label: '',
} );

/**
 * The open folder's ID, or null.
 *
 * @param {Filter} filter Filter.
 * @return {number|null} Folder.
 */
export function folderOf( filter ) {
	const match = /^folder:(\d+)$/.exec( filter?.view || '' );
	return match ? parseInt( match[ 1 ], 10 ) : null;
}

/**
 * The status shortcut, or null.
 *
 * @param {Filter} filter Filter.
 * @return {string|null} Status.
 */
export function statusOf( filter ) {
	const match = /^status:([a-z_]+)$/.exec( filter?.view || '' );
	return match ? match[ 1 ] : null;
}

/**
 * Props for a `wp.media` library collection. Unset keys are `null`, which
 * `wp.media.model.Query.get()` leaves out of the request.
 *
 * @param {Filter} filter Filter.
 * @return {Object<string, (string|null)>} Props.
 */
export function filterToProps( filter = DEFAULT_FILTER ) {
	const folder = folderOf( filter );
	const status = statusOf( filter );
	const props = {
		eorb_folder: null,
		eorb_subfolders: null,
		eorb_status: null,
		eorb_rights: RIGHTS.includes( filter.rights ) ? filter.rights : null,
		eorb_label: /^[a-z0-9_]+:\d+$/.test( filter.label || '' )
			? filter.label
			: null,
	};
	if ( filter.view === 'unfiled' ) {
		props.eorb_folder = 'unfiled';
	} else if ( folder ) {
		props.eorb_folder = String( folder );
		props.eorb_subfolders = filter.subfolders ? '1' : null;
	} else if ( status ) {
		props.eorb_status = status;
	}
	return props;
}

/**
 * The filter a set of props or URL parameters describes.
 *
 * @param {Object<string, any>|URLSearchParams} source Props or parameters.
 * @return {Filter} Filter.
 */
export function filterFromParams( source ) {
	const get = ( key ) => {
		const value =
			typeof source?.get === 'function'
				? source.get( key )
				: source?.[ key ];
		return value === null || value === undefined ? '' : String( value );
	};
	const filter = { ...DEFAULT_FILTER };
	const folder = get( 'eorb_folder' );
	const status = get( 'eorb_status' );
	if ( folder === 'unfiled' || folder === '0' ) {
		filter.view = 'unfiled';
	} else if ( /^\d+$/.test( folder ) ) {
		filter.view = `folder:${ parseInt( folder, 10 ) }`;
		filter.subfolders = [ '1', 'true' ].includes(
			get( 'eorb_subfolders' )
		);
	} else if ( /^[a-z_]+$/.test( status ) ) {
		filter.view = `status:${ status }`;
	}
	if ( RIGHTS.includes( get( 'eorb_rights' ) ) ) {
		filter.rights = get( 'eorb_rights' );
	}
	if ( /^[a-z0-9_]+:\d+$/.test( get( 'eorb_label' ) ) ) {
		filter.label = get( 'eorb_label' );
	}
	return filter;
}

/**
 * The list view URL for a filter: our keys replaced, the page reset, everything else kept.
 *
 * @param {Filter} filter Filter.
 * @param {string} href   Current URL.
 * @return {string} URL.
 */
export function filterToUrl( filter, href ) {
	const url = new URL( href );
	QUERY_KEYS.forEach( ( key ) => url.searchParams.delete( key ) );
	url.searchParams.delete( 'paged' );
	Object.entries( filterToProps( filter ) ).forEach( ( [ key, value ] ) => {
		if ( value !== null ) {
			url.searchParams.set( key, value );
		}
	} );
	return url.toString();
}

/**
 * Where an upload goes while this filter is on: a folder ID, or 0 (not filed).
 *
 * @param {Filter} filter Filter.
 * @return {number} Folder.
 */
export function uploadFolder( filter ) {
	return folderOf( filter ) || 0;
}

/** The REST field a browser-side upload carries its folder in (R979). */
export const UPLOAD_FOLDER_FIELD = 'eorb_upload_folder';

/**
 * Whether an apiFetch request creates an attachment: `POST /wp/v2/media`, not one of its
 * sub-routes (`/{id}/finalize`, `/sideload` …).
 *
 * @param {Object} options apiFetch options.
 * @return {boolean} True for an upload.
 */
export function isMediaUpload( options ) {
	const method = String( options?.method || 'GET' ).toUpperCase();
	const target = String( options?.path || options?.url || '' );
	return (
		method === 'POST' &&
		/\/wp\/v2\/media\/?(\?|$)/.test( target ) &&
		typeof FormData !== 'undefined' &&
		options.body instanceof FormData
	);
}

/**
 * apiFetch options for an upload, with the open folder added (WordPress 7.1+ uploads from
 * the browser through REST, so plupload's `multipart_params` never apply; R979).
 *
 * @param {Object} options apiFetch options.
 * @param {number} folder  Open folder, 0 for none.
 * @return {Object} Options (the same object when nothing changes).
 */
export function withUploadFolder( options, folder ) {
	if ( ! folder || ! isMediaUpload( options ) ) {
		return options;
	}
	const body = new FormData();
	for ( const [ key, value ] of options.body.entries() ) {
		body.append( key, value );
	}
	body.set( UPLOAD_FOLDER_FIELD, String( folder ) );
	return { ...options, body };
}

/**
 * Where the files on screen are now, when the view says so: the open folder (without
 * subfolders), 0 for Unfiled, else null.
 *
 * @param {Filter} filter Filter.
 * @return {number|null} Folder.
 */
export function sourceFolder( filter ) {
	if ( filter?.view === 'unfiled' ) {
		return 0;
	}
	const folder = folderOf( filter );
	return folder && ! filter.subfolders ? folder : null;
}

/**
 * Whether files moved to `to` still belong in this view (else they leave the grid).
 *
 * @param {Filter} filter Filter.
 * @param {number} to     Target folder; 0 = Unfiled.
 * @param {Array}  flat   Flat folders.
 * @return {boolean} Still shown.
 */
export function staysInView( filter, to, flat = [] ) {
	if ( filter?.view === 'unfiled' ) {
		return to === 0;
	}
	const folder = folderOf( filter );
	if ( folder ) {
		return filter.subfolders
			? withDescendants( flat, folder ).includes( to )
			: to === folder;
	}
	return true;
}

/**
 * Whether a library query should still show uploads as they arrive. Core stops watching
 * the upload queue once a query has args it doesn't know; a folder view (or Unfiled) with no
 * other filter of ours still matches every new upload, because uploads are filed there.
 *
 * @param {Object} args Query args.
 * @return {boolean} Watch the queue.
 */
export function watchesUploads( args = {} ) {
	const core = [
		's',
		'order',
		'orderby',
		'posts_per_page',
		'post_mime_type',
		'post_parent',
		'author',
	];
	const keys = Object.keys( args ).filter(
		( key ) => args[ key ] !== null && args[ key ] !== undefined
	);
	if ( ! keys.includes( 'eorb_folder' ) ) {
		return false;
	}
	return keys.every(
		( key ) =>
			core.includes( key ) ||
			key === 'eorb_folder' ||
			key === 'eorb_subfolders'
	);
}
