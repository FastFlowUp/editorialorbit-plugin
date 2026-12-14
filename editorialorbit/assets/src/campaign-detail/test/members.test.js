/*
 * Campaign page › Members card (M1-T102, EO-PLAN-024).
 *
 * @covers TC-PLAN-024 (unit part) an inheriting sub-campaign shows the parent's members and
 *         where they come from, with no Edit button.
 * @covers TC-PLAN-024c (unit part) switching "Inherit from parent" off saves
 *         `inherit_from_parent: false` at once; switching it on asks first; Edit saves
 *         `{members}` (null when both lists are empty).
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import {
	CampaignMembers,
	inherits,
	membersRequest,
	membersSummary,
} from '../CampaignMembers';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../campaign-members.scss', () => ( {} ), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		const Plain = ( { children } ) => <div>{ children }</div>;
		return {
			__toast: toast,
			useToast: () => toast,
			Avatar: ( { name } ) => <span>{ name }</span>,
			AvatarGroup: Plain,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			Card: ( { children } ) => <section>{ children }</section>,
			Combobox: () => null,
			FormField: Plain,
			IconTile: () => null,
			IconUsers: () => null,
			Dialog: ( { open, title, primaryAction, children } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						{ children }
						<button
							type="button"
							onClick={ primaryAction.onAction }
						>
							{ primaryAction.label }
						</button>
					</div>
				) : null,
			Toggle: ( { checked, label, description, onChange, confirm } ) => (
				<div>
					<button
						type="button"
						role="switch"
						aria-checked={ checked }
						onClick={ () => {
							const ask = confirm?.( ! checked );
							if ( ask ) {
								global.mockAsked = ask;
							}
							onChange( ! checked );
						} }
					>
						{ label }
					</button>
					<p>{ description }</p>
				</div>
			),
		};
	},
	{ virtual: true }
);

const people = [
	{ id: 7, name: 'Maya Chen' },
	{ id: 12, name: 'Priya Shah' },
];

beforeEach( () => {
	window.editorialOrbitCampaigns = {
		roles: [ { slug: 'author', name: 'Author' } ],
	};
	global.mockAsked = undefined;
} );

describe( 'helpers', () => {
	it( 'inherits only for sub-campaigns with the switch on', () => {
		expect( inherits( { parent_id: 3, inherit_from_parent: true } ) ).toBe(
			true
		);
		expect( inherits( { parent_id: 3, inherit_from_parent: false } ) ).toBe(
			false
		);
		expect(
			inherits( { parent_id: null, inherit_from_parent: true } )
		).toBe( false );
	} );

	it( 'sums up members', () => {
		expect( membersSummary( null ) ).toBe( 'Everyone who can open Plan' );
		expect(
			membersSummary( { users: [ 7, 12 ], roles: [ 'author' ] }, [
				{ slug: 'author', name: 'Author' },
			] )
		).toBe( 'Author · 2 people' );
		expect( membersSummary( { users: [], roles: [] } ) ).toBe(
			'Only the owner and campaign managers'
		);
	} );

	it( 'sends null when both lists are empty', () => {
		expect( membersRequest( [], [] ) ).toEqual( { members: null } );
		expect( membersRequest( [ '7' ], [ 'author' ] ) ).toEqual( {
			members: { users: [ 7 ], roles: [ 'author' ] },
		} );
	} );
} );

describe( 'CampaignMembers', () => {
	const inheriting = {
		id: 10,
		parent_id: 3,
		inherit_from_parent: true,
		inherited_from: { id: 3, ref: 'CPN-3', title: 'Q4 Product Launch' },
		members: { users: [ 7 ], roles: [ 'author' ] },
	};

	it( 'shows inherited members, where they come from, and no Edit', () => {
		render(
			<CampaignMembers
				campaign={ inheriting }
				api={ jest.fn() }
				people={ people }
				onChanged={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Maya Chen' ) ).toBeTruthy();
		expect( screen.getByText( 'Author · 1 person' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'Members and labels come from Q4 Product Launch and change when it does.'
			)
		).toBeTruthy();
		expect( screen.queryByText( 'Edit' ) ).toBeNull();
	} );

	it( 'switches off at once and on after asking', async () => {
		const api = jest.fn().mockResolvedValue( {} );
		const onChanged = jest.fn();
		const { rerender } = render(
			<CampaignMembers
				campaign={ inheriting }
				api={ api }
				people={ people }
				onChanged={ onChanged }
			/>
		);
		await act( async () => {
			fireEvent.click( screen.getByRole( 'switch' ) );
		} );
		expect( global.mockAsked ).toBeUndefined();
		expect( api ).toHaveBeenCalledWith( '/campaigns/10', {
			method: 'PATCH',
			data: { inherit_from_parent: false },
		} );
		expect( onChanged ).toHaveBeenCalled();

		const own = {
			...inheriting,
			inherit_from_parent: false,
			inherited_from: null,
		};
		rerender(
			<CampaignMembers
				campaign={ own }
				api={ api }
				people={ people }
				onChanged={ onChanged }
			/>
		);
		expect(
			screen.getByText( 'This campaign has its own members and labels.' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'switch' ) );
		} );
		expect( global.mockAsked.confirmLabel ).toBe( 'Inherit from parent' );
		expect( api ).toHaveBeenLastCalledWith( '/campaigns/10', {
			method: 'PATCH',
			data: { inherit_from_parent: true },
		} );
	} );

	it( 'edits own members', async () => {
		const api = jest.fn().mockResolvedValue( {} );
		render(
			<CampaignMembers
				campaign={ {
					id: 4,
					parent_id: null,
					inherit_from_parent: true,
					inherited_from: null,
					members: null,
				} }
				api={ api }
				people={ people }
				onChanged={ jest.fn() }
			/>
		);
		expect( screen.queryByRole( 'switch' ) ).toBeNull();
		fireEvent.click( screen.getByText( 'Edit' ) );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Save members' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/campaigns/4', {
			method: 'PATCH',
			data: { members: null },
		} );
	} );
} );
