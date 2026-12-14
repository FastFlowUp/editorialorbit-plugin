/**
 * Checklist (components/checklist.md).
 *
 * @covers TC-DS-008f Checklist: hidden status text per item, progressbar "2 of 5 done", item actions and Dismiss reached with Tab
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Checklist } from './Checklist';
import type { ChecklistItemData } from './Checklist';
import { renderOrbit } from '../../../tests/utils/render';

const setup: ChecklistItemData[] = [
	{ id: 'team', label: 'Invite your team', status: 'done' },
	{ id: 'steps', label: 'Choose your review steps', status: 'done' },
	{
		id: 'sites',
		label: 'Connect your other sites',
		status: 'open',
		action: <button type="button">Connect a site</button>,
	},
	{ id: 'labels', label: 'Add labels', status: 'open' },
	{ id: 'sso', label: 'Single sign-on', status: 'unavailable' },
];

describe( 'Checklist', () => {
	it( 'reads each item state and the progress (TC-DS-008f)', async () => {
		const user = userEvent.setup();
		const onDismiss = jest.fn();
		renderOrbit(
			<Checklist
				title="Set up EditorialOrbit"
				items={ setup }
				onDismiss={ onDismiss }
			/>
		);
		const items = within( screen.getByRole( 'list' ) ).getAllByRole(
			'listitem'
		);
		expect( items[ 0 ] ).toHaveTextContent( 'Invite your team, Done' );
		expect( items[ 2 ] ).toHaveTextContent(
			'Connect your other sites, Not done'
		);
		expect( items[ 4 ] ).toHaveTextContent( 'Not available' );
		expect(
			screen.getByRole( 'progressbar', { name: 'Set up EditorialOrbit' } )
		).toHaveAttribute( 'aria-valuetext', '2 of 5 done' );
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'Dismiss' } )
		).toHaveFocus();
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'Connect a site' } )
		).toHaveFocus();
		await user.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );
		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'collapses to "Setup complete." when everything is done', () => {
		renderOrbit(
			<Checklist
				title="Set up EditorialOrbit"
				items={ setup.map( ( item ) => ( {
					...item,
					status: 'done',
				} ) ) }
			/>
		);
		expect( screen.getByText( 'Setup complete.' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'progressbar' ) ).not.toBeInTheDocument();
	} );

	it( 'puts problems first in the approval check, links each fix and announces a re-check', () => {
		const items: ChecklistItemData[] = [
			{ id: 'image', label: 'Featured image', status: 'done' },
			{
				id: 'seo',
				label: 'Add a Search description',
				status: 'missing',
				href: '#seo',
			},
			{
				id: 'brand',
				label: 'Remove 2 words from your brand rules',
				status: 'blocking',
				href: '#brand',
			},
		];
		const { rerender, announce } = renderOrbit(
			<Checklist variant="check" title="Approval check" items={ items } />
		);
		const rows = screen.getAllByRole( 'listitem' );
		expect( rows[ 0 ] ).toHaveTextContent( 'Blocking' );
		expect( rows[ 1 ] ).toHaveTextContent( 'Missing' );
		expect(
			screen.getAllByRole( 'link', { name: 'Go to field' } )
		).toHaveLength( 2 );
		expect( announce ).not.toHaveBeenCalled();
		rerender(
			<Checklist
				variant="check"
				title="Approval check"
				items={ items.map( ( item ) =>
					item.id === 'brand' ? { ...item, status: 'done' } : item
				) }
			/>
		);
		expect( announce ).toHaveBeenCalledWith( '1 still missing', 'polite' );
	} );

	it( 'renders nothing for a check with nothing missing, and skeletons while busy', () => {
		const { container, rerender } = renderOrbit(
			<Checklist
				variant="check"
				items={ [
					{ id: 'a', label: 'Featured image', status: 'done' },
				] }
			/>
		);
		expect( container.querySelector( '.eo-checklist' ) ).toBeNull();
		rerender(
			<Checklist
				variant="check"
				title="Approval check"
				busy
				items={ [
					{ id: 'a', label: 'Featured image', status: 'done' },
				] }
			/>
		);
		expect( screen.getByText( 'Checking…' ) ).toBeInTheDocument();
		expect( container.querySelector( '.eo-checklist' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
	} );
} );
