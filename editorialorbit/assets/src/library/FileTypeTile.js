/**
 * A pastel IconTile for a file without a picture (R869): the kind of file at a glance,
 * from its MIME type or, failing that, the extension in its name. Peach for images, sky
 * for documents, pink for video, teal for audio, lilac for anything else. Decorative:
 * the file's name is written beside it.
 */
import {
	IconAudio,
	IconDocument,
	IconFile,
	IconImage,
	IconTile,
	IconVideo,
} from '@editorialorbit/ui';

const KINDS = {
	image: [ IconImage, 'peach' ],
	document: [ IconDocument, 'sky' ],
	video: [ IconVideo, 'pink' ],
	audio: [ IconAudio, 'teal' ],
	other: [ IconFile, 'lilac' ],
};

const EXTENSIONS = {
	image: /\.(jpe?g|png|gif|webp|avif|svg|heic|heif|bmp|tiff?|ico)$/i,
	video: /\.(mp4|mov|webm|m4v|avi|mkv)$/i,
	audio: /\.(mp3|wav|m4a|ogg|flac|aac)$/i,
	document: /\.(pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf|txt|csv|md)$/i,
};

/**
 * The kind of a file.
 *
 * @param {string} mime MIME type ('' when unknown).
 * @param {string} name File name or URL.
 * @return {string} image, document, video, audio or other.
 */
export function fileKind( mime = '', name = '' ) {
	const type = String( mime ).split( '/' )[ 0 ];
	if ( [ 'image', 'video', 'audio' ].includes( type ) ) {
		return type;
	}
	if ( type === 'application' || type === 'text' ) {
		return 'document';
	}
	const found = Object.keys( EXTENSIONS ).find( ( kind ) =>
		EXTENSIONS[ kind ].test( String( name ) )
	);
	return found || 'other';
}

/**
 * @param {Object} props
 * @param {string} [props.mime] MIME type.
 * @param {string} [props.name] File name or URL.
 * @param {string} [props.size] IconTile size.
 */
export function FileTypeTile( { mime, name, size = 'md' } ) {
	const [ icon, tint ] = KINDS[ fileKind( mime, name ) ];
	return <IconTile icon={ icon } tint={ tint } size={ size } />;
}
