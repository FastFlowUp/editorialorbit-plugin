/**
 * TreeList (components/tree-list.md).
 *
 * @covers TC-DS-007d → expands, ↓ moves to the child, ← moves to the parent, ← collapses; aria-level correct
 */
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { TreeList } from './TreeList';
import type { TreeNode } from './TreeList';
import { flush, renderOrbit } from '../../../tests/utils/render';

const items: TreeNode[] = [
	{
		id: 'q4',
		label: 'Q4 Product launch',
		children: [
			{
				id: 'emea',
				label: 'EMEA launch',
				children: [ { id: 'de', label: 'Germany' } ],
			},
			{ id: 'week', label: 'Launch week' },
		],
	},
	{ id: 'partner', label: 'Partner program' },
];

const item = ( name: string ) =>
	screen.getByRole( 'treeitem', { name: new RegExp( `^${ name }` ) } );

describe( 'TreeList', () => {
	it( 'follows the tree keyboard model (TC-DS-007d)', async () => {
		const user = userEvent.setup();
		renderOrbit( <TreeList label="Campaigns" items={ items } /> );
		expect(
			screen.getByRole( 'tree', { name: 'Campaigns' } )
		).toBeInTheDocument();

		await user.tab();
		const q4 = item( 'Q4 Product launch' );
		expect( q4 ).toHaveFocus();
		expect( q4 ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( q4 ).toHaveAttribute( 'aria-level', '1' );

		await user.keyboard( '{ArrowRight}' );
		expect( q4 ).toHaveAttribute( 'aria-expanded', 'true' );

		await user.keyboard( '{ArrowDown}' );
		const emea = item( 'EMEA launch' );
		expect( emea ).toHaveFocus();
		expect( emea ).toHaveAttribute( 'aria-level', '2' );
		expect( emea ).toHaveAttribute( 'aria-posinset', '1' );
		expect( emea ).toHaveAttribute( 'aria-setsize', '2' );

		// Level 3 on the way.
		await user.keyboard( '{ArrowRight}{ArrowRight}' );
		expect( item( 'Germany' ) ).toHaveFocus();
		expect( item( 'Germany' ) ).toHaveAttribute( 'aria-level', '3' );
		await user.keyboard( '{ArrowLeft}' );
		expect( item( 'EMEA launch' ) ).toHaveFocus();
		await user.keyboard( '{ArrowLeft}' );
		expect( item( 'EMEA launch' ) ).toHaveAttribute(
			'aria-expanded',
			'false'
		);

		// The TC's two ← presses from the collapsed child.
		await user.keyboard( '{ArrowLeft}' );
		expect( q4 ).toHaveFocus();
		await user.keyboard( '{ArrowLeft}' );
		expect( q4 ).toHaveAttribute( 'aria-expanded', 'false' );

		// One tab stop for the whole tree.
		expect(
			screen
				.getAllByRole( 'treeitem' )
				.filter( ( el ) => el.tabIndex === 0 )
		).toHaveLength( 1 );
	} );

	it( 'moves with ↑ ↓ Home End and marks the current item', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<TreeList
				label="Campaigns"
				items={ items }
				defaultExpanded={ [ 'q4' ] }
				current="week"
			/>
		);
		expect( item( 'Launch week' ) ).toHaveAttribute(
			'aria-current',
			'true'
		);
		await user.tab();
		expect( item( 'Launch week' ) ).toHaveFocus();
		await user.keyboard( '{Home}' );
		expect( item( 'Q4 Product launch' ) ).toHaveFocus();
		await user.keyboard( '{End}' );
		expect( item( 'Partner program' ) ).toHaveFocus();
		await user.keyboard( '{ArrowUp}' );
		expect( item( 'Launch week' ) ).toHaveFocus();
	} );

	it( 'selects with Space in multiple mode', async () => {
		const user = userEvent.setup();
		const onSelectedChange = jest.fn();
		renderOrbit(
			<TreeList
				label="Folders"
				items={ items }
				selectionMode="multiple"
				onSelectedChange={ onSelectedChange }
			/>
		);
		expect( screen.getByRole( 'tree' ) ).toHaveAttribute(
			'aria-multiselectable',
			'true'
		);
		await user.tab();
		await user.keyboard( ' ' );
		await user.keyboard( '{ArrowDown} ' );
		expect( onSelectedChange ).toHaveBeenLastCalledWith( [
			'q4',
			'partner',
		] );
		expect( item( 'Partner program' ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
	} );

	it( 'loads children lazily and offers Try again when loading fails', async () => {
		const user = userEvent.setup();
		const loadChildren = jest
			.fn()
			.mockRejectedValueOnce( new Error( 'offline' ) )
			.mockResolvedValueOnce( [ { id: 'c1', label: 'Child one' } ] );
		renderOrbit(
			<TreeList
				label="Campaigns"
				items={ [
					{ id: 'lazy', label: 'Q1 Planning', hasChildren: true },
				] }
				loadChildren={ loadChildren }
			/>
		);
		await user.tab();
		await user.keyboard( '{ArrowRight}' );
		expect( loadChildren ).toHaveBeenCalledWith( 'lazy' );
		await flush();
		expect(
			screen.getByText( /Couldn't load these items/ )
		).toBeInTheDocument();
		await user.keyboard( '{ArrowRight}' );
		await flush();
		expect( item( 'Child one' ) ).toHaveAttribute( 'aria-level', '2' );
	} );

	it( 'reorders with the keyboard and announces each step', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn();
		const { announce } = renderOrbit(
			<TreeList label="Campaigns" items={ items } onMove={ onMove } />
		);
		await user.tab();
		await user.keyboard( ' ' );
		expect( announce ).toHaveBeenLastCalledWith(
			expect.stringContaining( 'Q4 Product launch picked up' ),
			'assertive'
		);
		await user.keyboard( '{ArrowDown}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Q4 Product launch moved to position 2 of 2.',
			'assertive'
		);
		await act( async () => {
			await user.keyboard( ' ' );
		} );
		expect( onMove ).toHaveBeenCalledWith( 'q4', {
			parentId: null,
			index: 1,
		} );

		await user.keyboard( ' {ArrowUp}{Escape}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Move cancelled.',
			'assertive'
		);
		expect( onMove ).toHaveBeenCalledTimes( 1 );
	} );
} );
