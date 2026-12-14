/**
 * The **Upload from computer** tab of Choose featured image (SCR-WF-22): one file, dropped
 * or chosen, checked against the allowed image types and the size limit before anything is
 * sent; then `POST /wp/v2/media` with a progress row, and the new Library image goes to the
 * Selected panel. A refused file shows the reason in its row and is never uploaded.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FileDrop } from '@editorialorbit/ui';
import { uploadErrorMessage } from '../files/model';
import { fromMedia, isAllowedFile, rulesText, wrongTypeMessage } from './model';

let nextId = 0;

/**
 * Upload one file and report progress; shared by the Upload tab and the Details drop zone.
 *
 * @param {Object}   media    mediaCalls().
 * @param {string[]} types    Allowed MIME types.
 * @param {Function} onPicked `( image ) => void` once the file is in the Library.
 * @return {{items: Object[], refused: string, take: Function, retry: Function, remove: Function}} Upload state.
 */
export function useImageUpload( media, types, onPicked ) {
	const [ items, setItems ] = useState( [] );
	const [ refused, setRefused ] = useState( '' );
	const files = useRef( new Map() );
	const controllers = useRef( new Map() );

	useEffect(
		() => () => controllers.current.forEach( ( c ) => c.abort() ),
		[]
	);

	const patch = ( id, values ) =>
		setItems( ( previous ) =>
			previous.map( ( item ) =>
				item.id === id ? { ...item, ...values } : item
			)
		);

	const send = useCallback(
		async ( id ) => {
			const file = files.current.get( id );
			if ( ! file ) {
				return;
			}
			const controller =
				typeof window.AbortController === 'function'
					? new window.AbortController()
					: null;
			if ( controller ) {
				controllers.current.set( id, controller );
			}
			patch( id, { progress: 0, error: undefined } );
			try {
				const item = await media.upload(
					file,
					( progress ) => patch( id, { progress } ),
					controller?.signal
				);
				patch( id, { progress: undefined } );
				onPicked( fromMedia( item ) );
			} catch ( error ) {
				patch( id, {
					progress: undefined,
					error: uploadErrorMessage( error ),
				} );
			} finally {
				controllers.current.delete( id );
			}
		},
		[ media, onPicked ]
	);

	const take = useCallback(
		( incoming ) => {
			const file = incoming?.[ 0 ];
			if ( ! file ) {
				return;
			}
			if ( ! isAllowedFile( file, types ) ) {
				setRefused( wrongTypeMessage( file.name, types ) );
				return;
			}
			setRefused( '' );
			nextId += 1;
			const id = `featured-${ nextId }`;
			files.current = new Map( [ [ id, file ] ] );
			setItems( [
				{ id, name: file.name, size: file.size, progress: 0 },
			] );
			send( id );
		},
		[ types, send ]
	);

	const remove = useCallback( ( id ) => {
		controllers.current.get( id )?.abort();
		files.current.delete( id );
		setItems( ( previous ) =>
			previous.filter( ( item ) => item.id !== id )
		);
	}, [] );

	return { items, refused, take, retry: send, remove };
}

/**
 * @param {Object}   props
 * @param {Object}   props.upload  useImageUpload().
 * @param {string[]} props.types   Allowed MIME types.
 * @param {number}   props.maxSize Bytes.
 */
export function UploadTab( { upload, types, maxSize } ) {
	return (
		<div className="eo-featured-upload">
			<FileDrop
				variant="zone"
				multiple={ false }
				maxSize={ maxSize || undefined }
				onFiles={ upload.take }
				items={ upload.items }
				onRetry={ upload.retry }
				onRemove={ upload.remove }
				rules={ rulesText( types, maxSize ) }
				aria-label={ __( 'Upload an image', 'editorialorbit' ) }
			/>
			{ upload.refused && (
				<p className="eo-featured__refused" role="alert">
					{ upload.refused }
				</p>
			) }
		</div>
	);
}
