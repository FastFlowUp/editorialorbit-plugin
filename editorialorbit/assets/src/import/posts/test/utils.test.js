/*
 * Settings › Import & export › Posts (SCR-SET-20, EO-PLAN-042, M9-T05).
 *
 * @covers TC-PLAN-042a (unit part) the export body carries the filters and the picked columns.
 * @covers TC-PLAN-042c (unit part) the mapping is checked before the dry run.
 * @covers TC-PLAN-042k (unit part) the tab comes from `&section=`, a CMP run link opens the CMP tab.
 */
import {
	columnGroups,
	countsSentence,
	emptyExport,
	exportBody,
	exportFilters,
	exportLabel,
	importStep,
	isDate,
	mappingProblem,
	sectionFromUrl,
	targetOptions,
} from '../utils';

const PAGE =
	'https://site.test/wp-admin/admin.php?page=eorb-settings&tab=import';

describe( 'import and export tabs', () => {
	it( 'opens Posts, or CMP for a run link', () => {
		expect( sectionFromUrl( PAGE ) ).toBe( 'posts' );
		expect( sectionFromUrl( `${ PAGE }&job=4` ) ).toBe( 'cmp' );
		expect( sectionFromUrl( `${ PAGE }&section=cmp` ) ).toBe( 'cmp' );
		expect( sectionFromUrl( `${ PAGE }&section=nope` ) ).toBe( 'posts' );
		expect( sectionFromUrl( 'not a url' ) ).toBe( 'posts' );
	} );
} );

describe( 'export', () => {
	it( 'sends the filters and, for CSV, the columns', () => {
		const form = {
			...emptyExport( [ 'id', 'title' ] ),
			statuses: [ 'publish' ],
			from: '2026-01-01',
			to: 'soon',
			category: '7',
			campaign: '',
		};
		expect( exportFilters( form ) ).toEqual( {
			post_type: [ 'post' ],
			status: [ 'publish' ],
			from: '2026-01-01',
			category: 7,
		} );
		expect( exportBody( form ).columns ).toEqual( [ 'id', 'title' ] );
		expect(
			exportBody( { ...form, format: 'wxr' } ).columns
		).toBeUndefined();
		expect( isDate( 'soon' ) ).toBe( false );
		expect( isDate( '' ) ).toBe( true );
		expect( exportLabel( 1 ) ).toBe( 'Export 1 post' );
	} );

	it( 'groups the columns for the picker', () => {
		const groups = columnGroups( [
			{ key: 'id', label: 'ID', group: 'post' },
			{ key: 'campaign', label: 'Campaign', group: 'plan' },
			{ key: 'title', label: 'Title', group: 'post' },
			{ key: 'field:region', label: 'Region', group: 'fields' },
		] );
		expect( groups.map( ( group ) => group.title ) ).toEqual( [
			'Post',
			'Plan',
			'Custom fields',
		] );
		expect( groups[ 0 ].columns ).toHaveLength( 2 );
	} );
} );

describe( 'import', () => {
	it( 'checks the mapping', () => {
		expect( mappingProblem( [ 'title', '' ], 'none' ) ).toBe( '' );
		expect( mappingProblem( [ 'title', 'title' ], 'none' ) ).toMatch(
			/one column/
		);
		expect( mappingProblem( [ 'content' ], 'none' ) ).toMatch( /title/ );
		expect( mappingProblem( [ 'title' ], 'slug' ) ).toMatch( /match on/ );
		expect(
			targetOptions( [ { key: 'title', label: 'Title' } ] )[ 0 ]
		).toEqual( { value: '', label: 'Skip this column' } );
	} );

	it( 'follows the steps and words the result', () => {
		expect( importStep( null ) ).toBe( 'upload' );
		expect( importStep( { status: 'uploaded' } ) ).toBe( 'map' );
		expect( importStep( { status: 'checked' } ) ).toBe( 'checked' );
		expect( importStep( { status: 'running' } ) ).toBe( 'import' );
		expect(
			countsSentence(
				{ created: 3, updated: 2, skipped: 1, failed: 2 },
				true
			)
		).toBe(
			'3 to create and 2 to update. 1 row skipped. 2 rows can’t be imported.'
		);
		expect( countsSentence( { created: 1 } ) ).toBe(
			'1 created and 0 updated.'
		);
	} );
} );
