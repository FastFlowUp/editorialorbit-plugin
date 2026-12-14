/**
 * **Choose featured image** (SCR-WF-22, EO-WF-039, R66): an Orbit UI dialog with the
 * **Library** and **Upload from computer** tabs (Upload needs `upload_files`), the tabs
 * later tasks register (From a link, M1-T136; ✦ AI suggestions, M3: slots.js), and the
 * Selected panel: thumbnail, file facts, required **Alt text**, **Caption**, "Also save to
 * the image in the Library" and the Edit image seam. **Use this image** is the only primary
 * button and stays disabled with "Add alt text first" until the alt text has 1–250
 * characters; it sends `PUT /tasks/{id}/featured-image`. A source tab can swap that button
 * for its own while it needs it (From a link's **Add to Library**, M1-T136), and Edit image
 * opens on top of this dialog (editor.js).
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Checkbox,
	Dialog,
	FormField,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { AltTextField } from './AltTextField';
import { featuredCalls, mediaCalls } from './api';
import { ImageEditorHost } from './editor';
import { LibraryTab } from './LibraryTab';
import {
	CAPTION_MAX,
	allowedTypes,
	altState,
	featuredError,
	pixels,
	saveToLibraryDefault,
	sizeText,
} from './model';
import { extraSources, imageEditor } from './slots';
import { setFeatured } from './store';
import { UploadTab, useImageUpload } from './UploadTab';
import './featured.scss';

/**
 * `localStorage` key of the last tab, per user.
 *
 * @param {number} userId User.
 * @return {string} Key.
 */
const tabKey = ( userId ) => `eorb_featured_tab_${ userId || 0 }`;

/**
 * The tab to open on: the one asked for, else the person's last one, else Library.
 *
 * @param {string}   asked  Tab asked for.
 * @param {string[]} keys   Tabs this person has.
 * @param {number}   userId User.
 * @return {string} Tab key.
 */
export function openingTab( asked, keys, userId ) {
	if ( asked && keys.includes( asked ) ) {
		return asked;
	}
	let last = '';
	try {
		last = window.localStorage?.getItem( tabKey( userId ) ) || '';
	} catch {
		last = '';
	}
	return keys.includes( last ) ? last : 'library';
}

/**
 * The Selected panel.
 *
 * @param {Object}   props
 * @param {Object}   props.image     Library image.
 * @param {Object}   props.form      `{alt, caption, save}`.
 * @param {Function} props.onForm    `( values ) => void`.
 * @param {Object}   props.altRef    Alt text input ref.
 * @param {boolean}  props.touched   Alt text was left empty.
 * @param {Function} props.onTouch   The alt field was left.
 * @param {Function} [props.onEdit]  Opens Edit image (M1-T136).
 * @param {string}   [props.editOff] Why Edit image can't be used on this image.
 */
function SelectedPanel( {
	image,
	form,
	onForm,
	altRef,
	touched,
	onTouch,
	onEdit,
	editOff,
} ) {
	const facts = [
		image.file || image.title,
		pixels( image ),
		image.bytes ? sizeText( image.bytes ) : '',
	]
		.filter( Boolean )
		.join( ' · ' );
	const { error } = altState( form.alt );
	return (
		<section
			className="eo-featured-selected"
			aria-label={ __( 'Selected image', 'editorialorbit' ) }
		>
			<div className="eo-featured-selected__head">
				<span className="eo-featured-selected__label">
					{ __( 'Selected', 'editorialorbit' ) }
				</span>
				<img
					className="eo-featured-selected__thumb"
					src={ image.thumb || image.url }
					alt=""
				/>
				<span className="eo-featured-selected__facts">{ facts }</span>
			</div>
			<AltTextField
				ref={ altRef }
				value={ form.alt }
				onChange={ ( alt ) => onForm( { alt } ) }
				onBlur={ onTouch }
				error={ touched ? error : '' }
			/>
			<FormField
				label={ __( 'Caption', 'editorialorbit' ) }
				optional
				help={ __(
					'Shown under the image on themes that print captions.',
					'editorialorbit'
				) }
			>
				<Textarea
					rows={ 2 }
					maxLength={ CAPTION_MAX }
					value={ form.caption }
					onChange={ ( caption ) => onForm( { caption } ) }
				/>
			</FormField>
			<div className="eo-featured-selected__row">
				<Checkbox
					checked={ form.save }
					onChange={ ( save ) => onForm( { save } ) }
					label={ __(
						'Also save to the image in the Library',
						'editorialorbit'
					) }
					description={
						saveToLibraryDefault( image )
							? undefined
							: __(
									'The image has its own text in the Library; leave this off to use yours for this post only.',
									'editorialorbit'
							  )
					}
				/>
				{ onEdit && (
					<Button
						size="sm"
						variant="secondary"
						onClick={ onEdit }
						disabled={ Boolean( editOff ) }
						disabledReason={ editOff || undefined }
					>
						{ __( 'Edit image', 'editorialorbit' ) }
					</Button>
				) }
				{ onEdit && editOff && (
					<p className="eo-featured__edit-reason">{ editOff }</p>
				) }
			</div>
		</section>
	);
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open           Open.
 * @param {Function} props.onOpenChange   `( open ) => void`.
 * @param {Object}   props.task           Task (`id`).
 * @param {Object}   props.boot           Boot data (`user`, `adminUrl`, `task.uploads`).
 * @param {Function} props.api            Fetcher from createApi().
 * @param {string}   [props.initialTab]   `library`, `upload`, or a registered source.
 * @param {File[]}   [props.initialFiles] Files dropped on the Details zone: uploaded at once.
 * @param {Object}   [props.current]      The task's current FeaturedImage (Replace).
 * @param {Object}   [props.media]        mediaCalls(), replaceable in tests.
 */
export function FeaturedImageDialog( {
	open,
	onOpenChange,
	task,
	boot = {},
	api,
	initialTab = '',
	initialFiles,
	current = null,
	media: mediaProp,
} ) {
	const toast = useToast();
	const media = useMemo(
		() => mediaProp || mediaCalls( boot ),
		[ mediaProp, boot ]
	);
	const calls = useMemo( () => featuredCalls( api ), [ api ] );
	const types = useMemo( () => allowedTypes(), [] );
	const uploads = boot?.task?.uploads || {};
	const canUpload = Boolean( uploads.can_upload );
	const maxSize = Number( uploads.max_size ) || 0;
	const userId = boot?.user?.id;
	const adminBase = String( boot?.adminUrl || '' ).replace( /\/?$/, '/' );
	const extras = extraSources( { task, canUpload } );
	const keys = [
		'library',
		...( canUpload ? [ 'upload' ] : [] ),
		...extras.map( ( source ) => source.key ),
	];

	const [ tab, setTab ] = useState( () =>
		openingTab( initialTab, keys, userId )
	);
	const [ selected, setSelected ] = useState( null );
	const [ form, setForm ] = useState( {
		alt: '',
		caption: '',
		save: false,
	} );
	const [ touched, setTouched ] = useState( false );
	const [ sourceAction, setSourceAction ] = useState( null );
	const altRef = useRef( null );
	const focusAlt = useRef( false );
	const keepOpen = useRef( false );

	const pick = useCallback( ( image, source = 'library' ) => {
		if ( ! image?.id ) {
			return;
		}
		setSelected( { image, source } );
		setForm( {
			alt: image.alt || '',
			caption: image.caption || '',
			save: saveToLibraryDefault( image ),
		} );
		setTouched( false );
		focusAlt.current = ! String( image.alt || '' ).trim();
	}, [] );

	const onUploaded = useCallback(
		( image ) => pick( image, 'upload' ),
		[ pick ]
	);
	const upload = useImageUpload( media, types, onUploaded );

	// Open again: start clean on the asked tab; files dropped on Details upload at once.
	const takeFiles = upload.take;
	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setSelected( null );
		setTouched( false );
		setTab(
			initialFiles?.length
				? 'upload'
				: openingTab( initialTab, keys, userId )
		);
		if ( initialFiles?.length ) {
			takeFiles( initialFiles );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- only when it opens.
	}, [ open ] );

	// Edit image needs to know whether the server can edit the pick (`eorb_edit`, M1-T136).
	const selectedId = selected?.image?.id;
	const needsEditInfo = Boolean(
		selected && ! selected.image.edit && canUpload && imageEditor()
	);
	useEffect( () => {
		if ( ! needsEditInfo ) {
			return undefined;
		}
		let live = true;
		Promise.resolve( media.get( selectedId ) )
			.then( ( item ) => {
				if ( live && item?.eorb_edit ) {
					setSelected( ( previous ) =>
						previous?.image?.id === selectedId
							? {
									...previous,
									image: {
										...previous.image,
										edit: item.eorb_edit,
									},
							  }
							: previous
					);
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ needsEditInfo, selectedId, media ] );

	// A picked image without alt text: the field is required and focused.
	useEffect( () => {
		if ( focusAlt.current && selected ) {
			focusAlt.current = false;
			window.requestAnimationFrame?.( () => altRef.current?.focus() );
		}
	}, [ selected ] );

	const changeTab = ( next ) => {
		setTab( next );
		try {
			window.localStorage?.setItem( tabKey( userId ), next );
		} catch {
			// Private mode: the tab just isn't remembered.
		}
	};

	const { error: altError } = altState( form.alt );
	let disabledReason;
	if ( ! selected ) {
		disabledReason = __( 'Choose an image first', 'editorialorbit' );
	} else if ( altError ) {
		disabledReason = __( 'Add alt text first', 'editorialorbit' );
	}

	const useImage = async () => {
		try {
			const data = await calls.set( task.id, {
				attachment_id: selected.image.id,
				alt: form.alt.trim(),
				caption: form.caption,
				source: selected.source,
				save_to_attachment: form.save,
			} );
			setFeatured( task.id, data );
			toast.show( {
				variant: 'success',
				message: __( 'Featured image set', 'editorialorbit' ),
			} );
		} catch ( error ) {
			throw new Error( featuredError( error ) );
		}
	};

	const editor = imageEditor();
	const onEdit =
		editor && selected && canUpload
			? () =>
					editor( {
						image: selected.image,
						task,
						onSaved: ( next ) => pick( next, 'edit' ),
					} )
			: undefined;

	const editOff =
		selected?.image?.edit?.editable === false
			? selected.image.edit.reason ||
			  __( 'This image can’t be edited here.', 'editorialorbit' )
			: '';

	// A tab's own button (Add to Library) runs without closing the dialog.
	const primaryAction = sourceAction
		? {
				label: sourceAction.label,
				disabledReason: sourceAction.disabledReason,
				onAction: async () => {
					await sourceAction.onAction();
					keepOpen.current = Boolean( sourceAction.keepOpen );
				},
		  }
		: {
				label: __( 'Use this image', 'editorialorbit' ),
				onAction: useImage,
				disabledReason,
		  };
	const openChange = ( next ) => {
		if ( ! next && keepOpen.current ) {
			keepOpen.current = false;
			return;
		}
		onOpenChange( next );
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ openChange }
			title={ __( 'Choose featured image', 'editorialorbit' ) }
			size="lg"
			className="eo-featured-dialog"
			primaryAction={ primaryAction }
		>
			{ current && (
				<p className="eo-featured-dialog__current">
					{ sprintf(
						/* translators: %s: file name of the current featured image. */
						__( 'Replaces %s.', 'editorialorbit' ),
						current.file ||
							__( 'the current image', 'editorialorbit' )
					) }
				</p>
			) }
			<Tabs selectedId={ tab } onSelect={ changeTab } variant="panel">
				<TabList
					aria-label={ __(
						'Where the image comes from',
						'editorialorbit'
					) }
				>
					<Tab id="library">
						{ __( 'Library', 'editorialorbit' ) }
					</Tab>
					{ canUpload && (
						<Tab id="upload">
							{ __( 'Upload from computer', 'editorialorbit' ) }
						</Tab>
					) }
					{ extras.map( ( source ) => (
						<Tab key={ source.key } id={ source.key }>
							{ source.icon && (
								<source.icon size={ 14 } aria-hidden="true" />
							) }
							{ source.label }
						</Tab>
					) ) }
				</TabList>
				<TabPanel tabId="library" className="eo-featured-dialog__panel">
					<LibraryTab
						media={ media }
						types={ types }
						selectedId={
							selected?.source === 'library'
								? selected.image.id
								: undefined
						}
						onPick={ ( image ) => pick( image, 'library' ) }
						onUpload={
							canUpload ? () => changeTab( 'upload' ) : undefined
						}
						adminBase={ adminBase }
					/>
				</TabPanel>
				{ canUpload && (
					<TabPanel
						tabId="upload"
						className="eo-featured-dialog__panel"
						keepMounted
					>
						<UploadTab
							upload={ upload }
							types={ types }
							maxSize={ maxSize }
						/>
					</TabPanel>
				) }
				{ extras.map( ( source ) => (
					<TabPanel
						key={ source.key }
						tabId={ source.key }
						className="eo-featured-dialog__panel"
					>
						<source.Component
							task={ task }
							boot={ boot }
							api={ api }
							setAction={ setSourceAction }
							active={ tab === source.key }
							onPick={ ( image, from ) =>
								pick( image, from || source.key )
							}
						/>
					</TabPanel>
				) ) }
			</Tabs>
			{ selected && (
				<SelectedPanel
					image={ selected.image }
					form={ form }
					onForm={ ( values ) =>
						setForm( ( previous ) => ( {
							...previous,
							...values,
						} ) )
					}
					altRef={ altRef }
					touched={ touched }
					onTouch={ () => setTouched( true ) }
					onEdit={ onEdit }
					editOff={ editOff }
				/>
			) }
			<ImageEditorHost api={ api } />
		</Dialog>
	);
}

export default FeaturedImageDialog;
