/**
 * Board: columns, roving focus, keyboard pick-up and move, "Move to…" and refused moves.
 *
 * @covers TC-DS-009b Space → ↓ Space moves a Draft card to In review, position 2, with
 *        "Picked up …", "Over In review, position 1 of 4" and "Moved to In review,
 *        position 2 of 5"; onMove called once
 * @covers TC-DS-009c Esc puts a picked-up card back; "Move cancelled" announced; onMove
 *        not called
 * @covers TC-DS-009e A rejected onMove snaps the card back, shows an error Toast and
 *        announces assertively
 */
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { flush, renderOrbit } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { Board } from './Board';
import type { BoardCardData, BoardColumnData, BoardProps } from './Board';

const COLUMNS: BoardColumnData[] = [
	{ id: 'draft', title: 'Draft' },
	{ id: 'in-review', title: 'In review' },
	{
		id: 'published',
		title: 'Published',
		accepts: () => true,
	},
];

const card = ( id: string, title: string ): BoardCardData => ( {
	id,
	title,
	reference: `TSK-${ id }`,
} );

const CARDS: Record< string, BoardCardData[] > = {
	draft: [
		card( '1', 'Lumen 3.0 launch FAQ' ),
		card( '2', 'Webinar recap' ),
	],
	'in-review': [
		card( '3', 'Introducing Lumen 3.0' ),
		card( '4', 'Press release' ),
		card( '5', 'Customer story' ),
		card( '6', 'Release notes' ),
	],
	published: [ card( '7', 'Partner newsletter' ) ],
};

function renderBoard( props: Partial< BoardProps > = {} ) {
	return renderOrbit(
		<Board
			label="Tasks by status"
			columns={ COLUMNS }
			cards={ CARDS }
			{ ...props }
		/>
	);
}

const cardEl = ( id: string ) =>
	document.querySelector< HTMLElement >( `[data-board-card="${ id }"]` )!;
const column = ( name: RegExp ) => screen.getByRole( 'region', { name } );

describe( 'Board', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'renders labelled columns as lists with one tab stop', async () => {
		const user = userEvent.setup();
		renderBoard();
		expect(
			screen.getByRole( 'region', { name: 'Tasks by status' } )
		).toBeInTheDocument();
		const review = column( /^In review ?, 4 tasks$/ );
		expect( within( review ).getAllByRole( 'listitem' ) ).toHaveLength( 4 );
		expect(
			screen
				.getAllByRole( 'button' )
				.filter( ( button ) => button.tabIndex === 0 )
		).toHaveLength( 1 );
		await user.tab();
		expect( cardEl( '1' ) ).toHaveFocus();
		await user.keyboard( '{ArrowDown}' );
		expect( cardEl( '2' ) ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		expect( cardEl( '4' ) ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		expect( cardEl( '7' ) ).toHaveFocus();
		await user.keyboard( '{ArrowLeft}' );
		expect( cardEl( '3' ) ).toHaveFocus();
	} );

	it( 'opens a card with Enter', async () => {
		const user = userEvent.setup();
		const onOpen = jest.fn();
		renderBoard( { onOpen } );
		act( () => cardEl( '3' ).focus() );
		await user.keyboard( '{Enter}' );
		expect( onOpen ).toHaveBeenCalledWith(
			expect.objectContaining( { id: '3' } )
		);
	} );

	it( 'moves a card with the keyboard and announces each step (TC-DS-009b)', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const { announce } = renderBoard( { onMove } );
		act( () => cardEl( '1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith(
			'Picked up Lumen 3.0 launch FAQ. Draft, position 1 of 2.'
		);
		await user.keyboard( '{ArrowRight}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over In review, position 1 of 4'
		);
		expect(
			column( /^In review/ ).querySelector( '.eo-board__indicator' )
		).not.toBeNull();
		await user.keyboard( '{ArrowDown}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over In review, position 2 of 4'
		);
		await user.keyboard( ' ' );
		await flush();
		expect( onMove ).toHaveBeenCalledTimes( 1 );
		expect( onMove ).toHaveBeenCalledWith( '1', {
			columnId: 'in-review',
			index: 1,
		} );
		expect( announce ).toHaveBeenCalledWith(
			'Moved to In review, position 2 of 5'
		);
		const items = within( column( /^In review/ ) ).getAllByRole(
			'listitem'
		);
		expect( items ).toHaveLength( 5 );
		expect( items[ 1 ] ).toHaveTextContent( 'Lumen 3.0 launch FAQ' );
		expect( cardEl( '1' ) ).toHaveFocus();
	} );

	it( 'puts a card back with Esc (TC-DS-009c)', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const { announce } = renderBoard( { onMove } );
		act( () => cardEl( '1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect( onMove ).not.toHaveBeenCalled();
		expect( announce ).toHaveBeenLastCalledWith( 'Move cancelled.' );
		expect(
			within( column( /^Draft/ ) ).getAllByRole( 'listitem' )[ 0 ]
		).toHaveTextContent( 'Lumen 3.0 launch FAQ' );
		expect( document.querySelector( '.eo-board__indicator' ) ).toBeNull();
	} );

	it( 'snaps a refused move back with an error toast (TC-DS-009e)', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () =>
			Promise.reject( new Error( 'Needs approval before publishing' ) )
		);
		const { announce } = renderBoard( { onMove } );
		act( () => cardEl( '1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{ArrowRight}{ArrowRight}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over Published, position 1 of 1'
		);
		await user.keyboard( ' ' );
		await flush();
		expect( onMove ).toHaveBeenCalledWith( '1', {
			columnId: 'published',
			index: 0,
		} );
		expect(
			within( column( /^Draft/ ) ).getAllByRole( 'listitem' )[ 0 ]
		).toHaveTextContent( 'Lumen 3.0 launch FAQ' );
		expect(
			screen.getByText( 'Needs approval before publishing' )
		).toBeInTheDocument();
		expect( announce ).toHaveBeenCalledWith(
			'Needs approval before publishing',
			'assertive'
		);
	} );

	it( 'skips columns that refuse the card', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const { announce } = renderBoard( {
			onMove,
			columns: [
				COLUMNS[ 0 ],
				{ ...COLUMNS[ 1 ], accepts: () => false },
				COLUMNS[ 2 ],
			],
		} );
		act( () => cardEl( '1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{ArrowRight}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over Published, position 1 of 1'
		);
		await user.keyboard( '{Escape}' );
		await flush();
	} );

	it( 'offers the same moves in "Move to…" (M)', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		renderBoard( {
			onMove,
			moveMenu: () => [ { label: 'Change date…', onSelect: jest.fn() } ],
		} );
		act( () => cardEl( '1' ).focus() );
		await user.keyboard( 'm' );
		await flush();
		const menu = screen.getByRole( 'menu', { name: 'Move to…' } );
		expect(
			within( menu )
				.getAllByRole( 'menuitem' )
				.map( ( item ) => item.textContent )
		).toEqual( [ 'In review', 'Published', 'Change date…' ] );
		await user.click(
			within( menu ).getByRole( 'menuitem', { name: 'Published' } )
		);
		await flush();
		expect( onMove ).toHaveBeenCalledWith( '1', {
			columnId: 'published',
			index: 1,
		} );
	} );

	it( 'shows collapsed columns as a strip that expands', async () => {
		const user = userEvent.setup();
		const onCollapsedChange = jest.fn();
		renderBoard( {
			onCollapsedChange,
			columns: [
				COLUMNS[ 0 ],
				COLUMNS[ 1 ],
				{ ...COLUMNS[ 2 ], collapsed: true },
			],
		} );
		await user.click(
			screen.getByRole( 'button', {
				name: /^Expand Published ?, 1 task$/,
			} )
		);
		expect( onCollapsedChange ).toHaveBeenCalledWith( 'published', false );
	} );

	it( 'shows empty columns, the empty board and the busy state', () => {
		const { rerender } = renderBoard( {
			cards: { draft: [], 'in-review': [], published: [] },
		} );
		expect( screen.getAllByText( 'No tasks' ) ).toHaveLength( 3 );
		expect( screen.getByText( 'No tasks yet.' ) ).toBeInTheDocument();
		rerender(
			<Board
				label="Tasks by status"
				columns={ COLUMNS }
				cards={ CARDS }
				busy
			/>
		);
		screen
			.getAllByRole( 'list' )
			.forEach( ( list ) =>
				expect( list ).toHaveAttribute( 'aria-busy', 'true' )
			);
	} );
} );
