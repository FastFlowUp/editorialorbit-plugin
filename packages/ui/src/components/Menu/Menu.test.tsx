/**
 * Menu (components/menu.md).
 *
 * @covers TC-DS-005c Copy link, History, Delete task: Enter opens on the first item;
 *                    arrows wrap; "h" jumps to History; Esc closes and returns focus
 */
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { IconMore } from '../../icons';
import { IconButton } from '../../primitives/IconButton';
import { ToastRegion } from '../Toast';
import {
	Menu,
	MenuButton,
	MenuItem,
	MenuItemCheckbox,
	MenuSeparator,
} from './Menu';

const more = <IconButton icon={ IconMore } label="More" tooltip={ false } />;

describe( 'Menu', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'opens, wraps, jumps by letter and returns focus (TC-DS-005c)', async () => {
		const user = userEvent.setup();
		const onDelete = jest.fn();
		renderOrbit(
			<Menu trigger={ more } placement="bottom-end">
				<MenuItem>Copy link</MenuItem>
				<MenuItem>History</MenuItem>
				<MenuSeparator />
				<MenuItem tone="danger" onSelect={ onDelete }>
					Delete task
				</MenuItem>
			</Menu>
		);
		const trigger = screen.getByRole( 'button', { name: 'More' } );
		expect( trigger ).toHaveAttribute( 'aria-haspopup', 'menu' );
		await user.tab();
		expect( trigger ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		await flush();
		const menu = screen.getByRole( 'menu' );
		expect( menu.closest( '.eo-portal' ) ).not.toBeNull();
		expect( trigger ).toHaveAttribute( 'aria-expanded', 'true' );
		expect(
			screen.getByRole( 'menuitem', { name: 'Copy link' } )
		).toHaveFocus();
		await user.keyboard( '{ArrowDown}{ArrowDown}{ArrowDown}' );
		expect(
			screen.getByRole( 'menuitem', { name: 'Copy link' } )
		).toHaveFocus();
		await user.keyboard( 'h' );
		expect(
			screen.getByRole( 'menuitem', { name: 'History' } )
		).toHaveFocus();
		await user.keyboard( '{Escape}' );
		await flush();
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
		expect( trigger ).toHaveFocus();
		expect( onDelete ).not.toHaveBeenCalled();
	} );

	it( 'runs an item and closes; ↑ opens on the last item', async () => {
		const user = userEvent.setup();
		const onCopy = jest.fn();
		renderOrbit(
			<Menu
				trigger={ <MenuButton>Preview</MenuButton> }
				items={ [
					{ label: 'Copy link', onSelect: onCopy, shortcut: [ 'C' ] },
					'separator',
					{
						group: 'Share',
						items: [ { label: 'Share preview link' } ],
					},
				] }
			/>
		);
		const trigger = screen.getByRole( 'button', { name: 'Preview' } );
		act( () => trigger.focus() );
		await user.keyboard( '{ArrowUp}' );
		await flush();
		expect(
			screen.getByRole( 'menuitem', { name: 'Share preview link' } )
		).toHaveFocus();
		expect( screen.getByRole( 'group', { name: 'Share' } ) ).toBeVisible();
		await user.click(
			screen.getByRole( 'menuitem', { name: /Copy link/ } )
		);
		expect( onCopy ).toHaveBeenCalledTimes( 1 );
		await flush();
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
	} );

	it( 'keeps the menu open with a Spinner while an async item runs, then toasts a failure', async () => {
		const user = userEvent.setup();
		let reject: ( reason: Error ) => void = () => {};
		renderOrbit(
			<>
				<Menu trigger={ more }>
					<MenuItem
						onSelect={ () =>
							new Promise< void >( ( _, fail ) => {
								reject = fail;
							} )
						}
					>
						Duplicate
					</MenuItem>
				</Menu>
				<ToastRegion />
			</>
		);
		await user.click( screen.getByRole( 'button', { name: 'More' } ) );
		await flush();
		const item = screen.getByRole( 'menuitem', { name: /Duplicate/ } );
		await user.click( item );
		expect( item ).toHaveAttribute( 'aria-busy', 'true' );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
		reject( new Error( "Couldn't duplicate the task. Try again." ) );
		await flush();
		await waitFor( () =>
			expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument()
		);
		expect(
			await screen.findAllByText(
				"Couldn't duplicate the task. Try again."
			)
		).not.toHaveLength( 0 );
	} );

	it( 'keeps disabled items focusable and does not run them', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		renderOrbit(
			<Menu trigger={ more }>
				<MenuItem disabled onSelect={ onSelect }>
					Unpublish
				</MenuItem>
				<MenuItemCheckbox name="columns" value="status">
					Status
				</MenuItemCheckbox>
			</Menu>
		);
		await user.click( screen.getByRole( 'button', { name: 'More' } ) );
		await flush();
		const item = screen.getByRole( 'menuitem', { name: 'Unpublish' } );
		expect( item ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.click( item );
		expect( onSelect ).not.toHaveBeenCalled();
		const status = screen.getByRole( 'menuitemcheckbox', {
			name: 'Status',
		} );
		expect( status ).toHaveAttribute( 'aria-checked', 'false' );
		await user.click( status );
		expect( status ).toHaveAttribute( 'aria-checked', 'true' );
		expect( screen.getByRole( 'menu' ) ).toBeInTheDocument();
	} );

	it( 'opens a submenu with → and closes it with ←', async () => {
		const user = userEvent.setup();
		const onStatus = jest.fn();
		renderOrbit(
			<Menu
				trigger={ more }
				items={ [
					{
						label: 'Move to…',
						items: [ { label: 'Status', onSelect: onStatus } ],
					},
				] }
			/>
		);
		act( () => screen.getByRole( 'button', { name: 'More' } ).focus() );
		await user.keyboard( '{Enter}' );
		await flush();
		const moveTo = screen.getByRole( 'menuitem', { name: 'Move to…' } );
		expect( moveTo ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		await flush();
		expect(
			screen.getByRole( 'menuitem', { name: 'Status' } )
		).toHaveFocus();
		await user.keyboard( '{ArrowLeft}' );
		await flush();
		expect( moveTo ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		await flush();
		await user.keyboard( '{Enter}' );
		expect( onStatus ).toHaveBeenCalled();
		await flush();
		await flush();
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
	} );

	it( 'closes on Tab and moves on to the next control', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<>
				<Menu trigger={ more }>
					<MenuItem>Copy link</MenuItem>
				</Menu>
				<button type="button">Next</button>
			</>
		);
		await user.click( screen.getByRole( 'button', { name: 'More' } ) );
		await flush();
		await user.keyboard( '{ArrowDown}' );
		await user.tab();
		await flush();
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Next' } ) ).toHaveFocus();
	} );
} );
