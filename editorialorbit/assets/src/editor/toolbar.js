/**
 * What the Orbit UI EditorToolbar shows for the editor's state (editor-toolbar.md: Orbit UI
 * owns layout and focus, the editor package owns the Tiptap commands and which marks are
 * on). Pure functions of a Tiptap editor, so they're tested without rendering.
 */
import { __ } from '@wordpress/i18n';
import {
	IconAddComment,
	IconBold,
	IconBulletList,
	IconCode,
	IconEmbed,
	IconImage,
	IconItalic,
	IconLink,
	IconNumberedList,
	IconQuote,
	IconRedo,
	IconSeparator,
	IconStrikethrough,
	IconTable,
	IconUnderline,
	IconUndo,
} from '@editorialorbit/ui/editor';

/** ⌘ on Apple keyboards, Ctrl elsewhere, for tooltips. */
export function modKey() {
	const platform =
		typeof window === 'undefined'
			? ''
			: window.navigator?.userAgentData?.platform ||
			  window.navigator?.platform ||
			  '';
	return /mac|iphone|ipad/i.test( platform ) ? '⌘' : 'Ctrl+';
}

/**
 * The "Text style" options of the block type select.
 *
 * @return {{value: string, label: string}[]} Options.
 */
export function blockTypeOptions() {
	return [
		{ value: 'paragraph', label: __( 'Paragraph', 'editorialorbit' ) },
		{ value: 'h2', label: __( 'Heading 2', 'editorialorbit' ) },
		{ value: 'h3', label: __( 'Heading 3', 'editorialorbit' ) },
		{ value: 'h4', label: __( 'Heading 4', 'editorialorbit' ) },
		{ value: 'codeBlock', label: __( 'Code block', 'editorialorbit' ) },
	];
}

/**
 * The block type at the caret, as a block type option value.
 *
 * @param {Object} editor Tiptap editor.
 * @return {string} Value ('' when it's none of the options, e.g. an image).
 */
export function blockTypeOf( editor ) {
	if ( editor.isActive( 'codeBlock' ) ) {
		return 'codeBlock';
	}
	for ( const level of [ 2, 3, 4 ] ) {
		if ( editor.isActive( 'heading', { level } ) ) {
			return `h${ level }`;
		}
	}
	if ( editor.isActive( 'heading' ) ) {
		return 'h2';
	}
	return editor.isActive( 'paragraph' ) ? 'paragraph' : '';
}

/**
 * Turn the block at the caret into another type.
 *
 * @param {Object} editor Tiptap editor.
 * @param {string} value  Block type option value.
 * @return {boolean} Whether it ran.
 */
export function setBlockType( editor, value ) {
	const chain = editor.chain().focus();
	if ( value === 'paragraph' ) {
		return chain.setParagraph().run();
	}
	if ( value === 'codeBlock' ) {
		return chain.setCodeBlock().run();
	}
	const match = /^h([2-4])$/.exec( value );
	return match
		? chain.setHeading( { level: Number( match[ 1 ] ) } ).run()
		: false;
}

/**
 * The top toolbar's items.
 *
 * @param {Object}   editor               Tiptap editor.
 * @param {Object}   actions
 * @param {Function} actions.onLink       Open the link dialog.
 * @param {Function} actions.onImage      Open the Media Library.
 * @param {Function} actions.onEmbed      Open the embed dialog.
 * @param {Function} [actions.onAdd]      Open "Add a block" (shortcodes, gallery, pull quote,
 *                                        video; M9-T02). No item without it.
 * @param {Function} [actions.addIcon]    Its icon (Orbit UI's IconPlus, passed in so this file
 *                                        needs only the editor entry).
 * @param {boolean}  [actions.canMedia]   The Media Library is available.
 * @param {boolean}  [actions.mediaBusy]  The media frame is loading.
 * @param {boolean}  [actions.suggesting] Suggesting mode: only Undo and Redo work (formatting
 *                                        and blocks can't be suggested, EO-WF-026).
 * @return {Array} ToolbarItemDef[].
 */
export function toolbarItems(
	editor,
	{
		onLink,
		onImage,
		onEmbed,
		onAdd,
		addIcon,
		canMedia = true,
		mediaBusy = false,
		suggesting = false,
	}
) {
	const items = editingItems( editor, {
		onLink,
		onImage,
		onEmbed,
		onAdd,
		addIcon,
		canMedia,
		mediaBusy,
	} );
	if ( ! suggesting ) {
		return items;
	}
	return items.map( ( item ) =>
		item.group === 'history'
			? item
			: { ...item, isActive: undefined, isDisabled: true }
	);
}

function editingItems(
	editor,
	{ onLink, onImage, onEmbed, onAdd, addIcon, canMedia, mediaBusy }
) {
	const mod = modKey();
	const run = ( fn ) => () => fn( editor.chain().focus() ).run();
	const can = ( fn ) => fn( editor.can().chain().focus() ).run();
	const inTable = editor.isActive( 'table' );
	const inCode = editor.isActive( 'codeBlock' );

	const mark = ( id, name, label, icon, shortcut ) => ( {
		id,
		label,
		icon,
		shortcut,
		group: 'marks',
		isActive: editor.isActive( name ),
		isDisabled: ! can( ( chain ) => chain.toggleMark( name ) ),
		onSelect: run( ( chain ) => chain.toggleMark( name ) ),
	} );

	return [
		{
			id: 'undo',
			label: __( 'Undo', 'editorialorbit' ),
			icon: IconUndo,
			shortcut: `${ mod }Z`,
			group: 'history',
			isDisabled: ! can( ( chain ) => chain.undo() ),
			onSelect: run( ( chain ) => chain.undo() ),
		},
		{
			id: 'redo',
			label: __( 'Redo', 'editorialorbit' ),
			icon: IconRedo,
			shortcut: `${ mod }⇧Z`,
			group: 'history',
			isDisabled: ! can( ( chain ) => chain.redo() ),
			onSelect: run( ( chain ) => chain.redo() ),
		},
		mark(
			'bold',
			'bold',
			__( 'Bold', 'editorialorbit' ),
			IconBold,
			`${ mod }B`
		),
		mark(
			'italic',
			'italic',
			__( 'Italic', 'editorialorbit' ),
			IconItalic,
			`${ mod }I`
		),
		mark(
			'underline',
			'underline',
			__( 'Underline', 'editorialorbit' ),
			IconUnderline,
			`${ mod }U`
		),
		mark(
			'strike',
			'strike',
			__( 'Strikethrough', 'editorialorbit' ),
			IconStrikethrough
		),
		mark(
			'code',
			'code',
			__( 'Inline code', 'editorialorbit' ),
			IconCode,
			`${ mod }E`
		),
		{
			id: 'bullets',
			label: __( 'Bulleted list', 'editorialorbit' ),
			icon: IconBulletList,
			group: 'blocks',
			isActive: editor.isActive( 'bulletList' ),
			isDisabled: inCode,
			onSelect: run( ( chain ) => chain.toggleBulletList() ),
		},
		{
			id: 'numbers',
			label: __( 'Numbered list', 'editorialorbit' ),
			icon: IconNumberedList,
			group: 'blocks',
			isActive: editor.isActive( 'orderedList' ),
			isDisabled: inCode,
			onSelect: run( ( chain ) => chain.toggleOrderedList() ),
		},
		{
			id: 'quote',
			label: __( 'Quote', 'editorialorbit' ),
			icon: IconQuote,
			group: 'blocks',
			isActive: editor.isActive( 'blockquote' ),
			isDisabled: inCode,
			onSelect: run( ( chain ) => chain.toggleBlockquote() ),
		},
		{
			id: 'link',
			label: editor.isActive( 'link' )
				? __( 'Edit link', 'editorialorbit' )
				: __( 'Link', 'editorialorbit' ),
			icon: IconLink,
			shortcut: `${ mod }K`,
			group: 'insert',
			isActive: editor.isActive( 'link' ),
			isDisabled:
				inCode ||
				( editor.state.selection.empty && ! editor.isActive( 'link' ) ),
			onSelect: onLink,
		},
		{
			id: 'image',
			label: __( 'Image', 'editorialorbit' ),
			icon: IconImage,
			group: 'insert',
			isBusy: mediaBusy,
			isDisabled: ! canMedia || inCode,
			onSelect: onImage,
		},
		inTable
			? {
					id: 'table',
					label: __( 'Table', 'editorialorbit' ),
					icon: IconTable,
					group: 'insert',
					isActive: true,
					menu: [
						{
							id: 'row',
							label: __( 'Add row below', 'editorialorbit' ),
							onSelect: run( ( chain ) => chain.addRowAfter() ),
						},
						{
							id: 'column',
							label: __( 'Add column after', 'editorialorbit' ),
							onSelect: run( ( chain ) =>
								chain.addColumnAfter()
							),
						},
						{
							id: 'delete-row',
							label: __( 'Delete row', 'editorialorbit' ),
							onSelect: run( ( chain ) => chain.deleteRow() ),
						},
						{
							id: 'delete-column',
							label: __( 'Delete column', 'editorialorbit' ),
							onSelect: run( ( chain ) => chain.deleteColumn() ),
						},
						'separator',
						{
							id: 'delete-table',
							label: __( 'Delete table', 'editorialorbit' ),
							tone: 'danger',
							onSelect: run( ( chain ) => chain.deleteTable() ),
						},
					],
			  }
			: {
					id: 'table',
					label: __( 'Table', 'editorialorbit' ),
					icon: IconTable,
					group: 'insert',
					isDisabled: inCode,
					onSelect: run( ( chain ) =>
						chain.insertTable( {
							rows: 3,
							cols: 3,
							withHeaderRow: true,
						} )
					),
			  },
		{
			id: 'embed',
			label: __( 'Embed', 'editorialorbit' ),
			icon: IconEmbed,
			group: 'insert',
			isDisabled: inCode || inTable,
			onSelect: onEmbed,
		},
		{
			id: 'separator',
			label: __( 'Separator', 'editorialorbit' ),
			icon: IconSeparator,
			group: 'insert',
			isDisabled: inCode || inTable,
			onSelect: run( ( chain ) => chain.setHorizontalRule() ),
		},
		...( onAdd
			? [
					{
						id: 'add',
						label: __( 'Add a block', 'editorialorbit' ),
						icon: addIcon || IconEmbed,
						shortcut: '/',
						group: 'insert',
						isDisabled: inCode || inTable,
						onSelect: onAdd,
					},
			  ]
			: [] ),
	];
}

/**
 * The selection toolbar's items (SCR-WF-05 "Floating toolbar"): the marks people reach for
 * on a selection, then Comment (M1-T81) when the screen takes comments. While suggesting
 * (M1-T82) only Comment is left: formatting can't be suggested. AI joins it with M3.
 *
 * @param {Object}   editor               Tiptap editor.
 * @param {Object}   actions
 * @param {Function} actions.onLink       Open the link dialog.
 * @param {Function} [actions.onComment]  Comment on the selection (no Comment item without it).
 * @param {boolean}  [actions.canComment] The selection holds text to comment on.
 * @param {boolean}  [actions.suggesting] Suggesting mode: Comment only.
 * @return {Array} ToolbarItemDef[].
 */
export function selectionItems(
	editor,
	{ onLink, onComment, canComment, suggesting = false }
) {
	const items = selectionFormatItems( editor, {
		onLink,
		onComment,
		canComment,
	} );
	return suggesting
		? items.filter( ( item ) => item.group === 'comment' )
		: items;
}

function selectionFormatItems( editor, { onLink, onComment, canComment } ) {
	const mod = modKey();
	const toggle = ( name ) => () =>
		editor.chain().focus().toggleMark( name ).run();
	return [
		{
			id: 'bold',
			label: __( 'Bold', 'editorialorbit' ),
			icon: IconBold,
			shortcut: `${ mod }B`,
			group: 'marks',
			isActive: editor.isActive( 'bold' ),
			onSelect: toggle( 'bold' ),
		},
		{
			id: 'italic',
			label: __( 'Italic', 'editorialorbit' ),
			icon: IconItalic,
			shortcut: `${ mod }I`,
			group: 'marks',
			isActive: editor.isActive( 'italic' ),
			onSelect: toggle( 'italic' ),
		},
		{
			id: 'link',
			label: __( 'Link', 'editorialorbit' ),
			icon: IconLink,
			shortcut: `${ mod }K`,
			group: 'marks',
			isActive: editor.isActive( 'link' ),
			onSelect: onLink,
		},
		...( onComment
			? [
					{
						id: 'comment',
						label: __( 'Comment', 'editorialorbit' ),
						icon: IconAddComment,
						shortcut: `${ mod }⌥M`,
						group: 'comment',
						isDisabled: ! canComment,
						onSelect: onComment,
					},
			  ]
			: [] ),
	];
}
