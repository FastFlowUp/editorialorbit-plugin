/**
 * Drawer (components/drawer.md).
 *
 * @covers TC-DS-005b A drawer with a changed field asks "Discard changes?" on Esc; "Keep
 *                    editing" keeps it open; "Discard" closes and returns focus to the opener
 */
import { act, fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { Button } from '../../primitives/Button';
import { Input } from '../../primitives/Input';
import { FormField } from '../FormField';
import { Drawer } from './Drawer';
import type { DrawerProps } from './Drawer';

function Opener( {
	children,
	...props
}: Partial< DrawerProps > & { children?: ReactNode } ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button onClick={ () => setOpen( true ) }>Open drawer</Button>
			<Button>Page link</Button>
			<Drawer
				title="Check connection"
				{ ...props }
				open={ open }
				onOpenChange={ setOpen }
			>
				{ children }
			</Drawer>
		</>
	);
}

const field = (
	<FormField label="Site name">
		<Input />
	</FormField>
);

describe( 'Drawer', () => {
	it( 'asks to discard edits on Esc, keeps editing or discards (TC-DS-005b)', async () => {
		const user = userEvent.setup();
		renderOrbit( <Opener>{ field }</Opener> );
		const opener = screen.getByRole( 'button', { name: 'Open drawer' } );
		await user.click( opener );
		await flush();
		const input = screen.getByRole( 'textbox', { name: 'Site name' } );
		// Forms: focus moves to the first field.
		expect( input ).toHaveFocus();
		await user.type( input, 'Lumen blog' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect(
			screen.getByRole( 'group', { name: 'Discard changes?' } )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Check connection' } )
		).toBeInTheDocument();
		expect( input ).toHaveValue( 'Lumen blog' );
		await user.keyboard( '{Escape}' );
		await flush();
		await user.click( screen.getByRole( 'button', { name: 'Discard' } ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
	} );

	it( 'closes at once after edits when guardChanges is off (content that applies live, like Filters)', async () => {
		const user = userEvent.setup();
		renderOrbit( <Opener guardChanges={ false }>{ field }</Opener> );
		await user.click(
			screen.getByRole( 'button', { name: 'Open drawer' } )
		);
		await flush();
		await user.type(
			screen.getByRole( 'textbox', { name: 'Site name' } ),
			'Lumen blog'
		);
		await user.keyboard( '{Escape}' );
		await flush();
		expect(
			screen.queryByRole( 'group', { name: 'Discard changes?' } )
		).not.toBeInTheDocument();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'closes at once without edits, from Esc or Close, and returns focus', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener title="Notifications" size="sm">
				<p>No notifications yet.</p>
			</Opener>
		);
		const opener = screen.getByRole( 'button', { name: 'Open drawer' } );
		await user.click( opener );
		await flush();
		const drawer = screen.getByRole( 'dialog', { name: 'Notifications' } );
		expect( drawer ).toHaveAttribute( 'aria-modal', 'true' );
		expect( drawer ).toHaveClass( 'eo-drawer--sm' );
		expect( drawer.closest( '.eo-portal' ) ).not.toBeNull();
		// Lists: focus moves to the title.
		expect(
			screen.getByRole( 'heading', { name: 'Notifications', level: 2 } )
		).toHaveFocus();
		// Tab stays inside a modal drawer.
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'Close' } ) ).toHaveFocus();
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'Close' } ) ).toHaveFocus();
		// Esc closes the top layer only: first Close's tooltip, then the drawer.
		await user.keyboard( '{Escape}' );
		await flush();
		await user.keyboard( '{Escape}' );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
		await user.click( opener );
		await flush();
		await user.click( screen.getByRole( 'button', { name: 'Close' } ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
	} );

	it( 'renders a non-modal complementary region and moves focus with F6', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener title="Filters" modal={ false }>
				<Button>Status</Button>
			</Opener>
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Open drawer' } )
		);
		await flush();
		const region = screen.getByRole( 'complementary', { name: 'Filters' } );
		expect( region ).not.toHaveAttribute( 'aria-modal' );
		// Its header is not a banner landmark nested in the region.
		expect( screen.queryByRole( 'banner' ) ).not.toBeInTheDocument();
		expect( document.querySelector( '.eo-drawer-backdrop' ) ).toBeNull();
		// The page stays usable.
		const page = screen.getByRole( 'button', { name: 'Page link' } );
		act( () => page.focus() );
		expect( screen.getByRole( 'complementary' ) ).toBeInTheDocument();
		fireEvent.keyDown( page, { key: 'F6' } );
		expect(
			screen.getByRole( 'heading', { name: 'Filters' } )
		).toHaveFocus();
		fireEvent.keyDown( page.ownerDocument.activeElement as Element, {
			key: 'F6',
		} );
		expect( page ).toHaveFocus();
	} );

	it( 'shows the toolbar and a sticky footer', async () => {
		renderOrbit(
			<Drawer
				open
				title="blog.lumen.com settings"
				toolbar={ <span>Toolbar</span> }
				footer={ <Button variant="primary">Save settings</Button> }
			>
				Body
			</Drawer>
		);
		await flush();
		const drawer = screen.getByRole( 'dialog' );
		expect(
			drawer.querySelector( '.eo-drawer__toolbar' )
		).toHaveTextContent( 'Toolbar' );
		expect( drawer.querySelector( 'footer' ) ).toContainElement(
			screen.getByRole( 'button', { name: 'Save settings' } )
		);
	} );

	it( 'keeps the open drawer in the URL with urlKey', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-plan'
		);
		const user = userEvent.setup();
		renderOrbit( <Opener title="Filters" urlKey="filters" /> );
		await user.click(
			screen.getByRole( 'button', { name: 'Open drawer' } )
		);
		await flush();
		expect( window.location.search ).toBe(
			'?page=eorb-plan&panel=filters'
		);
		await user.click( screen.getByRole( 'button', { name: 'Close' } ) );
		await flush();
		expect( window.location.search ).toBe( '?page=eorb-plan' );
	} );

	it( 'opens from the URL when uncontrolled', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?panel=filters'
		);
		renderOrbit( <Drawer title="Filters" urlKey="filters" /> );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Filters' } )
		).toBeInTheDocument();
		window.history.replaceState( null, '', '/' );
	} );

	it( 'copies the root direction and shows a back arrow under 782px', async () => {
		const matchMedia = jest.fn( () => ( {
			matches: true,
			addEventListener: jest.fn(),
			removeEventListener: jest.fn(),
		} ) );
		Object.defineProperty( window, 'matchMedia', {
			configurable: true,
			value: matchMedia,
		} );
		renderOrbit( <Drawer open title="Filters" />, { dir: 'rtl' } );
		await flush();
		const drawer = screen.getByRole( 'dialog' );
		expect( drawer ).toHaveAttribute( 'dir', 'rtl' );
		expect( drawer ).toHaveClass( 'eo-drawer--mobile' );
		expect( matchMedia ).toHaveBeenCalledWith( '(max-width: 781px)' );
		expect(
			drawer.querySelector( '.eo-drawer__back' )
		).toHaveAccessibleName( 'Close' );
		expect( drawer.querySelector( '.eo-drawer__close' ) ).toBeNull();
		delete ( window as { matchMedia?: unknown } ).matchMedia;
	} );
} );
