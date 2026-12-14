/**
 * Combobox (components/combobox.md).
 *
 * @covers TC-DS-004e 500 people: "pri" filters (case and accent insensitive) fast; first
 *                    match active; Enter selects "Priya Raman" and closes the list
 * @covers TC-DS-004f multiple with two labels: Backspace on the empty input removes the
 *                    last chip and announces it; each chip's remove button is named
 */
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { FormField } from '../FormField';
import { Combobox, filterOptions } from './Combobox';
import type { ComboboxOption } from './Combobox';

const people: ComboboxOption[] = Array.from(
	{ length: 498 },
	( _, index ) => ( {
		value: `u${ index }`,
		label: `Person ${ index }`,
		hint: 'Author',
	} )
);
people.push(
	{ value: 'priya', label: 'Priya Raman', hint: 'Approver' },
	{ value: 'pria', label: 'Príamo Ortiz', hint: 'Editor' }
);

const labels: ComboboxOption[] = [
	{ value: 'pillar', label: 'Pillar' },
	{ value: 'launch', label: 'Product launch' },
	{ value: 'q4', label: 'Q4' },
];

describe( 'Combobox', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'filters 500 people fast and picks the first match with Enter (TC-DS-004e)', async () => {
		const start = performance.now();
		const found = filterOptions( people, 'PRI' );
		expect( performance.now() - start ).toBeLessThan( 50 );
		expect( found.map( ( option ) => option.label ) ).toEqual( [
			'Priya Raman',
			'Príamo Ortiz',
		] );

		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<FormField label="Approver">
				<Combobox
					variant="people"
					options={ people }
					onChange={ onChange }
				/>
			</FormField>
		);
		const input = screen.getByRole( 'combobox', { name: 'Approver' } );
		expect( input ).toHaveAttribute( 'aria-autocomplete', 'list' );
		await user.type( input, 'pri' );
		await flush();
		const options = screen.getAllByRole( 'option' );
		expect( options ).toHaveLength( 2 );
		expect( input ).toHaveAttribute(
			'aria-activedescendant',
			options[ 0 ].id
		);
		await user.keyboard( '{Enter}' );
		expect( onChange ).toHaveBeenCalledWith( 'priya' );
		await flush();
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
		expect( input ).toHaveValue( 'Priya Raman' );
	} );

	it( 'removes the last token with Backspace and announces it (TC-DS-004f)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		const { announce } = renderOrbit(
			<Combobox
				aria-label="Labels"
				multiple
				options={ labels }
				defaultValue={ [ 'pillar', 'launch' ] }
				onChange={ onChange }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Remove Pillar' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Remove Product launch' } )
		).toBeInTheDocument();
		await user.click( screen.getByRole( 'combobox' ) );
		await user.keyboard( '{Backspace}' );
		expect( onChange ).toHaveBeenLastCalledWith( [ 'pillar' ] );
		expect( announce ).toHaveBeenCalledWith(
			'Removed Product launch',
			'polite'
		);
		expect(
			screen.queryByRole( 'button', { name: 'Remove Product launch' } )
		).not.toBeInTheDocument();
		await flush();
	} );

	it( 'adds tokens with Enter, keeps the list open, and moves between tokens with arrows', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Combobox
				aria-label="Labels"
				multiple
				options={ labels }
				onChange={ onChange }
			/>
		);
		const input = screen.getByRole( 'combobox' );
		await user.type( input, 'q' );
		await flush();
		await user.keyboard( '{Enter}' );
		expect( onChange ).toHaveBeenLastCalledWith( [ 'q4' ] );
		expect( input ).toHaveValue( '' );
		expect( screen.getByRole( 'listbox' ) ).toBeInTheDocument();
		await user.keyboard( '{ArrowLeft}' );
		expect(
			screen.getByRole( 'button', { name: 'Remove Q4' } )
		).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		expect( input ).toHaveFocus();
		await flush();
	} );

	it( 'searches remotely with a Searching row, then offers to create', async () => {
		const user = userEvent.setup();
		const load = jest
			.fn()
			.mockResolvedValue( [ { value: 'q4', label: 'Q4' } ] );
		const onCreate = jest
			.fn()
			.mockResolvedValue( { value: 'q5', label: 'Q5 plans' } );
		const onChange = jest.fn();
		renderOrbit(
			<Combobox
				aria-label="Campaign"
				options={ load }
				onCreate={ onCreate }
				onChange={ onChange }
			/>
		);
		await user.type( screen.getByRole( 'combobox' ), 'Q5 plans' );
		expect( screen.getByText( 'Searching…' ) ).toBeInTheDocument();
		const create = await screen.findByRole( 'option', {
			name: 'Create “Q5 plans”',
		} );
		expect( load ).toHaveBeenLastCalledWith(
			'Q5 plans',
			expect.any( AbortSignal )
		);
		await user.click( create );
		await waitFor( () => expect( onChange ).toHaveBeenCalledWith( 'q5' ) );
		expect( onCreate ).toHaveBeenCalledWith( 'Q5 plans' );
		await flush();
	} );

	it( 'shows a retry row when a remote search fails', async () => {
		const user = userEvent.setup();
		let online = false;
		const load = jest.fn( () =>
			online
				? Promise.resolve( [
						{ value: 'priya', label: 'Priya Raman' },
				  ] )
				: Promise.reject( new Error( 'offline' ) )
		);
		renderOrbit( <Combobox aria-label="Owner" options={ load } /> );
		await user.type( screen.getByRole( 'combobox' ), 'pri' );
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			"Couldn't load these items."
		);
		online = true;
		await user.click( screen.getByRole( 'option', { name: /Try again/ } ) );
		expect(
			await screen.findByRole( 'option', { name: /Priya Raman/ } )
		).toBeInTheDocument();
	} );
} );
