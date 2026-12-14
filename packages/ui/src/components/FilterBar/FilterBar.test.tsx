/**
 * FilterBar, FilterChip and FilterPanel (components/filter-bar.md).
 *
 * @covers TC-DS-007e Clear filters removes both chips, onChange({}) once, focus to "Add filter", "Filters cleared" announced
 */
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { FilterBar, filterValueText } from './FilterBar';
import type { FilterDef, FilterValue } from './FilterBar';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { defaultMessages } from '../../provider/messages';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { OrbitProvider } from '../../provider/OrbitProvider';

const filters: FilterDef[] = [
	{
		id: 'status',
		label: 'Status',
		type: 'multiple',
		options: [
			{ value: 'draft', label: 'Draft' },
			{ value: 'in-review', label: 'In review' },
		],
	},
	{
		id: 'campaign',
		label: 'Campaign',
		type: 'single',
		options: [ { value: '3', label: 'Launch week' } ],
	},
	{ id: 'overdue', label: 'Overdue only', type: 'boolean' },
];

function Controlled( {
	initial,
	onChange,
	...rest
}: {
	initial: Record< string, FilterValue >;
	onChange?: ( value: Record< string, FilterValue > ) => void;
	resultCount?: number;
	onSearchChange?: ( search: string ) => void;
} ) {
	const [ value, setValue ] = useState( initial );
	return (
		<FilterBar
			aria-label="Filter tasks"
			filters={ filters }
			value={ value }
			onChange={ ( next ) => {
				onChange?.( next );
				setValue( next );
			} }
			{ ...rest }
		/>
	);
}

describe( 'FilterBar', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'clears every filter at once and moves focus to Add filter (TC-DS-007e)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		const { announce } = renderOrbit(
			<Controlled
				initial={ { status: [ 'in-review' ], campaign: '3' } }
				onChange={ onChange }
			/>
		);
		expect(
			screen.getByRole( 'search', { name: 'Filter tasks' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Status: In review, change' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', {
				name: 'Campaign: Launch week, change',
			} )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Clear filters' } )
		);
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( {} );
		expect(
			screen.queryByRole( 'button', { name: /change$/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Add filter' } )
		).toHaveFocus();
		expect( announce ).toHaveBeenCalledWith( 'Filters cleared', 'polite' );
		expect(
			screen.queryByRole( 'button', { name: 'Clear filters' } )
		).not.toBeInTheDocument();
		await flush();
	} );

	it( 'removes a chip with Backspace or its ✕', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Controlled
				initial={ { status: [ 'in-review', 'draft' ], overdue: true } }
				onChange={ onChange }
			/>
		);
		const chip = screen.getByRole( 'button', {
			name: 'Status: 2 selected, change',
		} );
		act( () => chip.focus() );
		await user.keyboard( '{Backspace}' );
		await flush();
		expect( onChange ).toHaveBeenLastCalledWith( { overdue: true } );
		await user.click(
			screen.getByRole( 'button', { name: 'Remove Overdue only filter' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( {} );
		await flush();
	} );

	it( 'adds a filter from the menu and edits it in the chip popover', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit( <Controlled initial={ {} } onChange={ onChange } /> );
		await user.click(
			screen.getByRole( 'button', { name: 'Add filter' } )
		);
		await flush();
		await user.click( screen.getByRole( 'menuitem', { name: 'Status' } ) );
		await flush();
		await flush();
		const dialog = await screen.findByRole( 'dialog', { name: 'Status' } );
		expect( dialog ).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'checkbox', { name: 'In review' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( {
			status: [ 'in-review' ],
		} );
		expect(
			screen.getByRole( 'button', { name: 'Status: In review, change' } )
		).toBeInTheDocument();
	} );

	it( 'focuses search with "/", debounces it and announces the result count', async () => {
		jest.useFakeTimers();
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		const onSearchChange = jest.fn();
		const { rerender, announce } = renderOrbit(
			<Controlled
				initial={ {} }
				onSearchChange={ onSearchChange }
				resultCount={ 20 }
			/>
		);
		await user.keyboard( '/' );
		const search = screen.getByRole( 'searchbox' );
		expect( search ).toHaveFocus();
		await user.keyboard( 'faq' );
		expect( onSearchChange ).not.toHaveBeenCalled();
		act( () => {
			jest.advanceTimersByTime( 250 );
		} );
		expect( onSearchChange ).toHaveBeenCalledWith( 'faq' );
		expect( onSearchChange ).toHaveBeenCalledTimes( 1 );
		rerender(
			<Controlled
				initial={ {} }
				onSearchChange={ onSearchChange }
				resultCount={ 12 }
			/>
		);
		expect( announce ).toHaveBeenCalledWith( '12 results', 'polite' );
		jest.useRealTimers();
	} );

	it( 'formats chip values', () => {
		const dates = createIntlDateAdapter( {
			locale: 'en-GB',
			timeZone: 'UTC',
		} );
		expect(
			filterValueText(
				{ id: 'due', label: 'Due', type: 'date-range' },
				{ from: '2026-11-01', to: '2026-11-09' },
				defaultMessages,
				dates
			)
		).toBe( '1 Nov 2026 – 9 Nov 2026' );
		expect(
			filterValueText(
				{ id: 'words', label: 'Word count', type: 'number-range' },
				{ from: 500 },
				defaultMessages,
				dates
			)
		).toBe( '≥ 500' );
	} );

	it( 'opens the Filters panel with F, grouped, with the count on the trigger', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<FilterBar
				panel
				filters={ filters }
				value={ { status: [ 'draft' ] } }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Filters (1)' } )
		).toBeInTheDocument();
		await user.keyboard( 'f' );
		await waitFor( () =>
			expect(
				screen.getByRole( 'dialog', { name: 'Filters' } )
			).toBeInTheDocument()
		);
		expect(
			screen.getByRole( 'checkbox', { name: 'Draft' } )
		).toBeChecked();
	} );

	it( 'ignores "/" and F when single-key shortcuts are off (WCAG 2.1.4)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<OrbitProvider shortcutsEnabled={ false }>
				<FilterBar
					panel
					filters={ filters }
					value={ {} }
					onChange={ () => {} }
					onSearchChange={ () => {} }
				/>
			</OrbitProvider>
		);
		await user.keyboard( '/' );
		expect( screen.getByRole( 'searchbox' ) ).not.toHaveFocus();
		await user.keyboard( 'f' );
		await flush();
		expect(
			screen.queryByRole( 'dialog', { name: 'Filters' } )
		).not.toBeInTheDocument();
	} );
} );
