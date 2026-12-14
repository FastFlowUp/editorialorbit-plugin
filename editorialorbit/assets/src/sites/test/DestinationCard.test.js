/*
 * This site as a destination (M2-T46, M2-T54; EO-HUB-020, SCR-HUB-08).
 *
 * @covers TC-HUB-020p (unit part) a paired full-plugin site can paste a code from another main
 *         site; the answer `switch_pending` puts `&view=switch` in the address.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { DestinationCard } from '../DestinationCard';

jest.mock( '../SwitchPanel', () => ( {
	SwitchPanel: () => <div data-testid="switch">Switch main site?</div>,
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const { Children, cloneElement, isValidElement } =
			jest.requireActual( 'react' );
		const toast = { show: jest.fn() };
		let next = 0;
		return {
			useToast: () => toast,
			Banner: ( { children } ) => <div role="status">{ children }</div>,
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Card: ( { title, children } ) => (
				<section aria-label={ title }>{ children }</section>
			),
			DescriptionList: () => null,
			Dialog: () => null,
			FormField: ( { label, children } ) => {
				next += 1;
				const id = `wpt_e2ea_field_${ next }`;
				return (
					<div>
						<label htmlFor={ id }>{ label }</label>
						{ Children.map( children, ( child ) =>
							isValidElement( child )
								? cloneElement( child, { id } )
								: child
						) }
					</div>
				);
			},
			Select: ( { id, value, options, onChange } ) => (
				<select
					id={ id }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					{ options.map( ( o ) => (
						<option key={ o.value } value={ o.value }>
							{ o.label }
						</option>
					) ) }
				</select>
			),
			Textarea: ( { id, value, onChange } ) => (
				<textarea
					id={ id }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				/>
			),
			Toggle: () => null,
		};
	},
	{ virtual: true }
);

const PAIRED = {
	paired: true,
	switch_pending: false,
	master: {
		name: 'Lumen',
		url: 'https://lumen.test',
		paired_at: '2026-12-01T09:00:00Z',
		acts_as_user: { id: 7, name: 'wpt_e2ea_bot' },
	},
	users: [ { id: 7, name: 'wpt_e2ea_bot' } ],
};

describe( 'DestinationCard on a paired site', () => {
	beforeEach( () => {
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=eorb-settings&tab=sites'
		);
	} );

	it( 'takes a code from another main site and opens the switch view at its own address', async () => {
		let pending = false;
		const api = jest.fn( async ( route, options = {} ) => {
			if ( route === '/pairing' && options.method === 'POST' ) {
				pending = true;
				return { switch_pending: true };
			}
			return { ...PAIRED, switch_pending: pending };
		} );

		await act( async () => {
			render( <DestinationCard api={ api } /> );
		} );

		expect( screen.getByText( 'Use a different main site' ) ).toBeTruthy();
		fireEvent.change( screen.getByLabelText( 'Connection code' ), {
			target: { value: 'wpt_e2ea_labs_code' },
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Connect to the main site',
				} )
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/pairing', {
			method: 'POST',
			data: { code: 'wpt_e2ea_labs_code', acts_as_user_id: 7 },
		} );
		expect( screen.getByTestId( 'switch' ) ).toBeTruthy();
		// While the switch waits, there is no second code form.
		expect( screen.queryByText( 'Use a different main site' ) ).toBeNull();
		expect( window.location.search ).toContain( 'view=switch' );
	} );

	it( 'drops view=switch from the address once nothing waits', async () => {
		window.history.replaceState(
			{},
			'',
			'/wp-admin/admin.php?page=eorb-settings&tab=sites&view=switch'
		);
		const api = jest.fn( async () => PAIRED );
		await act( async () => {
			render( <DestinationCard api={ api } /> );
		} );
		expect( window.location.search ).not.toContain( 'view=' );
		expect( window.location.search ).toContain( 'tab=sites' );
	} );
} );
