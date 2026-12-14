/**
 * The featured image's words and rules (M1-T133, EO-WF-039, R66, R213, SCR-WF-09,
 * SCR-WF-22, SCR-WF-05): alt text limits, the facts line, where the image came from, the
 * allowed image types and the plain-language errors for the `featured-image` route.
 */
import { __, sprintf } from '@wordpress/i18n';

/** Alt text is required and kept to 1–250 characters (R66). */
export const ALT_MAX = 250;

/** Above this the counter turns amber: screen readers read about 125 comfortably. */
export const ALT_COMFORT = 125;

/** Caption limit. */
export const CAPTION_MAX = 500;

/** Library tiles per page (SCR-WF-22). */
export const PER_PAGE = 24;

/** The DOM id the Details section's body carries, so `#eo-detail-featured` jumps to it. */
export const SECTION_ID = 'eo-detail-featured';

/** WordPress's web image types, used until the server says otherwise. */
export const DEFAULT_TYPES = [
	'image/jpeg',
	'image/png',
	'image/gif',
	'image/webp',
	'image/avif',
];

const TYPE_NAMES = {
	'image/jpeg': 'JPEG',
	'image/png': 'PNG',
	'image/gif': 'GIF',
	'image/webp': 'WebP',
	'image/avif': 'AVIF',
	'image/heic': 'HEIC',
	'image/heif': 'HEIF',
	'image/heic-sequence': 'HEIC',
	'image/heif-sequence': 'HEIF',
	'image/tiff': 'TIFF',
	'image/bmp': 'BMP',
	'image/x-icon': 'ICO',
};

/**
 * Formats an administrator can allow or refuse in Settings › Images (EO-IMG-002), by extension.
 */
const SETTING_FORMATS = {
	heic: 'HEIC',
	heif: 'HEIC',
	avif: 'AVIF',
	svg: 'SVG',
	webp: 'WebP',
	gif: 'GIF',
	png: 'PNG',
	jpg: 'JPEG',
	jpeg: 'JPEG',
};

/**
 * The Settings › Images formats among the allowed types, in the server's order (JPEG, PNG, WebP,
 * AVIF, GIF, SVG, HEIC), as `UploadPolicy::not_accepted_message()` lists them.
 *
 * @param {string[]} types MIME types.
 * @return {string[]} Names.
 */
function settingFormatNames( types ) {
	const names = new Set(
		types.map(
			( type ) =>
				TYPE_NAMES[ type ] ||
				String( type ).split( '/' ).pop().toUpperCase()
		)
	);
	return [ 'JPEG', 'PNG', 'WebP', 'AVIF', 'GIF', 'SVG', 'HEIC' ].filter(
		( name ) => names.has( name )
	);
}

/**
 * The image types the featured image accepts: `window.eorbFeaturedImage.types` (the
 * server's list, R60) or WordPress's web image types.
 *
 * @param {Object} [win] Window.
 * @return {string[]} MIME types.
 */
export function allowedTypes( win = window ) {
	const types = win?.eorbFeaturedImage?.types;
	return Array.isArray( types ) && types.length
		? types.filter( ( type ) => typeof type === 'string' )
		: DEFAULT_TYPES;
}

/**
 * "JPEG, PNG or WebP".
 *
 * @param {string[]} types MIME types.
 * @return {string} Names.
 */
export function typeNames( types ) {
	const names = [
		...new Set(
			types.map(
				( type ) =>
					TYPE_NAMES[ type ] ||
					String( type ).split( '/' ).pop().toUpperCase()
			)
		),
	];
	if ( names.length < 2 ) {
		return names.join( '' );
	}
	return sprintf(
		/* translators: 1: comma-separated types, e.g. "JPEG, PNG", 2: the last type, e.g. "WebP". */
		__( '%1$s or %2$s', 'editorialorbit' ),
		names.slice( 0, -1 ).join( ', ' ),
		names[ names.length - 1 ]
	);
}

/**
 * Whether a file is one of the allowed image types (by its type, else its extension).
 *
 * @param {File}     file  File.
 * @param {string[]} types MIME types.
 * @return {boolean} Allowed.
 */
export function isAllowedFile( file, types ) {
	const type = String( file?.type || '' ).toLowerCase();
	if ( type ) {
		return types.includes( type );
	}
	const ext = String( file?.name || '' )
		.split( '.' )
		.pop()
		.toLowerCase();
	const byExt = {
		jpg: 'image/jpeg',
		jpeg: 'image/jpeg',
		png: 'image/png',
		gif: 'image/gif',
		webp: 'image/webp',
		avif: 'image/avif',
	};
	return Boolean( byExt[ ext ] && types.includes( byExt[ ext ] ) );
}

/**
 * Why a file is refused (EO-WF-039).
 *
 * @param {string}   name  File name.
 * @param {string[]} types MIME types.
 * @return {string} "photo.tiff isn't an image type you can upload here. Use JPEG, PNG or WebP."
 */
export function wrongTypeMessage( name, types ) {
	// A format Settings › Images can allow (EO-IMG-002) gets the same sentence the server gives.
	const format =
		SETTING_FORMATS[ String( name ).split( '.' ).pop().toLowerCase() ];
	if ( format ) {
		return sprintf(
			/* translators: 1: format, e.g. "HEIC", 2: allowed formats, e.g. "JPEG, PNG, WebP, GIF". */
			__(
				"This site doesn't accept %1$s files. Allowed: %2$s.",
				'editorialorbit'
			),
			format,
			settingFormatNames( types ).join( ', ' )
		);
	}
	return sprintf(
		/* translators: 1: file name, 2: allowed types, e.g. "JPEG, PNG or WebP". */
		__(
			'%1$s isn’t an image type you can upload here. Use %2$s.',
			'editorialorbit'
		),
		name,
		typeNames( types )
	);
}

/**
 * "2.4 MB", "284 KB".
 *
 * @param {number} bytes Bytes.
 * @return {string} Size.
 */
export function sizeText( bytes ) {
	const value = Number( bytes ) || 0;
	if ( value >= 1024 * 1024 * 1024 ) {
		return sprintf(
			/* translators: %s: size in gigabytes. */
			__( '%s GB', 'editorialorbit' ),
			( Math.round( ( value / 1024 ** 3 ) * 10 ) / 10 ).toString()
		);
	}
	if ( value >= 1024 * 1024 ) {
		return sprintf(
			/* translators: %s: size in megabytes. */
			__( '%s MB', 'editorialorbit' ),
			( Math.round( ( value / ( 1024 * 1024 ) ) * 10 ) / 10 ).toString()
		);
	}
	return sprintf(
		/* translators: %s: size in kilobytes. */
		__( '%s KB', 'editorialorbit' ),
		Math.max( 1, Math.round( value / 1024 ) ).toString()
	);
}

/**
 * The upload rules line: "JPEG, PNG, WebP or AVIF · up to 10 MB · added to the Library".
 *
 * @param {string[]} types   MIME types.
 * @param {number}   maxSize Bytes, or 0.
 * @return {string} Rules.
 */
export function rulesText( types, maxSize ) {
	const parts = [ typeNames( types ) ];
	if ( maxSize ) {
		parts.push(
			sprintf(
				/* translators: %s: size, e.g. "10 MB". */
				__( 'up to %s', 'editorialorbit' ),
				sizeText( maxSize )
			)
		);
	}
	parts.push( __( 'added to the Library', 'editorialorbit' ) );
	return parts.join( ' · ' );
}

/**
 * "2400 × 1500", or ''.
 *
 * @param {Object} image `{width, height}`.
 * @return {string} Pixels.
 */
export function pixels( image ) {
	return image?.width && image?.height
		? `${ image.width } × ${ image.height }`
		: '';
}

/**
 * Where the image came from (EO-WF-039).
 *
 * @param {Object} image FeaturedImage.
 * @return {string} "From the Library", "Uploaded by Daniel Okafor", "From a link · host", "Edited from …".
 */
export function sourceText( image ) {
	if ( ! image ) {
		return '';
	}
	if ( image.edited_from?.file ) {
		return sprintf(
			/* translators: %s: file name of the original image. */
			__( 'Edited from %s', 'editorialorbit' ),
			image.edited_from.file
		);
	}
	if ( image.source === 'link' || image.source_url ) {
		let host = '';
		try {
			host = new URL( image.source_url ).host;
		} catch {
			host = '';
		}
		return host
			? sprintf(
					/* translators: %s: web site the image came from, e.g. "press.example.com". */
					__( 'From a link · %s', 'editorialorbit' ),
					host
			  )
			: __( 'From a link', 'editorialorbit' );
	}
	if ( image.source === 'upload' && image.uploaded_by?.name ) {
		return sprintf(
			/* translators: %s: person's name. */
			__( 'Uploaded by %s', 'editorialorbit' ),
			image.uploaded_by.name
		);
	}
	if ( image.source === 'import' || image.imported ) {
		return __( 'From the post in WordPress', 'editorialorbit' );
	}
	if ( image.source === 'ai' ) {
		return __( 'Suggested from the Library', 'editorialorbit' );
	}
	return __( 'From the Library', 'editorialorbit' );
}

/**
 * Whether the image still needs alt text.
 *
 * @param {Object|null} image FeaturedImage.
 * @return {boolean} Needs alt text.
 */
export function needsAlt( image ) {
	return Boolean(
		image && ( image.needs_alt || ! String( image.alt || '' ).trim() )
	);
}

/**
 * The fold's summary: file name and pixel size, "Needs alt text", or "None yet".
 *
 * @param {Object|null} image FeaturedImage.
 * @return {{text: string, alert: boolean}} Summary.
 */
export function summaryOf( image ) {
	if ( ! image ) {
		return { text: __( 'None yet', 'editorialorbit' ), alert: false };
	}
	if ( needsAlt( image ) ) {
		return {
			text: __( 'Needs alt text', 'editorialorbit' ),
			alert: true,
		};
	}
	return {
		text: [ image.file, pixels( image ) ].filter( Boolean ).join( ' · ' ),
		alert: false,
	};
}

/**
 * Alt text state: the count, whether the counter is amber, and the error.
 *
 * @param {string} value Alt text.
 * @return {{count: number, amber: boolean, error: string}} State.
 */
export function altState( value ) {
	const text = String( value ?? '' );
	const count = text.length;
	let error = '';
	if ( ! text.trim() ) {
		error = __(
			'Alt text is required. Describe what the image shows for people who can’t see it.',
			'editorialorbit'
		);
	} else if ( count > ALT_MAX ) {
		error = sprintf(
			/* translators: %d: the most characters alt text can have. */
			__( 'Keep alt text to %d characters.', 'editorialorbit' ),
			ALT_MAX
		);
	}
	return { count, amber: count > ALT_COMFORT, error };
}

/**
 * Text without tags (a caption from `wp/v2/media`).
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
export function plainText( html ) {
	const text = String( html || '' )
		.replace( /<[^>]*>/g, '' )
		.trim();
	if ( ! text || typeof document === 'undefined' ) {
		return text;
	}
	const node = document.createElement( 'textarea' );
	node.innerHTML = text;
	return node.value;
}

/**
 * A `wp/v2/media` item as a Library image.
 *
 * @param {Object} item Media item.
 * @return {Object} `{id, title, file, alt, caption, width, height, mime, bytes, thumb, url}`.
 */
export function fromMedia( item ) {
	const details = item?.media_details || {};
	const sizes = details.sizes || {};
	const thumb =
		sizes.medium?.source_url ||
		sizes.medium_large?.source_url ||
		sizes.thumbnail?.source_url ||
		item?.source_url ||
		'';
	const file =
		String( details.file || item?.source_url || '' )
			.split( '/' )
			.pop() || '';
	return {
		id: Number( item?.id ) || 0,
		title: plainText( item?.title?.rendered ?? item?.title ?? '' ) || file,
		file,
		alt: String( item?.alt_text || '' ),
		caption: plainText(
			item?.caption?.raw ?? item?.caption?.rendered ?? ''
		),
		width: Number( details.width ) || null,
		height: Number( details.height ) || null,
		mime: String( item?.mime_type || '' ),
		bytes: Number( details.filesize ) || 0,
		thumb,
		url: String( item?.source_url || '' ),
		// Edit image (M1-T136): `{editable, reason, width, height}` when the Library sent it.
		...( item?.eorb_edit ? { edit: item.eorb_edit } : {} ),
	};
}

/**
 * The tile's accessible name: "file.png, alt text" or "file.png, no alt text".
 *
 * @param {Object} image Library image.
 * @return {string} Name.
 */
export function tileName( image ) {
	return sprintf(
		/* translators: 1: image title or file name, 2: its alt text. */
		__( '%1$s, %2$s', 'editorialorbit' ),
		image.title || image.file,
		image.alt || __( 'no alt text', 'editorialorbit' )
	);
}

/**
 * Whether "Also save to the image in the Library" starts ticked: only when the image has
 * no alt text and no caption of its own.
 *
 * @param {Object} image Library image (`alt`, `caption`).
 * @return {boolean} Ticked.
 */
export function saveToLibraryDefault( image ) {
	return ! String( image?.alt || '' ).trim() && ! image?.caption;
}

/**
 * Page numbers for the pager: `[1, 2, 3, '…', 13]`.
 *
 * @param {number} current Current page.
 * @param {number} total   Pages.
 * @return {Array<number|string>} Items.
 */
export function pageItems( current, total ) {
	if ( total <= 7 ) {
		return Array.from( { length: total }, ( _, index ) => index + 1 );
	}
	const pages = new Set( [ 1, total, current - 1, current, current + 1 ] );
	const list = [ ...pages ]
		.filter( ( page ) => page >= 1 && page <= total )
		.sort( ( a, b ) => a - b );
	const out = [];
	list.forEach( ( page, index ) => {
		if ( index && page - list[ index - 1 ] > 1 ) {
			out.push( '…' );
		}
		out.push( page );
	} );
	return out;
}

/**
 * The next tile index for an arrow key in a grid.
 *
 * @param {string} key     `ArrowLeft|ArrowRight|ArrowUp|ArrowDown|Home|End`.
 * @param {number} index   Current index.
 * @param {number} count   Tiles.
 * @param {number} columns Tiles per row.
 * @return {number} Next index (unchanged for other keys).
 */
export function moveIndex( key, index, count, columns ) {
	const moves = {
		ArrowLeft: index - 1,
		ArrowRight: index + 1,
		ArrowUp: index - columns,
		ArrowDown: index + columns,
		Home: 0,
		End: count - 1,
	};
	if ( ! ( key in moves ) ) {
		return index;
	}
	return Math.min( count - 1, Math.max( 0, moves[ key ] ) );
}

/**
 * A plain-language sentence for a featured-image error.
 *
 * @param {Object} error Rejection `{code, message, data}`.
 * @return {string} Sentence.
 */
export function featuredError( error ) {
	switch ( error?.code ) {
		case 'eorb_featured_alt_required':
			return altState( '' ).error;
		case 'eorb_featured_alt_too_long':
			return altState( 'x'.repeat( ALT_MAX + 1 ) ).error;
		case 'eorb_featured_image_not_allowed':
			return __(
				'This image can’t be used as the featured image on this site.',
				'editorialorbit'
			);
		case 'eorb_not_an_image':
			return __(
				'That file isn’t an image type you can use here.',
				'editorialorbit'
			);
		case 'eorb_detached':
			return __(
				'This post is edited in WordPress now. Set its featured image there.',
				'editorialorbit'
			);
		case 'eorb_attachment_not_found':
			return __(
				'That image isn’t in the Library any more.',
				'editorialorbit'
			);
		case 'eorb_undo_expired':
			return __(
				'It’s too late to undo. Choose the image again.',
				'editorialorbit'
			);
		default:
			return typeof error?.message === 'string' && error.message
				? error.message
				: __( 'Couldn’t save. Try again.', 'editorialorbit' );
	}
}
