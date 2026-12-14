/**
 * CommandPalette (components/command-palette.md).
 *
 * @covers TC-DS-005f Ctrl + K opens with the search box focused; options are a listbox
 *                    with aria-activedescendant; Enter calls onSelect and closes
 */
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { CommandPalette } from './CommandPalette';
import type { CommandResultGroup } from './CommandPalette';

const groups: CommandResultGroup[] = [
	{
		id: 'tasks',
		label: 'Tasks',
		results: [
			{
				id: 't1',
				title: 'Introducing Lumen 3.0',
				status: 'In review',
				ref: 'TSK-123',
			},
			{
				id: 't2',
				title: 'Lumen 3.0 launch FAQ',
				status: 'Draft',
				ref: 'TSK-131',
			},
		],
	},
	{
		id: 'campaigns',
		label: 'Campaigns',
		results: [ { id: 'c1', title: 'Lumen launch', ref: 'CPN-12' } ],
	},
	{
		id: 'people',
		label: 'People',
		results: [ { id: 'p1', title: 'Lumen Bot' } ],
	},
];

describe( 'CommandPalette', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'opens with Ctrl + K, searches, and selects with Enter (TC-DS-005f)', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		const search = jest.fn().mockResolvedValue( groups );
		const { announce } = renderOrbit(
			<>
				<button type="button">Before</button>
				<CommandPalette search={ search } onSelect={ onSelect } />
			</>
		);
		const before = screen.getByRole( 'button', { name: 'Before' } );
		act( () => before.focus() );
		await user.keyboard( '{Control>}k{/Control}' );
		await flush();
		const dialog = screen.getByRole( 'dialog', { name: 'Search' } );
		expect( dialog.closest( '.eo-portal' ) ).not.toBeNull();
		const input = screen.getByRole( 'combobox' );
		expect( input ).toHaveFocus();
		await user.type( input, 'lumen' );
		await waitFor( () =>
			expect( search ).toHaveBeenCalledWith(
				'lumen',
				expect.any( AbortSignal )
			)
		);
		await flush();
		const listbox = screen.getByRole( 'listbox' );
		expect( input ).toHaveAttribute( 'aria-controls', listbox.id );
		expect(
			screen.getByRole( 'group', { name: 'Tasks' } )
		).toBeInTheDocument();
		expect( announce ).toHaveBeenCalledWith( '4 results', 'polite' );
		await user.keyboard( '{ArrowDown}' );
		const second = screen.getByRole( 'option', {
			name: /Lumen 3.0 launch FAQ/,
		} );
		expect( input ).toHaveAttribute( 'aria-activedescendant', second.id );
		await user.keyboard( '{Enter}' );
		expect( onSelect ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 't2' } ),
			false
		);
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( before ).toHaveFocus();
	} );

	it( 'shows recent items and actions for an empty query, and runs an action', async () => {
		const user = userEvent.setup();
		const run = jest.fn();
		renderOrbit(
			<CommandPalette
				open
				search={ jest.fn().mockResolvedValue( [] ) }
				recent={ [ { id: 't1', title: 'Introducing Lumen 3.0' } ] }
				actions={ [
					{ id: 'new', label: 'New task', shortcut: [ 'N' ], run },
				] }
			/>
		);
		await flush();
		expect(
			screen.getByRole( 'group', { name: 'Recently viewed' } )
		).toBeInTheDocument();
		await user.click( screen.getByRole( 'option', { name: /New task/ } ) );
		expect( run ).toHaveBeenCalled();
	} );

	it( 'clears the query on the first Esc and asks for a new tab with Ctrl + Enter', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		const onOpenChange = jest.fn();
		renderOrbit(
			<CommandPalette
				open
				onOpenChange={ onOpenChange }
				scope="tasks"
				search={ jest.fn().mockResolvedValue( groups ) }
				onSelect={ onSelect }
			/>
		);
		await flush();
		const input = screen.getByRole( 'combobox' );
		await user.type( input, 'lumen' );
		await screen.findByRole( 'option', { name: /Introducing/ } );
		// Scoped: only task results.
		expect(
			screen.queryByRole( 'group', { name: 'Campaigns' } )
		).not.toBeInTheDocument();
		await user.keyboard( '{Control>}{Enter}{/Control}' );
		expect( onSelect ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 't1' } ),
			true
		);
		onOpenChange.mockClear();
		await user.type( input, 'x' );
		await user.keyboard( '{Escape}' );
		expect( input ).toHaveValue( '' );
		expect( onOpenChange ).not.toHaveBeenCalledWith( false );
		await user.keyboard( '{Escape}' );
		expect( onOpenChange ).toHaveBeenCalledWith( false );
	} );

	it( 'shows the empty and error rows', async () => {
		const user = userEvent.setup();
		const search = jest
			.fn()
			.mockResolvedValueOnce( [] )
			.mockRejectedValueOnce( new Error( 'offline' ) )
			.mockResolvedValue( groups );
		renderOrbit( <CommandPalette open search={ search } /> );
		await flush();
		const input = screen.getByRole( 'combobox' );
		await user.type( input, 'launch faq' );
		expect(
			await screen.findByText( 'No results for “launch faq”.' )
		).toBeInTheDocument();
		fireEvent.change( input, { target: { value: 'lumen' } } );
		const alert = await screen.findByRole( 'alert' );
		expect( alert ).toHaveTextContent(
			"Couldn't search. Check your connection and try again."
		);
		await user.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect(
			await screen.findByRole( 'option', { name: /Introducing/ } )
		).toBeInTheDocument();
	} );
} );
