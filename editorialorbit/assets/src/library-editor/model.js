/**
 * Which blocks carry a Library file, and when inserting one earns the expiry warning
 * (EO-LIB-005 AC3, TC-LIB-005e). Kept apart from index.js so it runs in Jest without the
 * block editor's stores.
 */

export const MEDIA_BLOCKS = [ 'core/image', 'core/cover', 'core/media-text' ];

/**
 * The attachment ID of a block that shows an image, or 0.
 *
 * @param {string} name       Block name.
 * @param {Object} attributes Block attributes.
 * @return {number} Attachment ID.
 */
export function blockMediaId( name, attributes = {} ) {
	let id = 0;
	if ( name === 'core/image' ) {
		id = attributes.id;
	} else if ( name === 'core/cover' ) {
		id =
			! attributes.backgroundType || attributes.backgroundType === 'image'
				? attributes.id
				: 0;
	} else if ( name === 'core/media-text' ) {
		id = attributes.mediaType === 'image' ? attributes.mediaId : 0;
	}
	const value = Number( id );
	return Number.isInteger( value ) && value > 0 ? value : 0;
}

/**
 * Whether to warn: the block's file changed after it mounted (picked or replaced in this
 * session, not a file the post already had), it is expired, and this file wasn't warned yet.
 *
 * @param {Object}      args
 * @param {number}      args.id       The block's attachment ID now.
 * @param {number}      args.firstId  Its attachment ID when the block mounted.
 * @param {number|null} args.warnedId The last ID warned about in this block.
 * @param {Object|null} args.expiry   attachmentExpiry() of the file.
 * @return {boolean} Warn.
 */
export function shouldWarn( { id, firstId, warnedId, expiry } ) {
	return Boolean(
		id && expiry?.expired && id !== firstId && id !== warnedId
	);
}
