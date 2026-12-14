/**
 * The Files panel (M1-T75, EO-PLAN-035, SCR-WF-02): the words and rules it uses, kept free of
 * React so they can be tested alone.
 *
 * An attachment from `GET /tasks/{id}/attachments` is `{id, attachment_id, kind, title, mime,
 * size, thumb, url, added_by, created_at, expires_on?, expired?}`; `kind` is `upload` (sent
 * from this panel) or `library` (picked from the Media Library); the expiry fields come with
 * the Library's expiry dates (EO-LIB-010).
 */
import { __, sprintf } from '@wordpress/i18n';
import { shortDate } from '../../common/dates';
import { expiryBadge, siteToday } from '../../common/expiry';

/**
 * A file size in the units WordPress uses (`size_format`): "48 KB", "1.2 MB".
 *
 * @param {number} bytes Size.
 * @return {string} Text, or '' for an unknown size.
 */
export function formatSize( bytes ) {
	const size = Number( bytes );
	if ( ! Number.isFinite( size ) || size <= 0 ) {
		return '';
	}
	const units = [ 'B', 'KB', 'MB', 'GB' ];
	let value = size;
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit++;
	}
	const rounded =
		unit === 0 || value >= 10
			? Math.round( value )
			: Math.round( value * 10 ) / 10;
	return `${ rounded } ${ units[ unit ] }`;
}

/**
 * A short type tag for the row's icon: "PNG", "PDF", "DOCX".
 *
 * @param {Object} item Attachment.
 * @return {string} Tag.
 */
export function fileTag( item ) {
	const fromUrl = String( item?.url || '' )
		.split( /[?#]/ )[ 0 ]
		.split( '.' );
	const ext = fromUrl.length > 1 ? fromUrl.pop() : '';
	if ( ext && ext.length <= 4 ) {
		return ext.toUpperCase();
	}
	const sub = String( item?.mime || '' ).split( '/' )[ 1 ] || '';
	return ( sub.split( /[.+-]/ ).pop() || __( 'File', 'editorialorbit' ) )
		.slice( 0, 4 )
		.toUpperCase();
}

/**
 * Whether the row shows the image itself rather than a type tag.
 *
 * @param {Object} item Attachment.
 * @return {boolean} Image with a thumbnail.
 */
export function hasImageThumb( item ) {
	return (
		String( item?.mime || '' ).startsWith( 'image/' ) &&
		Boolean( item?.thumb )
	);
}

/**
 * The row's second line: "48 KB · Daniel Okafor · 6 Nov"; Media Library picks start with
 * "Media Library".
 *
 * @param {Object} item  Attachment.
 * @param {Object} dates Orbit UI date adapter.
 * @return {string} Text.
 */
export function fileDetails( item, dates ) {
	return [
		item?.kind === 'library' ? __( 'Media Library', 'editorialorbit' ) : '',
		formatSize( item?.size ),
		item?.added_by?.name || '',
		item?.created_at ? shortDate( dates, item.created_at ) : '',
	]
		.filter( Boolean )
		.join( ' · ' );
}

/**
 * The expiry chip with the Library's expiry dates (EO-LIB-010): red "Expired" after the date,
 * amber "Expires in N days" (or "Expires today") within 14 days, else "Expires 31 Dec".
 *
 * @param {Object} item  Attachment.
 * @param {Object} dates Orbit UI date adapter.
 * @param {string} today Today in the site timezone (`YYYY-MM-DD`); computed when left out.
 * @return {{text: string, expired: boolean, tone: string}|null} Chip, or null without an expiry date.
 */
export function expiryChip( item, dates, today = siteToday() ) {
	if ( ! item?.expires_on ) {
		return null;
	}
	const badge = expiryBadge( item.expires_on, today );
	if ( item.expired || badge?.state === 'expired' ) {
		return {
			text: __( 'Expired', 'editorialorbit' ),
			expired: true,
			tone: 'error',
		};
	}
	if ( badge?.state === 'expiring' ) {
		return { text: badge.text, expired: false, tone: 'warn' };
	}
	return {
		text: sprintf(
			/* translators: %s: a date, e.g. "31 Dec". */
			__( 'Expires %s', 'editorialorbit' ),
			shortDate( dates, item.expires_on )
		),
		expired: false,
		tone: 'neutral',
	};
}

/**
 * Add attachments from `POST` to the list in the server's order (oldest first): a row with
 * the same ID (attaching a file twice returns the existing row) is replaced in place, new
 * ones go at the end.
 *
 * @param {Object[]} list  Current rows.
 * @param {Object[]} added Rows from `POST`.
 * @return {Object[]} Rows.
 */
export function mergeAttachments( list, added ) {
	const rows = [ ...( list || [] ) ];
	for ( const item of Array.isArray( added ) ? added : [] ) {
		if ( ! item ) {
			continue;
		}
		const at = rows.findIndex( ( row ) => row.id === item.id );
		if ( at === -1 ) {
			rows.push( item );
		} else {
			rows[ at ] = item;
		}
	}
	return rows;
}

/**
 * Plain words for a failed upload (`413 eorb_file_too_large`, `415 eorb_file_type`).
 *
 * @param {any} error The rejection.
 * @return {string} Message.
 */
export function uploadErrorMessage( error ) {
	if ( error?.code === 'eorb_upload_aborted' ) {
		return __( 'Upload stopped.', 'editorialorbit' );
	}
	if ( typeof error?.message === 'string' && error.message ) {
		return error.message;
	}
	if ( error?.data?.status === 413 ) {
		return __( 'That file is too big for this site.', 'editorialorbit' );
	}
	return __( 'Couldn’t upload. Try again.', 'editorialorbit' );
}
