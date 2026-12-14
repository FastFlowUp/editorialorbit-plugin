/*
 * Global search (SCR-CORE-04, ux-guidelines §11, R560): Ctrl/⌘ K opens EditorialOrbit's
 * palette on our screens, before WordPress's own command palette, and searches tasks,
 * campaigns and people.
 */
jest.mock(
	'@editorialorbit/ui/palette',
	() => ( {
		CommandPalette: ( { open, placeholder } ) =>
			open ? <div role="dialog" aria-label={ placeholder } /> : null,
	} ),
	{ virtual: true }
);

// The page tiles' icons (R869): plain components are enough here.
jest.mock(
	'@editorialorbit/ui',
	() => new Proxy( {}, { get: ( target, name ) => () => name.toString() } ),
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { SearchPalette, isSearchKey, searchEverything } from '../SearchPalette';

describe( 'SearchPalette', () => {
	it( 'opens on Ctrl K and stops other listeners on document', () => {
		const wordpress = jest.fn();
		document.addEventListener( 'keydown', wordpress );
		render( <SearchPalette /> );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();

		act( () => {
			fireEvent.keyDown( document.body, { key: 'k', ctrlKey: true } );
		} );

		expect(
			screen.getByRole( 'dialog', {
				name: 'Search tasks, campaigns, people',
			} )
		).toBeTruthy();
		expect( wordpress ).not.toHaveBeenCalled();
		document.removeEventListener( 'keydown', wordpress );
	} );

	it( 'does nothing off our screens', () => {
		render( <SearchPalette enabled={ false } /> );
		act( () => {
			fireEvent.keyDown( document.body, { key: 'k', metaKey: true } );
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'leaves Ctrl K to the editor inside editable text', () => {
		expect(
			isSearchKey( {
				key: 'k',
				ctrlKey: true,
				target: { isContentEditable: true },
			} )
		).toBe( false );
		expect( isSearchKey( { key: 'K', metaKey: true, target: {} } ) ).toBe(
			true
		);
		expect( isSearchKey( { key: 'k', ctrlKey: true, altKey: true } ) ).toBe(
			false
		);
		expect( isSearchKey( { key: 'k' } ) ).toBe( false );
	} );

	it( 'groups tasks, campaigns and people and skips a failing group', async () => {
		const api = jest.fn( ( path ) => {
			if ( path === '/tasks' ) {
				return Promise.resolve( [
					{
						id: 41,
						title: 'Launch post',
						status_label: 'Draft',
						page_url: '/wp-admin/admin.php?page=eorb-task&id=41',
					},
				] );
			}
			if ( path === '/campaigns' ) {
				return Promise.reject( { code: 'rest_no_route' } );
			}
			return Promise.resolve( [ { id: 4, name: 'Daniel Okafor' } ] );
		} );

		const groups = await searchEverything( api, 'la', undefined );

		expect( groups.map( ( group ) => group.id ) ).toEqual( [
			'tasks',
			'people',
		] );
		expect( groups[ 0 ].results[ 0 ] ).toEqual( {
			id: 'task-41',
			title: 'Launch post',
			status: 'Draft',
			href: '/wp-admin/admin.php?page=eorb-task&id=41',
			icon: expect.anything(),
			tint: 'sky',
		} );
		expect( groups[ 1 ].results[ 0 ].href ).toContain(
			'f%5Bassignee%5D=4'
		);
		expect( api ).toHaveBeenCalledWith( '/tasks', {
			query: { search: 'la', per_page: 5 },
			signal: undefined,
		} );
	} );

	it( 'fails when every route fails, and waits for two characters', async () => {
		const api = jest.fn( () => Promise.reject( new Error( 'offline' ) ) );
		await expect( searchEverything( api, 'la' ) ).rejects.toThrow(
			'offline'
		);
		expect( await searchEverything( api, 'l' ) ).toEqual( [] );
	} );
} );
