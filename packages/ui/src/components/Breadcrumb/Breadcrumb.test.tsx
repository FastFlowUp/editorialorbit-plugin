/**
 * Breadcrumb (components/breadcrumb.md).
 *
 * @covers TC-DS-008f Breadcrumb in `<nav aria-label>` with `aria-current="page"`; keyboard
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { Breadcrumb } from './Breadcrumb';

describe( 'Breadcrumb', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'is a labelled nav with an ordered list and the current item (TC-DS-008f)', () => {
		renderOrbit(
			<Breadcrumb
				items={ [
					{
						label: 'Q4 Product Launch',
						href: '#cpn-12',
						color: 'violet',
					},
					{ label: 'Launch week' },
				] }
			/>
		);
		const nav = screen.getByRole( 'navigation', { name: 'Breadcrumb' } );
		expect( nav.querySelector( 'ol' ) ).not.toBeNull();
		expect(
			screen.getByRole( 'link', { name: 'Q4 Product Launch' } )
		).toHaveAttribute( 'href', '#cpn-12' );
		expect( screen.getByText( 'Launch week' ) ).toHaveAttribute(
			'aria-current',
			'page'
		);
		nav.querySelectorAll( '.eo-breadcrumb__separator' ).forEach( ( sep ) =>
			expect( sep ).toHaveAttribute( 'aria-hidden', 'true' )
		);
	} );

	it( 'ends at the parent without the current item, and renders nothing when empty', () => {
		const { container, rerender } = renderOrbit(
			<Breadcrumb
				withCurrent={ false }
				items={ [ { label: 'Q4 Product Launch', href: '#cpn-12' } ] }
			/>
		);
		expect( container.querySelector( '[aria-current]' ) ).toBeNull();
		expect( screen.getByRole( 'link' ) ).toBeInTheDocument();
		rerender( <Breadcrumb items={ [] } /> );
		expect( screen.queryByRole( 'navigation' ) ).not.toBeInTheDocument();
	} );

	it( 'shows ancestors without access as text', () => {
		renderOrbit(
			<Breadcrumb
				items={ [ { label: 'CPN-12' }, { label: 'Launch week' } ] }
			/>
		);
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'CPN-12' ) ).toBeInTheDocument();
	} );

	it( 'collapses deep paths into a menu reachable with the keyboard', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Breadcrumb
				items={ [
					{ label: 'Q4 Product Launch', href: '#1' },
					{ label: 'EMEA launch', href: '#2' },
					{ label: 'Germany', href: '#3' },
					{ label: 'Berlin', href: '#4' },
					{ label: 'Launch week' },
				] }
			/>
		);
		expect( screen.queryByText( 'EMEA launch' ) ).not.toBeInTheDocument();
		await user.tab();
		expect(
			screen.getByRole( 'link', { name: 'Q4 Product Launch' } )
		).toHaveFocus();
		await user.tab();
		const more = screen.getByRole( 'button', {
			name: 'Show hidden levels',
		} );
		expect( more ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		await flush();
		expect(
			screen.getByRole( 'menuitem', { name: 'EMEA launch' } )
		).toHaveFocus();
		expect(
			screen.getByRole( 'menuitem', { name: 'Germany' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Berlin' } )
		).toBeInTheDocument();
	} );

	it( 'truncates names over 32 characters and keeps the full name', () => {
		renderOrbit(
			<Breadcrumb
				items={ [
					{
						label: 'A very long campaign name that goes on and on',
						href: '#1',
					},
					{ label: 'Launch week' },
				] }
			/>
		);
		const link = screen.getByRole( 'link', {
			name: 'A very long campaign name that goes on and on',
		} );
		expect( link.textContent?.endsWith( '…' ) ).toBe( true );
		expect( link.textContent?.length ).toBeLessThanOrEqual( 32 );
	} );

	it( 'renders an item’s own control in place of its link (task page campaign picker)', () => {
		renderOrbit(
			<Breadcrumb
				withCurrent={ false }
				items={ [
					{
						label: 'Launch week',
						href: '#cpn-14',
						control: <button type="button">Launch week</button>,
					},
				] }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Launch week' } )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );
} );
