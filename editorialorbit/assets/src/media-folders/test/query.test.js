/*
 * Filter → media query mapping (EO-LIB-002, EO-LIB-003, EO-LIB-005, EO-LIB-009).
 *
 * @covers TC-LIB-002c
 * @covers TC-LIB-002d
 * @covers TC-LIB-002e
 * @covers TC-LIB-003b
 * @covers TC-LIB-005g
 * @covers TC-LIB-009b
 */
import {
	DEFAULT_FILTER,
	filterFromParams,
	filterToProps,
	filterToUrl,
	sourceFolder,
	staysInView,
	isMediaUpload,
	uploadFolder,
	watchesUploads,
	withUploadFolder,
} from '../query';

const folders = [
	{ id: 1, name: 'Campaigns', parent: 0, count: 2 },
	{ id: 3, name: 'Q4 Launch', parent: 1, count: 86 },
];

describe( 'filterToProps', () => {
	it( 'sends nothing for All files', () => {
		expect( filterToProps( DEFAULT_FILTER ) ).toEqual( {
			eorb_folder: null,
			eorb_subfolders: null,
			eorb_status: null,
			eorb_rights: null,
			eorb_label: null,
		} );
	} );

	it( 'sends a folder, with subfolders only when asked', () => {
		const off = filterToProps( { ...DEFAULT_FILTER, view: 'folder:1' } );
		expect( off.eorb_folder ).toBe( '1' );
		expect( off.eorb_subfolders ).toBeNull();
		const on = filterToProps( {
			...DEFAULT_FILTER,
			view: 'folder:1',
			subfolders: true,
		} );
		expect( on.eorb_subfolders ).toBe( '1' );
	} );

	it( 'sends Unfiled, statuses, rights and labels', () => {
		expect(
			filterToProps( { ...DEFAULT_FILTER, view: 'unfiled' } ).eorb_folder
		).toBe( 'unfiled' );
		expect(
			filterToProps( { ...DEFAULT_FILTER, view: 'status:archived' } )
		).toMatchObject( { eorb_status: 'archived', eorb_folder: null } );
		expect(
			filterToProps( {
				...DEFAULT_FILTER,
				rights: 'licensed',
				label: 'eorb_lbl_pillar:12',
			} )
		).toMatchObject( {
			eorb_rights: 'licensed',
			eorb_label: 'eorb_lbl_pillar:12',
		} );
	} );

	it( 'drops values the server would refuse', () => {
		expect(
			filterToProps( {
				...DEFAULT_FILTER,
				rights: 'stolen',
				label: 'x:y',
			} )
		).toMatchObject( { eorb_rights: null, eorb_label: null } );
	} );
} );

describe( 'filterFromParams and filterToUrl', () => {
	it( 'round-trips through the list view URL', () => {
		const filter = {
			...DEFAULT_FILTER,
			view: 'folder:3',
			subfolders: true,
			rights: 'cc',
		};
		const url = filterToUrl(
			filter,
			'https://site.test/wp-admin/upload.php?mode=list&paged=3&eorb_status=expired'
		);
		const params = new URL( url ).searchParams;
		expect( params.get( 'mode' ) ).toBe( 'list' );
		expect( params.get( 'paged' ) ).toBeNull();
		expect( params.get( 'eorb_status' ) ).toBeNull();
		expect( params.get( 'eorb_folder' ) ).toBe( '3' );
		expect( filterFromParams( params ) ).toEqual( filter );
	} );

	it( 'reads library props', () => {
		expect(
			filterFromParams( {
				eorb_folder: 'unfiled',
				eorb_label: 'category:4',
			} )
		).toEqual( {
			...DEFAULT_FILTER,
			view: 'unfiled',
			label: 'category:4',
		} );
		expect( filterFromParams( { eorb_status: 'expiring' } ).view ).toBe(
			'status:expiring'
		);
		expect( filterFromParams( {} ) ).toEqual( DEFAULT_FILTER );
	} );
} );

describe( 'moves and uploads', () => {
	it( 'files uploads in the open folder only', () => {
		expect( uploadFolder( { ...DEFAULT_FILTER, view: 'folder:3' } ) ).toBe(
			3
		);
		expect( uploadFolder( { ...DEFAULT_FILTER, view: 'unfiled' } ) ).toBe(
			0
		);
		expect(
			uploadFolder( { ...DEFAULT_FILTER, view: 'status:expired' } )
		).toBe( 0 );
	} );

	it( 'knows where the files on screen are', () => {
		expect( sourceFolder( { ...DEFAULT_FILTER, view: 'folder:3' } ) ).toBe(
			3
		);
		expect(
			sourceFolder( {
				...DEFAULT_FILTER,
				view: 'folder:1',
				subfolders: true,
			} )
		).toBeNull();
		expect( sourceFolder( { ...DEFAULT_FILTER, view: 'unfiled' } ) ).toBe(
			0
		);
		expect( sourceFolder( DEFAULT_FILTER ) ).toBeNull();
	} );

	it( 'says whether moved files stay in the view', () => {
		const folder = { ...DEFAULT_FILTER, view: 'folder:1' };
		expect( staysInView( folder, 3, folders ) ).toBe( false );
		expect(
			staysInView( { ...folder, subfolders: true }, 3, folders )
		).toBe( true );
		expect(
			staysInView( { ...DEFAULT_FILTER, view: 'unfiled' }, 3, folders )
		).toBe( false );
		expect( staysInView( DEFAULT_FILTER, 3, folders ) ).toBe( true );
	} );

	it( 'keeps watching the upload queue in a folder view only', () => {
		expect(
			watchesUploads( { posts_per_page: 80, orderby: 'date' } )
		).toBe( false );
		expect(
			watchesUploads( { posts_per_page: 80, eorb_folder: '3' } )
		).toBe( true );
		expect(
			watchesUploads( {
				eorb_folder: '3',
				eorb_rights: 'cc',
			} )
		).toBe( false );
		expect(
			watchesUploads( { eorb_folder: '3', eorb_status: null } )
		).toBe( true );
	} );
} );

describe( 'uploads through REST (WordPress 7.1+, R979)', () => {
	const upload = () => {
		const body = new FormData();
		body.append( 'file', new Blob( [ 'x' ] ), 'a.jpg' );
		return {
			method: 'POST',
			path: '/wp/v2/media?_embed=wp%3Afeaturedmedia',
			body,
		};
	};

	it( 'knows an upload from the media sub-routes and other requests', () => {
		expect( isMediaUpload( upload() ) ).toBe( true );
		expect(
			isMediaUpload( { ...upload(), path: '/wp/v2/media/12/finalize' } )
		).toBe( false );
		expect( isMediaUpload( { ...upload(), method: 'GET' } ) ).toBe( false );
		expect(
			isMediaUpload( { method: 'POST', path: '/wp/v2/media', data: {} } )
		).toBe( false );
	} );

	it( 'adds the open folder, keeps the file and leaves other requests alone', () => {
		const before = upload();
		const after = withUploadFolder( before, 42 );
		expect( after.body.get( 'eorb_upload_folder' ) ).toBe( '42' );
		expect( after.body.get( 'file' ) ).toBeTruthy();
		expect( before.body.get( 'eorb_upload_folder' ) ).toBeNull();
		expect( withUploadFolder( before, 0 ) ).toBe( before );
		const other = { method: 'POST', path: '/wp/v2/media/3/finalize' };
		expect( withUploadFolder( other, 42 ) ).toBe( other );
	} );
} );
