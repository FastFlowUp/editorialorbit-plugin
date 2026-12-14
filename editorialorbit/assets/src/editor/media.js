/**
 * Images and videos from the Media Library (EO-WF-024 AC1, EO-WF-048): the WordPress media frame (`wp.media`,
 * enqueued on the task page by the Workflows editor provider) and the image node it makes.
 */
import { __ } from '@wordpress/i18n';
import { attachmentExpiry } from '../common/expiry';

/**
 * Whether the media frame can open here.
 *
 * @param {Window} [win] Window.
 * @return {boolean} Available.
 */
export function hasMediaLibrary( win = window ) {
	return typeof win?.wp?.media === 'function';
}

/**
 * The image node attributes for a Media Library attachment (DocSchema `image`).
 *
 * @param {Object} attachment `attachment.toJSON()`.
 * @return {Object|null} Attributes, or null when it isn't an image.
 */
export function imageAttrs( attachment ) {
	if ( ! attachment || attachment.type !== 'image' || ! attachment.url ) {
		return null;
	}
	const size =
		attachment.sizes?.large || attachment.sizes?.full || attachment;
	const int = ( value ) =>
		Number.isInteger( Number( value ) ) && Number( value ) > 0
			? Number( value )
			: null;
	return {
		src: String( size.url || attachment.url ),
		alt: attachment.alt ? String( attachment.alt ) : null,
		title: null,
		id: int( attachment.id ),
		caption: attachment.caption ? String( attachment.caption ) : null,
		width: int( size.width ),
		height: int( size.height ),
	};
}

/**
 * Open the media frame for one image.
 *
 * @param {Function} onSelect `( attrs, attachment ) => void` with imageAttrs() of the choice and
 *                            its attachment JSON (with the Library's `eorb_expiry`).
 * @param {Window}   [win]    Window.
 * @return {boolean} Whether the frame opened.
 */
export function chooseImage( onSelect, win = window ) {
	if ( ! hasMediaLibrary( win ) ) {
		return false;
	}
	const frame = win.wp.media( {
		title: __( 'Add an image', 'editorialorbit' ),
		button: { text: __( 'Add image', 'editorialorbit' ) },
		library: { type: 'image' },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const attachment = frame.state().get( 'selection' ).first()?.toJSON();
		const attrs = imageAttrs( attachment );
		if ( attrs ) {
			onSelect( attrs, attachment );
		}
	} );
	frame.open();
	return true;
}

/**
 * The Library's rights expiry of some attachments (EO-LIB-010), through the media frame's
 * attachment models (`get-attachment`, which carries `eorb_expiry`). Files that can't be read
 * or have no expiry date are left out.
 *
 * @param {number[]} ids   Attachment IDs.
 * @param {Window}   [win] Window.
 * @return {Promise<Object<number, {expiresOn: string, expired: boolean}>>} Expiry by ID.
 */
export function fetchExpiry( ids, win = window ) {
	if (
		! ids?.length ||
		! hasMediaLibrary( win ) ||
		typeof win.wp.media.attachment !== 'function'
	) {
		return Promise.resolve( {} );
	}
	return Promise.all(
		ids.map(
			( id ) =>
				new Promise( ( resolve ) => {
					const model = win.wp.media.attachment( id );
					const done = () =>
						resolve( [ id, attachmentExpiry( model.toJSON() ) ] );
					if ( model.get( 'eorb_expiry' ) !== undefined ) {
						done();
						return;
					}
					Promise.resolve( model.fetch() ).then( done, () =>
						resolve( [ id, null ] )
					);
				} )
		)
	).then( ( entries ) =>
		Object.fromEntries( entries.filter( ( [ , expiry ] ) => expiry ) )
	);
}

/**
 * A gallery image from a Media Library attachment (DocSchema `gallery.images[]`): the large
 * size to show, the full file and the attachment page for "Link to".
 *
 * @param {Object} attachment `attachment.toJSON()`.
 * @return {Object|null} Image, or null when it isn't an image.
 */
export function galleryImage( attachment ) {
	const attrs = imageAttrs( attachment );
	if ( ! attrs ) {
		return null;
	}
	const item = { src: attrs.src, alt: attrs.alt || '' };
	if ( attrs.id ) {
		item.id = attrs.id;
	}
	if ( attrs.caption ) {
		item.caption = attrs.caption;
	}
	if ( attachment.url ) {
		item.full = String( attachment.url );
	}
	if ( attachment.link ) {
		item.link = String( attachment.link );
	}
	return item;
}

/**
 * Open the media frame for several images (the gallery, EO-WF-048).
 *
 * @param {Function} onSelect `( images ) => void` with galleryImage() of each choice.
 * @param {Window}   [win]    Window.
 * @return {boolean} Whether the frame opened.
 */
export function chooseImages( onSelect, win = window ) {
	if ( ! hasMediaLibrary( win ) ) {
		return false;
	}
	const frame = win.wp.media( {
		title: __( 'Add images to the gallery', 'editorialorbit' ),
		button: { text: __( 'Add to gallery', 'editorialorbit' ) },
		library: { type: 'image' },
		multiple: 'add',
	} );
	frame.on( 'select', () => {
		const images = frame
			.state()
			.get( 'selection' )
			.toJSON()
			.map( galleryImage )
			.filter( Boolean );
		if ( images.length ) {
			onSelect( images );
		}
	} );
	frame.open();
	return true;
}

/**
 * Open the media frame for one video (EO-WF-048).
 *
 * @param {Function} onSelect `( {src, id} ) => void`.
 * @param {Window}   [win]    Window.
 * @return {boolean} Whether the frame opened.
 */
export function chooseVideo( onSelect, win = window ) {
	if ( ! hasMediaLibrary( win ) ) {
		return false;
	}
	const frame = win.wp.media( {
		title: __( 'Add a video', 'editorialorbit' ),
		button: { text: __( 'Add video', 'editorialorbit' ) },
		library: { type: 'video' },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const attachment = frame.state().get( 'selection' ).first()?.toJSON();
		if ( attachment?.type === 'video' && attachment.url ) {
			onSelect( {
				src: String( attachment.url ),
				id: Number.isInteger( Number( attachment.id ) )
					? Number( attachment.id )
					: null,
			} );
		}
	} );
	frame.open();
	return true;
}
