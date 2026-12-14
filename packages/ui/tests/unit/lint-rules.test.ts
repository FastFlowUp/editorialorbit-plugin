/**
 * @jest-environment node
 *
 * Lint guards of the package.
 *
 * @covers TC-DS-001f Stylelint fails on a hard-coded hex or px; tokens pass
 * @covers TC-DS-013  @wordpress/* imports and window.wp only inside src/wp/
 */
import { spawnSync } from 'node:child_process';
import { dirname, join, resolve } from 'node:path';
// eslint-disable-next-line import/no-extraneous-dependencies
import { ESLint } from 'eslint';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const FIXTURES = join( PACKAGE_ROOT, 'tests/fixtures' );

describe( 'stylelint (TC-DS-001f)', () => {
	const stylelint = ( file: string ) =>
		spawnSync(
			process.execPath,
			[
				join(
					dirname( require.resolve( 'stylelint' ) ),
					'../bin/stylelint.mjs'
				),
				'--config',
				join( PACKAGE_ROOT, '.stylelintrc.json' ),
				'--formatter',
				'json',
				file,
			],
			{ cwd: PACKAGE_ROOT, encoding: 'utf8' }
		);

	it( 'fails a component stylesheet with a hard-coded hex and px', () => {
		const result = stylelint(
			join( FIXTURES, 'stylelint/hard-coded.css' )
		);
		expect( result.status ).not.toBe( 0 );
		const [ report ] = JSON.parse( result.stdout || result.stderr );
		const hits = report.warnings
			.filter(
				( w: { rule: string } ) =>
					w.rule === 'declaration-property-value-disallowed-list'
			)
			.map( ( w: { line: number } ) => w.line );
		// Line 3 is `color: #6D3FD6`, line 4 is `padding: 12px`.
		expect( hits ).toEqual( [ 3, 4 ] );
	} );

	it( 'passes the same stylesheet written with tokens, 0 and a 1px hairline', () => {
		const result = stylelint(
			join( FIXTURES, 'stylelint/tokens-only.css' )
		);
		expect( result.stdout + result.stderr ).not.toContain( 'disallowed' );
		expect( result.status ).toBe( 0 );
	} );

	it( 'passes the package stylesheets', () => {
		const result = stylelint( join( PACKAGE_ROOT, 'src/**/*.css' ) );
		expect( result.status ).toBe( 0 );
	} );
} );

describe( 'ESLint boundary (TC-DS-013)', () => {
	const eslint = new ESLint( { cwd: PACKAGE_ROOT } );
	const ruleIds = async ( code: string, filePath: string ) => {
		const [ result ] = await eslint.lintText( code, {
			filePath: join( PACKAGE_ROOT, filePath ),
		} );
		return result.messages.map( ( m ) => m.ruleId );
	};

	it( 'refuses @wordpress/* imports outside src/wp/', async () => {
		const ids = await ruleIds(
			"import { createElement } from '@wordpress/element';\nexport const x = createElement;\n",
			'src/components/Example/Example.tsx'
		);
		expect( ids ).toContain( 'no-restricted-imports' );
	} );

	it( 'allows them in src/wp/mount.tsx', async () => {
		const ids = await ruleIds(
			"import { createElement } from '@wordpress/element';\nexport const x = createElement;\n",
			'src/wp/mount.tsx'
		);
		expect( ids ).not.toContain( 'no-restricted-imports' );
	} );

	it( 'refuses window.wp and the wp global outside src/wp/', async () => {
		const ids = await ruleIds(
			'export const a = window.wp;\nexport const b = wp.a11y;\n',
			'src/components/Example/Example.tsx'
		);
		expect( ids ).toContain( 'no-restricted-properties' );
		expect( ids ).toContain( 'no-restricted-globals' );
	} );
} );
