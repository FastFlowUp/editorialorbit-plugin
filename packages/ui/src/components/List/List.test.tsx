/**
 * List, ListItem and ListGroup (components/list.md).
 *
 * @covers TC-DS-007f (List part) A `<ul>` with one `<li>` per row; row actions reachable by Tab
 * @covers TC-DS-006f (unit part) Skeleton rows use the real row height, so nothing jumps
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Button } from '../../primitives/Button';
import { List, ListGroup, ListItem } from './List';
import { renderOrbit } from '../../../tests/utils/render';
import { tokens } from '../../tokens';

const rows = [
	{ id: '1', title: 'Webinar recap' },
	{ id: '2', title: 'Lumen 3.0 launch FAQ' },
	{ id: '3', title: 'Customer story' },
];

describe( 'List', () => {
	it( 'renders a ul with one li per row and actions reachable by Tab (TC-DS-007f)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<List
				label="Waiting for your approval"
				items={ rows }
				renderItem={ ( row ) => (
					<ListItem
						key={ row.id }
						title={ row.title }
						href={ `#${ row.id }` }
						actions={ <Button size="sm">Approve</Button> }
					/>
				) }
			/>
		);
		const list = screen.getByRole( 'list', {
			name: 'Waiting for your approval',
		} );
		expect( list.tagName ).toBe( 'UL' );
		expect( within( list ).getAllByRole( 'listitem' ) ).toHaveLength( 3 );

		await user.tab();
		expect(
			screen.getByRole( 'link', { name: 'Webinar recap' } )
		).toHaveFocus();
		await user.tab();
		const approve = screen.getAllByRole( 'button', {
			name: 'Approve',
		} )[ 0 ];
		expect( approve ).toHaveFocus();
		// The action's group is named by the row title.
		expect(
			screen.getAllByRole( 'group', { name: 'Webinar recap' } )[ 0 ]
		).toContainElement( approve );
		await user.tab();
		expect(
			screen.getByRole( 'link', { name: 'Lumen 3.0 launch FAQ' } )
		).toHaveFocus();
	} );

	it( 'shows skeleton rows at the real row height while busy (TC-DS-006f)', () => {
		const { container, rerender } = renderOrbit(
			<List label="My tasks" busy size="lg" />
		);
		const skeletonRows = container.querySelectorAll< HTMLElement >(
			'.eo-skeleton-rows__row'
		);
		expect( skeletonRows.length ).toBeGreaterThan( 0 );
		skeletonRows.forEach( ( row ) =>
			expect( row.style.blockSize ).toBe( tokens.size.row[ 'list-lg' ] )
		);
		expect(
			container.querySelector( '[aria-busy="true"]' )
		).not.toBeNull();
		rerender(
			<List label="My tasks" busy>
				<ListItem title="A" />
			</List>
		);
		container
			.querySelectorAll< HTMLElement >( '.eo-skeleton-rows__row' )
			.forEach( ( row ) =>
				expect( row.style.blockSize ).toBe( tokens.size.row.list )
			);
	} );

	it( 'renders the empty slot when there are no rows', () => {
		renderOrbit(
			<List label="My tasks" items={ [] } empty="No tasks this week." />
		);
		expect( screen.getByText( 'No tasks this week.' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'list' ) ).not.toBeInTheDocument();
	} );

	it( 'moves a roving focus with the arrow keys in a selectable list', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<List label="Notifications" variant="selectable">
				{ rows.map( ( row, index ) => (
					<ListItem
						key={ row.id }
						title={ row.title }
						href={ `#${ row.id }` }
						current={ index === 1 }
					/>
				) ) }
			</List>
		);
		const links = screen.getAllByRole( 'link' );
		expect( links[ 1 ] ).toHaveAttribute( 'aria-current', 'true' );
		await user.tab();
		expect( links[ 1 ] ).toHaveFocus();
		await user.keyboard( '{ArrowDown}' );
		expect( links[ 2 ] ).toHaveFocus();
		await user.keyboard( '{Home}' );
		expect( links[ 0 ] ).toHaveFocus();
		await user.keyboard( '{End}' );
		expect( links[ 2 ] ).toHaveFocus();
		expect( links.filter( ( link ) => link.tabIndex === 0 ) ).toHaveLength(
			1
		);
	} );

	it( 'names a list by its ListGroup heading and count', () => {
		renderOrbit(
			<ListGroup label="Due today" count={ 3 }>
				<List>
					<ListItem title="Webinar recap" />
				</List>
			</ListGroup>
		);
		expect(
			screen.getByRole( 'list', { name: 'Due today · 3' } )
		).toBeInTheDocument();
	} );

	it( 'hides actions on a disabled row', () => {
		renderOrbit(
			<List label="Tasks">
				<ListItem
					title="Read only task"
					disabled
					actions={ <Button>Approve</Button> }
				/>
			</List>
		);
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'listitem' ) ).toHaveAttribute(
			'data-disabled',
			'true'
		);
	} );
} );
