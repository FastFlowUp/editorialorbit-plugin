/**
 * Details › **Featured image** (SCR-WF-09, EO-WF-039, R66), the first fold, open. With an
 * image: the whole image (never cropped), file name, pixel size and where it came from;
 * required **Alt text** (saved when the field is left; empty is refused and the last saved
 * text stays), **Caption**, "Also save to the image in the Library", **Edit image**
 * (M1-T136: needs `upload_files`; disabled with the reason when the server can't edit
 * the image; `&dialog=edit-image&image={id}` reopens it), **Replace** and **Remove** with Undo (Alt+Z). Without one: a drop zone with
 * **Choose from Library** and **Upload** (neither primary, R48). People who can't edit the
 * task see the image and its text read-only; without `upload_files` there's no drop zone.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Checkbox,
	Fold,
	FormField,
	Skeleton,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { AltTextField } from './AltTextField';
import { featuredCalls, mediaCalls } from './api';
import { ImageEditorHost } from './editor';
import { LazyFeaturedImageDialog as FeaturedImageDialog } from './LazyFeaturedImageDialog';
import {
	CAPTION_MAX,
	SECTION_ID,
	allowedTypes,
	altState,
	featuredError,
	fromMedia,
	isAllowedFile,
	needsAlt,
	pixels,
	rulesText,
	saveToLibraryDefault,
	sourceText,
	summaryOf,
	wrongTypeMessage,
} from './model';
import { imageEditor, previewsSlot } from './slots';
import { setFeatured, useFeaturedImage } from './store';
import { dialogFromUrl, editFromUrl, writeEditUrl } from './url';
import { useChooser } from './useChooser';
import './register';
import './featured.scss';

/**
 * The empty state: a drop zone (with `upload_files`) and the two buttons.
 *
 * @param {Object}   props
 * @param {boolean}  props.canUpload May upload.
 * @param {string[]} props.types     Allowed MIME types.
 * @param {number}   props.maxSize   Bytes.
 * @param {Function} props.onChoose  `( tab, files? ) => void`.
 */
function DropZone( { canUpload, types, maxSize, onChoose } ) {
	const input = useRef( null );
	const [ dragging, setDragging ] = useState( false );
	const [ refused, setRefused ] = useState( '' );

	const take = ( files ) => {
		const file = files?.[ 0 ];
		if ( ! file ) {
			return;
		}
		if ( ! isAllowedFile( file, types ) ) {
			setRefused( wrongTypeMessage( file.name, types ) );
			return;
		}
		if ( maxSize && file.size > maxSize ) {
			setRefused( rulesText( types, maxSize ) );
			return;
		}
		setRefused( '' );
		onChoose( 'upload', [ file ] );
	};

	const zoneProps = canUpload
		? {
				onDragEnter: ( event ) => {
					if ( event.dataTransfer?.types?.includes?.( 'Files' ) ) {
						event.preventDefault();
						setDragging( true );
					}
				},
				onDragOver: ( event ) => event.preventDefault(),
				onDragLeave: ( event ) => {
					if (
						! event.currentTarget.contains( event.relatedTarget )
					) {
						setDragging( false );
					}
				},
				onDrop: ( event ) => {
					event.preventDefault();
					setDragging( false );
					take( Array.from( event.dataTransfer?.files || [] ) );
				},
		  }
		: {};

	return (
		<div
			className="eo-featured__zone"
			data-dragging={ dragging ? '' : undefined }
			data-upload={ canUpload ? '' : undefined }
			{ ...zoneProps }
		>
			<p className="eo-featured__zone-text">
				{ __(
					'Add the image people see on the blog, in search results and when the post is shared.',
					'editorialorbit'
				) }
			</p>
			<div className="eo-featured__zone-actions">
				{ canUpload && (
					<span className="eo-featured__zone-drop" aria-hidden="true">
						{ __( 'Drop an image here', 'editorialorbit' ) }
					</span>
				) }
				<Button
					size="sm"
					variant="secondary"
					onClick={ () => onChoose( 'library' ) }
				>
					{ __( 'Choose from Library', 'editorialorbit' ) }
				</Button>
				{ canUpload && (
					<>
						<input
							ref={ input }
							type="file"
							hidden
							accept={ types.join( ',' ) }
							onChange={ ( event ) => {
								take( Array.from( event.target.files || [] ) );
								event.target.value = '';
							} }
						/>
						<Button
							size="sm"
							variant="secondary"
							onClick={ () => input.current?.click() }
						>
							{ __( 'Upload', 'editorialorbit' ) }
						</Button>
					</>
				) }
			</div>
			{ canUpload && (
				<p className="eo-featured__zone-rules">
					{ rulesText( types, maxSize ) }
				</p>
			) }
			{ refused && (
				<p className="eo-featured__refused" role="alert">
					{ refused }
				</p>
			) }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task    Task (`id`, `can.edit`).
 * @param {Object}   props.boot    Boot data.
 * @param {Function} props.api     Fetcher from createApi().
 * @param {Object}   [props.media] mediaCalls(), replaceable in tests.
 */
export function FeaturedImageSection( {
	task,
	boot = {},
	api,
	media: mediaProp,
} ) {
	const toast = useToast();
	const calls = useMemo( () => featuredCalls( api ), [ api ] );
	const media = useMemo(
		() => mediaProp || mediaCalls( boot ),
		[ mediaProp, boot ]
	);
	const types = useMemo( () => allowedTypes(), [] );
	const editable = task?.can?.edit !== false;
	const uploads = boot?.task?.uploads || {};
	const canUpload = editable && Boolean( uploads.can_upload );
	const maxSize = Number( uploads.max_size ) || 0;
	const { status, image, error, reload } = useFeaturedImage( task.id, api );
	const chooser = useChooser(
		editable && typeof window !== 'undefined'
			? dialogFromUrl( window.location.search )
			: ''
	);

	const [ alt, setAlt ] = useState( image?.alt || '' );
	const [ caption, setCaption ] = useState( image?.caption || '' );
	const [ save, setSave ] = useState( false );
	const [ altError, setAltError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const altRef = useRef( null );
	const editAsked = useRef(
		typeof window !== 'undefined'
			? editFromUrl( window.location.search )
			: 0
	);

	// Another save (the dialog, Undo, the Write tab) changes what's shown.
	useEffect( () => {
		setAlt( image?.alt || '' );
		setCaption( image?.caption || '' );
		setAltError( '' );
	}, [ image?.attachment_id, image?.alt, image?.caption ] );

	// "Also save to the image in the Library" starts ticked when the image has no text of its own.
	useEffect( () => {
		let live = true;
		setSave( false );
		if ( editable && image?.attachment_id ) {
			media
				.get( image.attachment_id )
				.then( ( item ) => {
					if ( live ) {
						setSave( saveToLibraryDefault( fromMedia( item ) ) );
					}
				} )
				.catch( () => {} );
		}
		return () => {
			live = false;
		};
	}, [ editable, media, image?.attachment_id ] );

	const saveText = async ( next ) => {
		const values = { alt, caption, ...next };
		const { error: invalid } = altState( values.alt );
		if ( invalid ) {
			setAltError( invalid );
			return;
		}
		if (
			values.alt.trim() === ( image.alt || '' ) &&
			values.caption === ( image.caption || '' )
		) {
			setAltError( '' );
			return;
		}
		setBusy( true );
		try {
			const data = await calls.set( task.id, {
				attachment_id: image.attachment_id,
				alt: values.alt.trim(),
				caption: values.caption,
				source:
					image.source && image.source !== 'import'
						? image.source
						: 'library',
				save_to_attachment: save,
			} );
			setAltError( '' );
			setFeatured( task.id, data );
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			const message = featuredError( failure );
			if (
				String( failure?.code || '' ).startsWith( 'eorb_featured_alt' )
			) {
				setAltError( message );
			} else {
				toast.show( { variant: 'error', message } );
			}
		} finally {
			setBusy( false );
		}
	};

	const remove = async () => {
		setBusy( true );
		try {
			const result = await calls.remove( task.id );
			setFeatured( task.id, null );
			toast.show( {
				message: __( 'Featured image removed', 'editorialorbit' ),
				onUndo: result?.undo_token
					? async () => {
							try {
								const data = await calls.undo(
									task.id,
									result.undo_token
								);
								setFeatured( task.id, data );
							} catch ( failure ) {
								toast.show( {
									variant: 'error',
									message: featuredError( failure ),
								} );
							}
					  }
					: undefined,
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: featuredError( failure ),
			} );
		} finally {
			setBusy( false );
		}
	};

	const editor = imageEditor();
	const editOff =
		image?.edit?.editable === false
			? image.edit.reason ||
			  __( 'This image can’t be edited here.', 'editorialorbit' )
			: '';
	const openEditor = () => {
		editor( {
			image,
			task,
			onSaved: ( next ) => setFeatured( task.id, next ),
		} );
		writeEditUrl( image.attachment_id );
	};

	// Reopen Edit image from the address once the image it names is shown.
	useEffect( () => {
		const asked = editAsked.current;
		if ( ! asked || status !== 'ready' ) {
			return;
		}
		editAsked.current = 0;
		if (
			canUpload &&
			editor &&
			! editOff &&
			image?.attachment_id === asked
		) {
			openEditor();
		} else {
			writeEditUrl( 0 );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when it's ready.
	}, [ status ] );

	const summary = summaryOf( status === 'ready' ? image : null );
	let body;
	if ( status === 'loading' || status === 'idle' ) {
		body = (
			<div className="eo-featured__loading" aria-busy="true">
				<span className="eo-visually-hidden">
					{ __( 'Loading the featured image…', 'editorialorbit' ) }
				</span>
				<Skeleton variant="block" height={ 160 } />
			</div>
		);
	} else if ( status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button size="sm" variant="secondary" onClick={ reload }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ featuredError( error ) }
			</Banner>
		);
	} else if ( ! image ) {
		body = editable ? (
			<DropZone
				canUpload={ canUpload }
				types={ types }
				maxSize={ maxSize }
				onChoose={ chooser.show }
			/>
		) : (
			<p className="eo-featured__none">
				{ __( 'No featured image yet.', 'editorialorbit' ) }
			</p>
		);
	} else {
		const Previews = previewsSlot();
		body = (
			<div className="eo-featured__set">
				<div className="eo-featured__media">
					<a
						className="eo-featured__thumb"
						href={ image.full_url || image.thumb_url }
						target="_blank"
						rel="noreferrer"
						aria-label={ __(
							'Open the image larger (new tab)',
							'editorialorbit'
						) }
					>
						<img src={ image.thumb_url || image.full_url } alt="" />
					</a>
					<p className="eo-featured__facts">
						<span className="eo-featured__file">
							{ image.file }
						</span>
						{ pixels( image ) && <span>{ pixels( image ) }</span> }
						<span>{ sourceText( image ) }</span>
					</p>
					{ Previews && <Previews task={ task } image={ image } /> }
					{ ! Previews && boot?.can?.manage_settings && (
						// Image optimisation off: one line for the people who can turn it
						// on (SCR-WF-09, TC-WF-040e; R381 drops "(Pro)").
						<p className="eo-featured__more">
							{ __(
								'Focal point and crop previews come with Image optimisation.',
								'editorialorbit'
							) }{ ' ' }
							<a
								href={ `${ String(
									boot.adminUrl || ''
								).replace(
									/\/?$/,
									'/'
								) }admin.php?page=eorb-settings&tab=modules` }
							>
								{ __(
									'Turn it on in Settings › Modules',
									'editorialorbit'
								) }
							</a>
						</p>
					) }
				</div>
				<div className="eo-featured__fields">
					<AltTextField
						ref={ altRef }
						value={ alt }
						readOnly={ ! editable }
						onChange={ ( next ) => {
							setAlt( next );
							if ( altError && ! altState( next ).error ) {
								setAltError( '' );
							}
						} }
						onBlur={ () => editable && saveText( { alt } ) }
						onEnter={ () => saveText( { alt } ) }
						error={
							altError ||
							( editable && needsAlt( image ) && ! alt.trim()
								? altState( '' ).error
								: '' )
						}
					/>
					<FormField
						label={ __( 'Caption', 'editorialorbit' ) }
						optional={ editable }
						help={
							editable
								? __(
										'Shown under the image on themes that print captions.',
										'editorialorbit'
								  )
								: undefined
						}
					>
						<Textarea
							rows={ 2 }
							maxLength={ CAPTION_MAX }
							value={ caption }
							readOnly={ ! editable }
							onChange={ setCaption }
							onBlur={ () =>
								editable &&
								caption !== ( image.caption || '' ) &&
								saveText( { caption } )
							}
						/>
					</FormField>
					{ editable && (
						<>
							<Checkbox
								checked={ save }
								onChange={ setSave }
								label={ __(
									'Also save to the image in the Library',
									'editorialorbit'
								) }
							/>
							<div className="eo-featured__actions">
								{ editor && canUpload && (
									<Button
										size="sm"
										variant="secondary"
										disabled={ Boolean( editOff ) }
										disabledReason={ editOff || undefined }
										onClick={ openEditor }
									>
										{ __( 'Edit image', 'editorialorbit' ) }
									</Button>
								) }
								<Button
									size="sm"
									variant="secondary"
									disabled={ busy }
									onClick={ () => chooser.show( 'library' ) }
								>
									{ __( 'Replace', 'editorialorbit' ) }
								</Button>
								<Button
									size="sm"
									variant="tertiary"
									disabled={ busy }
									onClick={ remove }
								>
									{ __( 'Remove', 'editorialorbit' ) }
								</Button>
							</div>
							{ editor && canUpload && editOff && (
								<p className="eo-featured__edit-reason">
									{ editOff }
								</p>
							) }
						</>
					) }
				</div>
			</div>
		);
	}

	return (
		<>
			<Fold
				title={ __( 'Featured image', 'editorialorbit' ) }
				summary={
					<span
						className="eo-featured__summary"
						data-alert={ summary.alert ? '' : undefined }
					>
						{ summary.text }
					</span>
				}
				defaultOpen
				persistKey="task-details-featured"
				className="eo-details__fold eo-featured"
			>
				<div id={ SECTION_ID } className="eo-featured__body">
					{ body }
				</div>
			</Fold>
			{ editable && (
				<FeaturedImageDialog
					open={ chooser.open }
					onOpenChange={ chooser.onOpenChange }
					task={ task }
					boot={ boot }
					api={ api }
					media={ media }
					initialTab={ chooser.tab }
					initialFiles={ chooser.files }
					current={ image }
				/>
			) }
			{ canUpload && (
				<ImageEditorHost
					api={ api }
					onOpen={ ( request ) =>
						! request?.open && writeEditUrl( 0 )
					}
				/>
			) }
		</>
	);
}

export default FeaturedImageSection;
