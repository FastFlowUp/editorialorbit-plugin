/**
 * SidePanel: the task page's right panel, its tabs, collapse to the strip and the
 * Drawer it becomes over narrower screens.
 *
 * @covers TC-DS-009g (SidePanel part) Collapsing and expanding the rail: the toggle has
 *        aria-expanded and the open tab is kept
 */
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { IconCheck, IconFile, IconInfo } from '../../icons';
import { flush, renderOrbit } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { SidePanel } from './SidePanel';
import type { SidePanelProps, SidePanelTab } from './SidePanel';

const TABS: SidePanelTab[] = [
	{ id: 'steps', label: 'Steps', icon: IconCheck, panel: <p>Step list</p> },
	{
		id: 'comments',
		label: 'Comments',
		icon: IconInfo,
		badge: 2,
		panel: <textarea aria-label="Reply" />,
	},
	{ id: 'files', label: 'Files', icon: IconFile, panel: <p>No files.</p> },
];

function Harness( props: Partial< SidePanelProps > ) {
	const [ selected, setSelected ] = useState( 'steps' );
	return (
		<SidePanel
			label="Task panel"
			tabs={ TABS }
			selected={ selected }
			onSelectedChange={ setSelected }
			variant="docked"
			{ ...props }
		/>
	);
}

describe( 'SidePanel', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'is a labelled aside with a tab list that follows the arrows', async () => {
		const user = userEvent.setup();
		const onSelectedChange = jest.fn();
		renderOrbit(
			<SidePanel
				label="Task panel"
				tabs={ TABS }
				variant="docked"
				onSelectedChange={ onSelectedChange }
			/>
		);
		const aside = screen.getByRole( 'complementary', {
			name: 'Task panel',
		} );
		const list = within( aside ).getByRole( 'tablist', {
			name: 'Task panel',
		} );
		expect( within( list ).getAllByRole( 'tab' ) ).toHaveLength( 3 );
		expect( screen.getByText( 'Step list' ) ).toBeVisible();
		act( () => screen.getByRole( 'tab', { name: 'Steps' } ).focus() );
		await user.keyboard( '{ArrowRight}' );
		await flush();
		expect(
			screen.getByRole( 'tab', { name: 'Comments' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		expect( onSelectedChange ).toHaveBeenCalledWith( 'comments' );
		// Panels mount on first open and stay mounted.
		await user.type(
			screen.getByRole( 'textbox', { name: 'Reply' } ),
			'Draft'
		);
		await user.click( screen.getByRole( 'tab', { name: 'Files' } ) );
		await user.click( screen.getByRole( 'tab', { name: 'Comments' } ) );
		expect( screen.getByRole( 'textbox', { name: 'Reply' } ) ).toHaveValue(
			'Draft'
		);
	} );

	it( 'collapses to the strip and back, keeping the open tab (TC-DS-009g)', async () => {
		const user = userEvent.setup();
		const onCollapsedChange = jest.fn();
		renderOrbit( <Harness onCollapsedChange={ onCollapsedChange } /> );
		await user.click( screen.getByRole( 'tab', { name: 'Comments' } ) );
		const collapse = screen.getByRole( 'button', {
			name: 'Collapse panel',
		} );
		expect( collapse ).toHaveAttribute( 'aria-expanded', 'true' );
		await user.click( collapse );
		expect( onCollapsedChange ).toHaveBeenLastCalledWith( true );
		expect( screen.queryByRole( 'tablist' ) ).toBeNull();
		const expand = screen.getByRole( 'button', { name: 'Expand panel' } );
		expect( expand ).toHaveAttribute( 'aria-expanded', 'false' );
		// Focus moves to the open tab's strip button, which names the unread count.
		expect(
			screen.getByRole( 'button', { name: 'Comments, 2 unread' } )
		).toHaveFocus();
		await user.click( expand );
		expect( onCollapsedChange ).toHaveBeenLastCalledWith( false );
		const tab = screen.getByRole( 'tab', { name: 'Comments' } );
		expect( tab ).toHaveAttribute( 'aria-selected', 'true' );
		expect( tab ).toHaveFocus();
	} );

	it( 'opens a tab from the strip and toggles with Ctrl + .', async () => {
		const user = userEvent.setup();
		renderOrbit( <Harness /> );
		await user.keyboard( '{Control>}.{/Control}' );
		expect( screen.queryByRole( 'tablist' ) ).toBeNull();
		await user.click( screen.getByRole( 'button', { name: 'Files' } ) );
		expect( screen.getByRole( 'tab', { name: 'Files' } ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		await user.keyboard( '{Meta>}.{/Meta}' );
		expect( screen.queryByRole( 'tablist' ) ).toBeNull();
	} );

	it( 'opens over the content as a Drawer in the overlay and sheet variants', async () => {
		const user = userEvent.setup();
		const { rerender } = renderOrbit( <Harness variant="overlay" /> );
		// Starts closed: only the strip.
		expect( screen.queryByRole( 'tablist' ) ).toBeNull();
		await user.click(
			screen.getByRole( 'button', { name: 'Comments, 2 unread' } )
		);
		await flush();
		const drawer = screen.getByRole( 'complementary', {
			name: 'Task panel',
			hidden: false,
		} );
		expect( drawer ).toBeInTheDocument();
		expect(
			screen.getByRole( 'tab', { name: 'Comments' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect( screen.queryByRole( 'tablist' ) ).toBeNull();

		rerender( <Harness variant="sheet" /> );
		const open = screen.getByRole( 'button', {
			name: 'Steps · Comments · Files',
		} );
		await user.click( open );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Task panel' } )
		).toBeVisible();
		await user.keyboard( '{Escape}' );
		await flush();
		expect( open ).toHaveFocus();
	} );
} );
