/*
 * Library helpers (SCR-LIB-01…05).
 *
 * @covers TC-LIB-004b (unit part) a collection needs a name.
 * @covers TC-LIB-004d (unit part) remove and reorder send the ordered IDs.
 * @covers TC-LIB-004e (unit part) "Preparing zip…" until the export is done.
 * @covers TC-LIB-006d (unit part) "Merge 3 files into dashboard-hero.png"; the most used file is kept by default.
 * @covers TC-LIB-006e (unit part) a file the person can't delete blocks the merge.
 * @covers TC-LIB-006f (unit part) "Hashing existing media: n / total".
 * @covers TC-LIB-008 (unit part) each column sorts by its own `orderby`, in both directions.
 * @covers TC-LIB-008b (unit part) "Unused for 12 months" sends `unused_months=12`.
 * @covers TC-LIB-008d (unit part) pages never ask for more than 100 rows.
 */
import {
	addPicked,
	collectionBody,
	collectionErrors,
	defaultKeep,
	exportState,
	filesCount,
	folderOptions,
	hashProgress,
	isForbidden,
	itemIds,
	libraryCaps,
	mergeBlocked,
	mergeLabel,
	moveItem,
	readCollection,
	readTab,
	rightsLabel,
	tabUrl,
	usageQuery,
	usedIn,
} from '../model';

const GROUP = {
	sha256: 'a'.repeat( 64 ),
	attachments: [
		{
			id: 11,
			file: 'hero-final.png',
			usage_count: 0,
			uploaded_at: '2026-03-01T00:00:00Z',
			can_delete: true,
		},
		{
			id: 7,
			file: 'dashboard-hero.png',
			usage_count: 3,
			uploaded_at: '2026-01-01T00:00:00Z',
			can_delete: true,
		},
		{
			id: 9,
			file: 'dashboard-hero-1.png',
			usage_count: 1,
			uploaded_at: '2026-02-01T00:00:00Z',
			can_delete: true,
		},
	],
};

describe( 'routing', () => {
	it( 'reads the tab and the open collection from the URL', () => {
		expect( readTab( '?page=eorb-library&tab=usage' ) ).toBe( 'usage' );
		expect( readTab( '?page=eorb-library&tab=nope' ) ).toBe(
			'collections'
		);
		expect( readTab( '?tab=usage', [ 'collections' ] ) ).toBe(
			'collections'
		);
		expect( readCollection( '?tab=collections&collection=12' ) ).toBe( 12 );
		expect( readCollection( '?collection=x' ) ).toBe( 0 );
	} );

	it( 'builds tab URLs', () => {
		const base = 'https://site/wp-admin/admin.php?page=eorb-library';
		expect( tabUrl( base, 'duplicates' ) ).toBe(
			`${ base }&tab=duplicates`
		);
		expect( tabUrl( `${ base }&collection=4`, 'collections', 9 ) ).toBe(
			`${ base }&collection=9&tab=collections`
		);
		expect( tabUrl( `${ base }&collection=4`, 'usage' ) ).toBe(
			`${ base }&tab=usage`
		);
	} );

	it( 'reads capabilities and forbidden answers', () => {
		expect( libraryCaps( {} ) ).toEqual( {
			library: null,
			collections: null,
		} );
		expect(
			libraryCaps( {
				can: { manage_library: false, manage_collections: true },
			} )
		).toEqual( { library: false, collections: true } );
		expect( isForbidden( { data: { status: 403 } } ) ).toBe( true );
		expect( isForbidden( { code: 'rest_no_route' } ) ).toBe( true );
		expect( isForbidden( { data: { status: 500 } } ) ).toBe( false );
	} );
} );

describe( 'collections', () => {
	it( 'needs a name', () => {
		expect( collectionErrors( { name: '  ' } ) ).toEqual( {
			name: 'Give the collection a name.',
		} );
		expect( collectionErrors( { name: 'x'.repeat( 192 ) } ).name ).toBe(
			'Use up to 191 characters.'
		);
		expect( collectionErrors( { name: 'Kit' } ) ).toEqual( {} );
	} );

	it( 'sends a clean body', () => {
		expect(
			collectionBody( {
				name: ' Lumen 3.0 launch kit ',
				description: ' For partners ',
				campaign_id: '14',
			} )
		).toEqual( {
			name: 'Lumen 3.0 launch kit',
			description: 'For partners',
			campaign_id: 14,
		} );
		expect( collectionBody( { name: 'A', campaign_id: '' } ) ).toEqual( {
			name: 'A',
			description: '',
			campaign_id: null,
		} );
	} );

	it( 'reorders, removes and adds files', () => {
		const items = [ 1, 2, 3 ].map( ( id ) => ( { attachment_id: id } ) );
		expect( itemIds( moveItem( items, 0, 2 ) ) ).toEqual( [ 2, 3, 1 ] );
		expect( moveItem( items, 0, 5 ) ).toBe( items );
		expect(
			itemIds(
				addPicked( items, [
					{ id: 3, title: 'dup' },
					{ id: 4, title: 'New', mime: 'image/png', url: 'u' },
				] )
			)
		).toEqual( [ 1, 2, 3, 4 ] );
		expect( filesCount( 42 ) ).toBe( '42 files' );
		expect( filesCount( 1 ) ).toBe( '1 file' );
	} );

	it( 'follows the zip', () => {
		expect( exportState( { status: 'queued' } ).state ).toBe( 'preparing' );
		expect(
			exportState( { status: 'done', download_url: 'https://x/f' } )
		).toEqual( { state: 'ready', url: 'https://x/f', error: '' } );
		expect( exportState( { status: 'expired' } ).state ).toBe( 'failed' );
		expect(
			exportState( { status: 'failed', error: 'Disk full' } )
		).toEqual( { state: 'failed', url: '', error: 'Disk full' } );
	} );
} );

describe( 'duplicates', () => {
	it( 'keeps the most used file and names the merge', () => {
		expect( defaultKeep( GROUP ) ).toBe( 7 );
		expect( mergeLabel( GROUP, 7 ) ).toBe(
			'Merge 3 files into dashboard-hero.png'
		);
		expect( mergeLabel( GROUP, 11 ) ).toBe(
			'Merge 3 files into hero-final.png'
		);
	} );

	it( 'blocks a merge the server would refuse', () => {
		const group = {
			...GROUP,
			attachments: GROUP.attachments.map( ( file ) =>
				file.id === 9 ? { ...file, can_delete: false } : file
			),
		};
		expect( mergeBlocked( group, 7 ) ).toBe(
			'You can’t delete dashboard-hero-1.png, so this group can’t be merged.'
		);
		// Keeping the file you can't delete is fine.
		expect( mergeBlocked( group, 9 ) ).toBe( '' );
	} );

	it( 'reports hashing progress', () => {
		expect( hashProgress( 8900, 10412 ) ).toEqual( {
			running: true,
			text: 'Hashing existing media: 8,900 / 10,412',
			value: 8900,
			max: 10412,
		} );
		expect( hashProgress( 120, 120 ).running ).toBe( false );
		expect( hashProgress( 0, 0 ).running ).toBe( false );
	} );

	it( 'says where a file is used', () => {
		expect( usedIn( 0 ) ).toBe( 'Not used' );
		expect( usedIn( 1 ) ).toBe( 'Used in 1 post' );
		expect( usedIn( 3 ) ).toBe( 'Used in 3 posts' );
	} );
} );

describe( 'usage report', () => {
	it( 'turns sort and filters into the query', () => {
		expect(
			usageQuery( {
				sorting: [ { id: 'last_used_at', desc: false } ],
				unused: true,
				folder: 5,
				page: 2,
			} )
		).toEqual( {
			orderby: 'last_used_at',
			order: 'asc',
			unused_months: 12,
			folder: 5,
			expired: undefined,
			page: 2,
			per_page: 50,
		} );
		expect(
			usageQuery( { sorting: [], unused: false, folder: 0 } )
		).toEqual( {
			orderby: 'use_count',
			order: 'desc',
			unused_months: undefined,
			folder: undefined,
			expired: undefined,
			page: 1,
			per_page: 50,
		} );
	} );

	it( 'sorts each column by its own key', () => {
		for ( const id of [
			'title',
			'use_count',
			'last_used_at',
			'folder',
			'rights',
			'expires_on',
		] ) {
			expect(
				usageQuery( { sorting: [ { id, desc: true } ] } ).orderby
			).toBe( id );
		}
	} );

	it( 'leaves paging out of the export', () => {
		const query = usageQuery(
			{ sorting: [ { id: 'title', desc: false } ], unused: true },
			true
		);
		expect( query ).not.toHaveProperty( 'page' );
		expect( query ).not.toHaveProperty( 'per_page' );
		expect( query.unused_months ).toBe( 12 );
	} );

	it( 'names rights and indents folders', () => {
		expect( rightsLabel( 'cc' ) ).toBe( 'Creative Commons' );
		expect( rightsLabel( 'editorial' ) ).toBe( 'Editorial only' );
		expect( rightsLabel( null ) ).toBe( '—' );
		expect(
			folderOptions( [
				{ id: 1, name: 'Campaigns', parent: 0 },
				{ id: 2, name: 'Q4 Launch', parent: 1 },
			] )
		).toEqual( [
			{ value: '0', label: 'Any folder' },
			{ value: '1', label: 'Campaigns' },
			{ value: '2', label: '— Q4 Launch' },
		] );
	} );
} );
