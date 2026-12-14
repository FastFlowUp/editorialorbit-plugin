/**
 * @jest-environment node
 *
 * Token pipeline (M1-T118, EO-DS-001).
 *
 * @covers TC-DS-001  Outputs written; tokens.css starts with @layer eo.tokens, scoped to .eo-root, .eo-portal
 * @covers TC-DS-001b Every colour, dimension, shadow, duration and z token has exactly one --eo-* variable with the same value
 * @covers TC-DS-001c The contrast gate fails, names the token, ratio and minimum, and changes no output
 * @covers TC-DS-001d A broken reference fails with its path
 * @covers TC-DS-001e (unit part) The admin-scheme SCSS reads color.accent and color.accent-tint
 */
import { spawnSync } from 'node:child_process';
import {
	existsSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
	mkdirSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const SCRIPT = join( PACKAGE_ROOT, 'scripts/build-tokens.mjs' );
const TOKENS = join( PACKAGE_ROOT, 'tokens/tokens.json' );
const OUTPUTS = [
	'dist/tokens.css',
	'src/tokens.ts',
	'scss/_admin-scheme.scss',
	'php/tokens.php',
];

type Tree = Record< string, any >;

const source = (): Tree => JSON.parse( readFileSync( TOKENS, 'utf8' ) );

function run( tree: Tree, extra: string[] = [] ) {
	const dir = mkdtempSync( join( tmpdir(), 'eo-tokens-' ) );
	const src = join( dir, 'tokens.json' );
	writeFileSync( src, JSON.stringify( tree ) );
	const result = spawnSync(
		process.execPath,
		[ SCRIPT, '--src', src, '--out', dir, ...extra ],
		{ encoding: 'utf8' }
	);
	return { dir, ...result };
}

function flatten(
	tree: Tree,
	path: string[] = [],
	out = new Map< string, any >()
) {
	for ( const [ key, node ] of Object.entries( tree ) ) {
		if ( key.startsWith( '$' ) || ! node || typeof node !== 'object' ) {
			continue;
		}
		if ( '$value' in node ) {
			out.set( [ ...path, key ].join( '.' ), node );
		} else {
			flatten( node, [ ...path, key ], out );
		}
	}
	return out;
}

const varName = ( path: string ) =>
	'--eo-' +
	path
		.split( '.' )
		.map( ( p ) =>
			p.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase()
		)
		.join( '-' );

describe( 'build-tokens', () => {
	let out: ReturnType< typeof run >;

	beforeAll( () => {
		out = run( source() );
	} );

	afterAll( () => {
		rmSync( out.dir, { recursive: true, force: true } );
	} );

	it( 'writes every output and scopes tokens.css to the roots (TC-DS-001)', () => {
		expect( out.status ).toBe( 0 );
		for ( const file of OUTPUTS ) {
			expect( existsSync( join( out.dir, file ) ) ).toBe( true );
		}
		const css = readFileSync( join( out.dir, 'dist/tokens.css' ), 'utf8' );
		expect( css.startsWith( '@layer eo.tokens {' ) ).toBe( true );
		expect( css ).toMatch(
			/@layer eo\.tokens \{[\s\S]*?\.eo-root,\s*\.eo-portal \{/
		);
		expect( css ).toContain( '@media (prefers-reduced-motion: reduce)' );
	} );

	it( 'gives every token exactly one --eo-* variable with the same value (TC-DS-001b)', () => {
		const css = readFileSync( join( out.dir, 'dist/tokens.css' ), 'utf8' );
		const main = css.slice( 0, css.indexOf( '@media' ) );
		const declared = new Map< string, string[] >();
		for ( const [ , name, value ] of main.matchAll(
			/^\s*(--eo-[\w-]+):\s*(.+?);(?:\s*\/\*.*\*\/)?$/gm
		) ) {
			declared.set( name, [ ...( declared.get( name ) ?? [] ), value ] );
		}
		const literal = ( name: string, seen: string[] = [] ): string => {
			const [ value ] = declared.get( name ) ?? [ '' ];
			return value.replace( /var\((--eo-[\w-]+)\)/g, ( _, inner ) =>
				seen.includes( inner )
					? ''
					: literal( inner, [ ...seen, name ] )
			);
		};

		const tokens = flatten( source() );
		const resolveJson = ( value: any ): any =>
			typeof value === 'string'
				? value.replace( /\{([^}]+)\}/g, ( _, ref ) =>
						resolveJson( tokens.get( ref ).$value )
				  )
				: value;

		const valueTypes = [ 'color', 'dimension', 'shadow', 'duration' ];
		const compared = [ ...tokens ].filter(
			( [ path, token ] ) =>
				valueTypes.includes( token.$type ) || path.startsWith( 'z.' )
		);
		for ( const [ path ] of tokens ) {
			expect( declared.get( varName( path ) ) ).toHaveLength( 1 );
		}
		for ( const [ path, token ] of compared ) {
			expect( literal( varName( path ) ).toLowerCase() ).toBe(
				String( resolveJson( token.$value ) ).toLowerCase()
			);
		}
		expect( compared.length ).toBeGreaterThan( 200 );
		expect( literal( '--eo-color-ink-3' ) ).toBe( '#5F6E85' );
		expect( literal( '--eo-space-4' ) ).toBe( '16px' );
		expect( literal( '--eo-z-dialog' ) ).toBe( '100010' );
		// Aliases from tokens.md.
		expect( literal( '--eo-ink-3' ) ).toBe( '#5F6E85' );
		expect( literal( '--eo-accent' ) ).toBe( '#6D3FD6' );
		expect( literal( '--eo-shadow-2' ) ).toBe(
			literal( '--eo-shadow-floating' )
		);
	} );

	it( 'writes every token into the TypeScript and PHP outputs', () => {
		const ts = readFileSync( join( out.dir, 'src/tokens.ts' ), 'utf8' );
		const php = readFileSync( join( out.dir, 'php/tokens.php' ), 'utf8' );
		for ( const path of flatten( source() ).keys() ) {
			expect( ts ).toContain( `| '${ path }'` );
			expect( php ).toContain( `'${ path }'` );
		}
		expect( ts ).toContain( 'export function statusStyle(' );
		expect( php ).toContain( 'declare(strict_types=1);' );
		expect( php ).toContain( "defined( 'ABSPATH' ) || exit;" );
	} );

	it( 'maps the admin colour scheme to the accent tokens (TC-DS-001e unit part)', () => {
		const scss = readFileSync(
			join( out.dir, 'scss/_admin-scheme.scss' ),
			'utf8'
		);
		expect( scss ).toMatch(
			/^\$highlight-color: #6D3FD6; \/\/ color\.accent$/m
		);
		expect( scss ).toMatch(
			/^\$menu-current-background: #F5F1FE; \/\/ color\.accent-tint$/m
		);
		expect( scss ).toMatch( /^\$menu-current-text: #6D3FD6;/m );
	} );

	it( 'fails the contrast gate without touching the outputs (TC-DS-001c)', () => {
		const tree = source();
		tree.color[ 'ink-3' ].$value = '#8A90A0';
		const dir = mkdtempSync( join( tmpdir(), 'eo-tokens-' ) );
		for ( const file of OUTPUTS ) {
			mkdirSync( join( dir, file, '..' ), { recursive: true } );
			writeFileSync( join( dir, file ), 'untouched' );
		}
		const src = join( dir, 'tokens.json' );
		writeFileSync( src, JSON.stringify( tree ) );
		const result = spawnSync(
			process.execPath,
			[ SCRIPT, '--src', src, '--out', dir ],
			{
				encoding: 'utf8',
			}
		);
		expect( result.status ).not.toBe( 0 );
		// #8A90A0 is 3.19:1 on white and 2.90:1 on color.surface-2, the pair tokens.json declares.
		expect( result.stderr ).toContain( 'color.ink-3: 2.90:1' );
		expect( result.stderr ).toContain( 'below the minimum 4.5:1' );
		for ( const file of OUTPUTS ) {
			expect( readFileSync( join( dir, file ), 'utf8' ) ).toBe(
				'untouched'
			);
		}
		rmSync( dir, { recursive: true, force: true } );
	} );

	it( 'fails on a broken reference and names its path (TC-DS-001d)', () => {
		const tree = source();
		tree.text.sm.$value.fontSize = '{font.size.tiny}';
		const result = run( tree );
		expect( result.status ).not.toBe( 0 );
		expect( result.stderr ).toContain(
			'text.sm.fontSize → font.size.tiny'
		);
		expect( existsSync( join( result.dir, 'dist/tokens.css' ) ) ).toBe(
			false
		);
		rmSync( result.dir, { recursive: true, force: true } );
	} );

	it( 'reports out-of-date outputs in --check mode (CI job ui-tokens)', () => {
		const fresh = run( source(), [ '--check' ] );
		expect( fresh.status ).not.toBe( 0 );
		expect( fresh.stderr ).toContain( 'out of date' );
		rmSync( fresh.dir, { recursive: true, force: true } );

		const committed = spawnSync(
			process.execPath,
			[ SCRIPT, '--check', '--quiet' ],
			{
				encoding: 'utf8',
			}
		);
		expect( committed.stderr ).toBe( '' );
		expect( committed.status ).toBe( 0 );
	} );
} );
