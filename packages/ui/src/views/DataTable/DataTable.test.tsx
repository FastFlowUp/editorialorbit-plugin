/**
 * DataTable (components/data-table.md), in the lazy `table` chunk (R81).
 *
 * @covers TC-DS-007 Header checkbox: mixed after two rows, all after checking it; "10 selected" announced
 * @covers TC-DS-007b Sort ascending then descending; aria-sort on the th; other headers none
 * @covers TC-DS-007c (unit part) 2,000 rows render virtualised: fewer than 60 rows in the DOM
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { DataTable } from './DataTable';
import type { DataTableColumn, RowSelectionState } from './DataTable';
import { renderOrbit } from '../../../tests/utils/render';

interface Row {
	id: string;
	title: string;
	due: string;
	words: number;
	subRows?: Row[];
}

const makeRows = ( count: number ): Row[] =>
	Array.from( { length: count }, ( _, i ) => ( {
		id: String( i + 1 ),
		title: `Task ${ String( i + 1 ).padStart( 4, '0' ) }`,
		due: `2026-11-${ String( ( ( i * 7 ) % 28 ) + 1 ).padStart( 2, '0' ) }`,
		words: 100 * ( i + 1 ),
	} ) );

const columns: DataTableColumn< Row >[] = [
	{ accessorKey: 'title', header: 'Title' },
	{ accessorKey: 'due', header: 'Due', hideable: true },
	{ accessorKey: 'words', header: 'Words', align: 'end', hideable: true },
];

const bodyTitles = () =>
	screen
		.getAllByRole( 'row' )
		.slice( 1 )
		.map(
			( row ) => within( row ).getAllByRole( 'cell' )[ 0 ].textContent
		);

function SelectableTable( {
	rows,
	onSelectionChange,
}: {
	rows: Row[];
	onSelectionChange?: ( s: RowSelectionState ) => void;
} ) {
	const [ selection, setSelection ] = useState< RowSelectionState >( {} );
	return (
		<DataTable
			caption="Tasks"
			columns={ columns }
			data={ rows }
			getRowId={ ( row ) => row.id }
			selection={ selection }
			onSelectionChange={ ( next ) => {
				setSelection( next );
				onSelectionChange?.( next );
			} }
			bulkActions={ <button type="button">Move to…</button> }
		/>
	);
}

describe( 'DataTable', () => {
	it( 'takes the compact density as a class on its root (R854)', () => {
		const { container, rerender } = renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 2 ) }
			/>
		);
		expect( container.querySelector( '.eo-table' ) ).not.toHaveClass(
			'eo-table--compact'
		);
		rerender(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 2 ) }
				density="compact"
			/>
		);
		expect( container.querySelector( '.eo-table' ) ).toHaveClass(
			'eo-table--compact'
		);
	} );

	it( 'selects all rows from the header checkbox with a mixed state first (TC-DS-007)', async () => {
		const user = userEvent.setup();
		const { announce } = renderOrbit(
			<SelectableTable rows={ makeRows( 10 ) } />
		);
		const all = screen.getByRole( 'checkbox', { name: 'Select all rows' } );
		await user.click(
			screen.getByRole( 'checkbox', { name: 'Select Task 0002' } )
		);
		await user.click(
			screen.getByRole( 'checkbox', { name: 'Select Task 0005' } )
		);
		expect( all ).toBePartiallyChecked();
		expect( screen.getByText( '2 selected' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Move to…' } )
		).toBeInTheDocument();

		await user.click( all );
		expect( all ).toBeChecked();
		screen
			.getAllByRole( 'checkbox', { name: /^Select Task/ } )
			.forEach( ( box ) => expect( box ).toBeChecked() );
		expect( announce ).toHaveBeenLastCalledWith( '10 selected', 'polite' );

		await user.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( all ).not.toBeChecked();
		expect( announce ).toHaveBeenLastCalledWith( '0 selected', 'polite' );
	} );

	it( 'selects a range with Shift + Space and everything with Ctrl + A', async () => {
		const user = userEvent.setup();
		const onSelectionChange = jest.fn();
		renderOrbit(
			<SelectableTable
				rows={ makeRows( 6 ) }
				onSelectionChange={ onSelectionChange }
			/>
		);
		await user.click(
			screen.getByRole( 'checkbox', { name: 'Select Task 0002' } )
		);
		screen.getByRole( 'checkbox', { name: 'Select Task 0004' } ).focus();
		await user.keyboard( '{Shift>} {/Shift}' );
		expect( onSelectionChange ).toHaveBeenLastCalledWith( {
			'2': true,
			'3': true,
			'4': true,
		} );
		await user.keyboard( '{Control>}a{/Control}' );
		expect( screen.getByText( '6 selected' ) ).toBeInTheDocument();
	} );

	it( 'sorts on the header button and sets aria-sort (TC-DS-007b)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 5 ) }
			/>
		);
		const due = screen.getByRole( 'columnheader', { name: 'Due' } );
		const title = screen.getByRole( 'columnheader', { name: 'Title' } );
		expect( due ).toHaveAttribute( 'aria-sort', 'none' );

		await user.click( within( due ).getByRole( 'button' ) );
		expect( due ).toHaveAttribute( 'aria-sort', 'ascending' );
		expect( title ).toHaveAttribute( 'aria-sort', 'none' );
		const dues = () =>
			screen
				.getAllByRole( 'row' )
				.slice( 1 )
				.map(
					( row ) =>
						within( row ).getAllByRole( 'cell' )[ 1 ].textContent
				);
		expect( dues() ).toEqual( [ ...dues() ].sort() );

		await user.click( within( due ).getByRole( 'button' ) );
		expect( due ).toHaveAttribute( 'aria-sort', 'descending' );
		expect( dues() ).toEqual( [ ...dues() ].sort().reverse() );
		expect( title ).toHaveAttribute( 'aria-sort', 'none' );
	} );

	it( 'virtualises more than 200 rows (TC-DS-007c, unit part)', () => {
		// jsdom has no layout: give the scroll box a 600px viewport.
		const height = jest
			.spyOn( HTMLElement.prototype, 'clientHeight', 'get' )
			.mockReturnValue( 600 );
		const width = jest
			.spyOn( HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 1000 );
		renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 2000 ) }
			/>
		);
		const rendered = screen
			.getAllByRole( 'row' )
			.filter( ( row ) => row.querySelector( 'td' ) );
		expect( rendered.length ).toBeGreaterThan( 0 );
		expect( rendered.length ).toBeLessThan( 60 );
		expect( screen.getByRole( 'table' ) ).toHaveAttribute(
			'aria-rowcount',
			'2001'
		);
		height.mockRestore();
		width.mockRestore();
	} );

	it( 'renders 200 rows without virtualising', () => {
		renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 200 ) }
			/>
		);
		expect( screen.getAllByRole( 'row' ) ).toHaveLength( 201 );
	} );

	it( 'hides and shows columns from the Columns picker', async () => {
		const user = userEvent.setup();
		const onColumnVisibilityChange = jest.fn();
		renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 3 ) }
				onColumnVisibilityChange={ onColumnVisibilityChange }
			/>
		);
		await user.click( screen.getByRole( 'button', { name: 'Columns' } ) );
		await user.click(
			await screen.findByRole( 'checkbox', { name: 'Words' } )
		);
		expect( onColumnVisibilityChange ).toHaveBeenLastCalledWith( {
			words: false,
		} );
		expect(
			screen.queryByRole( 'columnheader', { name: 'Words' } )
		).not.toBeInTheDocument();
	} );

	it( 'expands hierarchy rows from the chevron with → and ←', async () => {
		const user = userEvent.setup();
		const rows = makeRows( 2 );
		rows[ 0 ].subRows = [
			{ id: '1a', title: 'Sub task', due: '2026-11-02', words: 5 },
		];
		renderOrbit(
			<DataTable
				caption="Campaigns"
				columns={ columns }
				data={ rows }
				getSubRows={ ( row ) => row.subRows }
			/>
		);
		const expand = screen.getByRole( 'button', { name: 'Expand' } );
		expect( expand ).toHaveAttribute( 'aria-expanded', 'false' );
		expand.focus();
		await user.keyboard( '{ArrowRight}' );
		expect( screen.getByText( 'Sub task' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Collapse' } )
		).toHaveAttribute( 'aria-expanded', 'true' );
		await user.keyboard( '{ArrowLeft}' );
		expect( screen.queryByText( 'Sub task' ) ).not.toBeInTheDocument();
		expect( bodyTitles() ).toHaveLength( 2 );
	} );

	it( 'takes controlled open rows, names the chevron and sets aria-level', async () => {
		const user = userEvent.setup();
		const rows = makeRows( 1 );
		rows[ 0 ].subRows = [
			{ id: '1a', title: 'Sub task', due: '2026-11-02', words: 5 },
		];
		const changes: unknown[] = [];
		function Controlled() {
			const [ open, setOpen ] = useState< Record< string, boolean > >( {
				'1': true,
			} );
			return (
				<DataTable
					caption="Campaigns"
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => row.id }
					getSubRows={ ( row ) => row.subRows }
					expanded={ open }
					onExpandedChange={ ( next ) => {
						changes.push( next );
						setOpen( next as Record< string, boolean > );
					} }
					getExpanderLabel={ ( row, isOpen ) =>
						`${ isOpen ? 'Collapse' : 'Expand' } ${ row.title }`
					}
				/>
			);
		}
		renderOrbit( <Controlled /> );
		expect( screen.getByText( 'Sub task' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Sub task' ).closest( 'tr' )
		).toHaveAttribute( 'aria-level', '2' );
		// ARIA allows `aria-level` on rows only inside a treegrid (axe aria-conditional-attr).
		expect( screen.getByRole( 'treegrid' ) ).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Collapse Task 0001' } )
		);
		expect( changes ).toEqual( [ {} ] );
		expect( screen.queryByText( 'Sub task' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Expand Task 0001' } )
		).toBeInTheDocument();
	} );

	it( 'keeps the header for busy, empty and error bodies', () => {
		const { rerender, container } = renderOrbit(
			<DataTable caption="Tasks" columns={ columns } data={ [] } busy />
		);
		expect( screen.getByRole( 'table' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect(
			container.querySelectorAll( '.eo-table__row--skeleton' )
		).toHaveLength( 6 );

		rerender(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ [] }
				empty="No tasks match these filters."
			/>
		);
		const cell = screen
			.getByText( 'No tasks match these filters.' )
			.closest( 'td' )!;
		expect( cell ).toHaveAttribute( 'colspan', '3' );
		expect( screen.getAllByRole( 'columnheader' ) ).toHaveLength( 3 );

		rerender(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 2 ) }
				error="Couldn't load tasks."
			/>
		);
		expect(
			screen.getByText( "Couldn't load tasks." )
		).toBeInTheDocument();
		expect( screen.queryByText( 'Task 0001' ) ).not.toBeInTheDocument();
	} );

	it( 'locks rows that cannot be selected, with the reason', () => {
		renderOrbit(
			<DataTable
				caption="Tasks"
				columns={ columns }
				data={ makeRows( 2 ) }
				getRowId={ ( row ) => row.id }
				onSelectionChange={ () => {} }
				getRowDisabledReason={ ( row ) =>
					row.id === '2'
						? 'Scheduled tasks can’t be moved.'
						: undefined
				}
			/>
		);
		const locked = screen.getByRole( 'checkbox', {
			name: 'Select Task 0002',
		} );
		expect( locked ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( locked ).toHaveAccessibleDescription(
			/Scheduled tasks can’t be moved/
		);
	} );

	it( 'names its scroll region and caption', () => {
		renderOrbit(
			<DataTable
				caption="Activity log"
				columns={ columns }
				data={ makeRows( 1 ) }
			/>
		);
		expect(
			screen.getByRole( 'region', { name: 'Activity log' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'table', { name: 'Activity log' } )
		).toBeInTheDocument();
	} );

	it( 'lets a wrap column wrap with its minimum width', () => {
		renderOrbit(
			<DataTable
				caption="Fields"
				columns={ [
					{ accessorKey: 'title', header: 'Title' },
					{
						accessorKey: 'due',
						header: 'Used on',
						wrap: true,
						minWidth: 160,
					},
				] }
				data={ makeRows( 1 ) }
			/>
		);
		const cell = screen.getByRole( 'cell', { name: '2026-11-01' } );
		expect( cell ).toHaveClass( 'eo-table__cell--wrap' );
		expect( cell ).toHaveStyle( { minWidth: '160px' } );
		expect(
			screen.getByRole( 'columnheader', { name: 'Used on' } )
		).toHaveClass( 'eo-table__header--wrap' );
		expect(
			screen.getByRole( 'cell', { name: 'Task 0001' } )
		).not.toHaveClass( 'eo-table__cell--wrap' );
	} );

	it( 'hides a hideBelow column while its box is narrower (R307)', () => {
		const width = jest
			.spyOn( HTMLElement.prototype, 'clientWidth', 'get' )
			.mockReturnValue( 600 );
		const view = ( min: number ) => (
			<DataTable
				caption="Campaigns"
				columns={ [
					{ accessorKey: 'title', header: 'Title' },
					{ accessorKey: 'due', header: 'Owner', hideBelow: min },
				] }
				data={ makeRows( 1 ) }
			/>
		);
		const { rerender } = renderOrbit( view( 800 ) );
		expect(
			screen.queryByRole( 'columnheader', { name: 'Owner' } )
		).not.toBeInTheDocument();
		rerender( view( 500 ) );
		expect(
			screen.getByRole( 'columnheader', { name: 'Owner' } )
		).toBeInTheDocument();
		width.mockRestore();
	} );
} );
