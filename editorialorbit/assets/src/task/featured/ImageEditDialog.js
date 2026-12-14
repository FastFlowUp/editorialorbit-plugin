/**
 * **Edit image** (SCR-WF-23, EO-WF-045, R66, R221): the image with a crop box (8 handles,
 * rule-of-thirds lines, the outside darkened) that drags, resizes and moves with the keys;
 * Aspect ratio (Free, 16:9, 1.91:1, 1:1, 4:5); Width × Height of the result with Lock ratio;
 * turn and flip; Reset; **Save as new version** (`POST /images/{id}/edit`), which makes a
 * new Library image and never changes the original. From Details the new version becomes the
 * featured image with Undo; from Choose featured image it replaces the selection. The maths
 * is in crop.js; slots for the M3 image sizes and focal point are in slots.js.
 */
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	FormField,
	IconButton,
	Input,
	SegmentedControl,
	Skeleton,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { featuredCalls, imageCalls } from './api';
import {
	clampBox,
	cropLabel,
	editBody,
	hasChanges,
	initialState,
	isSmall,
	keyCrop,
	mirror,
	previewTransform,
	ratioOf,
	ratioOptions,
	resizeBox,
	resultSize,
	setCrop,
	setPreset,
	setRatio,
	setSize,
	sizeError,
	spaceOf,
	turn,
} from './crop';
import {
	IconFlipHorizontal,
	IconFlipVertical,
	IconRotateLeft,
	IconRotateRight,
} from './icons';
import { featuredError } from './model';
import { cropExtras } from './slots';
import { setFeatured } from './store';
import './image-edit.scss';

/** The eight handles, clockwise from the top-left corner. */
const HANDLES = [ 'nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w' ];

/** The tallest the canvas gets, in screen pixels. */
const CANVAS_MAX = 460;

/**
 * What the dialog needs from either image shape.
 *
 * @param {Object} image FeaturedImage (`attachment_id`, `full_url`, `edit`) or Library image
 *                       (`id`, `url`, `edit?`).
 * @return {Object} `{id, file, url, featured, width, height, editable, reason}`.
 */
export function editSource( image ) {
	const featured = Boolean( image?.attachment_id );
	const edit = image?.edit || {};
	return {
		id: Number( featured ? image.attachment_id : image?.id ) || 0,
		file: String( image?.file || image?.title || '' ),
		url: String(
			image?.full_url ||
				image?.url ||
				image?.thumb_url ||
				image?.thumb ||
				''
		),
		featured,
		width: Number( edit.width ) || Number( image?.width ) || 1,
		height: Number( edit.height ) || Number( image?.height ) || 1,
		editable: edit.editable !== false,
		reason: edit.reason || '',
	};
}

/**
 * A Library image for the new version (Choose featured image's selection).
 *
 * @param {Object} created  `POST /images/{id}/edit` answer.
 * @param {Object} original The Library image it was made from.
 * @return {Object} Library image.
 */
export function versionImage( created, original ) {
	const url = String( created?.url || '' );
	const file = String( created?.file || url.split( '/' ).pop() || '' );
	return {
		id: Number( created?.attachment_id ) || 0,
		title: file,
		file,
		alt: String( original?.alt || '' ),
		caption: String( original?.caption || '' ),
		width: Number( created?.width ) || null,
		height: Number( created?.height ) || null,
		mime: String( created?.mime || original?.mime || '' ),
		bytes: 0,
		thumb: url,
		url,
		edit: {
			editable: true,
			reason: null,
			width: Number( created?.width ) || 0,
			height: Number( created?.height ) || 0,
		},
		edited_from: { attachment_id: original?.id, file: original?.file },
	};
}

/**
 * A plain sentence for a save error.
 *
 * @param {Object} error Rejection `{code, message}`.
 * @return {string} Sentence.
 */
export function editError( error ) {
	const server = typeof error?.message === 'string' ? error.message : '';
	switch ( error?.code ) {
		case 'eorb_resize_too_large':
		case 'eorb_crop_out_of_bounds':
		case 'eorb_image_not_editable':
			return (
				server ||
				__( 'This image can’t be edited here.', 'editorialorbit' )
			);
		case 'eorb_featured_alt_required':
		case 'eorb_detached':
			return featuredError( error );
		default:
			return __(
				'Couldn’t save the new version. Try again.',
				'editorialorbit'
			);
	}
}

/**
 * The source the original goes back with on Undo (`import` can't be sent).
 *
 * @param {string} source FeaturedImage source.
 * @return {string} Sendable source.
 */
const sendable = ( source ) =>
	[ 'library', 'upload', 'link', 'ai', 'edit' ].includes( source )
		? source
		: 'library';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange `( open ) => void`.
 * @param {Object}   props.image        FeaturedImage or Library image.
 * @param {Object}   props.task         Task (`id`).
 * @param {Function} props.api          Fetcher.
 * @param {Function} [props.onSaved]    `( image ) => void` with the new version.
 */
export function ImageEditDialog( {
	open,
	onOpenChange,
	image,
	task,
	api,
	onSaved,
} ) {
	const toast = useToast();
	const calls = useMemo( () => imageCalls( api ), [ api ] );
	const featured = useMemo( () => featuredCalls( api ), [ api ] );
	const source = useMemo( () => editSource( image ), [ image ] );
	const fresh = useCallback(
		() => initialState( source.width, source.height ),
		[ source.width, source.height ]
	);
	const [ state, setState ] = useState( fresh );
	const [ loaded, setLoaded ] = useState( false );
	const [ broken, setBroken ] = useState( false );
	const [ room, setRoom ] = useState( { width: 640, height: CANVAS_MAX } );
	const [ spoken, setSpoken ] = useState( '' );
	const stageRef = useRef( null );
	const drag = useRef( null );
	const observer = useRef( null );
	const id = useId();
	const { Sizes, Focal, centre: focalCentre } = cropExtras();

	useEffect( () => () => observer.current?.disconnect(), [] );

	// The canvas's room, kept up to date (the dialog goes full screen on phones).
	const canvasRef = useCallback( ( node ) => {
		observer.current?.disconnect();
		if ( ! node ) {
			return;
		}
		const measure = () => {
			const width = node.clientWidth || 640;
			const viewport = window.innerHeight || 800;
			setRoom( {
				width,
				height: Math.max(
					200,
					Math.min( CANVAS_MAX, Math.round( viewport * 0.5 ) )
				),
			} );
		};
		measure();
		if ( typeof window.ResizeObserver === 'function' ) {
			observer.current = new window.ResizeObserver( measure );
			observer.current.observe( node );
		}
	}, [] );

	const space = spaceOf( state );
	const stageWidth = Math.max(
		1,
		Math.min( room.width, ( room.height * space.width ) / space.height )
	);
	const shown = stageWidth / space.width; // Screen pixels per image pixel.
	const scale = 1 / shown;

	// Canvas changes don't fire input events: tell the dialog there are edits.
	const markDirty = () =>
		stageRef.current?.dispatchEvent(
			new window.Event( 'input', { bubbles: true } )
		);
	const change = ( next ) => {
		setState( next );
		markDirty();
	};

	const startDrag = ( event, handle ) => {
		if ( event.button !== undefined && event.button !== 0 ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		event.currentTarget.setPointerCapture?.( event.pointerId );
		drag.current = {
			handle,
			x: event.clientX,
			y: event.clientY,
			start: state.crop,
		};
	};
	const moveDrag = ( event ) => {
		const current = drag.current;
		if ( ! current ) {
			return;
		}
		const dx = ( event.clientX - current.x ) * scale;
		const dy = ( event.clientY - current.y ) * scale;
		const shift = event.shiftKey;
		setState( ( previous ) => {
			const area = spaceOf( previous );
			if ( current.handle === 'move' ) {
				return {
					...previous,
					crop: clampBox(
						{
							...current.start,
							x: current.start.x + dx,
							y: current.start.y + dy,
						},
						area
					),
				};
			}
			// Shift keeps the shape on Free.
			const ratio =
				ratioOf( previous.ratio ) ??
				( shift ? current.start.w / current.start.h : null );
			return setCrop(
				previous,
				resizeBox( current.start, current.handle, dx, dy, area, ratio )
			);
		} );
		markDirty();
	};
	const endDrag = () => {
		if ( drag.current ) {
			drag.current = null;
			setSpoken( cropLabel( state.crop ) );
		}
	};

	const onBoxKey = ( event ) => {
		const next = keyCrop( state, event, scale );
		if ( ! next ) {
			return;
		}
		event.preventDefault();
		change( next );
		setSpoken( cropLabel( next.crop ) );
	};

	const size = resultSize( state );
	const sizeProblem = sizeError( state );
	const changed = hasChanges( state );
	let disabledReason;
	if ( ! source.editable ) {
		disabledReason =
			source.reason ||
			__( 'This image can’t be edited here.', 'editorialorbit' );
	} else if ( ! loaded ) {
		disabledReason = __( 'The image is still loading', 'editorialorbit' );
	} else if ( ! changed ) {
		disabledReason = __( 'Change something first', 'editorialorbit' );
	} else if ( sizeProblem ) {
		disabledReason = sizeProblem;
	}

	const savedMessage = __(
		'Saved as a new version. The original is kept.',
		'editorialorbit'
	);

	const save = async () => {
		const body = editBody( state );
		if ( source.featured ) {
			body.task_id = task.id;
			body.set_featured = true;
		}
		let created;
		try {
			created = await calls.edit( source.id, body );
		} catch ( failure ) {
			throw new Error( editError( failure ) );
		}
		if ( ! source.featured ) {
			onSaved?.( versionImage( created, image ) );
			toast.show( { variant: 'success', message: savedMessage } );
			return;
		}
		const previous = image;
		onSaved?.( created?.featured_image || null );
		toast.show( {
			message: savedMessage,
			onUndo: async () => {
				try {
					const data = await featured.set( task.id, {
						attachment_id: previous.attachment_id,
						alt: previous.alt,
						caption: previous.caption || '',
						source: sendable( previous.source ),
					} );
					setFeatured( task.id, data );
					toast.show( {
						message: __( 'Original put back', 'editorialorbit' ),
					} );
				} catch ( failure ) {
					toast.show( {
						variant: 'error',
						message: featuredError( failure ),
					} );
				}
			},
		} );
	};

	const pct = ( value, total ) => `${ ( value / total ) * 100 }%`;
	const { crop } = state;
	const title = source.file
		? sprintf(
				/* translators: %s: file name of the image. */
				__( 'Edit image · %s', 'editorialorbit' ),
				source.file
		  )
		: __( 'Edit image', 'editorialorbit' );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ title }
			size="lg"
			className="eo-image-edit"
			footerStart={
				<Button
					variant="tertiary"
					disabled={ ! changed }
					onClick={ () => {
						setState( fresh() );
						setSpoken(
							__( 'Back to the original image', 'editorialorbit' )
						);
					} }
				>
					{ __( 'Reset', 'editorialorbit' ) }
				</Button>
			}
			primaryAction={ {
				label: __( 'Save as new version', 'editorialorbit' ),
				onAction: save,
				disabledReason,
			} }
		>
			<div className="eo-image-edit__layout">
				<div className="eo-image-edit__canvas" ref={ canvasRef }>
					{ ! source.editable && (
						<Banner kind="warning">{ disabledReason }</Banner>
					) }
					{ broken && (
						<Banner kind="error">
							{ __(
								'Couldn’t load the image. Close and try again.',
								'editorialorbit'
							) }
						</Banner>
					) }
					{ ! loaded && ! broken && (
						<Skeleton variant="block" height={ 240 } />
					) }
					{ source.editable && ! broken && (
						// Pointer moves bubble up from the captured box or handle.
						// eslint-disable-next-line jsx-a11y/no-static-element-interactions
						<div
							ref={ stageRef }
							className="eo-image-edit__stage"
							data-loaded={ loaded ? '' : undefined }
							style={ {
								width: `${ stageWidth }px`,
								height: `${
									( stageWidth * space.height ) / space.width
								}px`,
							} }
							onPointerMove={ moveDrag }
							onPointerUp={ endDrag }
							onPointerCancel={ endDrag }
						>
							<img
								className="eo-image-edit__image"
								src={ source.url }
								alt=""
								draggable={ false }
								onLoad={ () => setLoaded( true ) }
								onError={ () => setBroken( true ) }
								style={ {
									width: `${ state.source.width * shown }px`,
									height: `${
										state.source.height * shown
									}px`,
									transform: previewTransform( state ),
								} }
							/>
							{ Focal && (
								<Focal image={ image } state={ state } />
							) }
							{ /* The box is the keyboard control for the crop (SCR-WF-23). */ }
							{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex, jsx-a11y/no-noninteractive-element-interactions */ }
							<div
								className="eo-image-edit__box"
								role="group"
								tabIndex={ 0 }
								aria-label={ cropLabel( crop ) }
								aria-describedby={ `${ id }-keys` }
								style={ {
									left: pct( crop.x, space.width ),
									top: pct( crop.y, space.height ),
									width: pct( crop.w, space.width ),
									height: pct( crop.h, space.height ),
								} }
								onPointerDown={ ( event ) =>
									startDrag( event, 'move' )
								}
								onKeyDown={ onBoxKey }
							>
								<i className="eo-image-edit__third eo-image-edit__third--v1" />
								<i className="eo-image-edit__third eo-image-edit__third--v2" />
								<i className="eo-image-edit__third eo-image-edit__third--h1" />
								<i className="eo-image-edit__third eo-image-edit__third--h2" />
								{ HANDLES.map( ( handle ) => (
									// Handles are mouse-only; Alt+arrows resize from the keyboard.
									// eslint-disable-next-line jsx-a11y/no-static-element-interactions
									<span
										key={ handle }
										className="eo-image-edit__handle"
										data-handle={ handle }
										aria-hidden="true"
										onPointerDown={ ( event ) =>
											startDrag( event, handle )
										}
									/>
								) ) }
							</div>
						</div>
					) }
					<p id={ `${ id }-keys` } className="eo-image-edit__keys">
						{ __(
							'Drag the box or its handles. With the box focused, arrow keys move it (Shift for bigger steps) and Alt with arrow keys resizes it.',
							'editorialorbit'
						) }
					</p>
					<span className="eo-visually-hidden" aria-live="polite">
						{ spoken }
					</span>
				</div>

				<div className="eo-image-edit__controls">
					<div className="eo-image-edit__group">
						<span
							className="eo-image-edit__label"
							id={ `${ id }-ratio` }
						>
							{ __( 'Aspect ratio', 'editorialorbit' ) }
						</span>
						<SegmentedControl
							label={ __( 'Aspect ratio', 'editorialorbit' ) }
							size="sm"
							options={ ratioOptions() }
							value={ state.ratio }
							disabled={ ! source.editable }
							onChange={ ( key ) => {
								if ( ! focalCentre || key === 'free' ) {
									change( setRatio( state, key ) );
									return;
								}
								// With a focal point (EO-WF-046) ratios sit around it.
								focalCentre( image, state ).then( ( centre ) =>
									change( setRatio( state, key, centre ) )
								);
							} }
							className="eo-image-edit__ratios"
						/>
					</div>
					{ Sizes && (
						<Sizes
							image={ image }
							state={ state }
							onPick={ ( pick ) => {
								if ( pick.key ) {
									change( setPreset( state, pick ) );
									return;
								}
								const { ratio, width, height } = pick;
								const next = ratio
									? setRatio( state, ratio )
									: state;
								change(
									width && height
										? { ...next, size: { width, height } }
										: next
								);
							} }
						/>
					) }
					<div
						className="eo-image-edit__group"
						role="group"
						aria-labelledby={ `${ id }-size` }
					>
						<span
							className="eo-image-edit__label"
							id={ `${ id }-size` }
						>
							{ __( 'Size of the result', 'editorialorbit' ) }
						</span>
						<div className="eo-image-edit__size">
							<FormField
								label={ __( 'Width', 'editorialorbit' ) }
							>
								<Input
									type="number"
									size="sm"
									width="full"
									value={ String( size.width || '' ) }
									invalid={ Boolean( sizeProblem ) }
									disabled={ ! source.editable }
									onChange={ ( value ) =>
										change(
											setSize( state, 'width', value )
										)
									}
								/>
							</FormField>
							<span
								className="eo-image-edit__times"
								aria-hidden="true"
							>
								×
							</span>
							<FormField
								label={ __( 'Height', 'editorialorbit' ) }
							>
								<Input
									type="number"
									size="sm"
									width="full"
									value={ String( size.height || '' ) }
									invalid={ Boolean( sizeProblem ) }
									disabled={ ! source.editable }
									onChange={ ( value ) =>
										change(
											setSize( state, 'height', value )
										)
									}
								/>
							</FormField>
						</div>
						<Toggle
							size="sm"
							checked={ state.lock }
							disabled={ ! source.editable }
							label={ __( 'Lock ratio', 'editorialorbit' ) }
							onChange={ ( lock ) =>
								setState( ( previous ) => ( {
									...previous,
									lock,
								} ) )
							}
						/>
						<p className="eo-image-edit__crop-size">
							{ sprintf(
								/* translators: 1: width, 2: height, in pixels. */
								__(
									'Crop area %1$d × %2$d px',
									'editorialorbit'
								),
								crop.w,
								crop.h
							) }
						</p>
						{ sizeProblem && (
							<p className="eo-image-edit__error" role="alert">
								{ sizeProblem }
							</p>
						) }
						{ ! sizeProblem && isSmall( state ) && (
							<p className="eo-image-edit__small" role="status">
								{ __(
									'This image is small and may look blurry when shared.',
									'editorialorbit'
								) }
							</p>
						) }
					</div>
					<div
						className="eo-image-edit__group"
						role="group"
						aria-labelledby={ `${ id }-turn` }
					>
						<span
							className="eo-image-edit__label"
							id={ `${ id }-turn` }
						>
							{ __( 'Turn and flip', 'editorialorbit' ) }
						</span>
						<div className="eo-image-edit__turns">
							<IconButton
								icon={ IconRotateLeft }
								label={ __( 'Rotate left', 'editorialorbit' ) }
								variant="bordered"
								disabled={ ! source.editable }
								onClick={ () =>
									change( turn( state, 'left' ) )
								}
							/>
							<IconButton
								icon={ IconRotateRight }
								label={ __( 'Rotate right', 'editorialorbit' ) }
								variant="bordered"
								disabled={ ! source.editable }
								onClick={ () =>
									change( turn( state, 'right' ) )
								}
							/>
							<IconButton
								icon={ IconFlipHorizontal }
								label={ __(
									'Flip horizontally',
									'editorialorbit'
								) }
								variant="bordered"
								pressed={ state.flip.h }
								disabled={ ! source.editable }
								onClick={ () => change( mirror( state, 'h' ) ) }
							/>
							<IconButton
								icon={ IconFlipVertical }
								label={ __(
									'Flip vertically',
									'editorialorbit'
								) }
								variant="bordered"
								pressed={ state.flip.v }
								disabled={ ! source.editable }
								onClick={ () => change( mirror( state, 'v' ) ) }
							/>
						</div>
					</div>
					<p className="eo-image-edit__note">
						{ source.featured
							? __(
									'The original is always kept. Saving makes a new image in the Library and uses it here.',
									'editorialorbit'
							  )
							: __(
									'The original is always kept. Saving makes a new image in the Library and selects it.',
									'editorialorbit'
							  ) }
					</p>
				</div>
			</div>
		</Dialog>
	);
}

export default ImageEditDialog;
