/**
 * SideNav (components/side-nav.md).
 *
 * @covers TC-DS-008f SideNav marks the current item; operated with the keyboard
 */
import { fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit } from '../../../tests/utils/render';
import { SideNav } from './SideNav';
import type { SideNavGroup } from './SideNav';

const groups: SideNavGroup[] = [
	{
		label: 'Workspace',
		items: [
			{ id: 'general', label: 'General', href: '#general' },
			{ id: 'brand', label: 'Brand rules', href: '#brand', cloud: true },
		],
	},
	{
		label: 'Publishing',
		items: [
			{
				id: 'sites',
				label: 'Sites & feeds',
				href: '#sites',
				children: [
					{ id: 'site-1', label: 'lumen.com', href: '#site-1' },
				],
			},
		],
	},
	{ label: 'Intelligence', items: [] },
];

function mockWidth( narrow: boolean ) {
	window.matchMedia = jest.fn().mockImplementation( ( query: string ) => ( {
		matches: narrow,
		media: query,
		addEventListener: jest.fn(),
		removeEventListener: jest.fn(),
	} ) );
}

describe( 'SideNav', () => {
	const original = window.matchMedia;
	afterEach( () => {
		window.matchMedia = original;
	} );

	it( 'groups links under headings and marks the current item (TC-DS-008f)', async () => {
		const user = userEvent.setup();
		renderOrbit( <SideNav groups={ groups } currentId="general" /> );
		const nav = screen.getByRole( 'navigation', { name: 'Settings' } );
		expect(
			within( nav )
				.getAllByRole( 'heading', { level: 2 } )
				.map( ( h ) => h.textContent )
		).toEqual( [ 'Workspace', 'Publishing' ] );
		const general = screen.getByRole( 'link', { name: 'General' } );
		expect( general ).toHaveAttribute( 'aria-current', 'page' );
		expect(
			screen.getByRole( 'link', { name: /Brand rules/ } )
		).toHaveTextContent( 'Cloud' );
		// Children show only under the current item.
		expect(
			screen.queryByRole( 'link', { name: 'lumen.com' } )
		).not.toBeInTheDocument();
		await user.tab();
		expect( general ).toHaveFocus();
		await user.tab();
		expect(
			screen.getByRole( 'link', { name: /Brand rules/ } )
		).toHaveFocus();
	} );

	it( 'shows nested items under the current item', () => {
		renderOrbit( <SideNav groups={ groups } currentId="site-1" /> );
		expect(
			screen.getByRole( 'link', { name: 'lumen.com' } )
		).toHaveAttribute( 'aria-current', 'page' );
	} );

	it( 'lets the page block navigation', async () => {
		const user = userEvent.setup();
		const onNavigate = jest.fn( ( _id, event ) => event.preventDefault() );
		renderOrbit(
			<SideNav
				groups={ groups }
				currentId="general"
				onNavigate={ onNavigate }
			/>
		);
		await user.click( screen.getByRole( 'link', { name: /Brand rules/ } ) );
		expect( onNavigate ).toHaveBeenCalledWith( 'brand', expect.anything() );
	} );

	it( 'collapses to a labelled select with groups when narrow', () => {
		mockWidth( true );
		const onNavigate = jest.fn( ( _id, event ) => event.preventDefault() );
		renderOrbit(
			<SideNav
				groups={ groups }
				currentId="general"
				onNavigate={ onNavigate }
			/>
		);
		const select = screen.getByRole( 'combobox', {
			name: 'Settings section',
		} );
		expect( select ).toHaveValue( 'general' );
		expect( select.querySelectorAll( 'optgroup' ) ).toHaveLength( 2 );
		fireEvent.change( select, { target: { value: 'site-1' } } );
		expect( onNavigate ).toHaveBeenCalledWith(
			'site-1',
			expect.anything()
		);
	} );
} );
