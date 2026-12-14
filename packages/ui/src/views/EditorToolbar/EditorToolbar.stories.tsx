import { useRef, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { EditorToolbar } from './EditorToolbar';
import type { EditorToolbarProps, ToolbarItemDef } from './EditorToolbar';
import {
	IconAddComment,
	IconAi,
	IconBold,
	IconBulletList,
	IconImage,
	IconItalic,
	IconLink,
	IconNumberedList,
	IconQuote,
	IconStrikethrough,
	IconSuggest,
	IconTable,
	IconUnderline,
} from './editorIcons';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const noop = () => {};

/** What the editor package passes: marks are toggles (`isActive` true or false). */
const ITEMS: ToolbarItemDef[] = [
	{
		id: 'bold',
		label: 'Bold',
		icon: IconBold,
		shortcut: '⌘B',
		group: 'marks',
		isActive: true,
		onSelect: noop,
	},
	{
		id: 'italic',
		label: 'Italic',
		icon: IconItalic,
		shortcut: '⌘I',
		group: 'marks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'underline',
		label: 'Underline',
		icon: IconUnderline,
		shortcut: '⌘U',
		group: 'marks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'strike',
		label: 'Strikethrough',
		icon: IconStrikethrough,
		group: 'marks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'bullets',
		label: 'Bulleted list',
		icon: IconBulletList,
		group: 'blocks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'numbers',
		label: 'Numbered list',
		icon: IconNumberedList,
		group: 'blocks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'quote',
		label: 'Quote',
		icon: IconQuote,
		group: 'blocks',
		isActive: false,
		onSelect: noop,
	},
	{
		id: 'link',
		label: 'Link',
		icon: IconLink,
		shortcut: '⌘K',
		group: 'insert',
		onSelect: noop,
	},
	{
		id: 'image',
		label: 'Image',
		icon: IconImage,
		group: 'insert',
		onSelect: noop,
	},
	{
		id: 'table',
		label: 'Table',
		icon: IconTable,
		group: 'insert',
		onSelect: noop,
	},
];

const SELECTION: ToolbarItemDef[] = [
	{
		id: 'comment',
		label: 'Comment',
		icon: IconAddComment,
		shortcut: '⌘⌥M',
		group: 'review',
		onSelect: noop,
	},
	{
		id: 'suggest',
		label: 'Suggest',
		icon: IconSuggest,
		group: 'review',
		onSelect: noop,
	},
	{
		id: 'rewrite',
		label: 'Rewrite',
		icon: IconAi,
		group: 'ai',
		menu: [
			{ label: 'Shorter', onSelect: noop },
			{ label: 'Clearer', onSelect: noop },
			{ label: 'Friendlier', onSelect: noop },
		],
	},
];

const with_ = (
	changes: Record< string, Partial< ToolbarItemDef > >
): ToolbarItemDef[] =>
	ITEMS.map( ( item ) => ( { ...item, ...changes[ item.id ] } ) );

/** The Write tab: the bar above a canvas; the editor package owns the commands. */
const Stateful = ( args: EditorToolbarProps ) => {
	const [ block, setBlock ] = useState( 'p' );
	const [ mode, setMode ] = useState< 'editing' | 'suggesting' >(
		args.mode?.value ?? 'editing'
	);
	return (
		<div style={ { background: 'var(--eo-color-surface)' } }>
			<EditorToolbar
				{ ...args }
				blockType={ {
					value: block,
					onChange: setBlock,
					options: [
						{ value: 'p', label: 'Paragraph' },
						{ value: 'h2', label: 'Heading 2' },
						{ value: 'h3', label: 'Heading 3' },
					],
				} }
				mode={ { value: mode, onChange: setMode } }
			/>
			<div
				id="story-canvas"
				style={ {
					maxWidth: 'var(--eo-size-layout-editor-measure)',
					margin: '0 auto',
					padding: 'var(--eo-space-8) var(--eo-space-6)',
					font: 'var(--eo-text-editor)',
				} }
			>
				Lumen 3.0 brings faster search and a cleaner layout.
			</div>
		</div>
	);
};

/** The selection toolbar over selected text in the canvas. */
const SelectionDemo = ( args: EditorToolbarProps ) => {
	const mark = useRef< HTMLElement | null >( null );
	return (
		<div
			id="story-canvas"
			style={ {
				padding: 'calc(var(--eo-space-16) * 2) var(--eo-space-6)',
				background: 'var(--eo-color-surface)',
				font: 'var(--eo-text-editor)',
			} }
		>
			Lumen 3.0 brings{ ' ' }
			<mark
				ref={ mark }
				style={ { background: 'var(--eo-color-accent-tint-strong)' } }
			>
				faster search and a cleaner layout
			</mark>{ ' ' }
			for every team.
			<EditorToolbar
				{ ...args }
				anchorRect={ () =>
					mark.current?.getBoundingClientRect() ?? null
				}
			/>
		</div>
	);
};

const meta = {
	title: 'Views/EditorToolbar',
	component: EditorToolbar,
	parameters: wikiPage( 'editor-toolbar' ),
	args: {
		items: ITEMS,
		saveState: 'saved',
		controls: 'story-canvas',
	},
	render: Stateful,
} satisfies Meta< typeof EditorToolbar >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (editor-toolbar.md "States").
export const Default: Story = {};

export const Hover: Story = {
	parameters: forceHover( '[data-item="italic"]' ),
};

export const Focus: Story = {
	parameters: forceFocus( '[data-item="italic"]' ),
};

/** Marks on at the caret: Bold and Bulleted list pressed. */
export const Active: Story = {
	args: { items: with_( { bullets: { isActive: true } } ) },
};

/** Link can't apply without a selection: 45% and `aria-disabled`, still focusable. */
export const Disabled: Story = {
	args: {
		items: with_( {
			link: { isDisabled: true },
			table: { isDisabled: true },
		} ),
	},
};

/** Saving, and the Image button waiting for the media frame. */
export const Loading: Story = {
	args: { saveState: 'saving', items: with_( { image: { isBusy: true } } ) },
};

export const Error: Story = {
	args: { saveState: 'error', onRetry: noop },
};

// Variants (editor-toolbar.md "Variants and sizes").
export const Top: Story = {};

/** Floating above the selection, text labels, Rewrite opens a menu. */
export const Selection: Story = {
	args: { variant: 'selection', items: SELECTION, saveState: undefined },
	render: SelectionDemo,
};

/** The brief panel and the comment composer: B, I, link, lists. */
export const Compact: Story = {
	args: {
		variant: 'compact',
		saveState: undefined,
		controls: undefined,
		items: ITEMS.filter( ( item ) =>
			[ 'bold', 'italic', 'link', 'bullets', 'numbers' ].includes(
				item.id
			)
		),
	},
	render: ( args ) => (
		<div
			style={ {
				display: 'inline-block',
				border: '1px solid var(--eo-color-line)',
				borderRadius: 'var(--eo-radius-sm)',
				background: 'var(--eo-color-surface)',
			} }
		>
			<EditorToolbar { ...args } />
		</div>
	),
};

/** Too narrow for every group: the last ones move into ⋯. */
export const Overflow: Story = {
	render: ( args ) => (
		<div style={ { maxWidth: 420 } }>
			<Stateful { ...args } />
		</div>
	),
};
