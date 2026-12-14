/**
 * Tabs (components/tabs.md).
 *
 * @covers TC-DS-008c Write · Details · Publish: → twice and Home select as focus moves;
 *                    onSelect gets details, publish, write; aria-selected and aria-controls
 * @covers TC-DS-003e `→` moves to the visually next tab in RTL
 */
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { Tab, TabList, TabPanel, Tabs, useUrlParam } from './Tabs';

function TaskTabs( props: Partial< Parameters< typeof Tabs >[ 0 ] > ) {
	return (
		<Tabs { ...props }>
			<TabList aria-label="Task sections">
				<Tab id="write">Write</Tab>
				<Tab id="details">Details</Tab>
				<Tab id="publish" cloud>
					Publish
				</Tab>
			</TabList>
			<TabPanel tabId="write">Write panel</TabPanel>
			<TabPanel tabId="details">Details panel</TabPanel>
			<TabPanel tabId="publish">Publish panel</TabPanel>
		</Tabs>
	);
}

describe( 'Tabs', () => {
	it( 'selects as focus moves with arrows and Home (TC-DS-008c)', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		renderOrbit( <TaskTabs onSelect={ onSelect } /> );
		await flush();
		const list = screen.getByRole( 'tablist', { name: 'Task sections' } );
		expect( list ).toBeInTheDocument();
		const write = screen.getByRole( 'tab', { name: 'Write' } );
		expect( write ).toHaveAttribute( 'aria-selected', 'true' );
		expect( onSelect ).not.toHaveBeenCalled();
		await user.tab();
		expect( write ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( '{Home}' );
		expect( onSelect.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [
			'details',
			'publish',
			'write',
		] );
		expect( write ).toHaveAttribute( 'aria-selected', 'true' );
		// The Publish panel may still be leaving on a slow runner: wait until only one shows.
		const panel = await screen.findByRole( 'tabpanel' );
		expect( write ).toHaveAttribute( 'aria-controls', panel.id );
		expect( panel ).toHaveAttribute( 'aria-labelledby', write.id );
		expect( panel ).toHaveTextContent( 'Write panel' );
	} );

	it( 'shows the Cloud badge and wraps with arrows', async () => {
		const user = userEvent.setup();
		renderOrbit( <TaskTabs defaultSelectedId="publish" /> );
		await flush();
		const publish = screen.getByRole( 'tab', { name: /Publish/ } );
		expect( publish ).toHaveTextContent( 'Cloud' );
		expect( publish ).toHaveAttribute( 'aria-selected', 'true' );
		await user.tab();
		await user.keyboard( '{ArrowRight}' );
		expect( screen.getByRole( 'tab', { name: 'Write' } ) ).toHaveFocus();
		await user.keyboard( '{End}' );
		expect( publish ).toHaveFocus();
	} );

	it( 'waits for Enter when selectOnMove is off', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		renderOrbit(
			<TaskTabs selectOnMove={ false } onSelect={ onSelect } />
		);
		await flush();
		await user.tab();
		await user.keyboard( '{ArrowRight}' );
		const details = screen.getByRole( 'tab', { name: 'Details' } );
		expect( details ).toHaveFocus();
		expect( details ).toHaveAttribute( 'aria-selected', 'false' );
		expect( onSelect ).not.toHaveBeenCalled();
		await user.keyboard( '{Enter}' );
		expect( onSelect ).toHaveBeenCalledWith( 'details' );
		expect( details ).toHaveAttribute( 'aria-selected', 'true' );
	} );

	it( 'follows the visual order in RTL (TC-DS-003e)', async () => {
		const user = userEvent.setup();
		const onSelect = jest.fn();
		renderOrbit( <TaskTabs onSelect={ onSelect } />, { dir: 'rtl' } );
		await flush();
		await user.tab();
		await user.keyboard( '{ArrowLeft}' );
		expect( onSelect ).toHaveBeenCalledWith( 'details' );
	} );

	it( 'renders link tabs that change the URL', async () => {
		renderOrbit(
			<Tabs selectedId="board">
				<TabList aria-label="Plan views">
					<Tab id="calendar" href="?view=calendar">
						Calendar
					</Tab>
					<Tab id="board" href="?view=board">
						Board
					</Tab>
				</TabList>
			</Tabs>
		);
		await flush();
		const board = screen.getByRole( 'tab', { name: 'Board' } );
		expect( board.tagName ).toBe( 'A' );
		expect( board ).toHaveAttribute( 'href', '?view=board' );
		expect( board ).toHaveAttribute( 'aria-selected', 'true' );
	} );

	it( 'keeps a value in the query string and follows Back', () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-plan'
		);
		let current: [ string, ( value: string ) => void ] = [ '', () => {} ];
		function Probe() {
			current = useUrlParam( 'view', 'calendar' );
			return null;
		}
		renderOrbit( <Probe /> );
		expect( current[ 0 ] ).toBe( 'calendar' );
		act( () => current[ 1 ]( 'board' ) );
		expect( current[ 0 ] ).toBe( 'board' );
		expect( window.location.search ).toBe( '?page=eorb-plan&view=board' );
		act( () => {
			window.history.replaceState(
				null,
				'',
				'?page=eorb-plan&view=list'
			);
			window.dispatchEvent( new PopStateEvent( 'popstate' ) );
		} );
		expect( current[ 0 ] ).toBe( 'list' );
	} );
} );
