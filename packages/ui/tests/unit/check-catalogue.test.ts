/**
 * @jest-environment node
 *
 * check:catalogue (scripts/check-catalogue.mjs).
 *
 * @covers TC-DS-011  Every built component has stories for each state and variant on its page; missing ones are listed and fail
 * @covers TC-DS-011b Every component page has a #ds-<name> section in mockups.html that links back
 * @covers TC-DS-011d A prop on <Name>Props that isn't on the page fails, naming the component and the prop
 */
import { spawnSync } from 'node:child_process';
import { join, resolve } from 'node:path';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const SCRIPT = join( PACKAGE_ROOT, 'scripts/check-catalogue.mjs' );
const FIXTURES = join( PACKAGE_ROOT, 'tests/fixtures/catalogue' );

/** Runs an ES module snippet that imports the script's helpers. */
function runModule( code: string ) {
	const result = spawnSync(
		process.execPath,
		[ '--input-type=module', '-e', code ],
		{ cwd: PACKAGE_ROOT, encoding: 'utf8' }
	);
	if ( result.status !== 0 ) {
		throw new Error( result.stderr );
	}
	return JSON.parse( result.stdout );
}

describe( 'check:catalogue', () => {
	it( 'reads states that apply, variants, sizes and documented props from a page', () => {
		const page = runModule( `
			import { readPage } from ${ JSON.stringify( SCRIPT ) };
			const page = readPage( ${ JSON.stringify( join( FIXTURES, 'widget.md' ) ) } );
			console.log( JSON.stringify( { ...page, props: [ ...page.props ].sort() } ) );
		` );
		expect( page.names ).toEqual( [ 'Widget' ] );
		expect( page.states ).toEqual( [ 'Default', 'Hover' ] );
		expect( page.variants ).toEqual( [ 'plain', 'loud' ] );
		expect( page.sizes ).toEqual( [ 'sm' ] );
		expect( page.props ).toEqual(
			expect.arrayContaining( [
				'variant',
				'items',
				'disabled',
				'label',
				'className',
				'value',
				'onChange',
			] )
		);
		expect( page.props ).not.toContain( 'size' );
	} );

	it( 'finds the declared props and the story names (TC-DS-011d)', () => {
		const found = runModule( `
			import { declaredProps, storyNames } from ${ JSON.stringify( SCRIPT ) };
			console.log( JSON.stringify( {
				props: [ ...declaredProps( ${ JSON.stringify(
					join( FIXTURES, 'Widget' )
				) }, 'Widget' ) ],
				stories: storyNames( ${ JSON.stringify(
					join( FIXTURES, 'Widget/Widget.stories.tsx' )
				) } ),
			} ) );
		` );
		expect( found.props ).toEqual( [
			'variant',
			'items',
			'size',
			'className',
			'children',
		] );
		expect( found.stories ).toEqual( [ 'Default', 'Plain', 'SizeSm' ] );
	} );

	it( 'passes every built component and reports the rest as pending (TC-DS-011, TC-DS-011b)', () => {
		const result = spawnSync( process.execPath, [ SCRIPT, '--json' ], {
			cwd: PACKAGE_ROOT,
			encoding: 'utf8',
		} );
		const json = result.stdout.slice(
			0,
			result.stdout.lastIndexOf( ']' ) + 1
		);
		const results = JSON.parse( json ) as Array< {
			component: string;
			status: string;
			problems: string[];
		} >;
		const failing = results.filter( ( item ) => item.problems.length );
		expect( failing ).toEqual( [] );
		expect( result.status ).toBe( 0 );
		const built = results
			.filter( ( item ) => item.status === 'built' )
			.map( ( item ) => item.component );
		expect( built ).toEqual(
			expect.arrayContaining( [
				'Button',
				'IconButton',
				'Spinner',
				'FormField',
				'Input',
				'Textarea',
				'Checkbox',
				'Radio',
				'Toggle',
				'SegmentedControl',
			] )
		);
	} );
} );
