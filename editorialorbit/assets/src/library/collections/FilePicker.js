/**
 * Choose files to add to a collection. Uses the WordPress media frame (multiple) when the page
 * loaded it (`wp_enqueue_media()`), else a small dialog over `GET /wp/v2/media`.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Checkbox,
	Dialog,
	EmptyState,
	Input,
	SkeletonText,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';

/**
 * Open the media frame to choose several files.
 *
 * @param {Function} onSelect Gets the chosen attachments (`toJSON()` of each).
 * @return {boolean} Whether the frame opened.
 */
export function openMediaFrame( onSelect ) {
	const media = typeof window !== 'undefined' ? window.wp?.media : null;
	if ( typeof media !== 'function' ) {
		return false;
	}
	const frame = media( {
		title: __( 'Add files to the collection', 'editorialorbit' ),
		button: { text: __( 'Add to collection', 'editorialorbit' ) },
		multiple: 'add',
	} );
	frame.on( 'select', () => {
		const picked = frame
			.state()
			.get( 'selection' )
			.map( ( item ) => item.toJSON() );
		onSelect( picked );
	} );
	frame.open();
	return true;
}

/**
 * The fallback picker.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Shown.
 * @param {Function} props.onOpenChange Open or close.
 * @param {Function} props.onSelect     Gets `{id, title, url, mime}` for each chosen file.
 */
export function FilePickerDialog( { open, onOpenChange, onSelect } ) {
	const [ search, setSearch ] = useState( '' );
	const [ files, setFiles ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ chosen, setChosen ] = useState( () => new Map() );

	useEffect( () => {
		if ( open ) {
			setChosen( new Map() );
		}
	}, [ open ] );

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		let live = true;
		const timer = window.setTimeout( () => {
			setFiles( null );
			apiFetch( {
				path: `/wp/v2/media?per_page=40&_fields=id,title,source_url,mime_type,media_details&search=${ encodeURIComponent(
					search
				) }`,
			} )
				.then( ( rows ) => {
					if ( live ) {
						setError( '' );
						setFiles( Array.isArray( rows ) ? rows : [] );
					}
				} )
				.catch( ( failure ) => {
					if ( live ) {
						setFiles( [] );
						setError( errorMessage( failure ) );
					}
				} );
		}, 250 );
		return () => {
			live = false;
			window.clearTimeout( timer );
		};
	}, [ open, search ] );

	const toggle = ( file, on ) =>
		setChosen( ( current ) => {
			const next = new Map( current );
			if ( on ) {
				next.set( file.id, {
					id: file.id,
					title: file.title?.rendered || '',
					url:
						file.media_details?.sizes?.medium?.source_url ||
						file.source_url ||
						'',
					mime: file.mime_type || '',
				} );
			} else {
				next.delete( file.id );
			}
			return next;
		} );

	let body;
	if ( files === null ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading files', 'editorialorbit' ) }
			/>
		);
	} else if ( error ) {
		body = <p role="alert">{ error }</p>;
	} else if ( ! files.length ) {
		body = (
			<EmptyState
				size="inline"
				kind="filtered"
				message={ __( 'No files match.', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<ul className="eo-library__picker">
				{ files.map( ( file ) => (
					<li key={ file.id } className="eo-library__picker-item">
						<Checkbox
							checked={ chosen.has( file.id ) }
							onChange={ ( on ) => toggle( file, on ) }
							label={
								file.title?.rendered ||
								sprintf(
									/* translators: %d: attachment ID. */
									__( 'File #%d', 'editorialorbit' ),
									file.id
								)
							}
						/>
					</li>
				) ) }
			</ul>
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Add files to the collection', 'editorialorbit' ) }
			size="lg"
			primaryAction={ {
				label: __( 'Add to collection', 'editorialorbit' ),
				disabledReason: chosen.size
					? undefined
					: __( 'Choose at least one file.', 'editorialorbit' ),
				onAction: () => onSelect( Array.from( chosen.values() ) ),
			} }
		>
			<div className="eo-library__form">
				<Input
					variant="search"
					value={ search }
					aria-label={ __( 'Search files', 'editorialorbit' ) }
					placeholder={ __( 'Search files', 'editorialorbit' ) }
					onChange={ setSearch }
				/>
				{ body }
			</div>
		</Dialog>
	);
}
