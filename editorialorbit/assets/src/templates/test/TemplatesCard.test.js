/*
 * Settings › Templates card (M1-T110, SCR-PLAN-14).
 *
 * @covers TC-PLAN-029c (unit part) the list shows Name, Creates, Steps and Used; Duplicate
 *         adds the copy; Delete removes the row at once and Undo brings it back with
 *         `POST /templates/{id}/restore`; Use opens Start from template with it chosen.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { TemplatesCard } from '../TemplatesCard';
import { host } from '../host';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../TemplateEditDialog', () => ( {
	TemplateEditDialog: () => null,
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		const Plain = ( { children } ) => <div>{ children }</div>;
		return {
			__toast: toast,
			useToast: () => toast,
			Badge: ( { children } ) => <span>{ children }</span>,
			Banner: ( { children, actions } ) => (
				<div role="alert">
					{ children }
					{ actions }
				</div>
			),
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Card: Plain,
			CardHeader: ( { title, actions } ) => (
				<header>
					<h2>{ title }</h2>
					{ actions }
				</header>
			),
			EmptyState: ( { message, action } ) => (
				<p>
					{ message }
					{ action }
				</p>
			),
			IconButton: ( { label } ) => <span>{ label }</span>,
			IconMore: () => null,
			Input: () => null,
			Select: () => null,
			SkeletonText: ( { label } ) => <p>{ label }</p>,
			Menu: ( { trigger, items } ) => (
				<div>
					{ trigger }
					{ items
						.filter( ( item ) => item !== 'separator' )
						.map( ( item ) => (
							<button
								key={ item.id }
								type="button"
								onClick={ item.onSelect }
							>
								{ item.label }
							</button>
						) ) }
				</div>
			),
			Tabs: Plain,
			TabList: Plain,
			Tab: ( { children } ) => <span>{ children }</span>,
			TabPanel: Plain,
		};
	},
	{ virtual: true }
);

const NAME = { selector: '.eo-templates__name' };

const { __toast: toast } = jest.requireMock( '@editorialorbit/ui' );

const row = ( props ) => ( {
	id: 1,
	type: 'campaign',
	name: 'Launch week',
	description: 'Seven days',
	visibility: 'everyone',
	dates: 'relative',
	summary: {
		campaigns: 1,
		tasks: 5,
		brief: true,
		workflows: [ { id: 1, name: 'Review and approve' } ],
	},
	used: 4,
	created_by: 1,
	created_by_name: 'admin',
	can: { edit: true, use: true },
	...props,
} );

function setup( list ) {
	const api = jest.fn( ( path, options = {} ) => {
		if ( path === '/templates' ) {
			return Promise.resolve( list );
		}
		if ( path.endsWith( '/duplicate' ) ) {
			return Promise.resolve(
				row( { id: 9, name: 'Launch week (copy)', used: 0 } )
			);
		}
		if ( options.method === 'DELETE' ) {
			return Promise.resolve( { deleted: true, id: 1 } );
		}
		if ( path.endsWith( '/restore' ) ) {
			return Promise.resolve( row() );
		}
		return Promise.reject( new Error( 'unexpected ' + path ) );
	} );
	render( <TemplatesCard api={ api } can={ { manage_campaigns: true } } /> );
	return api;
}

beforeEach( () => {
	toast.show.mockClear();
} );

it( 'lists templates with what they create, their steps and uses', async () => {
	setup( [ row(), row( { id: 2, type: 'task', name: 'Blog post' } ) ] );
	expect( await screen.findByText( 'Launch week', NAME ) ).toBeTruthy();
	expect( screen.getByText( 'Campaign · 5 tasks · brief' ) ).toBeTruthy();
	expect( screen.getByText( 'Review and approve' ) ).toBeTruthy();
	expect( screen.getByText( '4' ) ).toBeTruthy();
	// Task templates sit in the other tab.
	expect( screen.queryByText( 'Blog post' ) ).toBeNull();
} );

it( 'duplicates a template', async () => {
	const api = setup( [ row() ] );
	await screen.findByText( 'Launch week', NAME );
	await act( async () => {
		fireEvent.click( screen.getByText( 'Duplicate' ) );
	} );
	expect( api ).toHaveBeenCalledWith( '/templates/1/duplicate', {
		method: 'POST',
	} );
	expect( screen.getByText( 'Launch week (copy)', NAME ) ).toBeTruthy();
	expect( toast.show ).toHaveBeenCalledWith(
		expect.objectContaining( { message: 'Template duplicated' } )
	);
} );

it( 'deletes at once and Undo restores it', async () => {
	const api = setup( [ row() ] );
	await screen.findByText( 'Launch week', NAME );
	await act( async () => {
		fireEvent.click( screen.getByText( 'Delete' ) );
	} );
	expect( api ).toHaveBeenCalledWith( '/templates/1', {
		method: 'DELETE',
	} );
	expect( screen.queryByText( 'Launch week', NAME ) ).toBeNull();
	const shown = toast.show.mock.calls.at( -1 )[ 0 ];
	expect( shown.message ).toBe( 'Template deleted' );
	await act( async () => {
		await shown.onUndo();
	} );
	expect( api ).toHaveBeenCalledWith( '/templates/1/restore', {
		method: 'POST',
	} );
	expect( screen.getByText( 'Launch week', NAME ) ).toBeTruthy();
} );

it( 'Use opens Start from template with the template chosen', async () => {
	setup( [ row() ] );
	await screen.findByText( 'Launch week', NAME );
	fireEvent.click(
		screen.getByText( 'Use', { exact: false, selector: 'button' } )
	);
	expect( host.get() ).toMatchObject( {
		kind: 'start',
		props: { templateId: 1 },
	} );
} );

it( 'shows the empty state', async () => {
	setup( [] );
	expect(
		await screen.findByText(
			/No templates yet\. Save any campaign as a template/
		)
	).toBeTruthy();
} );
