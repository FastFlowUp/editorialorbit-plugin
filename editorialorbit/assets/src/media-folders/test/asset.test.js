/*
 * File details helpers, duplicate polling and the delete warning (EO-LIB-005, EO-LIB-006,
 * EO-LIB-007, EO-STO-005).
 *
 * @covers TC-LIB-005
 * @covers TC-LIB-006b
 * @covers TC-LIB-006c
 * @covers TC-LIB-007b
 * @covers TC-LIB-007c
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	firstDuplicate,
	offloadLine,
	publishedUsage,
	rightsFields,
	rightsOptions,
	rightsPatch,
	usageRows,
	waitForHash,
} from '../asset';
import { duplicateNotices, resolveUpload, watchUpload } from '../duplicates';

describe( 'rights', () => {
	it( 'offers exactly the five rights types', () => {
		expect( rightsOptions().map( ( option ) => option.label ) ).toEqual( [
			'Owned',
			'Licensed',
			'Creative Commons',
			'Editorial only',
			'Unknown',
		] );
	} );

	it( 'sends only changed fields, null to clear a type or date', () => {
		const before = rightsFields( {
			rights: {
				type: 'licensed',
				credit: 'Unsplash / J. Doe',
				source_url: null,
				notes: null,
				expires_on: '2026-11-30',
			},
		} );
		expect(
			rightsPatch( before, {
				...before,
				credit: 'Getty',
				expires_on: '',
				rights_type: '',
			} )
		).toEqual( { credit: 'Getty', expires_on: null, rights_type: null } );
		expect( rightsPatch( before, before ) ).toEqual( {} );
	} );
} );

describe( 'usage', () => {
	const asset = {
		usage: [
			{ post_id: 1, status: 'publish' },
			{ post_id: 1, status: 'publish', context: 'featured' },
			{ post_id: 2, status: 'publish' },
			{ post_id: 3, status: 'draft' },
		],
	};

	it( 'counts published posts once each', () => {
		expect( publishedUsage( asset ) ).toBe( 2 );
		expect( publishedUsage( { usage: [] } ) ).toBe( 0 );
		expect( publishedUsage( null ) ).toBe( 0 );
	} );

	it( 'lists each post once', () => {
		expect( usageRows( asset ).map( ( row ) => row.post_id ) ).toEqual( [
			1, 2, 3,
		] );
	} );
} );

describe( 'storage line', () => {
	it( 'describes where the file is kept', () => {
		expect( offloadLine( undefined ) ).toBeNull();
		expect( offloadLine( { state: 'none' } ) ).toBeNull();
		expect(
			offloadLine( { state: 'offloaded', local_present: true } ).text
		).toBe( 'In storage' );
		expect(
			offloadLine( { state: 'offloaded', local_present: false } ).text
		).toBe( 'In storage · local copy removed' );
		expect(
			offloadLine( {
				state: 'failed',
				error: { message: 'Access denied' },
			} )
		).toEqual( {
			tone: 'error',
			text: 'Couldn’t be moved: Access denied',
		} );
	} );
} );

describe( 'duplicates', () => {
	it( 'picks the oldest other copy', () => {
		expect( firstDuplicate( { id: 9, duplicates: [ 7, 3, 9 ] } ) ).toBe(
			3
		);
		expect( firstDuplicate( { id: 9, duplicates: [] } ) ).toBe( 0 );
	} );

	it( 'polls until the file is hashed', async () => {
		const load = jest
			.fn()
			.mockResolvedValueOnce( { id: 5, sha256: null } )
			.mockResolvedValueOnce( { id: 5, sha256: null } )
			.mockResolvedValueOnce( {
				id: 5,
				sha256: 'abc',
				duplicates: [ 2 ],
			} );
		const wait = jest.fn( () => Promise.resolve() );
		const asset = await waitForHash( 5, { load, wait, interval: 2000 } );
		expect( asset.sha256 ).toBe( 'abc' );
		expect( load ).toHaveBeenCalledTimes( 3 );
		expect( wait ).toHaveBeenCalledWith( 2000 );
	} );

	it( 'gives up after the last attempt or a 404', async () => {
		const wait = () => Promise.resolve();
		const never = jest.fn( async () => ( { sha256: null } ) );
		expect(
			await waitForHash( 5, { load: never, wait, attempts: 3 } )
		).toBeNull();
		expect( never ).toHaveBeenCalledTimes( 3 );
		const gone = jest.fn( () =>
			Promise.reject( { data: { status: 404 } } )
		);
		expect( await waitForHash( 5, { load: gone, wait } ) ).toBeNull();
		expect( gone ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'raises a notice and resolves it', async () => {
		const client = jest.fn( async ( path ) => {
			if ( path === '/assets/11' ) {
				return { id: 11, sha256: 'abc', duplicates: [ 4 ] };
			}
			if ( path === '/assets/4' ) {
				return { id: 4, title: 'dashboard-hero.png' };
			}
			return { use_id: 4 };
		} );
		const notice = await watchUpload(
			11,
			{ wait: () => Promise.resolve() },
			client
		);
		expect( notice ).toEqual( {
			newId: 11,
			existingId: 4,
			title: 'dashboard-hero.png',
		} );
		expect( duplicateNotices.getState() ).toHaveLength( 1 );
		expect( await resolveUpload( notice, 'use_existing', client ) ).toBe(
			4
		);
		expect( client ).toHaveBeenLastCalledWith(
			'/duplicates/resolve-upload',
			{
				method: 'POST',
				data: { new_id: 11, existing_id: 4, action: 'use_existing' },
			}
		);
		expect( duplicateNotices.getState() ).toHaveLength( 0 );
	} );
} );
