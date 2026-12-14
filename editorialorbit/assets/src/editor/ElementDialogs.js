/**
 * The editor's element dialogs (M9-T02, EO-WF-047, EO-WF-048; SCR-WF-05 "Add a block"), a lazy
 * chunk of the editor (`editor-elements`):
 *
 * - **Add a block** (toolbar "+" or "/" on an empty line): a search over Gallery, Pull quote,
 *   Video, "Type a shortcode" and every shortcode the theme and plugins register, grouped by
 *   where they come from. Arrow keys move, Enter chooses.
 * - **Shortcode**: its attributes as a form (name and value rows, content between the tags) or
 *   as text, with a server preview.
 * - **Gallery**: images from the Library (alt text, caption, order), columns, "Link to", caption.
 * - **Video**: replace, caption and playback settings.
 * - **Block**: a theme or plugin block's simple attributes and its preview.
 *
 * Previews come from `POST /tasks/{id}/content/render` and show in an iframe with
 * `sandbox=""` (no scripts, no same origin, no forms) and a strict Content-Security-Policy, so
 * nothing in them runs in wp-admin (R898).
 */
import {
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Dialog,
	FormField,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconClose,
	IconCode,
	IconImage,
	IconPlus,
	IconQuote,
	IconTile,
	IconVideo,
	Input,
	SegmentedControl,
	Select,
	Spinner,
	Textarea,
	Toggle,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { insertBlock } from './extensions';
import {
	blockParts,
	buildShortcode,
	describeElement,
	humanize,
	insertPullquote,
	isSimpleAttrs,
	parseShortcode,
	shortcodeProblem,
	sourceText,
	withBlockAttrs,
} from './elements';
import { chooseImages, chooseVideo } from './media';

// Add a block.

/**
 * The choices of "Add a block", grouped and filtered by a search.
 *
 * @param {Object}  options
 * @param {Array}   options.shortcodes Offered shortcodes `[{tag, label, source}]`.
 * @param {string}  options.query      Search.
 * @param {boolean} options.canMedia   The Media Library is available.
 * @return {{key: string, label: string, items: Object[]}[]} Groups with their choices.
 */
export function insertChoices( {
	shortcodes = [],
	query = '',
	canMedia = true,
} ) {
	const words = String( query || '' )
		.toLowerCase()
		.split( /\s+/ )
		.filter( Boolean );
	const matches = ( ...texts ) => {
		const hay = texts.join( ' ' ).toLowerCase();
		return words.every( ( word ) => hay.includes( word ) );
	};

	const blocks = [
		canMedia && {
			id: 'gallery',
			kind: 'gallery',
			label: __( 'Gallery', 'editorialorbit' ),
			meta: __( 'Several images from the Library', 'editorialorbit' ),
		},
		{
			id: 'pullquote',
			kind: 'pullquote',
			label: __( 'Pull quote', 'editorialorbit' ),
			meta: __( 'A quote set large, with who said it', 'editorialorbit' ),
		},
		canMedia && {
			id: 'video',
			kind: 'video',
			label: __( 'Video', 'editorialorbit' ),
			meta: __( 'A video from the Library', 'editorialorbit' ),
		},
		{
			id: 'shortcode',
			kind: 'shortcode',
			tag: '',
			label: __( 'Type a shortcode', 'editorialorbit' ),
			meta: __( 'Any shortcode, written by hand', 'editorialorbit' ),
		},
	]
		.filter( Boolean )
		.filter( ( item ) =>
			matches( item.label, item.meta, 'block shortcode' )
		);

	const groups = [];
	if ( blocks.length ) {
		groups.push( {
			key: 'blocks',
			label: __( 'Blocks', 'editorialorbit' ),
			items: blocks,
		} );
	}

	const bySource = new Map();
	shortcodes.forEach( ( shortcode ) => {
		const source = shortcode.source || {
			type: 'other',
			slug: '',
			name: '',
		};
		if ( ! matches( shortcode.label, shortcode.tag, source.name ) ) {
			return;
		}
		const key = `${ source.type }:${ source.slug }`;
		if ( ! bySource.has( key ) ) {
			let label =
				source.name || __( 'Other shortcodes', 'editorialorbit' );
			if ( source.type === 'theme' ) {
				label = sprintf(
					/* translators: %s: theme name. */
					__( 'Your theme · %s', 'editorialorbit' ),
					source.name
				);
			} else if ( source.type === 'wordpress' ) {
				label = __( 'WordPress', 'editorialorbit' );
			}
			bySource.set( key, { key, label, items: [] } );
		}
		bySource.get( key ).items.push( {
			id: `sc-${ shortcode.tag }`,
			kind: 'shortcode',
			tag: shortcode.tag,
			label: shortcode.label || humanize( shortcode.tag ),
			meta: `[${ shortcode.tag }]`,
		} );
	} );

	return [ ...groups, ...bySource.values() ];
}

// Each choice's tile (R869 IconTile, identity only): blocks by kind, shortcodes alike.
const CHOICE_TILES = {
	gallery: [ IconImage, 'sky' ],
	pullquote: [ IconQuote, 'lilac' ],
	video: [ IconVideo, 'pink' ],
	shortcode: [ IconCode, 'teal' ],
};

function InsertDialog( { open, onClose, onChoose, bridge, canMedia, status } ) {
	const [ query, setQuery ] = useState( '' );
	const [ active, setActive ] = useState( 0 );
	const inputRef = useRef( null );
	const listId = useId();
	useEffect( () => {
		if ( open ) {
			setQuery( '' );
			setActive( 0 );
		}
	}, [ open ] );

	const groups = useMemo(
		() =>
			insertChoices( {
				shortcodes: [ ...bridge.shortcodes.values() ],
				query,
				canMedia,
			} ),
		// The bridge's list changes when the catalog arrives (status).
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ query, canMedia, status, bridge ]
	);
	const flat = groups.flatMap( ( group ) => group.items );
	const current = flat[ Math.min( active, flat.length - 1 ) ];
	const optionId = ( item ) => `${ listId }-${ item.id }`;

	const onKeyDown = ( event ) => {
		if ( ! flat.length ) {
			return;
		}
		const moves = {
			ArrowDown: ( index ) => ( index + 1 ) % flat.length,
			ArrowUp: ( index ) => ( index - 1 + flat.length ) % flat.length,
			Home: () => 0,
			End: () => flat.length - 1,
		};
		if ( moves[ event.key ] ) {
			event.preventDefault();
			setActive( ( index ) =>
				moves[ event.key ]( Math.min( index, flat.length - 1 ) )
			);
			return;
		}
		if ( event.key === 'Enter' && current ) {
			event.preventDefault();
			onChoose( current );
		}
	};

	useEffect( () => {
		if ( current ) {
			inputRef.current?.ownerDocument
				.getElementById( optionId( current ) )
				?.scrollIntoView?.( { block: 'nearest' } );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ current?.id ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="md"
			title={ __( 'Add a block', 'editorialorbit' ) }
			description={ __(
				'Galleries, pull quotes, videos and the shortcodes your theme and plugins provide.',
				'editorialorbit'
			) }
			initialFocus={ inputRef }
			className="eo-insert"
		>
			<Input
				ref={ inputRef }
				value={ query }
				onChange={ ( next ) => {
					setQuery( next );
					setActive( 0 );
				} }
				onKeyDown={ onKeyDown }
				placeholder={ __(
					'Search, e.g. form or slider',
					'editorialorbit'
				) }
				aria-label={ __(
					'Search blocks and shortcodes',
					'editorialorbit'
				) }
				role="combobox"
				aria-expanded="true"
				aria-autocomplete="list"
				aria-controls={ listId }
				aria-activedescendant={
					current ? optionId( current ) : undefined
				}
				width="full"
			/>
			<div
				className="eo-insert__list"
				role="listbox"
				id={ listId }
				aria-label={ __( 'Blocks and shortcodes', 'editorialorbit' ) }
			>
				{ groups.map( ( group ) => (
					<div
						key={ group.key }
						role="group"
						aria-labelledby={ `${ listId }-g-${ group.key }` }
						className="eo-insert__group"
					>
						<div
							className="eo-insert__group-label"
							id={ `${ listId }-g-${ group.key }` }
						>
							{ group.label }
						</div>
						{ group.items.map( ( item ) => (
							// Keyboard use goes through the search box (aria-activedescendant).
							// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/interactive-supports-focus
							<div
								key={ item.id }
								id={ optionId( item ) }
								role="option"
								aria-selected={ current?.id === item.id }
								className="eo-insert__option"
								onMouseDown={ ( event ) =>
									event.preventDefault()
								}
								onMouseMove={ () =>
									setActive( flat.indexOf( item ) )
								}
								onClick={ () => onChoose( item ) }
							>
								<IconTile
									icon={ CHOICE_TILES[ item.kind ][ 0 ] }
									tint={ CHOICE_TILES[ item.kind ][ 1 ] }
									size="md"
								/>
								<span className="eo-insert__label">
									{ item.label }
								</span>
								<span
									className={
										item.tag
											? 'eo-insert__meta eo-insert__meta--code'
											: 'eo-insert__meta'
									}
								>
									{ item.meta }
								</span>
							</div>
						) ) }
					</div>
				) ) }
			</div>
			{ status === 'loading' && (
				<div className="eo-insert__note">
					<Spinner
						size="sm"
						label={ __( 'Loading shortcodes', 'editorialorbit' ) }
						visibleLabel
					/>
				</div>
			) }
			{ status === 'error' && (
				<p className="eo-insert__note" role="status">
					{ __(
						'The shortcode list couldn’t load. You can still type a shortcode.',
						'editorialorbit'
					) }
				</p>
			) }
			{ status === 'ready' && ! flat.length && (
				<p className="eo-insert__note" role="status">
					{ __(
						'Nothing matches. Choose “Type a shortcode” to write one by hand.',
						'editorialorbit'
					) }
				</p>
			) }
		</Dialog>
	);
}

// Preview.

/**
 * Text for an HTML attribute.
 *
 * @param {string} value Value.
 * @return {string} Escaped.
 */
function attr( value ) {
	return String( value ?? '' )
		.replace( /&/g, '&amp;' )
		.replace( /"/g, '&quot;' )
		.replace( /</g, '&lt;' );
}

/**
 * The preview iframe's document: the rendered HTML with the site's stylesheets, under a
 * Content-Security-Policy that allows no scripts, frames, forms or connections.
 *
 * @param {Object}   data        From the render route.
 * @param {string}   data.html   Rendered HTML.
 * @param {string[]} data.styles Stylesheet URLs.
 * @param {string}   data.css    Global styles CSS.
 * @return {string} HTML document.
 */
export function previewDocument( { html = '', styles = [], css = '' } = {} ) {
	const links = ( Array.isArray( styles ) ? styles : [] )
		.filter( ( url ) => /^https?:\/\//i.test( String( url ) ) )
		.map( ( url ) => `<link rel="stylesheet" href="${ attr( url ) }">` )
		.join( '' );
	const policy =
		"default-src 'none'; img-src https: http: data:; media-src https: http:; style-src https: http: 'unsafe-inline'; font-src https: http: data:";
	return `<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${ policy }"><base target="_blank">${ links }<style>${ String(
		css || ''
	).replace(
		/<\/style/gi,
		'<\\/style'
	) }</style><style>body{margin:16px;background:#fff}</style></head><body>${ String(
		html || ''
	) }</body></html>`;
}

function PreviewFrame( { markup, render, title } ) {
	const [ state, setState ] = useState( { status: 'idle' } );
	useEffect( () => setState( { status: 'idle' } ), [ markup ] );
	if ( ! render ) {
		return null;
	}
	const load = () => {
		setState( { status: 'loading' } );
		render( markup ).then(
			( data ) =>
				setState( { status: 'ready', doc: previewDocument( data ) } ),
			( error ) =>
				setState( { status: 'error', message: errorMessage( error ) } )
		);
	};
	return (
		<div className="eo-preview" aria-live="polite">
			<div className="eo-preview__bar">
				<span className="eo-preview__label">
					{ __( 'Preview', 'editorialorbit' ) }
				</span>
				<Button
					size="sm"
					variant="secondary"
					onClick={ load }
					disabled={ ! markup || state.status === 'loading' }
				>
					{ state.status === 'ready'
						? __( 'Refresh preview', 'editorialorbit' )
						: __( 'Show preview', 'editorialorbit' ) }
				</Button>
			</div>
			{ state.status === 'loading' && (
				<Spinner
					size="sm"
					label={ __( 'Rendering the preview', 'editorialorbit' ) }
					visibleLabel
				/>
			) }
			{ state.status === 'error' && (
				<p className="eo-preview__error" role="alert">
					{ state.message }
				</p>
			) }
			{ state.status === 'ready' && (
				<iframe
					className="eo-preview__frame"
					title={ title }
					sandbox=""
					srcDoc={ state.doc }
				/>
			) }
			{ state.status === 'idle' && (
				<p className="eo-preview__hint">
					{ __(
						'Shows it the way your site draws it. Scripts don’t run in the preview, so sliders stay still.',
						'editorialorbit'
					) }
				</p>
			) }
		</div>
	);
}

// Shortcode.

function ShortcodeDialog( {
	open,
	initialText,
	isNew,
	onSave,
	onRemove,
	onClose,
	render,
	bridge,
} ) {
	const [ view, setView ] = useState( 'form' );
	const [ text, setText ] = useState( '' );
	const [ parts, setParts ] = useState( null );
	useEffect( () => {
		if ( ! open ) {
			return;
		}
		const parsed = parseShortcode( initialText );
		setText( initialText || '' );
		setParts(
			parsed || { tag: '', attrs: [], content: null, selfClosing: false }
		);
		setView( parsed || ! initialText ? 'form' : 'text' );
	}, [ open, initialText ] );

	const current = view === 'form' && parts ? buildShortcode( parts ) : text;
	const problem =
		view === 'form' && parts && ! parts.tag
			? __( 'Give the shortcode’s name.', 'editorialorbit' )
			: shortcodeProblem( current );
	const known = parts?.tag ? bridge.shortcodes.get( parts.tag ) : null;
	const setAttr = ( index, change ) =>
		setParts( ( previous ) => ( {
			...previous,
			attrs: previous.attrs.map( ( item, at ) =>
				at === index ? { ...item, ...change } : item
			),
		} ) );

	const switchView = ( next ) => {
		if ( next === 'text' ) {
			setText( current );
			setView( 'text' );
			return;
		}
		const parsed = parseShortcode( text );
		if ( parsed ) {
			setParts( parsed );
			setView( 'form' );
		}
	};

	let title = __( 'Shortcode', 'editorialorbit' );
	if ( known ) {
		title = known.label;
	} else if ( parts?.tag ) {
		title = humanize( parts.tag );
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="lg"
			title={ title }
			description={
				known
					? sprintf(
							/* translators: %s: "from Contact Form 7". */
							__( 'Shortcode %s.', 'editorialorbit' ),
							sourceText( known.source )
					  )
					: __(
							'Your site runs it when the post is shown.',
							'editorialorbit'
					  )
			}
			primaryAction={ {
				label: isNew
					? __( 'Insert shortcode', 'editorialorbit' )
					: __( 'Save shortcode', 'editorialorbit' ),
				disabledReason: problem || undefined,
				onAction: () => onSave( current.trim() ),
			} }
			footerStart={
				onRemove ? (
					<Button variant="danger-secondary" onClick={ onRemove }>
						{ __( 'Remove shortcode', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
			className="eo-element-dialog"
		>
			<SegmentedControl
				label={ __( 'Edit as', 'editorialorbit' ) }
				size="sm"
				value={ view }
				onChange={ switchView }
				options={ [
					{
						value: 'form',
						label: __( 'Fields', 'editorialorbit' ),
						disabled: view === 'text' && ! parseShortcode( text ),
					},
					{ value: 'text', label: __( 'Text', 'editorialorbit' ) },
				] }
			/>
			{ view === 'text' && (
				<FormField
					label={ __( 'Shortcode', 'editorialorbit' ) }
					error={ text && problem ? problem : undefined }
				>
					<Textarea
						variant="mono"
						rows={ 4 }
						value={ text }
						onChange={ ( next ) => setText( next ) }
					/>
				</FormField>
			) }
			{ view === 'form' && parts && (
				<div className="eo-sc-form">
					<FormField
						label={ __( 'Name', 'editorialorbit' ) }
						required
					>
						<Input
							value={ parts.tag }
							onChange={ ( next ) =>
								setParts( ( previous ) => ( {
									...previous,
									tag: next.replace( /[\s[\]/<>&="']/g, '' ),
								} ) )
							}
							placeholder="contact-form"
						/>
					</FormField>
					<fieldset className="eo-sc-form__attrs">
						<legend>
							{ __( 'Attributes', 'editorialorbit' ) }
						</legend>
						{ ! parts.attrs.length && (
							<p className="eo-sc-form__empty">
								{ __( 'No attributes yet.', 'editorialorbit' ) }
							</p>
						) }
						{ parts.attrs.map( ( item, index ) => (
							<div className="eo-sc-form__row" key={ index }>
								<Input
									value={ item.name }
									onChange={ ( next ) =>
										setAttr( index, {
											name: next.replace( /[^\w-]/g, '' ),
										} )
									}
									placeholder={ __(
										'name',
										'editorialorbit'
									) }
									aria-label={ sprintf(
										/* translators: %d: attribute number. */
										__(
											'Name of attribute %d',
											'editorialorbit'
										),
										index + 1
									) }
								/>
								<Input
									value={ item.value }
									onChange={ ( next ) =>
										setAttr( index, { value: next } )
									}
									placeholder={ __(
										'value',
										'editorialorbit'
									) }
									aria-label={ sprintf(
										/* translators: %s: attribute name. */
										__( 'Value of %s', 'editorialorbit' ),
										item.name || String( index + 1 )
									) }
									width="full"
								/>
								<IconButton
									icon={ IconClose }
									label={ sprintf(
										/* translators: %s: attribute name. */
										__( 'Remove %s', 'editorialorbit' ),
										item.name ||
											__(
												'this attribute',
												'editorialorbit'
											)
									) }
									onClick={ () =>
										setParts( ( previous ) => ( {
											...previous,
											attrs: previous.attrs.filter(
												( _, at ) => at !== index
											),
										} ) )
									}
								/>
							</div>
						) ) }
						<Button
							size="sm"
							variant="tertiary"
							icon={ IconPlus }
							className="eo-sc-form__add"
							onClick={ () =>
								setParts( ( previous ) => ( {
									...previous,
									attrs: [
										...previous.attrs,
										{ name: '', value: '' },
									],
								} ) )
							}
						>
							{ __( 'Add attribute', 'editorialorbit' ) }
						</Button>
					</fieldset>
					{ parts.content === null ? (
						<Button
							size="sm"
							variant="tertiary"
							onClick={ () =>
								setParts( ( previous ) => ( {
									...previous,
									content: '',
									selfClosing: false,
								} ) )
							}
						>
							{ __(
								'Add content between the tags',
								'editorialorbit'
							) }
						</Button>
					) : (
						<FormField
							label={ sprintf(
								/* translators: 1: opening tag, 2: closing tag. */
								__(
									'Content between %1$s and %2$s',
									'editorialorbit'
								),
								`[${ parts.tag || '…' }]`,
								`[/${ parts.tag || '…' }]`
							) }
						>
							<Textarea
								rows={ 4 }
								value={ parts.content }
								onChange={ ( next ) =>
									setParts( ( previous ) => ( {
										...previous,
										content: next,
									} ) )
								}
							/>
						</FormField>
					) }
					<p className="eo-sc-form__result">
						<code className="eo-sc-form__code">{ current }</code>
					</p>
				</div>
			) }
			<PreviewFrame
				markup={ problem ? '' : current.trim() }
				render={ render }
				title={ sprintf(
					/* translators: %s: shortcode name. */
					__( 'Preview of %s', 'editorialorbit' ),
					title
				) }
			/>
		</Dialog>
	);
}

// Gallery.

function GalleryDialog( { open, attrs, isNew, onSave, onRemove, onClose } ) {
	const [ value, setValue ] = useState( null );
	useEffect( () => {
		if ( open ) {
			setValue( {
				images: Array.isArray( attrs?.images ) ? attrs.images : [],
				columns: attrs?.columns ?? null,
				linkTo: attrs?.linkTo || 'none',
				caption: attrs?.caption || '',
				imageCrop: attrs?.imageCrop ?? null,
			} );
		}
	}, [ open, attrs ] );
	if ( ! value ) {
		return null;
	}
	const setImage = ( index, change ) =>
		setValue( ( previous ) => ( {
			...previous,
			images: previous.images.map( ( image, at ) =>
				at === index ? { ...image, ...change } : image
			),
		} ) );
	const move = ( index, by ) =>
		setValue( ( previous ) => {
			const images = [ ...previous.images ];
			const [ image ] = images.splice( index, 1 );
			images.splice( index + by, 0, image );
			return { ...previous, images };
		} );

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="lg"
			title={ __( 'Gallery', 'editorialorbit' ) }
			primaryAction={ {
				label: isNew
					? __( 'Insert gallery', 'editorialorbit' )
					: __( 'Save gallery', 'editorialorbit' ),
				disabledReason: value.images.length
					? undefined
					: __( 'Add at least one image.', 'editorialorbit' ),
				onAction: () =>
					onSave( {
						images: value.images,
						columns: value.columns,
						linkTo: value.linkTo,
						caption: value.caption.trim() || null,
						imageCrop: value.imageCrop === false ? false : null,
					} ),
			} }
			footerStart={
				onRemove ? (
					<Button variant="danger-secondary" onClick={ onRemove }>
						{ __( 'Remove gallery', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
			className="eo-element-dialog"
		>
			<p className="eo-element-dialog__note">
				{ __(
					'Describe each image for people who can’t see it, then add a caption if you like.',
					'editorialorbit'
				) }
			</p>
			<ol
				className="eo-gallery-edit"
				aria-label={ __( 'Images', 'editorialorbit' ) }
			>
				{ value.images.map( ( image, index ) => (
					<li
						className="eo-gallery-edit__image"
						key={ `${ image.id || image.src }-${ index }` }
					>
						{ /^https?:\/\//i.test( String( image.src || '' ) ) && (
							<img
								className="eo-gallery-edit__thumb"
								src={ image.src }
								alt=""
							/>
						) }
						<div className="eo-gallery-edit__fields">
							<Input
								size="sm"
								value={ image.alt || '' }
								onChange={ ( next ) =>
									setImage( index, { alt: next } )
								}
								aria-label={ sprintf(
									/* translators: %d: image number. */
									__(
										'Alt text of image %d',
										'editorialorbit'
									),
									index + 1
								) }
								placeholder={ __(
									'Alt text',
									'editorialorbit'
								) }
								width="full"
							/>
							<Input
								size="sm"
								value={ image.caption || '' }
								onChange={ ( next ) =>
									setImage( index, {
										caption: next || undefined,
									} )
								}
								aria-label={ sprintf(
									/* translators: %d: image number. */
									__(
										'Caption of image %d',
										'editorialorbit'
									),
									index + 1
								) }
								placeholder={ __(
									'Caption (optional)',
									'editorialorbit'
								) }
								width="full"
							/>
						</div>
						<div className="eo-gallery-edit__actions">
							<IconButton
								icon={ IconChevronUp }
								size="sm"
								label={ sprintf(
									/* translators: %d: image number. */
									__( 'Move image %d up', 'editorialorbit' ),
									index + 1
								) }
								disabled={ index === 0 }
								onClick={ () => move( index, -1 ) }
							/>
							<IconButton
								icon={ IconChevronDown }
								size="sm"
								label={ sprintf(
									/* translators: %d: image number. */
									__(
										'Move image %d down',
										'editorialorbit'
									),
									index + 1
								) }
								disabled={ index === value.images.length - 1 }
								onClick={ () => move( index, 1 ) }
							/>
							<IconButton
								icon={ IconClose }
								size="sm"
								label={ sprintf(
									/* translators: %d: image number. */
									__( 'Remove image %d', 'editorialorbit' ),
									index + 1
								) }
								onClick={ () =>
									setValue( ( previous ) => ( {
										...previous,
										images: previous.images.filter(
											( _, at ) => at !== index
										),
									} ) )
								}
							/>
						</div>
					</li>
				) ) }
			</ol>
			<Button
				size="sm"
				variant="secondary"
				icon={ IconPlus }
				className="eo-gallery-edit__add"
				onClick={ () =>
					chooseImages( ( images ) =>
						setValue( ( previous ) => ( {
							...previous,
							images: [ ...previous.images, ...images ],
						} ) )
					)
				}
			>
				{ __( 'Add images', 'editorialorbit' ) }
			</Button>
			<div className="eo-element-dialog__grid">
				<FormField label={ __( 'Columns', 'editorialorbit' ) }>
					<Select
						value={
							value.columns ? String( value.columns ) : 'auto'
						}
						onChange={ ( next ) =>
							setValue( ( previous ) => ( {
								...previous,
								columns:
									next === 'auto' ? null : Number( next ),
							} ) )
						}
						options={ [
							{
								value: 'auto',
								label: __( 'Automatic', 'editorialorbit' ),
							},
							...[ 1, 2, 3, 4, 5, 6, 7, 8 ].map( ( count ) => ( {
								value: String( count ),
								label: String( count ),
							} ) ),
						] }
					/>
				</FormField>
				<FormField
					label={ __( 'Link each image to', 'editorialorbit' ) }
				>
					<Select
						value={ value.linkTo }
						onChange={ ( next ) =>
							setValue( ( previous ) => ( {
								...previous,
								linkTo: next,
							} ) )
						}
						options={ [
							{
								value: 'none',
								label: __( 'Nothing', 'editorialorbit' ),
							},
							{
								value: 'media',
								label: __( 'The image file', 'editorialorbit' ),
							},
							{
								value: 'attachment',
								label: __(
									'The attachment page',
									'editorialorbit'
								),
							},
						] }
					/>
				</FormField>
			</div>
			<FormField
				label={ __( 'Gallery caption', 'editorialorbit' ) }
				optional
			>
				<Input
					value={ value.caption }
					onChange={ ( next ) =>
						setValue( ( previous ) => ( {
							...previous,
							caption: next,
						} ) )
					}
					width="full"
				/>
			</FormField>
			<Toggle
				label={ __( 'Crop images to fit the grid', 'editorialorbit' ) }
				checked={ value.imageCrop !== false }
				onChange={ ( checked ) =>
					setValue( ( previous ) => ( {
						...previous,
						imageCrop: checked ? null : false,
					} ) )
				}
			/>
		</Dialog>
	);
}

// Video.

function VideoDialog( { open, attrs, onSave, onRemove, onClose } ) {
	const [ value, setValue ] = useState( null );
	useEffect( () => {
		if ( open ) {
			setValue( { ...attrs } );
		}
	}, [ open, attrs ] );
	if ( ! value ) {
		return null;
	}
	const flag = ( key, label, on ) => (
		<Toggle
			label={ label }
			checked={ on }
			onChange={ ( checked ) =>
				setValue( ( previous ) => ( {
					...previous,
					[ key ]: checked,
				} ) )
			}
		/>
	);
	const safe = /^https?:\/\//i.test( String( value.src || '' ) );
	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="md"
			title={ __( 'Video', 'editorialorbit' ) }
			primaryAction={ {
				label: __( 'Save video', 'editorialorbit' ),
				disabledReason: safe
					? undefined
					: __( 'Choose a video.', 'editorialorbit' ),
				onAction: () =>
					onSave( {
						src: value.src,
						id: value.id ?? null,
						caption: String( value.caption || '' ).trim() || null,
						autoplay: value.autoplay ? true : null,
						loop: value.loop ? true : null,
						muted: value.muted ? true : null,
						playsInline: value.playsInline ? true : null,
						controls: value.controls === false ? false : null,
					} ),
			} }
			footerStart={
				onRemove ? (
					<Button variant="danger-secondary" onClick={ onRemove }>
						{ __( 'Remove video', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
			className="eo-element-dialog"
		>
			{ safe && (
				// eslint-disable-next-line jsx-a11y/media-has-caption -- the post's own video, shown to check it.
				<video
					className="eo-element-dialog__video"
					src={ value.src }
					poster={
						/^https?:\/\//i.test( String( value.poster || '' ) )
							? value.poster
							: undefined
					}
					controls
					preload="metadata"
				/>
			) }
			<Button
				size="sm"
				variant="secondary"
				onClick={ () =>
					chooseVideo( ( chosen ) =>
						setValue( ( previous ) => ( {
							...previous,
							...chosen,
						} ) )
					)
				}
			>
				{ __( 'Replace video', 'editorialorbit' ) }
			</Button>
			<FormField label={ __( 'Caption', 'editorialorbit' ) } optional>
				<Input
					value={ value.caption || '' }
					onChange={ ( next ) =>
						setValue( ( previous ) => ( {
							...previous,
							caption: next,
						} ) )
					}
					width="full"
				/>
			</FormField>
			<div className="eo-element-dialog__toggles">
				{ flag(
					'autoplay',
					__( 'Play on its own', 'editorialorbit' ),
					value.autoplay === true
				) }
				{ flag(
					'loop',
					__( 'Loop', 'editorialorbit' ),
					value.loop === true
				) }
				{ flag(
					'muted',
					__( 'Start muted', 'editorialorbit' ),
					value.muted === true
				) }
				{ flag(
					'playsInline',
					__( 'Play in the page on phones', 'editorialorbit' ),
					value.playsInline === true
				) }
				{ flag(
					'controls',
					__( 'Show play controls', 'editorialorbit' ),
					value.controls !== false
				) }
			</div>
		</Dialog>
	);
}

// Other blocks.

/**
 * A block attribute's new value from its input: numbers stay numbers (the old value when the
 * input isn't one).
 *
 * @param {any}    original The attribute's value as it came.
 * @param {string} next     What was typed.
 * @return {any} Value.
 */
export function attrValue( original, next ) {
	if ( typeof original !== 'number' ) {
		return next;
	}
	return next !== '' && Number.isFinite( Number( next ) )
		? Number( next )
		: original;
}

function BlockDialog( {
	open,
	attrs,
	onSave,
	onRemove,
	onClose,
	render,
	bridge,
} ) {
	const parts = useMemo( () => blockParts( attrs?.raw ), [ attrs ] );
	const [ values, setValues ] = useState( {} );
	useEffect( () => {
		if ( open ) {
			setValues( { ...( parts?.attrs || {} ) } );
		}
	}, [ open, parts ] );
	const name = String( attrs?.name || parts?.name || '' );
	const known = bridge.blocks.get( name );
	const { title, meta } = describeElement(
		{ type: 'wpBlock', attrs: attrs || {} },
		bridge
	);
	const simple = isSimpleAttrs( parts?.attrs );
	const keys = Object.keys( parts?.attrs || {} );
	const raw = simple
		? withBlockAttrs( attrs?.raw, values )
		: String( attrs?.raw || '' );
	const changed = raw !== attrs?.raw;

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="lg"
			title={ title }
			description={ meta }
			primaryAction={
				simple && keys.length
					? {
							label: __( 'Save block', 'editorialorbit' ),
							disabledReason: changed
								? undefined
								: __(
										'Nothing has changed yet.',
										'editorialorbit'
								  ),
							onAction: () => onSave( raw ),
					  }
					: undefined
			}
			cancelLabel={
				simple && keys.length
					? undefined
					: __( 'Close', 'editorialorbit' )
			}
			footerStart={
				onRemove ? (
					<Button variant="danger-secondary" onClick={ onRemove }>
						{ __( 'Remove block', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
			className="eo-element-dialog"
		>
			<p className="eo-element-dialog__note">
				{ known?.dynamic
					? __(
							'Your site builds this block when the post is shown. It is kept exactly as it is.',
							'editorialorbit'
					  )
					: __(
							'This block is kept exactly as it is. Its look is set by the theme or plugin that made it.',
							'editorialorbit'
					  ) }
			</p>
			{ simple && keys.length > 0 && (
				<fieldset className="eo-element-dialog__attrs">
					<legend>{ __( 'Settings', 'editorialorbit' ) }</legend>
					{ keys.map( ( key ) => {
						const original = parts.attrs[ key ];
						const label = humanize(
							key.replace( /([a-z])([A-Z])/g, '$1 $2' )
						);
						if ( typeof original === 'boolean' ) {
							return (
								<Toggle
									key={ key }
									label={ label }
									checked={ values[ key ] === true }
									onChange={ ( checked ) =>
										setValues( ( previous ) => ( {
											...previous,
											[ key ]: checked,
										} ) )
									}
								/>
							);
						}
						return (
							<FormField key={ key } label={ label }>
								<Input
									type={
										typeof original === 'number'
											? 'number'
											: 'text'
									}
									value={
										values[ key ] === null ||
										values[ key ] === undefined
											? ''
											: String( values[ key ] )
									}
									onChange={ ( next ) =>
										setValues( ( previous ) => ( {
											...previous,
											[ key ]: attrValue(
												original,
												next
											),
										} ) )
									}
									width="full"
								/>
							</FormField>
						);
					} ) }
					{ changed && ! known?.dynamic && (
						<p className="eo-element-dialog__note">
							{ __(
								'This block saves its own HTML, so a changed setting may only show once the block is opened and saved in the block editor.',
								'editorialorbit'
							) }
						</p>
					) }
				</fieldset>
			) }
			{ ! simple && (
				<p className="eo-element-dialog__note">
					{ __(
						'This block’s settings can only be changed in the block editor.',
						'editorialorbit'
					) }
				</p>
			) }
			<PreviewFrame
				markup={ raw }
				render={ render }
				title={ sprintf(
					/* translators: %s: block name. */
					__( 'Preview of %s', 'editorialorbit' ),
					title
				) }
			/>
		</Dialog>
	);
}

/**
 * All the element dialogs of one editor.
 *
 * @param {Object}   props
 * @param {Object}   props.editor        Tiptap editor.
 * @param {Object}   props.bridge        Elements bridge.
 * @param {string}   props.status        Catalog: `loading`, `ready` or `error`.
 * @param {boolean}  props.insertOpen    "Add a block" is open.
 * @param {Function} props.onInsertClose Close it.
 * @param {Object}   props.editing       `{pos, node}` being edited, or null.
 * @param {Function} props.onEditClose   Close the element dialog.
 * @param {Function} [props.render]      `( markup ) => Promise<{html, styles, css}>` (preview).
 * @param {boolean}  [props.canMedia]    The Media Library is available.
 */
export default function ElementDialogs( {
	editor,
	bridge,
	status,
	insertOpen,
	onInsertClose,
	editing,
	onEditClose,
	render,
	canMedia = true,
} ) {
	const [ newShortcode, setNewShortcode ] = useState( null );

	const choose = ( item ) => {
		onInsertClose();
		if ( item.kind === 'gallery' ) {
			chooseImages( ( images ) =>
				insertBlock( editor, {
					type: 'gallery',
					attrs: { images, linkTo: 'none' },
				} )
			);
		} else if ( item.kind === 'video' ) {
			chooseVideo( ( video ) =>
				insertBlock( editor, { type: 'video', attrs: video } )
			);
		} else if ( item.kind === 'pullquote' ) {
			insertPullquote( editor );
		} else {
			// After "Add a block" has gone: two modal dialogs at once leave the second inert.
			const text = item.tag ? `[${ item.tag }]` : '';
			window.setTimeout( () => setNewShortcode( text ), 120 );
		}
	};

	// The node at `pos` is still the one being edited (nothing moved it meanwhile).
	const target = () => {
		const node = editing && editor.state.doc.nodeAt( editing.pos );
		return node && node.type === editing.node.type ? editing.pos : null;
	};
	const update = ( attrs ) => {
		const pos = target();
		if ( pos !== null ) {
			editor
				.chain()
				.focus()
				.command( ( { tr } ) => {
					tr.setNodeMarkup( pos, undefined, {
						...editing.node.attrs,
						...attrs,
					} );
					return true;
				} )
				.run();
		}
		onEditClose();
	};
	const remove = () => {
		const pos = target();
		if ( pos !== null ) {
			editor
				.chain()
				.focus()
				.deleteRange( { from: pos, to: pos + editing.node.nodeSize } )
				.run();
		}
		onEditClose();
	};

	const type = editing?.node?.type?.name;
	const attrs = editing?.node?.attrs;

	return (
		<>
			<InsertDialog
				open={ insertOpen }
				onClose={ onInsertClose }
				onChoose={ choose }
				bridge={ bridge }
				canMedia={ canMedia }
				status={ status }
			/>
			<ShortcodeDialog
				open={ newShortcode !== null }
				initialText={ newShortcode || '' }
				isNew
				bridge={ bridge }
				render={ render }
				onClose={ () => setNewShortcode( null ) }
				onSave={ ( text ) => {
					setNewShortcode( null );
					insertBlock( editor, {
						type: 'shortcode',
						attrs: { text },
					} );
				} }
			/>
			<ShortcodeDialog
				open={ type === 'shortcode' || type === 'shortcodeInline' }
				initialText={ attrs?.text || '' }
				isNew={ false }
				bridge={ bridge }
				render={ render }
				onClose={ onEditClose }
				onSave={ ( text ) => update( { text } ) }
				onRemove={ remove }
			/>
			<GalleryDialog
				open={ type === 'gallery' }
				attrs={ type === 'gallery' ? attrs : null }
				onClose={ onEditClose }
				onSave={ update }
				onRemove={ remove }
			/>
			<VideoDialog
				open={ type === 'video' }
				attrs={ type === 'video' ? attrs : null }
				onClose={ onEditClose }
				onSave={ update }
				onRemove={ remove }
			/>
			<BlockDialog
				open={ type === 'wpBlock' }
				attrs={ type === 'wpBlock' ? attrs : null }
				bridge={ bridge }
				render={ render }
				onClose={ onEditClose }
				onSave={ ( raw ) => update( { raw } ) }
				onRemove={ remove }
			/>
		</>
	);
}
