/*
 * Library tabs (SCR-LIB-01, 02, 04, 05).
 *
 * @covers TC-LIB-004 (unit part) Add collection → "Collection created".
 * @covers TC-LIB-004b (unit part) the name is required before anything is sent.
 * @covers TC-LIB-004d (unit part) Remove from collection sends the remaining IDs in order.
 * @covers TC-LIB-004e (unit part) Download zip shows "Preparing zip…" then "Zip ready · Download".
 * @covers TC-LIB-004g (unit part) without the capability the collection is read-only.
 * @covers TC-LIB-004i (unit part) the empty Collections tab text.
 * @covers TC-LIB-006d (unit part) merge confirm → `POST /duplicates/{sha256}/merge {keep_id}` → "Files merged".
 * @covers TC-LIB-006f (unit part) "Hashing existing media: n / total".
 * @covers TC-LIB-006g (unit part) 403 hides Duplicates and Where it's used.
 * @covers TC-LIB-006h (unit part) "No duplicates found."
 * @covers TC-LIB-008 (unit part) sorting a column asks the server with that `orderby`.
 * @covers TC-LIB-008b (unit part) "Unused for 12 months" sends `unused_months=12`.
 * @covers TC-LIB-008c (unit part) Export CSV sends the same filters.
 * @covers TC-LIB-008f (unit part) "No assets match."
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { LibraryApp } from '../LibraryApp';
import { CollectionDetail } from '../collections/CollectionDetail';
import { CollectionsTab } from '../collections/CollectionsTab';
import { DuplicatesTab } from '../DuplicatesTab';
import { UsageTab } from '../UsageTab';
import { EXPORT_POLL_MS } from '../useExport';
import { confirmMock, fakeApi, toast } from '../test-utils/ui-mock';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( '../test-utils/ui-mock' ).ui, {
	virtual: true,
} );
jest.mock(
	'@editorialorbit/ui/table',
	() => ( { DataTable: require( '../test-utils/ui-mock' ).DataTable } ),
	{ virtual: true }
);
jest.mock(
	'@editorialorbit/ui/dnd',
	() => require( '../test-utils/ui-mock' ).dnd,
	{
		virtual: true,
	}
);

const flush = () => act( () => Promise.resolve() );

afterEach( () => {
	toast.show.mockClear();
	confirmMock.mockClear();
	jest.useRealTimers();
	window.history.replaceState( null, '', '/' );
} );

describe( 'LibraryApp', () => {
	it( 'shows the four tabs with Files linking to the Media Library', async () => {
		const api = fakeApi( () => [] );
		await act( async () => {
			render(
				<LibraryApp
					boot={ { adminUrl: 'https://site/wp-admin/' } }
					api={ api }
				/>
			);
		} );
		const tabs = screen
			.getAllByRole( 'tab' )
			.map( ( tab ) => tab.textContent );
		expect( tabs ).toEqual( [
			'Files',
			'Collections',
			'Duplicates',
			'Where it’s used',
		] );
		expect(
			screen.getByRole( 'tab', { name: 'Files' } ).getAttribute( 'href' )
		).toBe( 'https://site/wp-admin/upload.php' );
	} );

	it( 'hides Duplicates and Where it’s used without the capability', async () => {
		const api = fakeApi( () => [] );
		await act( async () => {
			render(
				<LibraryApp
					boot={ { can: { manage_library: false } } }
					api={ api }
				/>
			);
		} );
		expect( screen.queryByText( 'Duplicates' ) ).toBeNull();
		expect( screen.queryByText( 'Where it’s used' ) ).toBeNull();
	} );
} );

describe( 'CollectionsTab', () => {
	it( 'says there are no collections yet and adds one', async () => {
		const onOpen = jest.fn();
		const api = fakeApi( ( path, options ) => {
			if ( path === '/collections' && options?.method === 'POST' ) {
				return { id: 5, name: options.data.name };
			}
			if ( path === '/campaigns' ) {
				return [ { id: 14, title: 'Q4 Product Launch' } ];
			}
			return [];
		} );
		await act( async () => {
			render(
				<CollectionsTab
					api={ api }
					canEdit
					collectionId={ 0 }
					onOpen={ onOpen }
					onDenied={ () => {} }
				/>
			);
		} );
		expect(
			screen.getByText(
				'No collections yet. Group assets for a campaign or a partner.'
			)
		).toBeTruthy();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add collection' } )
		);
		await flush();
		const dialog = screen.getByRole( 'dialog' );
		// Name is required.
		await act( async () => {
			fireEvent.click( dialog.querySelector( 'button:last-of-type' ) );
		} );
		expect(
			screen.getByText( 'Give the collection a name.' )
		).toBeTruthy();
		expect(
			api.mock.calls.some(
				( [ path, options ] ) =>
					path === '/collections' && options?.method === 'POST'
			)
		).toBe( false );

		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Lumen 3.0 launch kit' } ),
			{
				target: { value: 'Lumen 3.0 launch kit' },
			}
		);
		await act( async () => {
			fireEvent.click( dialog.querySelector( 'button:last-of-type' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/collections', {
			method: 'POST',
			data: {
				name: 'Lumen 3.0 launch kit',
				description: '',
				campaign_id: null,
			},
		} );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Collection created',
		} );
		expect( onOpen ).toHaveBeenCalledWith( 5 );
	} );
} );

describe( 'CollectionDetail', () => {
	const COLLECTION = {
		id: 3,
		name: 'Lumen 3.0 launch kit',
		description: '',
		campaign: null,
		count: 3,
		items: [ 1, 2, 3 ].map( ( id ) => ( {
			attachment_id: id,
			position: id - 1,
			title: `file-${ id }.png`,
			mime: 'image/png',
			thumb: '',
		} ) ),
	};

	it( 'removes a file and sends the rest in order', async () => {
		const api = fakeApi( ( path, options ) =>
			options?.method === 'PUT'
				? {
						...COLLECTION,
						items: COLLECTION.items.filter( ( item ) =>
							options.data.items.includes( item.attachment_id )
						),
				  }
				: COLLECTION
		);
		await act( async () => {
			render(
				<CollectionDetail
					api={ api }
					id={ 3 }
					canEdit
					onBack={ () => {} }
					onChanged={ () => {} }
					onDenied={ () => {} }
				/>
			);
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Remove file-2.png from collection',
				} )
			);
		} );
		expect( api ).toHaveBeenCalledWith( '/collections/3/items', {
			method: 'PUT',
			data: { items: [ 1, 3 ] },
		} );
		expect( screen.queryByText( 'file-2.png' ) ).toBeNull();
		expect( screen.getByText( '2 files' ) ).toBeTruthy();
	} );

	it( 'is read-only without the capability', async () => {
		const api = fakeApi( () => COLLECTION );
		await act( async () => {
			render(
				<CollectionDetail
					api={ api }
					id={ 3 }
					canEdit={ false }
					onBack={ () => {} }
					onChanged={ () => {} }
					onDenied={ () => {} }
				/>
			);
		} );
		expect( screen.queryByText( 'Add files' ) ).toBeNull();
		expect( screen.queryByText( 'Delete' ) ).toBeNull();
		expect( screen.getByText( 'Download zip' ) ).toBeTruthy();
	} );

	it( 'prepares the zip, then offers it', async () => {
		jest.useFakeTimers();
		let polls = 0;
		const api = fakeApi( ( path ) => {
			if ( path === '/collections/3/download' ) {
				return { export_id: 77 };
			}
			if ( path === '/exports/77' ) {
				polls += 1;
				return polls < 2
					? { status: 'queued' }
					: { status: 'done', download_url: 'https://site/zip' };
			}
			return COLLECTION;
		} );
		await act( async () => {
			render(
				<CollectionDetail
					api={ api }
					id={ 3 }
					canEdit
					onBack={ () => {} }
					onChanged={ () => {} }
					onDenied={ () => {} }
				/>
			);
		} );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Download zip' ) );
		} );
		expect( screen.getByText( 'Preparing zip…' ) ).toBeTruthy();
		await act( async () => {
			jest.advanceTimersByTime( EXPORT_POLL_MS );
		} );
		await act( async () => {
			jest.advanceTimersByTime( EXPORT_POLL_MS );
		} );
		const link = screen.getByText( 'Zip ready · Download' );
		expect( link.getAttribute( 'href' ) ).toBe( 'https://site/zip' );
	} );
} );

describe( 'DuplicatesTab', () => {
	const GROUP = {
		sha256: 'b'.repeat( 64 ),
		attachments: [
			{
				id: 7,
				file: 'dashboard-hero.png',
				usage_count: 3,
				can_delete: true,
			},
			{
				id: 9,
				file: 'dashboard-hero-1.png',
				usage_count: 1,
				can_delete: true,
			},
			{
				id: 11,
				file: 'hero-final.png',
				usage_count: 0,
				can_delete: true,
			},
		],
	};

	it( 'merges a group after the confirm', async () => {
		const api = fakeApi( ( path ) =>
			path === '/duplicates'
				? {
						data: [ GROUP ],
						total: 1,
						headers: {
							'X-EO-Hashed': '8900',
							'X-EO-Hash-Total': '10412',
						},
				  }
				: { kept: 7, trashed: [ 9, 11 ], repointed_posts: 4 }
		);
		await act( async () => {
			render( <DuplicatesTab api={ api } onForbidden={ () => {} } /> );
		} );
		expect(
			screen.getByText( 'Hashing existing media: 8,900 / 10,412' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Merge 3 files into dashboard-hero.png',
				} )
			);
		} );
		expect( confirmMock ).toHaveBeenCalledWith(
			expect.objectContaining( {
				title: 'Merge 3 files into dashboard-hero.png?',
				tone: 'danger',
			} )
		);
		expect( api ).toHaveBeenCalledWith(
			`/duplicates/${ GROUP.sha256 }/merge`,
			{
				method: 'POST',
				data: { keep_id: 7 },
			}
		);
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Files merged',
		} );
		expect( screen.getByText( 'No duplicates found.' ) ).toBeTruthy();
	} );

	it( 'hides itself on a 403', async () => {
		const onForbidden = jest.fn();
		const api = fakeApi( () => {
			throw { code: 'rest_forbidden', data: { status: 403 } }; // eslint-disable-line no-throw-literal
		} );
		await act( async () => {
			render( <DuplicatesTab api={ api } onForbidden={ onForbidden } /> );
		} );
		expect( onForbidden ).toHaveBeenCalled();
	} );
} );

describe( 'UsageTab', () => {
	const ROW = {
		attachment_id: 4,
		title: 'dashboard-hero.png',
		thumb: '',
		use_count: 3,
		last_used_at: '2026-11-09T10:00:00Z',
		folder: 'Q4 Launch',
		folder_id: 2,
		rights_type: 'licensed',
		expires_on: '2026-12-10',
	};

	it( 'sorts and filters on the server and exports the same filters', async () => {
		const api = fakeApi( ( path ) => {
			if ( path === '/folders' ) {
				return [ { id: 2, name: 'Q4 Launch', parent: 0 } ];
			}
			if ( path === '/usage-report/export' ) {
				return { export_id: 9 };
			}
			return { data: [ ROW ], total: 1 };
		} );
		await act( async () => {
			render( <UsageTab api={ api } onForbidden={ () => {} } /> );
		} );
		expect( screen.getByText( 'Licensed' ) ).toBeTruthy();
		// Expires in 4 days: an amber pill with the date.
		expect( screen.getByText( /10 Dec/ ) ).toBeTruthy();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Last used' } )
			);
		} );
		expect( api.list ).toHaveBeenLastCalledWith( '/usage-report', {
			query: expect.objectContaining( {
				orderby: 'last_used_at',
				order: 'asc',
			} ),
		} );

		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Unused for 12 months' ) );
		} );
		await act( async () => {
			fireEvent.change( screen.getByLabelText( 'Folder' ), {
				target: { value: '2' },
			} );
		} );
		expect( api.list ).toHaveBeenLastCalledWith( '/usage-report', {
			query: expect.objectContaining( {
				unused_months: 12,
				folder: 2,
				page: 1,
				per_page: 50,
			} ),
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Export CSV' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/usage-report/export', {
			method: 'POST',
			data: {
				orderby: 'last_used_at',
				order: 'asc',
				unused_months: 12,
				folder: 2,
				expired: undefined,
			},
		} );
		expect( screen.getByText( 'Preparing CSV…' ) ).toBeTruthy();
	} );

	it( 'says when nothing matches', async () => {
		const api = fakeApi( ( path ) => ( path === '/folders' ? [] : [] ) );
		await act( async () => {
			render( <UsageTab api={ api } onForbidden={ () => {} } /> );
		} );
		expect( screen.getByText( 'No assets match.' ) ).toBeTruthy();
	} );
} );
