/**
 * Pure helpers for the Library screen (SCR-LIB-01 tabs, SCR-LIB-02 collections, SCR-LIB-04
 * duplicates, SCR-LIB-05 where files are used; EO-LIB-004, EO-LIB-006, EO-LIB-008).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** The tabs this screen renders; "Files" is a link to the Media Library. */
export const TABS = [ 'collections', 'duplicates', 'usage' ];

/**
 * The tab in the URL, or the first one the person may open.
 *
 * @param {string}   search  `window.location.search`.
 * @param {string[]} allowed Tabs shown.
 * @return {string} Tab key.
 */
export function readTab( search, allowed = TABS ) {
	const tab = new URLSearchParams( search ).get( 'tab' ) || '';
	return allowed.includes( tab ) ? tab : allowed[ 0 ] || 'collections';
}

/**
 * The open collection in the URL (`&collection=12`), or 0.
 *
 * @param {string} search `window.location.search`.
 * @return {number} Collection ID.
 */
export function readCollection( search ) {
	const id = parseInt(
		new URLSearchParams( search ).get( 'collection' ) || '',
		10
	);
	return Number.isFinite( id ) && id > 0 ? id : 0;
}

/**
 * The URL for a tab (and an open collection).
 *
 * @param {string} href         Current URL.
 * @param {string} tab          Tab key.
 * @param {number} [collection] Collection ID, or 0.
 * @return {string} URL.
 */
export function tabUrl( href, tab, collection = 0 ) {
	const url = new URL( href );
	url.searchParams.set( 'tab', tab );
	if ( collection ) {
		url.searchParams.set( 'collection', String( collection ) );
	} else {
		url.searchParams.delete( 'collection' );
	}
	return url.toString();
}

/**
 * What the person may do, from the boot data (`boot.can`). `manage_library` and
 * `manage_collections` are `undefined` until the server lists them; then the tabs show and
 * a `403` hides or locks them.
 *
 * @param {Object} boot Boot data.
 * @return {{library: (boolean|null), collections: (boolean|null)}} Capabilities; null = unknown.
 */
export function libraryCaps( boot ) {
	const can = boot?.can || {};
	const read = ( key ) =>
		typeof can[ key ] === 'boolean' ? can[ key ] : null;
	return {
		library: read( 'manage_library' ),
		collections: read( 'manage_collections' ),
	};
}

/**
 * Whether a request failed because the person lacks the capability (or the route is off).
 *
 * @param {any} error Rejection.
 * @return {boolean} Forbidden.
 */
export const isForbidden = ( error ) =>
	[ 401, 403, 404 ].includes( Number( error?.data?.status ) ) ||
	[ 'rest_forbidden', 'rest_no_route', 'eorb_requires_pro' ].includes(
		error?.code
	);

const number = ( value ) =>
	new Intl.NumberFormat().format( Math.max( 0, Number( value ) || 0 ) );

/**
 * "42 files".
 *
 * @param {number} count Files.
 * @return {string} Text.
 */
export function filesCount( count ) {
	return sprintf(
		/* translators: %s: number of files. */
		_n( '%s file', '%s files', Number( count ) || 0, 'editorialorbit' ),
		number( count )
	);
}

/**
 * Collection form problems before sending (name required, up to 191 characters).
 *
 * @param {{name: string}} input Form.
 * @return {Object<string, string>} Field => message.
 */
export function collectionErrors( input ) {
	const name = String( input?.name || '' ).trim();
	if ( ! name ) {
		return { name: __( 'Give the collection a name.', 'editorialorbit' ) };
	}
	if ( name.length > 191 ) {
		return { name: __( 'Use up to 191 characters.', 'editorialorbit' ) };
	}
	return {};
}

/**
 * The body for `POST|PATCH /collections`.
 *
 * @param {{name: string, description: string, campaign_id: (number|string|null)}} input Form.
 * @return {{name: string, description: string, campaign_id: (number|null)}} Body.
 */
export function collectionBody( input ) {
	const campaign = parseInt( input?.campaign_id || '', 10 );
	return {
		name: String( input?.name || '' ).trim(),
		description: String( input?.description || '' ).trim(),
		campaign_id:
			Number.isFinite( campaign ) && campaign > 0 ? campaign : null,
	};
}

/**
 * Move one entry of a list.
 *
 * @param {Array}  list Items.
 * @param {number} from Index.
 * @param {number} to   Index.
 * @return {Array} New list.
 */
export function moveItem( list, from, to ) {
	if (
		from === to ||
		from < 0 ||
		to < 0 ||
		from >= list.length ||
		to >= list.length
	) {
		return list;
	}
	const next = list.slice();
	const [ item ] = next.splice( from, 1 );
	next.splice( to, 0, item );
	return next;
}

/**
 * The attachment IDs for `PUT /collections/{id}/items`, in order.
 *
 * @param {Array<{attachment_id: number}>} items Items.
 * @return {number[]} IDs.
 */
export const itemIds = ( items ) =>
	items.map( ( item ) => Number( item.attachment_id ) );

/**
 * Add picked files to the end, skipping ones already there.
 *
 * @param {Array} items  Current items.
 * @param {Array} picked `{id, title, url, mime}` from the media frame.
 * @return {Array} Items.
 */
export function addPicked( items, picked ) {
	const have = new Set( itemIds( items ) );
	const added = [];
	for ( const file of picked || [] ) {
		const id = Number( file?.id );
		if ( id > 0 && ! have.has( id ) ) {
			have.add( id );
			added.push( {
				attachment_id: id,
				title: file.title || file.filename || '',
				thumb: file.sizes?.medium?.url || file.icon || file.url || '',
				mime: file.mime || '',
			} );
		}
	}
	return items.concat( added );
}

/**
 * The zip or CSV export from `GET /exports/{id}` as a screen state.
 *
 * @param {Object|null} row Export row.
 * @return {{state: ('preparing'|'ready'|'failed'), url: string, error: string}} State.
 */
export function exportState( row ) {
	if ( row?.status === 'done' && row.download_url ) {
		return { state: 'ready', url: row.download_url, error: '' };
	}
	if ( row?.status === 'failed' || row?.status === 'expired' ) {
		return {
			state: 'failed',
			url: '',
			error:
				row.error ||
				( row.status === 'expired'
					? __(
							'The file expired. Start it again.',
							'editorialorbit'
					  )
					: __( 'Couldn’t build the file.', 'editorialorbit' ) ),
		};
	}
	return { state: 'preparing', url: '', error: '' };
}

/**
 * "Hashing existing media: 8,900 / 10,412" while hashing runs (TC-LIB-006f).
 *
 * @param {number} hashed Files hashed (`X-EO-Hashed`).
 * @param {number} total  All files (`X-EO-Hash-Total`).
 * @return {{running: boolean, text: string, value: number, max: number}} Progress.
 */
export function hashProgress( hashed, total ) {
	const done = Math.max( 0, Number( hashed ) || 0 );
	const max = Math.max( 0, Number( total ) || 0 );
	return {
		running: max > 0 && done < max,
		text: sprintf(
			/* translators: 1: files hashed, 2: all files. */
			__( 'Hashing existing media: %1$s / %2$s', 'editorialorbit' ),
			number( done ),
			number( max )
		),
		value: Math.min( done, max ),
		max,
	};
}

/**
 * The file to keep by default: the most used, then the oldest upload.
 *
 * @param {{attachments: Array}} group Duplicate group.
 * @return {number} Attachment ID.
 */
export function defaultKeep( group ) {
	const files = ( group?.attachments || [] ).slice();
	files.sort(
		( a, b ) =>
			( Number( b.usage_count ) || 0 ) -
				( Number( a.usage_count ) || 0 ) ||
			String( a.uploaded_at || '' ).localeCompare(
				String( b.uploaded_at || '' )
			) ||
			a.id - b.id
	);
	return files[ 0 ]?.id || 0;
}

/**
 * The file's display name.
 *
 * @param {{file?: string, title?: string, id: number}} file Attachment.
 * @return {string} Name.
 */
export const fileName = ( file ) =>
	file?.file || file?.title || `#${ file?.id ?? '' }`;

/**
 * "Merge 3 files into dashboard-hero.png" (TC-LIB-006d).
 *
 * @param {{attachments: Array}} group  Group.
 * @param {number}               keepId File kept.
 * @return {string} Label.
 */
export function mergeLabel( group, keepId ) {
	const files = group?.attachments || [];
	const kept = files.find( ( file ) => file.id === keepId );
	return sprintf(
		/* translators: 1: number of files, 2: the kept file's name. */
		_n(
			'Merge %1$d file into %2$s',
			'Merge %1$d files into %2$s',
			files.length,
			'editorialorbit'
		),
		files.length,
		fileName( kept )
	);
}

/**
 * Why a merge can't run, or '' (the server refuses a partial merge, TC-LIB-006e).
 *
 * @param {{attachments: Array}} group  Group.
 * @param {number}               keepId File kept.
 * @return {string} Reason.
 */
export function mergeBlocked( group, keepId ) {
	const blocked = ( group?.attachments || [] ).find(
		( file ) => file.id !== keepId && file.can_delete === false
	);
	return blocked
		? sprintf(
				/* translators: %s: file name. */
				__(
					'You can’t delete %s, so this group can’t be merged.',
					'editorialorbit'
				),
				fileName( blocked )
		  )
		: '';
}

/**
 * "Used in 3 posts", "Not used".
 *
 * @param {number} count Uses.
 * @return {string} Text.
 */
export function usedIn( count ) {
	const n = Number( count ) || 0;
	if ( ! n ) {
		return __( 'Not used', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: number of posts. */
		_n( 'Used in %s post', 'Used in %s posts', n, 'editorialorbit' ),
		number( n )
	);
}

/** Usage report columns and the `orderby` each one sorts by. */
export const USAGE_SORTS = {
	title: 'title',
	use_count: 'use_count',
	last_used_at: 'last_used_at',
	folder: 'folder',
	rights: 'rights',
	expires_on: 'expires_on',
};

/** The usage report starts with the most used files. */
export const DEFAULT_SORT = [ { id: 'use_count', desc: true } ];

/** Rows per page (the route allows up to 100, TC-LIB-008d). */
export const USAGE_PER_PAGE = 50;

/**
 * Query parameters for `GET /usage-report` and `POST /usage-report/export`.
 *
 * @param {Object}  state           Screen state.
 * @param {Array}   state.sorting   TanStack sorting, one column.
 * @param {boolean} state.unused    "Unused for 12 months".
 * @param {number}  state.folder    Folder term ID, 0 for any.
 * @param {boolean} [state.expired] Only expired files.
 * @param {number}  [state.page]    Page (list only).
 * @param {boolean} [forExport]     Leave out paging.
 * @return {Object} Query.
 */
export function usageQuery(
	{ sorting, unused, folder, expired, page = 1 },
	forExport = false
) {
	const sort = ( sorting && sorting[ 0 ] ) || DEFAULT_SORT[ 0 ];
	const query = {
		orderby: USAGE_SORTS[ sort.id ] || 'use_count',
		order: sort.desc ? 'desc' : 'asc',
		unused_months: unused ? 12 : undefined,
		folder: folder > 0 ? folder : undefined,
		expired: expired ? true : undefined,
	};
	if ( ! forExport ) {
		query.page = Math.max( 1, page );
		query.per_page = USAGE_PER_PAGE;
	}
	return query;
}

/**
 * Rights words (EO-LIB-005: Owned, Licensed, Creative Commons, Editorial only, Unknown).
 *
 * @param {string|null} type `rights_type`.
 * @return {string} Word, or '—'.
 */
export function rightsLabel( type ) {
	switch ( type ) {
		case 'owned':
			return __( 'Owned', 'editorialorbit' );
		case 'licensed':
			return __( 'Licensed', 'editorialorbit' );
		case 'cc':
			return __( 'Creative Commons', 'editorialorbit' );
		case 'editorial':
			return __( 'Editorial only', 'editorialorbit' );
		case 'unknown':
			return __( 'Unknown', 'editorialorbit' );
	}
	return '—';
}

/**
 * Folders from `GET /folders` as Select options, indented by depth.
 *
 * @param {Array<{id: number, name: string, parent: number}>} folders Flat list, parents first.
 * @return {Array<{value: string, label: string}>} Options, "Any folder" first.
 */
export function folderOptions( folders ) {
	const depth = new Map();
	const options = [
		{ value: '0', label: __( 'Any folder', 'editorialorbit' ) },
	];
	for ( const folder of Array.isArray( folders ) ? folders : [] ) {
		const level = folder.parent
			? ( depth.get( folder.parent ) ?? 0 ) + 1
			: 0;
		depth.set( folder.id, level );
		options.push( {
			value: String( folder.id ),
			label: `${ '— '.repeat( level ) }${ folder.name }`,
		} );
	}
	return options;
}
