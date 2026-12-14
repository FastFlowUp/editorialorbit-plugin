/**
 * EditorToolbar: one tab stop with roving focus, pressed and disabled commands, the mode
 * menu, save state announcements, Alt + F10 / Esc and the selection toolbar.
 *
 * @covers TC-DS-009g (EditorToolbar part) The toolbar is role="toolbar" with roving focus
 *        along the arrows and aria-pressed on Bold
 */
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { flush, renderOrbit } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { EditorToolbar, SelectionToolbar } from './EditorToolbar';
import type { EditorToolbarProps, ToolbarItemDef } from './EditorToolbar';
import {
	IconBold,
	IconBulletList,
	IconAddComment,
	IconItalic,
	IconLink,
} from './editorIcons';

const items = (
	overrides: Partial< Record< string, Partial< ToolbarItemDef > > > = {}
) =>
	[
		{
			id: 'bold',
			label: 'Bold',
			icon: IconBold,
			shortcut: '⌘B',
			group: 'marks',
			isActive: true,
		},
		{
			id: 'italic',
			label: 'Italic',
			icon: IconItalic,
			group: 'marks',
			isActive: false,
		},
		{
			id: 'link',
			label: 'Link',
			icon: IconLink,
			group: 'insert',
			isDisabled: true,
		},
		{
			id: 'bullets',
			label: 'Bulleted list',
			icon: IconBulletList,
			group: 'lists',
		},
	].map( ( item ) => ( {
		onSelect: jest.fn(),
		...item,
		...overrides[ item.id ],
	} ) ) as ToolbarItemDef[];

const BLOCK_TYPE = {
	value: 'p',
	options: [
		{ value: 'p', label: 'Paragraph' },
		{ value: 'h2', label: 'Heading 2' },
	],
	onChange: jest.fn(),
};

function Editor( props: Partial< EditorToolbarProps > ) {
	return (
		<>
			<div
				id="canvas"
				contentEditable
				tabIndex={ 0 }
				role="textbox"
				aria-label="Body"
			/>
			<EditorToolbar
				items={ items() }
				controls="canvas"
				blockType={ BLOCK_TYPE }
				mode={ { value: 'editing', onChange: jest.fn() } }
				saveState="saved"
				{ ...props }
			/>
		</>
	);
}

async function renderToolbar( props: Partial< EditorToolbarProps > = {} ) {
	const result = renderOrbit( <Editor { ...props } /> );
	await flush();
	return result;
}

describe( 'EditorToolbar', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'is one tab stop with roving focus and pressed Bold (TC-DS-009g)', async () => {
		const user = userEvent.setup();
		await renderToolbar();
		const toolbar = screen.getByRole( 'toolbar', { name: 'Formatting' } );
		expect( toolbar ).toHaveAttribute( 'aria-controls', 'canvas' );
		const bold = within( toolbar ).getByRole( 'button', { name: 'Bold' } );
		expect( bold ).toHaveAttribute( 'aria-pressed', 'true' );
		expect(
			within( toolbar ).getByRole( 'button', { name: 'Italic' } )
		).toHaveAttribute( 'aria-pressed', 'false' );
		// Disabled commands stay focusable.
		expect(
			within( toolbar ).getByRole( 'button', { name: 'Link' } )
		).toHaveAttribute( 'aria-disabled', 'true' );

		await user.tab(); // the canvas
		await user.tab();
		const select = within( toolbar ).getByRole( 'combobox', {
			name: /Text style/,
		} );
		expect( select ).toHaveFocus();
		await user.tab();
		// One tab stop: Tab leaves the toolbar.
		expect( toolbar ).not.toContainElement(
			toolbar.ownerDocument.activeElement as HTMLElement
		);
		await user.tab( { shift: true } );
		expect( select ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		expect( bold ).toHaveFocus();
		await user.keyboard( '{ArrowRight}{ArrowRight}' );
		expect(
			within( toolbar ).getByRole( 'button', { name: 'Link' } )
		).toHaveFocus();
		await user.keyboard( '{End}' );
		expect( toolbar.contains( toolbar.ownerDocument.activeElement ) ).toBe(
			true
		);
		await user.keyboard( '{Home}' );
		expect( select ).toHaveFocus();
	} );

	it( 'runs commands, skips disabled ones and switches the mode', async () => {
		const user = userEvent.setup();
		const list = items();
		const mode = { value: 'editing' as const, onChange: jest.fn() };
		await renderToolbar( { items: list, mode } );
		await user.click( screen.getByRole( 'button', { name: 'Italic' } ) );
		expect( list[ 1 ].onSelect ).toHaveBeenCalledTimes( 1 );
		await user.click( screen.getByRole( 'button', { name: 'Link' } ) );
		expect( list[ 2 ].onSelect ).not.toHaveBeenCalled();
		await user.click(
			screen.getByRole( 'button', { name: 'Mode: Editing' } )
		);
		await flush();
		await user.click(
			await screen.findByRole( 'menuitem', { name: 'Suggesting' } )
		);
		expect( mode.onChange ).toHaveBeenCalledWith( 'suggesting' );
	} );

	it( 'moves focus in with Alt + F10 and back to the canvas with Esc', async () => {
		const user = userEvent.setup();
		const onEscape = jest.fn(
			() => document.getElementById( 'canvas' )?.focus()
		);
		await renderToolbar( { onEscape } );
		const canvas = screen.getByRole( 'textbox', { name: 'Body' } );
		act( () => canvas.focus() );
		await user.keyboard( '{Alt>}{F10}{/Alt}' );
		const toolbar = screen.getByRole( 'toolbar' );
		expect( toolbar.contains( toolbar.ownerDocument.activeElement ) ).toBe(
			true
		);
		await user.keyboard( '{Escape}' );
		expect( onEscape ).toHaveBeenCalled();
		expect( canvas ).toHaveFocus();
	} );

	it( 'announces save state changes, errors assertively, with Try again', async () => {
		const user = userEvent.setup();
		const onRetry = jest.fn();
		const { announce, rerender } = await renderToolbar( {
			saveState: 'saving',
		} );
		expect( screen.getByText( 'Saving…' ) ).toBeInTheDocument();
		rerender( <Editor saveState="error" onRetry={ onRetry } /> );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith(
			"Couldn't save",
			'assertive'
		);
		await user.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( onRetry ).toHaveBeenCalled();
		rerender( <Editor saveState="saved" /> );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith( 'Saved' );
	} );

	it( 'shows the selection toolbar with text labels after the selection settles', async () => {
		jest.useFakeTimers();
		try {
			const onComment = jest.fn();
			const { rerender } = renderOrbit(
				<SelectionToolbar
					open={ false }
					items={ [
						{
							id: 'comment',
							label: 'Comment',
							icon: IconAddComment,
							group: 'review',
							onSelect: onComment,
						},
					] }
					anchorRect={ () =>
						( {
							top: 200,
							bottom: 220,
							left: 100,
							right: 180,
							width: 80,
							height: 20,
							x: 100,
							y: 200,
						} ) as DOMRect
					}
				/>
			);
			expect( screen.queryByRole( 'toolbar' ) ).toBeNull();
			rerender(
				<SelectionToolbar
					open
					items={ [
						{
							id: 'comment',
							label: 'Comment',
							icon: IconAddComment,
							group: 'review',
							onSelect: onComment,
						},
					] }
					anchorRect={ () =>
						( {
							top: 200,
							bottom: 220,
							left: 100,
							right: 180,
							width: 80,
							height: 20,
							x: 100,
							y: 200,
						} ) as DOMRect
					}
				/>
			);
			const toolbar = screen.getByRole( 'toolbar', { hidden: true } );
			expect( toolbar ).not.toHaveClass( 'eo-editor-toolbar--shown' );
			// It never takes focus.
			expect(
				toolbar.contains( toolbar.ownerDocument.activeElement )
			).toBe( false );
			act( () => {
				jest.advanceTimersByTime( 150 );
			} );
			expect( toolbar ).toHaveClass( 'eo-editor-toolbar--shown' );
			expect(
				within( toolbar ).getByRole( 'button', { name: 'Comment' } )
			).toHaveTextContent( 'Comment' );
		} finally {
			jest.useRealTimers();
		}
	} );
} );
