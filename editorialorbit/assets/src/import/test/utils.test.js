/**
 * Settings › Import helpers (SCR-IMP-01, SCR-IMP-02; M2-T17).
 */
import {
	cliCommand,
	entityLabel,
	groupMissing,
	isRunning,
	jobUrl,
	progressRows,
	runResult,
	runSubtitle,
	runTitle,
	summarySentence,
	totalRows,
} from '../utils';
import { registerImport } from '../tab';

describe( 'run words', () => {
	it( 'names the source and the day', () => {
		expect(
			runTitle( {
				source: { platform: 'optimizely_cmp' },
				started_at: '2026-11-03T10:00:00+00:00',
			} )
		).toBe( 'From CMP · 3 Nov' );
		expect( runTitle( { source: { platform: 'csv' } } ) ).toBe(
			'From a spreadsheet'
		);
	} );

	it( 'says what the result was', () => {
		expect(
			runResult( { status: 'done', counts: { failed: 0 } } )
		).toEqual( {
			tone: 'ok',
			text: 'Finished',
		} );
		expect(
			runResult( { status: 'done', counts: { failed: 3 } } ).text
		).toBe( 'Finished · 3 couldn’t be imported' );
		expect(
			runResult( {
				status: 'done',
				dry_run: true,
				counts: { failed: 0 },
			} )
		).toEqual( { tone: 'ok', text: 'Test passed' } );
		expect( runResult( { status: 'failed' } ).tone ).toBe( 'error' );
		expect( runResult( { status: 'importing' } ).text ).toBe( 'Importing' );
	} );

	it( 'marks test runs and running runs', () => {
		expect( runSubtitle( { dry_run: true } ) ).toBe(
			'Test run · nothing was saved'
		);
		expect( isRunning( { status: 'validating' } ) ).toBe( true );
		expect( isRunning( { status: 'done' } ) ).toBe( false );
	} );
} );

describe( 'totals', () => {
	const totals = {
		history: { created: 80, updated: 0, skipped: 0, failed: 0 },
		tasks: { created: 18, updated: 2, skipped: 1, failed: 2 },
		users: { created: 0, skipped: 8 },
		campaigns: { created: 7 },
		watchers: { created: 0 },
	};

	it( 'orders rows as imported and leaves out empty ones', () => {
		const rows = totalRows( totals );
		expect( rows.map( ( row ) => row.key ) ).toEqual( [
			'campaigns',
			'tasks',
			'history',
		] );
		expect( rows[ 1 ] ).toMatchObject( {
			label: 'Tasks',
			imported: 20,
			failed: 2,
		} );
		expect( entityLabel( 'workflows' ) ).toBe( 'Sets of steps' );
	} );

	it( 'sums the summary sentence', () => {
		expect( summarySentence( totals ) ).toBe(
			'Imported 107 items · 2 couldn’t be imported · 1 unchanged.'
		);
		expect( summarySentence( totals, true ) ).toMatch(
			/^Would add 105 and update 2/
		);
	} );

	it( 'lists progress of phases with records', () => {
		expect(
			progressRows( {
				labels: { done: 5, total: 5 },
				teams: { done: 0, total: 0 },
			} )
		).toEqual( [
			{ key: 'labels', label: 'Label types', done: 5, total: 5 },
		] );
	} );
} );

describe( 'urls and commands', () => {
	it( 'sets and clears the job', () => {
		const base =
			'https://site.test/wp-admin/admin.php?page=eorb-settings&tab=import';
		expect( jobUrl( base, 14 ) ).toBe( `${ base }&job=14` );
		expect( jobUrl( `${ base }&job=14`, null ) ).toBe( base );
	} );

	it( 'shows the CLI command', () => {
		expect( cliCommand( true ) ).toBe(
			'wp editorialorbit import bundle.zip --user=<your-login> --dry-run'
		);
	} );
} );

describe( 'registerImport', () => {
	afterEach( () => {
		delete window.editorialOrbit;
	} );

	it( 'registers the import section', () => {
		const registerTab = jest.fn( () => true );
		window.editorialOrbit = { settings: { registerTab } };
		expect( registerImport() ).toBe( true );
		expect( registerTab ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'import',
				title: 'Import & export',
			} )
		);
	} );

	it( 'does nothing without the shell', () => {
		expect( registerImport() ).toBe( false );
	} );
} );

describe( 'groupMissing', () => {
	it( 'counts each type with a few examples', () => {
		const rows = [ 't1', 't2', 't3', 't4' ].map( ( id ) => ( {
			entity: 'tasks',
			source_id: id,
		} ) );
		rows.push( { entity: 'campaigns', source_id: 'c1' } );
		expect( groupMissing( rows ) ).toEqual( [
			{
				rowId: 'tasks',
				item: 'Tasks',
				count: 4,
				examples: 't1, t2, t3, …',
			},
			{ rowId: 'campaigns', item: 'Campaigns', count: 1, examples: 'c1' },
		] );
	} );
} );
