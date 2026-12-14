/**
 * From a link (SCR-WF-22, EO-WF-044, R220): the browser's first check of the address and
 * the plain-language sentence for each server answer. The server does the real checks.
 */
import { __, sprintf } from '@wordpress/i18n';
import { altState, sizeText, typeNames } from './model';

/** The address field's limit (rest-api.md: `url` ≤ 2,048). */
export const URL_MAX = 2048;

/**
 * Why an address can't be sent, or ''.
 *
 * @param {string} value What was typed.
 * @return {string} Message.
 */
export function addressError( value ) {
	const text = String( value || '' ).trim();
	if ( ! text ) {
		return __( 'Paste the address of an image.', 'editorialorbit' );
	}
	let url;
	try {
		url = new URL( text );
	} catch {
		url = null;
	}
	if ( ! url || ! [ 'http:', 'https:' ].includes( url.protocol ) ) {
		return __(
			'Use a web address that starts with https:// or http://.',
			'editorialorbit'
		);
	}
	if ( text.length > URL_MAX ) {
		return __( 'That address is too long.', 'editorialorbit' );
	}
	return '';
}

/**
 * "lumen-rollout.png · PNG · 1920 × 1080 · 1.2 MB".
 *
 * @param {Object} preview `{filename, mime, width, height, bytes}`.
 * @return {string} Facts.
 */
export function previewFacts( preview ) {
	const type = preview?.mime ? typeNames( [ preview.mime ] ) : '';
	return [
		preview?.filename,
		type,
		preview?.width && preview?.height
			? `${ preview.width } × ${ preview.height }`
			: '',
		preview?.bytes ? sizeText( preview.bytes ) : '',
	]
		.filter( Boolean )
		.join( ' · ' );
}

/** The sentence when links are turned off (`EORB_DISABLE_EXTERNAL_REQUESTS`). */
export const turnedOffText = () =>
	__(
		'Adding images from a link is turned off on this site.',
		'editorialorbit'
	);

/**
 * A plain sentence for a preview or import error (never the code).
 *
 * @param {Object}   error            Rejection `{code, message, data}`.
 * @param {Object}   [limits]         Limits.
 * @param {number}   [limits.maxSize] Largest upload, in bytes.
 * @param {string[]} [limits.types]   Allowed MIME types.
 * @return {string} Sentence.
 */
export function linkError( error, { maxSize = 0, types = [] } = {} ) {
	const server = typeof error?.message === 'string' ? error.message : '';
	switch ( error?.code ) {
		case 'eorb_url_invalid':
			return (
				server ||
				__(
					'Use a web address that starts with https:// or http://.',
					'editorialorbit'
				)
			);
		case 'eorb_url_blocked':
			return __(
				'This address points to a private network, so it can’t be used.',
				'editorialorbit'
			);
		case 'eorb_remote_too_large':
			return maxSize
				? sprintf(
						/* translators: %s: size, e.g. "10 MB". */
						__( 'This image is bigger than %s.', 'editorialorbit' ),
						sizeText( maxSize )
				  )
				: __(
						'This image is bigger than this site allows.',
						'editorialorbit'
				  );
		case 'eorb_remote_type_not_allowed':
			return types.length
				? sprintf(
						/* translators: %s: allowed types, e.g. "JPEG, PNG, WebP or AVIF". */
						__(
							'This link isn’t an image you can add here. Use %s.',
							'editorialorbit'
						),
						typeNames( types )
				  )
				: __(
						'This link isn’t an image you can add here.',
						'editorialorbit'
				  );
		case 'eorb_remote_timeout':
			return __( 'The site didn’t answer in time.', 'editorialorbit' );
		case 'eorb_remote_failed':
			return __(
				'Couldn’t get the image from that address. Check the link and try again.',
				'editorialorbit'
			);
		case 'eorb_rate_limited':
			return __(
				'You’ve added a lot of images from links. Try again in a few minutes.',
				'editorialorbit'
			);
		case 'eorb_external_requests_disabled':
			return turnedOffText();
		case 'eorb_token_expired':
			return __(
				'This preview has expired. Get the image again.',
				'editorialorbit'
			);
		case 'eorb_featured_alt_required':
			return altState( '' ).error;
		case 'eorb_import_failed':
			return __(
				'The Library didn’t accept this image. Try another one.',
				'editorialorbit'
			);
		case 'rest_forbidden':
			return __(
				'You can’t add images to the Library.',
				'editorialorbit'
			);
		case 'fetch_error':
			return (
				server ||
				__(
					'Couldn’t reach the site. Check your connection and try again.',
					'editorialorbit'
				)
			);
		default:
			return __( 'Couldn’t get the image. Try again.', 'editorialorbit' );
	}
}

/**
 * The Library image the Selected panel gets after Add to Library.
 *
 * @param {Object} created `POST /media/from-url/import` answer.
 * @param {Object} preview The preview.
 * @param {Object} text    `{alt, caption}` sent.
 * @return {Object} Library image.
 */
export function importedImage( created, preview, text ) {
	const url = String( created?.url || '' );
	const file =
		url.split( '/' ).pop() || String( preview?.filename || '' ) || '';
	return {
		id: Number( created?.attachment_id ) || 0,
		title: file,
		file,
		alt: String( created?.alt ?? text.alt ?? '' ),
		caption: String( text.caption || '' ),
		width: Number( created?.width ) || preview?.width || null,
		height: Number( created?.height ) || preview?.height || null,
		mime: String( created?.mime || preview?.mime || '' ),
		bytes: Number( preview?.bytes ) || 0,
		thumb: url,
		url,
		source_url: preview?.final_url || '',
	};
}
