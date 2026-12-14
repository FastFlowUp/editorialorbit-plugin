/**
 * The EditorialOrbit editor (R35, ADR-012, EO-WF-024; SCR-WF-05 canvas): a Tiptap editor
 * on a 720px measure with the Orbit UI EditorToolbar on top and the selection toolbar over
 * selected text. It knows nothing about tasks or REST: the Write tab (task/write/) passes
 * the doc in, gets every change out, and tells it the save state. The same component is
 * meant for the Stage 3 app.
 *
 *   <Editor
 *     initialDoc={ doc } editable={ canEdit } saveState="saved"
 *     onChange={ ( doc ) => saver.change( doc ) } onRetry={ saver.retry }
 *     onReady={ ( api ) => ( editorApi.current = api ) }
 *   />
 *
 * `onReady` hands over `{ setDoc( doc ), getDoc(), focus(), addCommentMark( range, markId ),
 * revealAnchor( markId ) }` so the tab can load another version after a conflict and anchor
 * comments (M1-T81).
 * It also has the text tools of text-tools.js (`revealText`, `replaceText`, `setHighlights`,
 * `getText`, `getSelectionText`) for the AI, SEO and Brand rules panels (M3).
 *
 * Comments anchored to text (EO-WF-025, comments.js): with `comments={ { open, active,
 * onComment, onAnchorClick, onAnchorFocus } }` the selection toolbar offers Comment (and
 * Ctrl/⌘+Alt+M), `onComment( {from, to, quote} )` gets the selection, open anchors are
 * highlighted and the active one stands out; clicking a highlight calls `onAnchorClick( markId )`
 * and moving the caret into one calls `onAnchorFocus( markId )`. Read-only (no `edit_post`, a conflict, the M1-T80 edit lock):
 * `editable={ false }` hides the toolbars and makes the canvas read-only.
 *
 * Suggested edits (EO-WF-026, suggestions.js): with `suggestions={ { mode, onModeChange,
 * userId, describe, active, revision, onSuggestionClick } }` the toolbar shows the Editing /
 * Suggesting menu; while suggesting, typing and deleting become suggestions, and only Undo,
 * Redo and Comment stay in the toolbars (formatting and blocks can't be suggested). `onReady`
 * adds `decideSuggestions( decisions )` and `revealSuggestion( markId )`.
 *
 * Shortcodes and rich elements (M9-T02, EO-WF-047, EO-WF-048, elements.js): with
 * `elements={ { load, render } }` the toolbar's **Add a block** (and "/" on an empty line) opens
 * a search over Gallery, Pull quote, Video and the shortcodes the theme and plugins register
 * (`load()` resolves `{shortcodes, blocks}` from the server); cards and chips open their dialog
 * with **Edit**, a click or Enter, and `render( markup )` gives their server preview. The dialogs
 * are a lazy chunk of their own (`editor-elements`).
 *
 * Lives in the lazy `editor` chunk (EditorChunk.js) with Tiptap and ProseMirror.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { AiMark, Highlights, textTools } from './text-tools';
import { insertTools } from './insert-tools';
import { Extension, Editor as TiptapEditor } from '@tiptap/core';
import {
	Dialog,
	FormField,
	Input,
	Button,
	IconPlus,
	useToast,
} from '@editorialorbit/ui';
import { EditorToolbar, SelectionToolbar } from '@editorialorbit/ui/editor';
import {
	createExtensions,
	embedProvider,
	insertBlock,
	isWebUrl,
} from './extensions';
import {
	addCommentMark,
	anchorStyles,
	markRange,
	selectionAnchor,
} from './comments';
import { SKIP_META, decideSuggestions, suggestionRange } from './suggestions';
import { chooseImage, fetchExpiry, hasMediaLibrary } from './media';
import { createElementsBridge, selectedElement } from './elements';
import { ExpiredImages, imageIds, setExpiredImages } from './expired-images';
import { attachmentExpiry, expiredWarning } from '../common/expiry';
import {
	blockTypeOf,
	blockTypeOptions,
	selectionItems,
	setBlockType,
	toolbarItems,
} from './toolbar';
import './editor.scss';

const ElementDialogs = lazy( () =>
	import( /* webpackChunkName: "editor-elements" */ './ElementDialogs' )
);

/**
 * A link address as typed: adds https:// to a bare domain, keeps mailto:, tel:, #, /.
 *
 * @param {string} value Typed address.
 * @return {string} Href ('' when empty).
 */
export function normaliseHref( value ) {
	const href = String( value || '' ).trim();
	if ( ! href ) {
		return '';
	}
	if ( /^(https?:|mailto:|tel:|#|\/)/i.test( href ) ) {
		return href;
	}
	return /^[^\s/]+\.[^\s]+$/.test( href ) ? `https://${ href }` : href;
}

/**
 * Whether a typed link address can be saved (no `javascript:` and friends).
 *
 * @param {string} href From normaliseHref().
 * @return {boolean} Allowed.
 */
export function isAllowedHref( href ) {
	return /^(https?:\/\/[^\s]+|mailto:[^\s]+|tel:[^\s]+|#[^\s]*|\/[^\s]*)$/i.test(
		href
	);
}

function LinkDialog( { open, initial, onClose, onSave, onRemove } ) {
	const [ value, setValue ] = useState( initial );
	useEffect( () => {
		if ( open ) {
			setValue( initial );
		}
	}, [ open, initial ] );
	const href = normaliseHref( value );
	let reason;
	if ( ! href ) {
		reason = __( 'Type or paste an address.', 'editorialorbit' );
	} else if ( ! isAllowedHref( href ) ) {
		reason = __(
			'Use a web address (https://…), mailto: or tel:.',
			'editorialorbit'
		);
	}
	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="sm"
			title={
				initial
					? __( 'Edit link', 'editorialorbit' )
					: __( 'Add a link', 'editorialorbit' )
			}
			primaryAction={ {
				label: __( 'Save link', 'editorialorbit' ),
				disabledReason: reason,
				onAction: () => onSave( href ),
			} }
			footerStart={
				initial ? (
					<Button variant="danger-secondary" onClick={ onRemove }>
						{ __( 'Remove link', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		>
			<FormField label={ __( 'Address', 'editorialorbit' ) } required>
				<Input
					type="url"
					value={ value }
					onChange={ ( next ) => setValue( next ) }
					placeholder="https://"
				/>
			</FormField>
		</Dialog>
	);
}

function EmbedDialog( { open, onClose, onSave } ) {
	const [ value, setValue ] = useState( '' );
	useEffect( () => {
		if ( open ) {
			setValue( '' );
		}
	}, [ open ] );
	const url = value.trim();
	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="sm"
			title={ __( 'Embed', 'editorialorbit' ) }
			description={ __(
				'Paste a link to a video, post or other page. WordPress shows it in the post.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: __( 'Embed', 'editorialorbit' ),
				disabledReason: isWebUrl( url )
					? undefined
					: __(
							'Paste a web address that starts with https://.',
							'editorialorbit'
					  ),
				onAction: () => onSave( url ),
			} }
		>
			<FormField label={ __( 'Address', 'editorialorbit' ) } required>
				<Input
					type="url"
					value={ value }
					onChange={ ( next ) => setValue( next ) }
					placeholder="https://"
				/>
			</FormField>
		</Dialog>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.initialDoc    The doc to open (ProseMirror JSON).
 * @param {boolean}  [props.editable]    Editable (default true).
 * @param {Function} [props.onChange]    `( doc ) => void` on every edit.
 * @param {Function} [props.onReady]     `( api ) => void` once the editor exists.
 * @param {string}   [props.saveState]   EditorToolbar save state.
 * @param {Function} [props.onRetry]     "Couldn't save" › Try again.
 * @param {string}   [props.id]          The canvas id (toolbar `aria-controls`).
 * @param {string}   [props.label]       The canvas's accessible name.
 * @param {string}   [props.placeholder] Shown while the doc is empty.
 * @param {Object}   [props.comments]    Anchored comments: `{open: string[], active, onComment,
 *                                       onAnchorClick, onAnchorFocus}`.
 * @param {Object}   [props.suggestions] Suggested edits: `{mode: 'editing'|'suggesting',
 *                                       onModeChange, userId, describe, active, revision,
 *                                       onSuggestionClick}`.
 * @param {*}        [props.header]      Above the canvas, under the toolbar (the sheet title).
 * @param {Object}   [props.elements]    Shortcodes and blocks: `{load(): Promise<{shortcodes,
 *                                       blocks}>, render( markup ): Promise<{html, styles, css}>}`.
 */
export function Editor( {
	initialDoc,
	editable = true,
	onChange,
	onReady,
	saveState,
	onRetry,
	id = 'eo-editor-canvas',
	label,
	placeholder,
	comments,
	suggestions,
	header,
	elements,
} ) {
	const mountRef = useRef( null );
	const bridgeRef = useRef( null );
	if ( ! bridgeRef.current ) {
		bridgeRef.current = createElementsBridge();
	}
	const bridge = bridgeRef.current;
	const [ insertOpen, setInsertOpen ] = useState( false );
	const [ editing, setEditing ] = useState( null );
	const [ dialogsUsed, setDialogsUsed ] = useState( false );
	const [ catalog, setCatalog ] = useState( 'idle' );
	const selectionRef = useRef( null );
	const [ editor, setEditor ] = useState( null );
	const [ , rerender ] = useReducer( ( count ) => count + 1, 0 );
	const [ linkOpen, setLinkOpen ] = useState( false );
	const [ embedOpen, setEmbedOpen ] = useState( false );
	const [ mediaBusy, setMediaBusy ] = useState( false );
	const handlers = useRef( {} );
	handlers.current = {
		onChange,
		onReady,
		comments,
		suggestions,
		editable,
		openLink: () => setLinkOpen( true ),
		openInsert: elements
			? () => {
					setDialogsUsed( true );
					setInsertOpen( true );
			  }
			: null,
	};
	bridge.onEdit = ( target ) => {
		setDialogsUsed( true );
		setEditing( target );
	};
	const caretAnchor = useRef( null );
	const toast = useToast();
	// Library rights expiry by attachment ID (null: no expiry), for the "Expired" badge (EO-LIB-010).
	const expiry = useRef( {} );
	const expiryPending = useRef( new Set() );
	const showExpired = useCallback( ( instance ) => {
		const expired = {};
		Object.entries( expiry.current ).forEach( ( [ imageId, item ] ) => {
			if ( item?.expired ) {
				expired[ imageId ] = item.expiresOn;
			}
		} );
		setExpiredImages( instance, expired );
	}, [] );
	const syncExpiry = useCallback(
		( instance ) => {
			const missing = imageIds( instance.state.doc ).filter(
				( imageId ) =>
					! ( imageId in expiry.current ) &&
					! expiryPending.current.has( imageId )
			);
			if ( ! missing.length ) {
				return;
			}
			missing.forEach( ( imageId ) =>
				expiryPending.current.add( imageId )
			);
			fetchExpiry( missing ).then( ( found ) => {
				missing.forEach( ( imageId ) => {
					expiryPending.current.delete( imageId );
					expiry.current[ imageId ] = found[ imageId ] || null;
				} );
				if ( Object.values( found ).some( ( item ) => item.expired ) ) {
					showExpired( instance );
				}
			} );
		},
		[ showExpired ]
	);

	useEffect( () => {
		const shortcuts = Extension.create( {
			name: 'eoShortcuts',
			priority: 1000,
			addKeyboardShortcuts() {
				return {
					// Enter on a selected shortcode, gallery, video or block opens its dialog.
					Enter: () => {
						const target = selectedElement( this.editor.state );
						if ( ! target || ! this.editor.isEditable ) {
							return false;
						}
						bridge.onEdit( target );
						return true;
					},
					'Mod-k': () => {
						handlers.current.openLink();
						return true;
					},
					'Mod-Alt-m': () => {
						const onComment = handlers.current.comments?.onComment;
						const anchor = selectionAnchor( this.editor );
						if (
							! onComment ||
							! anchor ||
							! this.editor.isEditable
						) {
							return false;
						}
						onComment( anchor );
						return true;
					},
				};
			},
		} );
		const suggesting = () =>
			Boolean(
				handlers.current.editable &&
					handlers.current.suggestions?.mode === 'suggesting'
			);
		bridge.canTransform = () =>
			Boolean( handlers.current.editable ) && ! suggesting();
		const instance = new TiptapEditor( {
			element: mountRef.current,
			extensions: [
				...createExtensions( {
					suggestions: {
						isSuggesting: suggesting,
						userId: () => handlers.current.suggestions?.userId || 0,
						describe: ( attrs, kind ) =>
							handlers.current.suggestions?.describe?.(
								attrs,
								kind
							) || '',
						active: () => handlers.current.suggestions?.active,
						revision: () =>
							handlers.current.suggestions?.revision || 0,
					},
					elements: { bridge },
				} ),
				shortcuts,
				Highlights,
				AiMark,
				ExpiredImages,
			],
			content: initialDoc,
			editable,
			editorProps: {
				attributes: {
					id,
					role: 'textbox',
					'aria-multiline': 'true',
					'aria-label':
						label || __( 'Article text', 'editorialorbit' ),
					class: 'eo-editor__prose',
				},
				// "/" on an empty line opens "Add a block" (M9-T02).
				handleTextInput: ( view, from, to, text ) => {
					const { $from } = view.state.selection;
					if (
						text !== '/' ||
						! handlers.current.openInsert ||
						suggesting() ||
						$from.depth !== 1 ||
						$from.parent.type.name !== 'paragraph' ||
						$from.parent.content.size !== 0
					) {
						return false;
					}
					handlers.current.openInsert();
					return true;
				},
			},
			onUpdate: ( { editor: current } ) =>
				handlers.current.onChange?.( current.getJSON() ),
			onSelectionUpdate: ( { editor: current } ) => {
				// The caret in a highlighted passage focuses its thread.
				const open = handlers.current.comments?.open || [];
				const mark = current.state.selection.$from
					.marks()
					.find(
						( item ) =>
							item.type.name === 'eoComment' &&
							open.includes( item.attrs.mark_id )
					);
				const markId = mark ? mark.attrs.mark_id : null;
				if ( markId && markId !== caretAnchor.current ) {
					handlers.current.comments?.onAnchorFocus?.( markId );
				}
				caretAnchor.current = markId;
			},
			onTransaction: ( { editor: current, transaction } ) => {
				rerender();
				if ( transaction.docChanged ) {
					syncExpiry( current );
				}
			},
			onFocus: () => rerender(),
			onBlur: () => rerender(),
		} );
		setEditor( instance );
		syncExpiry( instance );
		handlers.current.onReady?.( {
			...textTools( instance ),
			...insertTools( instance ),
			setDoc: ( doc ) =>
				instance
					.chain()
					.setMeta( SKIP_META, true )
					.setContent( doc, false )
					.run(),
			getDoc: () => instance.getJSON(),
			focus: () => instance.commands.focus(),
			addCommentMark: ( range, markId ) =>
				addCommentMark( instance, range, markId ),
			decideSuggestions: ( decisions ) =>
				decideSuggestions( instance, decisions ),
			revealSuggestion: ( markId ) => {
				const range = suggestionRange( instance, markId );
				if ( ! range ) {
					return false;
				}
				instance.commands.setTextSelection( range );
				instance.view.focus();
				instance.view
					.domAtPos( range.from )
					?.node?.parentElement?.scrollIntoView?.( {
						block: 'center',
					} );
				return true;
			},
			revealAnchor: ( markId ) => {
				const range = markRange( instance, markId );
				if ( ! range ) {
					return false;
				}
				instance.commands.setTextSelection( range );
				instance.view.focus();
				const node = instance.view.dom.querySelector(
					`[data-eo-comment="${ String( markId ).replace(
						/[^\w-]/g,
						''
					) }"]`
				);
				node?.scrollIntoView?.( { block: 'center' } );
				return true;
			},
		} );
		return () => instance.destroy();
		// The editor is made once; later docs come in through onReady's setDoc().
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		if ( editor && editor.isEditable !== editable ) {
			editor.setEditable( editable );
		}
		bridge.refresh();
	}, [ editor, editable, bridge ] );

	// The shortcode and block lists, once, for chips, card names and "Add a block".
	const loadElements = elements?.load;
	useEffect( () => {
		if ( ! loadElements || catalog !== 'idle' ) {
			return;
		}
		setCatalog( 'loading' );
		Promise.resolve()
			.then( loadElements )
			.then(
				( lists ) => {
					bridge.setCatalog( lists || {} );
					setCatalog( 'ready' );
				},
				() => setCatalog( 'error' )
			);
	}, [ loadElements, catalog, bridge ] );

	// Hover titles and the active suggestion are decorations: redraw them when they change.
	const suggestionActive = suggestions?.active;
	const suggestionRevision = suggestions?.revision;
	useEffect( () => {
		if ( ! editor || editor.isDestroyed ) {
			return;
		}
		editor.view.dispatch(
			editor.state.tr
				.setMeta( SKIP_META, true )
				.setMeta( 'addToHistory', false )
		);
	}, [ editor, suggestionActive, suggestionRevision ] );

	// Clicking a highlighted passage opens its thread (readers too).
	useEffect( () => {
		const mount = mountRef.current;
		if ( ! mount ) {
			return;
		}
		const onClick = ( event ) => {
			const suggestion = event.target?.closest?.(
				'[data-eo-insertion],[data-eo-deletion]'
			);
			const suggestionId =
				suggestion?.getAttribute( 'data-eo-insertion' ) ||
				suggestion?.getAttribute( 'data-eo-deletion' );
			if ( suggestionId ) {
				handlers.current.suggestions?.onSuggestionClick?.(
					suggestionId
				);
			}
			const current = handlers.current.comments;
			const span = event.target?.closest?.( '[data-eo-comment]' );
			const markId = span?.getAttribute( 'data-eo-comment' );
			if ( markId && current?.open?.includes( markId ) ) {
				current.onAnchorClick?.( markId );
			}
		};
		mount.addEventListener( 'click', onClick );
		return () => mount.removeEventListener( 'click', onClick );
	}, [] );

	const openImage = useCallback( () => {
		if ( ! editor ) {
			return;
		}
		setMediaBusy( true );
		chooseImage( ( attrs, attachment ) => {
			insertBlock( editor, { type: 'image', attrs } );
			// An expired file still goes in (LIB rule 6), with a warning and the badge (EO-LIB-005 AC3).
			const item = attachmentExpiry( attachment );
			if ( attrs.id ) {
				expiry.current[ attrs.id ] = item;
			}
			if ( item?.expired ) {
				showExpired( editor );
				toast.show( {
					message: expiredWarning( item.expiresOn ),
					duration: 'sticky',
				} );
			}
		} );
		setMediaBusy( false );
	}, [ editor, showExpired, toast ] );

	const saveLink = ( href ) => {
		editor
			.chain()
			.focus()
			.extendMarkRange( 'link' )
			.setLink( { href } )
			.run();
		setLinkOpen( false );
	};

	const removeLink = () => {
		editor.chain().focus().extendMarkRange( 'link' ).unsetLink().run();
		setLinkOpen( false );
	};

	const saveEmbed = ( url ) => {
		insertBlock( editor, {
			type: 'embed',
			attrs: { url, provider: embedProvider( url ) },
		} );
		setEmbedOpen( false );
	};

	const anchorRect = useCallback( () => {
		if ( ! editor || editor.isDestroyed ) {
			return null;
		}
		const { from, to } = editor.state.selection;
		try {
			const start = editor.view.coordsAtPos( from );
			const end = editor.view.coordsAtPos( to );
			const left = Math.min( start.left, end.left );
			const right = Math.max( start.right, end.right );
			return new window.DOMRect(
				left,
				Math.min( start.top, end.top ),
				Math.max( right - left, 1 ),
				Math.max( end.bottom, start.bottom ) -
					Math.min( start.top, end.top )
			);
		} catch {
			return null;
		}
	}, [ editor ] );

	const ready = editor && ! editor.isDestroyed;
	const selection = ready ? editor.state.selection : null;
	const doc = selection?.$from?.doc;
	const focusInBar = selectionRef.current?.contains(
		selectionRef.current?.ownerDocument.activeElement
	);
	const suggesting = Boolean(
		suggestions && editable && suggestions.mode === 'suggesting'
	);
	const selectionOpen = Boolean(
		ready &&
			editable &&
			( ! suggesting || comments?.onComment ) &&
			selection &&
			! selection.empty &&
			! selection.node &&
			! editor.isActive( 'codeBlock' ) &&
			( editor.isFocused || focusInBar )
	);
	const empty = ready ? editor.isEmpty : ! doc;
	const commentOn = comments?.onComment;
	// From the editor's selection, not focus: clicking Comment moves focus to the toolbar.
	const commentAnchor =
		ready && editable && commentOn && ! selection.empty
			? selectionAnchor( editor )
			: null;
	const highlight = anchorStyles( id, comments?.open, comments?.active );

	return (
		<div
			className="eo-editor"
			data-readonly={ editable ? undefined : 'true' }
			data-suggesting={ suggesting ? 'true' : undefined }
		>
			{ highlight && <style>{ highlight }</style> }
			{ ready && editable && (
				<EditorToolbar
					className="eo-editor__toolbar"
					items={ toolbarItems( editor, {
						onLink: () => setLinkOpen( true ),
						onImage: openImage,
						onEmbed: () => setEmbedOpen( true ),
						onAdd: handlers.current.openInsert || undefined,
						addIcon: IconPlus,
						canMedia: hasMediaLibrary(),
						mediaBusy,
						suggesting,
					} ) }
					blockType={
						suggesting
							? undefined
							: {
									value: blockTypeOf( editor ),
									options: blockTypeOptions(),
									onChange: ( value ) =>
										setBlockType( editor, value ),
							  }
					}
					mode={
						suggestions?.onModeChange
							? {
									value: suggesting
										? 'suggesting'
										: 'editing',
									onChange: suggestions.onModeChange,
							  }
							: undefined
					}
					saveState={ saveState }
					onRetry={ onRetry }
					controls={ id }
					onEscape={ () => editor.commands.focus() }
				/>
			) }
			{ header && <div className="eo-editor__header">{ header }</div> }
			<div
				className="eo-editor__canvas"
				data-empty={ empty && editable ? 'true' : undefined }
				data-placeholder={
					placeholder || __( 'Start writing…', 'editorialorbit' )
				}
				ref={ mountRef }
			/>
			{ ready && editable && (
				<SelectionToolbar
					ref={ selectionRef }
					items={ selectionItems( editor, {
						onLink: () => setLinkOpen( true ),
						onComment: commentOn
							? () => {
									// Read at click time: focus has left the canvas by now.
									const anchor = selectionAnchor( editor );
									if ( anchor ) {
										commentOn( anchor );
									}
							  }
							: undefined,
						canComment: Boolean( commentAnchor ),
						suggesting,
					} ) }
					anchorRect={ anchorRect }
					open={ selectionOpen }
					controls={ id }
					onEscape={ () => editor.commands.focus() }
					label={ __( 'Selection', 'editorialorbit' ) }
				/>
			) }
			{ ready && (
				<>
					<LinkDialog
						open={ linkOpen }
						initial={ editor.getAttributes( 'link' ).href || '' }
						onClose={ () => setLinkOpen( false ) }
						onSave={ saveLink }
						onRemove={ removeLink }
					/>
					<EmbedDialog
						open={ embedOpen }
						onClose={ () => setEmbedOpen( false ) }
						onSave={ saveEmbed }
					/>
					{ dialogsUsed && (
						<Suspense fallback={ null }>
							<ElementDialogs
								editor={ editor }
								bridge={ bridge }
								status={ catalog }
								insertOpen={ insertOpen }
								onInsertClose={ () => setInsertOpen( false ) }
								editing={ editing }
								onEditClose={ () => setEditing( null ) }
								render={ elements?.render }
								canMedia={ hasMediaLibrary() }
							/>
						</Suspense>
					) }
				</>
			) }
		</div>
	);
}

export default Editor;
